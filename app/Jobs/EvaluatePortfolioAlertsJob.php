<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Alert\EvaluateAlert;
use App\Models\Alert;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Gate;

/**
 * Checks every enabled portfolio alert against the portfolio's latest daily change. Runs after the
 * daily changes are captured, so each alert is checked once per close.
 */
class EvaluatePortfolioAlertsJob implements ShouldQueue
{
    use Queueable;

    public function handle(EvaluateAlert $evaluateAlert): void
    {
        Alert::enabled()
            ->ofType(Alert::TYPE_PORTFOLIO)
            ->with(['user', 'portfolio'])
            ->each(function (Alert $alert) use ($evaluateAlert) {

                // a portfolio that's no longer shared with the user turns their alert off
                if ($alert->portfolio && ! Gate::forUser($alert->user)->allows('readOnly', $alert->portfolio)) {
                    $alert->update(['enabled' => false, 'off_reason' => Alert::OFF_REASON_LOST_ACCESS]);

                    return;
                }

                $evaluateAlert->handle($alert);
            });
    }
}
