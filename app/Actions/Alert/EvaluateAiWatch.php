<?php

declare(strict_types=1);

namespace App\Actions\Alert;

use App\Ai\Agents\EvaluateAlertConditionAgent;
use App\Models\Alert;
use App\Models\AlertFiring;
use App\Support\Ai;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

class EvaluateAiWatch
{
    /**
     * The value an AI watch's answer counts as: crossing from "no" (0) to "yes" (1) fires it.
     */
    public const MET = 1.0;

    public const NOT_MET = 0.0;

    public function __construct(protected EvaluateAlert $evaluateAlert) {}

    /**
     * Ask the model whether an AI watch's condition is true now, then run it through the same crossing
     * rules as other alerts: it fires when the answer turns from no to yes, and the first check only
     * records the starting answer.
     */
    public function handle(Alert $alert): ?AlertFiring
    {
        if (! Ai::enabled() || $alert->type !== Alert::TYPE_AI_WATCH || ! $alert->enabled) {
            return null;
        }

        // a portfolio that's no longer shared with the user turns their watch off, as for portfolio alerts
        if ($alert->portfolio_id && ! Gate::forUser($alert->user)->allows('readOnly', $alert->portfolio)) {
            $alert->update(['enabled' => false, 'off_reason' => Alert::OFF_REASON_LOST_ACCESS]);

            return null;
        }

        try {
            $answer = ReadAlertValue::asUser($alert->user, function () use ($alert) {
                $agent = EvaluateAlertConditionAgent::make(alert: $alert);

                return $agent->prompt($agent->condition())->toArray();
            });
        } catch (Throwable $e) {
            // a provider that's down skips this check rather than flipping the answer
            Log::warning('Could not check an AI watch.', ['alert_id' => $alert->id, 'error' => $e->getMessage()]);

            return null;
        }

        $met = (bool) ($answer['met'] ?? false);

        return $this->evaluateAlert->handle(
            $alert,
            $met ? self::MET : self::NOT_MET,
            message: trim((string) ($answer['message'] ?? '')) ?: null,
        );
    }
}
