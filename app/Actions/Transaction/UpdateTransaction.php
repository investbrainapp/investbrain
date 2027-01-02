<?php

declare(strict_types=1);

namespace App\Actions\Transaction;

use App\Models\Portfolio;
use App\Models\Transaction;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class UpdateTransaction
{
    public function __construct(private readonly TransactionRules $rules) {}

    /**
     * Validate, authorize, and update a transaction. Shared by the API controller and
     * the update-transaction MCP tool so both enforce identical rules.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(Transaction $transaction, array $data): Transaction
    {
        Gate::authorize('fullAccess', $transaction->portfolio);

        $portfolio = isset($data['portfolio_id'])
            ? (is_string($data['portfolio_id']) ? Portfolio::find($data['portfolio_id']) : null)
            : $transaction->portfolio;

        // moving a transaction also requires full access to the destination portfolio, checked before
        // validating for the same reason as in CreateTransaction; a missing one is left for validation to report
        if ($portfolio) {
            Gate::authorize('fullAccess', $portfolio);
        }

        // the quantity rule only runs when there's a quantity, but moving a transaction can oversell too
        if (Arr::hasAny($data, ['portfolio_id', 'symbol', 'transaction_type', 'date'])) {
            $data += ['quantity' => $transaction->quantity];
        }

        $validated = Validator::make($data, $this->rules->build($data, $portfolio, $transaction))->validate();

        $transaction->update($validated);

        return $transaction;
    }
}
