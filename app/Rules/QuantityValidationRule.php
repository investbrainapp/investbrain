<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Portfolio;
use App\Models\Transaction;
use App\Support\Quantity;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

class QuantityValidationRule implements ValidationRule
{
    /**
     * Create a new rule instance.
     *
     * @return void
     */
    public function __construct(
        protected ?Portfolio $portfolio,
        protected ?string $symbol,
        protected ?string $transactionType,
        protected string|Carbon|null $date,
        protected ?Transaction $transaction
    ) {}

    /**
     * Validate the attribute.
     */
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (is_null($this->portfolio) || is_null($this->symbol) || is_null($this->transactionType) || is_null($this->date)) {
            //
            $fail(__('The quantity must not be greater than the available quantity.'));

            return;
        }

        if ($this->transactionType == 'SELL') {

            $purchase_qty = (float) $this->portfolio->transactions()
                ->symbol($this->symbol)
                ->buy()
                ->beforeDate($this->date)
                ->sum('quantity');

            $sales_qty = (float) $this->portfolio->transactions()
                ->where('id', '!=', $this->transaction?->id)
                ->symbol($this->symbol)
                ->sell()
                ->beforeDate($this->date)
                ->sum('quantity');

            $maxQuantity = $purchase_qty - $sales_qty;

            if (Quantity::exceeds((float) $value, $maxQuantity)) {
                $fail(__('The quantity must not be greater than the available quantity.'));

                return;
            }
        }

        if ($date = $this->firstDateLeftShort((float) $value)) {
            $fail(__('This would leave fewer shares than were sold by :date.', ['date' => $date]));
        }
    }

    /**
     * The first date on which saving the transaction would leave more shares sold than bought.
     *
     * Dates that were already short, and don't get any shorter, are ignored so that existing
     * mistakes can still be corrected one transaction at a time.
     */
    private function firstDateLeftShort(float $quantity): ?string
    {
        $date = rescue(fn () => Carbon::parse($this->date)->toDateString(), null, false);

        if (is_null($date)) {
            return null; // left for the date's own rules to report
        }

        $symbol = strtoupper($this->symbol);
        $change = [
            'date' => $date,
            'quantity' => $this->transactionType === 'SELL' ? -$quantity : $quantity,
        ];

        $transaction = $this->transaction?->exists ? $this->transaction : null;
        $movedHolding = $transaction
            && ($transaction->portfolio_id !== $this->portfolio->id || $transaction->symbol !== $symbol);

        // a transaction that changes portfolio or symbol also takes its shares out of the holding it leaves
        return ($movedHolding ? $this->firstShortDateInHolding($transaction->portfolio_id, $transaction->symbol, null) : null)
            ?? $this->firstShortDateInHolding($this->portfolio->id, $symbol, $change);
    }

    /**
     * @param  array{date: string, quantity: float}|null  $change
     */
    private function firstShortDateInHolding(string $portfolioId, string $symbol, ?array $change): ?string
    {
        $before = Transaction::query()
            ->portfolio($portfolioId)
            ->symbol($symbol)
            ->get(['id', 'transaction_type', 'date', 'quantity'])
            ->map(fn (Transaction $transaction) => [
                'id' => $transaction->id,
                'date' => $transaction->date->toDateString(),
                'quantity' => $transaction->transaction_type === 'SELL' ? -$transaction->quantity : $transaction->quantity,
            ]);

        $after = $before->where('id', '!=', $this->transaction?->id)->when($change, fn ($rows) => $rows->push($change));

        $changesBefore = $before->groupBy('date')->map->sum('quantity');
        $changesAfter = $after->groupBy('date')->map->sum('quantity');

        $ownedBefore = $ownedAfter = 0.0;

        foreach ($changesBefore->keys()->merge($changesAfter->keys())->unique()->sort() as $date) {
            $ownedBefore += $changesBefore->get($date, 0);
            $ownedAfter += $changesAfter->get($date, 0);

            if (Quantity::exceeds(0, $ownedAfter) && Quantity::exceeds($ownedBefore, $ownedAfter)) {
                return $date;
            }
        }

        return null;
    }
}
