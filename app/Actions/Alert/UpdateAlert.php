<?php

declare(strict_types=1);

namespace App\Actions\Alert;

use App\Models\Alert;
use App\Support\Ai;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

        if (($data['enabled'] ?? false) && ! $alert->enabled && $alert->type === Alert::TYPE_AI_WATCH && ! Ai::enabled()) {
            throw ValidationException::withMessages(['enabled' => __('AI features are off on this server, so AI watches can\'t be turned on.')]);
        }

        $validated = Validator::make($data, [
            ...CreateAlert::rules($data, partial: true),
            // an alert keeps its own type even when that type can't be created now, so an AI watch can
            // still be turned off or edited while AI is off
            'type' => ['sometimes', Rule::in(array_unique([...CreateAlert::allowedTypes(), $alert->type]))],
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

        if (! in_array($alert->type, [Alert::TYPE_PORTFOLIO, Alert::TYPE_AI_WATCH], true)) {
            $alert->portfolio_id = null;
        }

        if ($alert->type !== Alert::TYPE_AI_WATCH) {
            $alert->prompt = null;
            $alert->check_frequency = null;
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
