<?php

declare(strict_types=1);

namespace App\Actions\Alert;

use App\Ai\Agents\WriteAlertMessageAgent;
use App\Models\Alert;
use App\Models\AlertFiring;
use App\Notifications\AlertTriggeredNotification;
use App\Support\Ai;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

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
     *
     * An AI watch passes its answer as the value and the model's message, which replaces the standard one.
     */
    public function handle(Alert $alert, ?float $value = null, ?string $message = null): ?AlertFiring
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
                $firing = $this->fire($alert, $value, $message);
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

    protected function fire(Alert $alert, float $value, ?string $aiMessage): AlertFiring
    {
        $title = $this->title($alert);
        $message = $aiMessage ?? $this->message($alert, $value);
        $writtenByAi = $aiMessage !== null;

        // the AI-written message replaces the standard one, so there's only ever one summary
        if (! $writtenByAi && $alert->ai_message && Ai::enabled()) {
            $written = $this->writeAiMessage($alert, $title, $message);

            if ($written !== null) {
                $message = $written;
                $writtenByAi = true;
            }
        }

        $alert->last_fired_at = now();

        if ($alert->repeat === Alert::REPEAT_ONCE) {
            $alert->enabled = false;
            $alert->off_reason = Alert::OFF_REASON_FIRED_ONCE;
        }

        $firing = $alert->firings()->create([
            'value' => $value,
            'title' => $title,
            'message' => $message,
            'written_by_ai' => $writtenByAi,
            'fired_at' => now(),
        ]);

        $alert->user->notify(new AlertTriggeredNotification($alert, $firing));

        return $firing;
    }

    /**
     * The model's version of the message, or null to keep the standard one when it can't be written.
     */
    protected function writeAiMessage(Alert $alert, string $title, string $standardMessage): ?string
    {
        try {
            $message = ReadAlertValue::asUser($alert->user, function () use ($alert, $title, $standardMessage) {
                $agent = WriteAlertMessageAgent::make(alert: $alert, title: $title, standardMessage: $standardMessage);

                return trim((string) $agent->prompt($agent->firing()));
            });

            return $message !== '' ? $message : null;
        } catch (Throwable $e) {
            Log::warning('Could not write an AI alert message.', ['alert_id' => $alert->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * e.g. "AAPL fell below $180.00"
     */
    protected function title(Alert $alert): string
    {
        if ($alert->type === Alert::TYPE_AI_WATCH) {
            return Str::limit((string) $alert->prompt, 120);
        }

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
        if ($alert->type === Alert::TYPE_AI_WATCH) {
            return __('The condition you asked AI to watch for is now true.');
        }

        return $alert->type === Alert::TYPE_PRICE
            ? __(':symbol is at :value.', ['symbol' => $alert->symbol, 'value' => $alert->formatValue($value)])
            : __(':what is at :value after today\'s close.', [
                'what' => $alert->subject().' '.mb_strtolower(Alert::metricLabel($alert->metric)),
                'value' => $alert->formatValue($value),
            ]);
    }
}
