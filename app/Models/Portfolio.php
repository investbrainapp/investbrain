<?php

declare(strict_types=1);

namespace App\Models;

use App\Interfaces\MarketData\MarketDataInterface;
use App\Notifications\InvitedOnboardingNotification;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Portfolio extends Model
{
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'title',
        'notes',
        'wishlist',
    ];

    public static ?string $owner_id = null;

    /**
     * The portfolio's totals in the signed-in user's display currency, once worked out
     *
     * @var array{currency: string, total_cost_basis: float, total_market_value: float, total_market_gain_dollars: float, realized_gain_dollars: float, total_dividends_earned: float}|null
     */
    protected ?array $totals = null;

    protected static function boot()
    {
        parent::boot();

        static::saved(function ($portfolio) {

            self::ensurePortfolioHasOwner($portfolio);
        });
    }

    protected $hidden = [];

    protected $casts = [
        'wishlist' => 'boolean',
    ];

    protected $with = ['users'];

    public function users()
    {
        return $this->belongsToMany(User::class)->withPivot(['owner', 'full_access', 'invite_accepted_at']);
    }

    public function holdings()
    {
        return $this->hasMany(Holding::class, 'portfolio_id')
            ->withMarketData()
            ->withPerformance();
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class)->orderBy('created_at', 'DESC');
    }

    public function daily_change()
    {
        return $this->hasMany(DailyChange::class);
    }

    public function chatWithConversation(): MorphOne
    {
        return $this->morphOne(ChatWithConversation::class, 'chatable')
            ->where('user_id', auth()->id());
    }

    /**
     * Ids of the portfolios a user has access to, as a subquery
     *
     * Filtering on these with whereIn() looks the rows up by portfolio_id, where whereHas() would check
     * each row of the table against the user's access in turn.
     */
    public static function idsForUser(?string $userId): QueryBuilder
    {
        return DB::table('portfolio_user')
            ->select('portfolio_user.portfolio_id')
            ->where('portfolio_user.user_id', $userId);
    }

    /**
     * Works out the totals of several portfolios with one query, ready for totals() to return
     *
     * @param  iterable<int, Portfolio>  $portfolios
     */
    public static function loadTotals(iterable $portfolios): void
    {
        $portfolios = collect($portfolios);

        $holdings = $portfolios->isEmpty()
            ? collect()
            : Holding::query()
                ->whereIn('holdings.portfolio_id', $portfolios->pluck('id'))
                ->withPortfolioMetrics()
                ->get()
                ->groupBy('portfolio_id');

        $currency = auth()->user()->getCurrency();

        $portfolios->each(function (Portfolio $portfolio) use ($holdings, $currency) {
            $metrics = $holdings->get($portfolio->id, collect());

            $portfolio->totals = [
                'currency' => $currency,
                'total_cost_basis' => (float) $metrics->sum('total_cost_basis'),
                'total_market_value' => (float) $metrics->sum('total_market_value'),
                'total_market_gain_dollars' => (float) $metrics->sum('total_market_gain_dollars'),
                'realized_gain_dollars' => (float) $metrics->sum('realized_gain_dollars'),
                'total_dividends_earned' => (float) $metrics->sum('total_dividends_earned'),
            ];
        });
    }

    /**
     * Cost basis, market value, gains and dividends across the portfolio's holdings, in the signed-in user's display currency
     *
     * @return array{currency: string, total_cost_basis: float, total_market_value: float, total_market_gain_dollars: float, realized_gain_dollars: float, total_dividends_earned: float}
     */
    public function totals(): array
    {
        if (is_null($this->totals)) {
            self::loadTotals([$this]);
        }

        return $this->totals;
    }

    /**
     * Ids of the portfolios that aren't wishlists, as a subquery
     */
    public static function idsWithoutWishlists(): QueryBuilder
    {
        return DB::table('portfolios')
            ->select('portfolios.id')
            ->where('portfolios.wishlist', 0);
    }

    public function scopeMyPortfolios($query)
    {
        return $query->whereHas('users', function ($query) {
            $query->where('user_id', auth()->user()->id);
        });
    }

    public function scopeFullAccess($query, $user_id = null)
    {
        return $query->whereHas('users', function ($query) use ($user_id) {
            $query->where('user_id', $user_id ?? auth()->user()->id)
                ->where(function ($query) {
                    $query->where('full_access', true)
                        ->orWhere('owner', true);
                });
        });
    }

    public function scopeWithoutWishlists($query)
    {
        return $query->where(['wishlist' => false]);
    }

    public function setOwnerIdAttribute($value)
    {
        // enable queued jobs to create portfolios with owners
        if (! auth()->user()?->id && ! $this->owner_id) {
            static::$owner_id = $value;
        }
    }

    public function getOwnerIdAttribute()
    {
        return $this->owner?->id;
    }

    public function getOwnerAttribute()
    {
        // always reload: the owner is attached right after the portfolio is saved, so an already
        // loaded users relation can be missing it
        $this->load('users');

        return $this->users->where('pivot.owner', true)->first();
    }

    public static function ensurePortfolioHasOwner(self $portfolio)
    {
        // make sure we don't remove owner access
        if (! $portfolio->owner_id) {
            $owner[static::$owner_id ?? auth()->user()->id] = ['owner' => true];

            // save
            $portfolio->users()->sync($owner);
            static::$owner_id = null;
        }
    }

    /**
     * Writes daily change history for a portfolio to the database
     */
    public function syncDailyChanges(): void
    {
        $holdings = $this->holdings()
            ->with('market_data')
            ->join('transactions', function ($join) {
                $join->on('transactions.symbol', '=', 'holdings.symbol')
                    ->where('transactions.portfolio_id', '=', $this->id);
            })
            ->select('holdings.symbol', 'holdings.portfolio_id', DB::raw('min(transactions.date) as first_transaction_date')) // get first transaction date
            ->groupBy(['holdings.symbol', 'holdings.portfolio_id'])
            ->get();

        $total_performance = [];

        // get unique currencies for holdings
        $currency_rates = [];
        foreach ($holdings->groupBy('market_data.currency')->keys() as $currency) {
            $currency_rates[$currency] = CurrencyRate::timeSeriesRates($currency, $holdings->min('first_transaction_date'), now());
        }

        $holdings->each(function ($holding) use (&$total_performance, $currency_rates) {

            $period = CarbonPeriod::create(
                $holding->first_transaction_date,
                now()->isBefore(Carbon::parse(config('investbrain.daily_change_time_of_day')))
                    ? now()->subDay()
                    : now()
            );

            $daily_performance = $holding->dailyPerformance($holding->first_transaction_date, now());
            $all_history = MarketData::preloadedHistory($holding->symbol, $holding->first_transaction_date)
                ?? app(MarketDataInterface::class)->history($holding->symbol, $holding->first_transaction_date, now());

            $holding_performance = [];

            foreach ($period as $date) {
                $date = $date->toDateString();

                $close = $this->getMostRecentCloseData($all_history, $date);

                $total_market_value = $daily_performance->get($date)->owned * $close;

                if (Carbon::parse($date)->isWeekday()) {

                    $holding_performance[$date] = [
                        'date' => $date,
                        'portfolio_id' => $this->id,
                        'total_market_value' => $total_market_value * (1 / Arr::get($currency_rates[$holding->market_data->currency], $date, 1)),
                    ];
                }
            }

            foreach ($holding_performance as $date => $performance) {
                if (Arr::get($total_performance, $date) == null) {

                    $total_performance[$date] = $performance;

                } else {

                    $total_performance[$date]['total_market_value'] += $performance['total_market_value'];
                }
            }
        });

        if (! empty($total_performance)) {
            DB::transaction(function () use ($total_performance) {

                // delete old history
                $firstDate = array_keys($total_performance)[0];
                $this->daily_change()->where('date', '<', $firstDate)->delete();

                // upsert new history
                $this->daily_change()->upsert(
                    $total_performance,
                    ['date', 'portfolio_id'],
                    [
                        'total_market_value',
                    ]
                );
            });
        }

        // the chart opens on either of these, depending on the time of year
        foreach (['YTD', '1Y'] as $scope) {
            cache()->forget('graph-'.$scope.'-'.$this->id);
            cache()->forget('graph-'.$scope.'-'.request()->user()?->id);
        }
    }

    protected function getMostRecentCloseData($history, $date, $i = 0, $max_attempts = 5)
    {
        $close = Arr::get($history, "$date.close", 0);

        if (! $close && $i < $max_attempts) {

            $i++;

            $date = Carbon::parse($date)->subDay()->toDateString();

            return $this->getMostRecentCloseData($history, $date, $i);
        }

        return $close;
    }

    public function getFormattedHoldings()
    {
        $formattedHoldings = '';
        foreach ($this->holdings as $holding) {
            $formattedHoldings .= ' * Holding of '.$holding->market_data->name.' ('.$holding->symbol.')'
                                    .'; with '.($holding->quantity > 0 ? $holding->quantity : 'ZERO').' shares'
                                    .'; avg cost basis '.$holding->average_cost_basis
                                    .'; curr market value '.$holding->market_data->market_value
                                    .'; unrealized gains '.$holding->market_gain_dollars
                                    .'; realized gains '.$holding->realized_gain_dollars
                                    .'; dividends earned '.$holding->dividends_earned
                                    ."\n\n";
        }

        return $formattedHoldings;
    }

    /**
     * Share a portfolio with a user
     */
    public function share(string $email, bool $fullAccess = false): void
    {
        // emails are stored in lower case, so look the address up the same way
        $email = Str::lower(trim($email));

        $user = User::firstOrCreate([
            'email' => $email,
        ], [
            'name' => Str::title(Str::before($email, '@')),
        ]);

        $permissions[$user->id] = [
            'full_access' => $fullAccess,
        ];

        $sync = $this->users()->syncWithoutDetaching($permissions);

        if (! empty($sync['attached'])) {

            foreach ($sync['attached'] as $newUserId) {
                User::find($newUserId)->notify(new InvitedOnboardingNotification($this, auth()->user()));
            }
        }
    }

    /**
     * Un-share a portfolio
     */
    public function unShare(string $userId): void
    {
        $this->users()->detach($userId);
    }
}
