<?php

declare(strict_types=1);

namespace App\Actions\Alert;

use App\Models\Alert;
use App\Models\AlertFiring;
use App\Notifications\AlertTriggeredNotification;

class EvaluateAlert
{
    public function __construct(protected ReadAlertValue $readAlertValue) {}

    /**
     * Check an alert against its current value, firing it if the value has just crossed its line.
     *
     * The first check only records which side of the line the value is on. After that the alert fires
     * when it is armed and the value is past the line. Firing disarms it: a fire-once alert turns
     * itself off, and an every-crossing alert re-arms once the value has moved back across the line.
     * Price alerts fire at most once a day.
     */
    public function handle(Alert $alert, ?float $value = null): ?AlertFiring
    {
        $value ??= $this->readAlertValue->handle($alert);

        if ($value === null || ! $alert->enabled || $alert->threshold === null) {
            return null;
        }

        $isPast = $alert->isPast($value);
        $firing = null;

        if ($alert->was_past === null) {
            // the starting point: wait for the value to cross, even if it's already past the line
            $alert->armed = ! $isPast;
        } elseif (! $alert->armed) {
            $alert->armed = $alert->hasMovedBack($value);
        } elseif ($isPast) {
            $alert->armed = false;

            if (! $this->firedToday($alert)) {
                $firing = $this->fire($alert, $value);
            }
        }

        $alert->was_past = $isPast;
        $alert->last_value = $value;
        $alert->last_checked_at = now();
        $alert->save();

        return $firing;
    }

    protected function firedToday(Alert $alert): bool
    {
        return $alert->type === Alert::TYPE_PRICE && $alert->last_fired_at?->isToday();
    }

    protected function fire(Alert $alert, float $value): AlertFiring
    {
        $alert->last_fired_at = now();

        if ($alert->repeat === Alert::REPEAT_ONCE) {
            $alert->enabled = false;
            $alert->off_reason = Alert::OFF_REASON_FIRED_ONCE;
        }

        $firing = $alert->firings()->create([
            'value' => $value,
            'title' => $this->title($alert),
            'message' => $this->message($alert, $value),
            'fired_at' => now(),
        ]);

        $alert->user->notify(new AlertTriggeredNotification($alert, $firing));

        return $firing;
    }

    /**
     * e.g. "AAPL fell below $180.00"
     */
    protected function title(Alert $alert): string
    {
        $what = $alert->type === Alert::TYPE_PRICE
            ? $alert->subject()
            : $alert->subject().' '.mb_strtolower(Alert::metricLabel($alert->metric));

        return $alert->direction === Alert::DIRECTION_ABOVE
            ? __(':what rose above :value', ['what' => $what, 'value' => $alert->formatValue($alert->threshold)])
            : __(':what fell below :value', ['what' => $what, 'value' => $alert->formatValue($alert->threshold)]);
    }

    /**
     * The standard message: what the value is now.
     */
    protected function message(Alert $alert, float $value): string
    {
        return $alert->type === Alert::TYPE_PRICE
            ? __(':symbol is at :value.', ['symbol' => $alert->symbol, 'value' => $alert->formatValue($value)])
            : __(':what is at :value after today\'s close.', [
                'what' => $alert->subject().' '.mb_strtolower(Alert::metricLabel($alert->metric)),
                'value' => $alert->formatValue($value),
            ]);
    }
}
