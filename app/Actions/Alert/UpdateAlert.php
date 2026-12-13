<?php

declare(strict_types=1);

namespace App\Actions\Alert;

use App\Models\Alert;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class UpdateAlert
{
    public function __construct(protected EvaluateAlert $evaluateAlert) {}

    /**
     * Validate, authorize, and update an alert. Turning an alert back on, or changing what it watches,
     * starts it fresh: it records where the value is now and fires on the next crossing.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(Alert $alert, array $data): Alert
    {
        Gate::authorize('manage', $alert);

        // validate against the alert's type unless the update changes it
        $data = CreateAlert::normalize([...['type' => $alert->type], ...$data]);

        $validated = Validator::make($data, [
            ...CreateAlert::rules($data, partial: true),
            'enabled' => ['sometimes', 'boolean'],
        ])->validate();

        if (array_key_exists('portfolio_id', $validated)) {
            CreateAlert::authorizePortfolio($validated['portfolio_id']);
        }

        $turningOn = ($validated['enabled'] ?? false) && ! $alert->enabled;
        $startOver = $turningOn || CreateAlert::changesCondition($alert, $validated);

        $alert->fill($validated);

        // a price alert watches a symbol and a portfolio alert a portfolio, never both
        if ($alert->type !== Alert::TYPE_PRICE) {
            $alert->symbol = null;
        }

        if ($alert->type !== Alert::TYPE_PORTFOLIO) {
            $alert->portfolio_id = null;
        }

        // turned off by hand, so there's no reason to show
        if (array_key_exists('enabled', $validated) && ! $alert->enabled) {
            $alert->off_reason = null;
        }

        if ($startOver) {
            $alert->fill(['off_reason' => null, 'was_past' => null, 'armed' => true]);
        }

        $alert->save();

        if ($startOver && $alert->enabled) {
            CreateAlert::recordStartingPoint($alert, $this->evaluateAlert);
        }

        return $alert->refresh();
    }
}
