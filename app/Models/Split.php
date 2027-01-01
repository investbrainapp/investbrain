<?php

declare(strict_types=1);

namespace App\Models;

use App\Interfaces\MarketData\MarketDataInterface;
use App\Jobs\SyncDailyChangesJob;
use App\Traits\HasMarketData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Split extends Model
{
    use HasFactory;
    use HasMarketData;
    use HasUuids;

    protected $fillable = [
        'symbol',
        'date',
        'new_shares',
        'old_shares',
    ];

    protected $hidden = [];

    protected $casts = [
        'date' => 'datetime',
        'last_date' => 'datetime',
        'dividends_adjusted_at' => 'datetime',
        'new_shares' => 'float',
        'old_shares' => 'float',
    ];

    public function holdings(): HasMany
    {
        return $this->hasMany(Holding::class, 'symbol', 'symbol');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'symbol', 'symbol');
    }

    /**
     * The splits of symbols the signed-in user had already bought when the split happened, optionally in one portfolio
     */
    public function scopeMySplits(Builder $query, ?string $portfolioId = null): Builder
    {
        return $query->whereExists(
            fn ($transactions) => $transactions->from('transactions')
                ->whereColumn('transactions.symbol', 'splits.symbol')
                ->whereRaw(Transaction::dateSql('transactions.date').' <= '.Transaction::dateSql('splits.date'))
                ->whereIn('transactions.portfolio_id', Portfolio::idsForUser(auth()->id()))
                ->when($portfolioId, fn ($transactions) => $transactions->where('transactions.portfolio_id', $portfolioId))
        );
    }

    /**
     * Transactions that were restated for this split
     */
    public function adjustedTransactions(): BelongsToMany
    {
        return $this->belongsToMany(Transaction::class)->withTimestamps();
    }

    /**
     * Grab new split data
     */
    public static function refreshSplitData(string $symbol): void
    {
        // dates for split data
        $splits_meta = self::where(['symbol' => $symbol])
            ->selectRaw('COUNT(symbol) as total_splits')
            ->selectRaw('MAX(date) as last_date')
            ->get()
            ->first();

        // assume need to populate all split data because it didnt exist before
        $start_date = new \DateTime('@0');
        $end_date = now();

        // nope, need to populate newer split data
        if ($splits_meta->total_splits) {

            $start_date = $splits_meta->last_date->addHours(48);
            $end_date = now();
        }

        // get some data
        if ($split_data = collect() && $start_date && $end_date) {
            $split_data = app(MarketDataInterface::class)->splits($symbol, $start_date, $end_date);
        }

        // an announced split can still change, so it is picked up once it has taken effect
        $split_data = $split_data->reject(
            fn ($split) => Carbon::parse($split['date'])->isAfter(now()->endOfDay())
                || $split->getNewShares() <= 0
                || $split->getOldShares() <= 0
        );

        if ($split_data->isNotEmpty()) {

            // insert records
            (new self)->insertOrIgnore($split_data->map(function ($split) {

                return [
                    'id' => Str::uuid()->toString(),
                    'symbol' => $split->getSymbol(),
                    'date' => $split['date'],
                    'new_shares' => $split->getNewShares(),
                    'old_shares' => $split->getOldShares(),
                ];
            })->values()->toArray());
        }

        // sync to transactions
        self::syncToTransactions($symbol);
    }

    /**
     * Restates the transactions of every holding of a symbol for the splits that took effect
     * since the holding last synced its splits.
     *
     * Transactions dated before a split are rewritten in post-split terms (the quantity is multiplied
     * by the split ratio and prices are divided by it), so the shares owned reflect the split while
     * the total cost and realized gains stay the same. Transactions added to a holding afterwards are
     * taken to be in post-split terms already, the way a broker shows them.
     */
    public static function syncToTransactions(string $symbol): void
    {
        $splits = self::where(['symbol' => $symbol])
            ->whereDate('date', '<=', now()->toDateString())
            ->orderBy('date', 'ASC')
            ->get();

        if ($splits->isEmpty()) {

            return;
        }

        $dividends_were_adjusted = $splits
            ->filter(fn (Split $split) => is_null($split->dividends_adjusted_at))
            ->each(fn (Split $split) => $split->applyToDividends())
            ->isNotEmpty();

        Holding::where(['symbol' => $symbol])
            ->get()
            ->each(function (Holding $holding) use ($splits) {

                $pending_splits = $splits->filter(
                    fn (Split $split) => is_null($holding->splits_synced_at)
                        || $split->date->toDateString() > $holding->splits_synced_at->toDateString()
                );

                if ($pending_splits->isEmpty()) {

                    return;
                }

                DB::transaction(function () use ($holding, $pending_splits) {

                    $pending_splits->each(
                        fn (Split $split) => $split->applyToTransactions($holding->portfolio_id)
                    );

                    $holding->splits_synced_at = now();

                    $holding->syncTransactionsAndDividends();
                });

                self::portfolioChanged($holding->portfolio_id);
            });

        if ($dividends_were_adjusted) {

            Dividend::syncHoldings($symbol);
        }
    }

    /**
     * Restates a portfolio's transactions dated before this split in post-split terms, and records
     * which transactions were restated. Returns how many were.
     */
    public function applyToTransactions(string $portfolio_id): int
    {
        [$new_shares, $old_shares] = $this->shareRatio();

        if ($new_shares <= 0 || $new_shares == $old_shares) {

            return 0;
        }

        $transactions = DB::table('transactions')
            ->where([
                'portfolio_id' => $portfolio_id,
                'symbol' => $this->symbol,
            ])
            ->whereDate('date', '<', $this->date->toDateString())
            ->whereNotIn('id', DB::table('split_transaction')->where('split_id', $this->id)->select('transaction_id'))
            ->get();

        self::restateTransactions($transactions, $new_shares, $old_shares);

        $this->adjustedTransactions()->attach($transactions->pluck('id'));

        return $transactions->count();
    }

    /**
     * Restates per share dividend amounts that were recorded before this split in post-split terms.
     *
     * Dividends fetched after a split are already split adjusted by the market data provider, so
     * only those fetched before it took effect are changed.
     */
    public function applyToDividends(): void
    {
        [$new_shares, $old_shares] = $this->shareRatio();

        if ($new_shares > 0 && $new_shares != $old_shares) {

            $this->dividendsRecordedBefore()->each(
                fn (object $dividend) => self::restateDividend($dividend, $old_shares, $new_shares)
            );
        }

        $this->dividends_adjusted_at = now();
        $this->save();
    }

    /**
     * Undoes this split everywhere it was applied, for when a market data provider reported a split
     * that didn't happen. The split stays on record so it isn't fetched and applied again.
     *
     * @return int how many transactions were restored
     */
    public function revert(): int
    {
        [$new_shares, $old_shares] = $this->shareRatio();

        return DB::transaction(function () use ($new_shares, $old_shares) {

            $transactions = DB::table('transactions')
                ->whereIn('id', DB::table('split_transaction')->where('split_id', $this->id)->select('transaction_id'))
                ->get();

            // the other way around puts the original numbers back
            self::restateTransactions($transactions, $old_shares, $new_shares);

            $this->adjustedTransactions()->detach();

            if ($this->dividends_adjusted_at) {

                $this->dividendsRecordedBefore()->each(
                    fn (object $dividend) => self::restateDividend($dividend, $new_shares, $old_shares)
                );
            }

            // holdings that hadn't picked up the split yet shouldn't pick it up later either
            Holding::where(['symbol' => $this->symbol])
                ->where(fn ($query) => $query
                    ->whereNull('splits_synced_at')
                    ->orWhereDate('splits_synced_at', '<', $this->date->toDateString())
                )
                ->update(['splits_synced_at' => now()]);

            Holding::where(['symbol' => $this->symbol])
                ->get()
                ->each(function (Holding $holding) {

                    $holding->syncTransactionsAndDividends();

                    self::portfolioChanged($holding->portfolio_id);
                });

            return $transactions->count();
        });
    }

    /**
     * Folds the zero cost "split" transactions created by older versions into the transactions that
     * came before them, then applies any split those versions left out (they skipped holdings that
     * had been sold).
     *
     * A split transaction is left alone when the shares it was calculated from can't be worked out.
     *
     * @return array{converted: int, skipped: int}
     */
    public static function convertLegacySplitTransactions(): array
    {
        $results = ['converted' => 0, 'skipped' => 0];

        DB::table('transactions')
            ->where('split', true)
            ->orderBy('date')
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn (object $split_transaction) => $split_transaction->portfolio_id.'|'.$split_transaction->symbol)
            ->each(function (Collection $split_transactions) use (&$results) {

                $first = $split_transactions->first();

                DB::transaction(function () use ($split_transactions, $first, &$results) {

                    foreach ($split_transactions as $split_transaction) {

                        self::convertLegacySplitTransaction($split_transaction)
                            ? $results['converted']++
                            : $results['skipped']++;
                    }

                    $holding = Holding::where([
                        'portfolio_id' => $first->portfolio_id,
                        'symbol' => $first->symbol,
                    ])->first();

                    if (is_null($holding)) {

                        return;
                    }

                    // these splits are accounted for, so they must not be applied again
                    $last_split_date = Carbon::parse($split_transactions->max('date'))->toDateString();

                    if (is_null($holding->splits_synced_at) || $holding->splits_synced_at->toDateString() < $last_split_date) {

                        $holding->splits_synced_at = now();
                    }

                    $holding->syncTransactionsAndDividends();
                });

                self::portfolioChanged($first->portfolio_id);
            });

        self::query()
            ->distinct()
            ->pluck('symbol')
            ->each(fn (string $symbol) => self::syncToTransactions($symbol));

        return $results;
    }

    /**
     * New shares and the old shares they replace, i.e. [10, 1] for a 10-for-1 split or [1, 10] for a
     * 1-for-10 reverse split. Keeping both sides avoids rounding errors like 300 shares x 0.3333 = 99.99 shares.
     *
     * @return array{0: float, 1: float}
     */
    public function shareRatio(): array
    {
        return [(float) $this->new_shares, (float) $this->old_shares];
    }

    /**
     * The split as old shares to new shares, i.e. "1:10" for a 10-for-1 split
     */
    public function ratioLabel(): string
    {
        [$new_shares, $old_shares] = $this->shareRatio();

        return $old_shares.':'.$new_shares;
    }

    /**
     * Finds the simplest whole number ratio for a split given as one number (new shares for each old share),
     * for market data providers that don't report both sides and for splits saved by older versions.
     *
     * Such a number is often rounded to four decimal places (0.3333 for a 1-for-3 reverse split), so one
     * with that few decimals also matches a ratio it could have been rounded from.
     *
     * @return array{0: float, 1: float}
     */
    public static function toRatio(float $split_amount): array
    {
        $is_rounded = abs($split_amount - round($split_amount, 4)) < 1e-9;

        foreach ($is_rounded ? [1e-9, 5e-5] : [1e-9] as $tolerance) {

            for ($old_shares = 1; $old_shares <= 1000; $old_shares++) {

                $new_shares = round($split_amount * $old_shares);

                if ($new_shares > 0 && abs($split_amount - ($new_shares / $old_shares)) <= $tolerance) {

                    return [$new_shares, (float) $old_shares];
                }
            }
        }

        return [$split_amount, 1.0];
    }

    /**
     * Folds one legacy split transaction into the transactions it was calculated from
     */
    protected static function convertLegacySplitTransaction(object $split_transaction): bool
    {
        // a transaction recorded after the split transaction wasn't counted in it, and was entered in post-split terms
        $transactions = DB::table('transactions')
            ->where([
                'portfolio_id' => $split_transaction->portfolio_id,
                'symbol' => $split_transaction->symbol,
            ])
            ->where('id', '!=', $split_transaction->id)
            ->whereDate('date', '<', Carbon::parse($split_transaction->date)->toDateString())
            ->when($split_transaction->created_at, fn ($query) => $query->where(
                fn ($query) => $query
                    ->whereNull('created_at')
                    ->orWhere('created_at', '<=', $split_transaction->created_at)
            ))
            ->get();

        $shares_owned = $transactions->sum(
            fn (object $transaction) => $transaction->transaction_type === 'SELL' ? -$transaction->quantity : $transaction->quantity
        );

        $shares_after = $shares_owned + $split_transaction->quantity;

        if ($shares_owned <= 0 || $shares_after <= 0) {

            return false;
        }

        [$new_shares, $old_shares] = self::toRatio(round($shares_after / $shares_owned, 4));

        // use the recorded split when it agrees with the shares that were added, as it is exact
        $split = self::where(['symbol' => $split_transaction->symbol])
            ->whereDate('date', Carbon::parse($split_transaction->date)->toDateString())
            ->first();

        if ($split) {

            [$split_new_shares, $split_old_shares] = $split->shareRatio();

            $shares_after_split = $shares_owned * $split_new_shares / $split_old_shares;

            if (abs($shares_after_split - $shares_after) > $shares_after * 0.01) {

                $split = null;
            } else {

                [$new_shares, $old_shares] = [$split_new_shares, $split_old_shares];
            }
        }

        self::restateTransactions($transactions, $new_shares, $old_shares);

        $split?->adjustedTransactions()->syncWithoutDetaching($transactions->pluck('id'));

        DB::table('transactions')->where('id', $split_transaction->id)->delete();

        return true;
    }

    /**
     * Dividends dated before this split that were fetched before it took effect
     *
     * @return Collection<int, object>
     */
    protected function dividendsRecordedBefore(): Collection
    {
        return DB::table('dividends')
            ->where(['symbol' => $this->symbol])
            ->whereDate('date', '<', $this->date->toDateString())
            ->where('created_at', '<', $this->date->copy()->startOfDay())
            ->get();
    }

    /**
     * Multiplies quantities by new shares over old shares, and divides prices by the same
     *
     * @param  Collection<int, object>  $transactions
     */
    protected static function restateTransactions(Collection $transactions, float $new_shares, float $old_shares): void
    {
        $price = fn (mixed $value) => is_null($value) ? null : $value * $old_shares / $new_shares;

        // without model events, as the holding is synced once after all of its transactions are restated
        $transactions->each(fn (object $transaction) => DB::table('transactions')
            ->where('id', $transaction->id)
            ->update([
                'quantity' => $transaction->quantity * $new_shares / $old_shares,
                'cost_basis' => $price($transaction->cost_basis),
                'sale_price' => $price($transaction->sale_price),
                'cost_basis_base' => $price($transaction->cost_basis_base),
                'sale_price_base' => $price($transaction->sale_price_base),
                'updated_at' => now(),
            ])
        );
    }

    /**
     * Multiplies a per share dividend amount by the first number over the second
     */
    protected static function restateDividend(object $dividend, float $multiply_by, float $divide_by): void
    {
        DB::table('dividends')
            ->where('id', $dividend->id)
            ->update([
                'dividend_amount' => $dividend->dividend_amount * $multiply_by / $divide_by,
                'dividend_amount_base' => $dividend->dividend_amount_base * $multiply_by / $divide_by,
            ]);
    }

    /**
     * A portfolio's history changed, so its cached metrics and daily performance are out of date
     */
    protected static function portfolioChanged(string $portfolio_id): void
    {
        cache()->forget('portfolio-metrics-'.$portfolio_id);

        if (config('app.env') != 'testing' && ($portfolio = Portfolio::find($portfolio_id))) {

            SyncDailyChangesJob::dispatch($portfolio);
        }
    }
}
