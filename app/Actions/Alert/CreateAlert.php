<?php

declare(strict_types=1);

namespace App\Actions\Alert;

use App\Models\Alert;
use App\Models\MarketData;
use App\Models\Portfolio;
use App\Rules\SymbolValidationRule;
use App\Rules\WebhookUrl;
use App\Support\Ai;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CreateAlert
{
    public function __construct(protected EvaluateAlert $evaluateAlert) {}

    /**
     * Validate and create an alert for the signed-in user, then record where its value starts. Shared
     * by the alert form and the create-alert MCP tool so both enforce identical rules.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data): Alert
    {
        $data = static::normalize($data);

        $validated = Validator::make($data, static::rules($data))
            ->after(function ($validator) use ($data) {
                if (($data['type'] ?? null) === Alert::TYPE_AI_WATCH && static::reachedAiWatchLimit()) {
                    $validator->errors()->add('type', trans_choice('You can have up to :count AI watch.|You can have up to :count AI watches.', static::aiWatchLimit(), ['count' => static::aiWatchLimit()]));
                }
            })
            ->validate();

        static::authorizePortfolio($validated['portfolio_id'] ?? null);

        $alert = Alert::create([
            ...$validated,
            'check_frequency' => $validated['type'] === Alert::TYPE_AI_WATCH ? ($validated['check_frequency'] ?? Alert::FREQUENCY_DAILY) : null,
            'user_id' => auth()->id(),
            'enabled' => true,
            'armed' => true,
            'was_past' => null,
        ]);

        static::recordStartingPoint($alert, $this->evaluateAlert);

        return $alert->refresh();
    }

    /**
     * Upper-case the symbol and fill in the metric a price alert always watches.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data): array
    {
        if (isset($data['symbol']) && is_string($data['symbol'])) {
            $data['symbol'] = mb_strtoupper(trim($data['symbol']));
        }

        if (($data['type'] ?? null) === Alert::TYPE_PRICE) {
            $data['metric'] = Alert::METRIC_PRICE;
        }

        // an AI watch fires when the answer turns from no (0) to yes (1)
        if (($data['type'] ?? null) === Alert::TYPE_AI_WATCH) {
            $data['metric'] = Alert::METRIC_AI;
            $data['direction'] = Alert::DIRECTION_ABOVE;
            $data['threshold'] = EvaluateAiWatch::MET;
        }

        if (! Ai::enabled()) {
            unset($data['ai_message']);
        }

        if (array_key_exists('webhook_url', $data) && blank($data['webhook_url'])) {
            $data['webhook_url'] = null;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array<int, mixed>>
     */
    public static function rules(array $data, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $type = $data['type'] ?? null;

        return [
            'type' => [$required, Rule::in(static::allowedTypes())],
            'symbol' => $type === Alert::TYPE_PRICE ? [$required, 'string', new SymbolValidationRule] : ['prohibited'],
            'portfolio_id' => in_array($type, [Alert::TYPE_PORTFOLIO, Alert::TYPE_AI_WATCH], true) ? ['nullable', 'string', Rule::exists('portfolios', 'id')] : ['prohibited'],
            'metric' => [$required, Rule::in(match ($type) {
                Alert::TYPE_PORTFOLIO => Alert::PORTFOLIO_METRICS,
                Alert::TYPE_AI_WATCH => [Alert::METRIC_AI],
                default => [Alert::METRIC_PRICE],
            })],
            'prompt' => $type === Alert::TYPE_AI_WATCH ? [$required, 'string', 'min:10', 'max:'.Alert::PROMPT_MAX_LENGTH] : ['prohibited'],
            'check_frequency' => $type === Alert::TYPE_AI_WATCH ? ['sometimes', Rule::in([Alert::FREQUENCY_DAILY, Alert::FREQUENCY_WEEKLY])] : ['prohibited'],
            'ai_message' => ['sometimes', 'boolean'],
            'direction' => [$required, Rule::in([Alert::DIRECTION_ABOVE, Alert::DIRECTION_BELOW])],
            'threshold' => [$required, 'numeric', ...($type === Alert::TYPE_PRICE ? ['gt:0'] : [])],
            'repeat' => ['sometimes', Rule::in([Alert::REPEAT_ONCE, Alert::REPEAT_EVERY_CROSSING])],
            'notify_email' => ['sometimes', 'boolean'],
            'webhook_url' => ['sometimes', 'nullable', 'string', 'max:2048', new WebhookUrl],
        ];
    }

    /**
     * The alert types that can be created.
     *
     * @return list<string>
     */
    public static function allowedTypes(): array
    {
        return Ai::enabled()
            ? [Alert::TYPE_PRICE, Alert::TYPE_PORTFOLIO, Alert::TYPE_AI_WATCH]
            : [Alert::TYPE_PRICE, Alert::TYPE_PORTFOLIO];
    }

    /**
     * How many AI watches each person can have, since every check calls the AI provider.
     */
    public static function aiWatchLimit(): int
    {
        return max(0, (int) config('investbrain.alerts.ai_watch_limit'));
    }

    public static function reachedAiWatchLimit(): bool
    {
        return Alert::myAlerts()->ofType(Alert::TYPE_AI_WATCH)->count() >= static::aiWatchLimit();
    }

    /**
     * A portfolio alert needs access to the portfolio it watches.
     */
    public static function authorizePortfolio(?string $portfolioId): void
    {
        if ($portfolioId) {
            Gate::authorize('readOnly', Portfolio::findOrFail($portfolioId));
        }
    }

    /**
     * Read the alert's value so it waits for the next crossing, fetching a price that's never been looked up.
     */
    public static function recordStartingPoint(Alert $alert, EvaluateAlert $evaluateAlert): void
    {
        if ($alert->type === Alert::TYPE_PRICE) {
            MarketData::getMarketData($alert->symbol);
        }

        $evaluateAlert->handle($alert);
    }

    /**
     * The fields that decide when an alert fires; changing any of them starts it over.
     *
     * @return list<string>
     */
    public static function conditionFields(): array
    {
        return ['type', 'symbol', 'portfolio_id', 'metric', 'direction', 'threshold', 'prompt'];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function changesCondition(Alert $alert, array $validated): bool
    {
        return collect(Arr::only($validated, static::conditionFields()))
            ->contains(fn ($value, $field) => $alert->getAttribute($field) != $value);
    }
}
