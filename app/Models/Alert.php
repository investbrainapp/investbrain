<?php

declare(strict_types=1);

namespace App\Models;

use Closure;
use Database\Factories\AlertFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;

/**
 * A rule that notifies its user when a value crosses a line.
 *
 * Alerts fire on the crossing, never while the value stays past the line. An alert starts by
 * recording which side of the line the value is on, so one created while the value is already
 * past the line waits for the next crossing.
 *
 * The settings a user picks in the form (direction, threshold, prompt, check frequency, repeat and
 * delivery) are stored together in the `options` JSON column and read and written as ordinary
 * attributes, such as `$alert->threshold`.
 *
 * @property string|null $direction
 * @property float|null $threshold
 * @property string|null $prompt
 * @property string|null $check_frequency
 * @property string $repeat
 * @property bool $notify_email
 * @property string|null $webhook_url
 * @property bool $ai_message
 */
class Alert extends Model
{
    /** @use HasFactory<AlertFactory> */
    use HasFactory;

    use HasUuids;

    public const TYPE_PRICE = 'price';

    public const TYPE_PORTFOLIO = 'portfolio';

    public const TYPE_AI_WATCH = 'ai_watch';

    public const METRIC_PRICE = 'price';

    public const METRIC_MARKET_GAIN_PERCENT = 'market_gain_percent';

    public const METRIC_MARKET_GAIN = 'market_gain';

    public const METRIC_MARKET_VALUE = 'market_value';

    public const METRIC_DAY_CHANGE_PERCENT = 'day_change_percent';

    public const METRIC_AI = 'ai';

    public const DIRECTION_ABOVE = 'above';

    public const DIRECTION_BELOW = 'below';

    public const REPEAT_ONCE = 'once';

    public const REPEAT_EVERY_CROSSING = 'every_crossing';

    public const OFF_REASON_FIRED_ONCE = 'fired_once';

    public const OFF_REASON_AI_DISABLED = 'ai_disabled';

    public const OFF_REASON_LOST_ACCESS = 'lost_access';

    /**
     * How far back past the line a price must move before an every-crossing price alert can fire again,
     * so a price hovering around the line doesn't fire over and over.
     */
    public const FREQUENCY_DAILY = 'daily';

    public const FREQUENCY_WEEKLY = 'weekly';

    /**
     * The longest condition an AI watch can be given.
     */
    public const PROMPT_MAX_LENGTH = 500;

    public const PRICE_REARM_BUFFER = 0.01;

    /**
     * The metrics a portfolio alert can watch.
     */
    public const PORTFOLIO_METRICS = [
        self::METRIC_MARKET_GAIN_PERCENT,
        self::METRIC_MARKET_GAIN,
        self::METRIC_MARKET_VALUE,
        self::METRIC_DAY_CHANGE_PERCENT,
    ];

    protected $fillable = [
        'user_id',
        'type',
        'symbol',
        'portfolio_id',
        'metric',
        'direction',
        'threshold',
        'prompt',
        'check_frequency',
        'repeat',
        'notify_email',
        'webhook_url',
        'ai_message',
        'enabled',
        'off_reason',
        'armed',
        'was_past',
        'last_value',
        'last_checked_at',
        'last_fired_at',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'enabled' => 'boolean',
            'armed' => 'boolean',
            'was_past' => 'boolean',
            'last_value' => 'float',
            'last_checked_at' => 'datetime',
            'last_fired_at' => 'datetime',
        ];
    }

    protected function direction(): Attribute
    {
        return $this->option('direction');
    }

    protected function threshold(): Attribute
    {
        return $this->option('threshold', fn (mixed $value): float => (float) $value);
    }

    protected function prompt(): Attribute
    {
        return $this->option('prompt');
    }

    protected function checkFrequency(): Attribute
    {
        return $this->option('check_frequency');
    }

    protected function repeat(): Attribute
    {
        return $this->option('repeat', default: self::REPEAT_EVERY_CROSSING);
    }

    protected function notifyEmail(): Attribute
    {
        return $this->option('notify_email', fn (mixed $value): bool => (bool) $value, default: false);
    }

    protected function webhookUrl(): Attribute
    {
        return $this->option('webhook_url');
    }

    protected function aiMessage(): Attribute
    {
        return $this->option('ai_message', fn (mixed $value): bool => (bool) $value, default: false);
    }

    /**
     * An attribute stored as a key of the `options` column. A null value removes the key, so a missing
     * setting reads as SQL NULL in JSON queries on every database.
     */
    private function option(string $key, ?Closure $cast = null, mixed $default = null): Attribute
    {
        $readOptions = fn (array $attributes): array => json_decode($attributes['options'] ?? '', true) ?: [];

        return Attribute::make(
            get: function (mixed $value, array $attributes) use ($key, $cast, $default, $readOptions): mixed {
                $stored = $readOptions($attributes)[$key] ?? null;

                if ($stored === null) {
                    return $default;
                }

                return $cast ? $cast($stored) : $stored;
            },
            set: function (mixed $value, array $attributes) use ($key, $cast, $readOptions): array {
                $options = $readOptions($attributes);

                if ($value === null || $value === '') {
                    unset($options[$key]);
                } else {
                    $options[$key] = $cast ? $cast($value) : $value;
                }

                return ['options' => $options ? json_encode($options) : null];
            },
        )->withoutObjectCaching();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    public function firings(): HasMany
    {
        return $this->hasMany(AlertFiring::class)->latest('fired_at');
    }

    public function marketData(): BelongsTo
    {
        return $this->belongsTo(MarketData::class, 'symbol', 'symbol');
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('enabled', true);
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function scopeMyAlerts(Builder $query, ?string $userId = null): Builder
    {
        return $query->where('alerts.user_id', $userId ?? auth()->id());
    }

    /**
     * Whether a value is on the far side of the line, where the alert wants to know about it.
     */
    public function isPast(float $value): bool
    {
        return $this->direction === self::DIRECTION_ABOVE
            ? $value >= $this->threshold
            : $value <= $this->threshold;
    }

    /**
     * Whether a value has moved far enough back across the line for the alert to fire again.
     */
    public function hasMovedBack(float $value): bool
    {
        $buffer = $this->type === self::TYPE_PRICE ? abs($this->threshold) * self::PRICE_REARM_BUFFER : 0;

        return $this->direction === self::DIRECTION_ABOVE
            ? $value < $this->threshold - $buffer
            : $value > $this->threshold + $buffer;
    }

    /**
     * The line an every-crossing alert re-arms at, as a value.
     */
    public function rearmValue(): ?float
    {
        if ($this->threshold === null || $this->type !== self::TYPE_PRICE) {
            return $this->threshold;
        }

        $buffer = abs($this->threshold) * self::PRICE_REARM_BUFFER;

        return $this->direction === self::DIRECTION_ABOVE ? $this->threshold - $buffer : $this->threshold + $buffer;
    }

    public function isPercentMetric(): bool
    {
        return in_array($this->metric, [self::METRIC_MARKET_GAIN_PERCENT, self::METRIC_DAY_CHANGE_PERCENT], true);
    }

    /**
     * The currency a price or dollar threshold is in: the symbol's own currency for price alerts, the
     * user's display currency for portfolio alerts.
     */
    public function currency(): string
    {
        return $this->type === self::TYPE_PRICE
            ? ($this->marketData?->currency ?? config('investbrain.base_currency'))
            : $this->user->getCurrency();
    }

    /**
     * A value formatted the way this alert's metric is shown.
     */
    public function formatValue(?float $value): string
    {
        if ($value === null) {
            return '—';
        }

        return $this->isPercentMetric()
            ? Number::format($value, maxPrecision: 2).'%'
            : Number::currency($value, $this->currency());
    }

    /**
     * What is being watched, e.g. "AAPL" or "All portfolios".
     */
    public function subject(): string
    {
        return match ($this->type) {
            self::TYPE_PRICE => (string) $this->symbol,
            self::TYPE_PORTFOLIO => match (true) {
                $this->portfolio_id === null => __('All portfolios'),
                // the alert outlives the user's access to its portfolio, and the form takes any portfolio ID
                $this->portfolio && $this->user && Gate::forUser($this->user)->allows('readOnly', $this->portfolio) => $this->portfolio->title,
                default => __('A portfolio you can no longer see'),
            },
            default => __('AI watch'),
        };
    }

    public static function metricLabel(string $metric): string
    {
        return match ($metric) {
            self::METRIC_PRICE => __('Price'),
            self::METRIC_MARKET_GAIN_PERCENT => __('Market gain %'),
            self::METRIC_MARKET_GAIN => __('Market gain'),
            self::METRIC_MARKET_VALUE => __('Market value'),
            self::METRIC_DAY_CHANGE_PERCENT => __('Day change %'),
            default => __('AI watch'),
        };
    }

    public static function typeLabel(string $type): string
    {
        return match ($type) {
            self::TYPE_PRICE => __('Price'),
            self::TYPE_PORTFOLIO => __('Portfolio'),
            default => __('AI watch'),
        };
    }

    /**
     * The condition in plain words, e.g. "AAPL falls below $180.00".
     */
    public function description(): string
    {
        if ($this->type === self::TYPE_AI_WATCH) {
            return (string) $this->prompt;
        }

        $what = $this->type === self::TYPE_PRICE
            ? $this->subject()
            : $this->subject().' '.mb_strtolower(self::metricLabel($this->metric));

        return $this->direction === self::DIRECTION_ABOVE
            ? __(':what rises above :value', ['what' => $what, 'value' => $this->formatValue($this->threshold)])
            : __(':what falls below :value', ['what' => $what, 'value' => $this->formatValue($this->threshold)]);
    }

    /**
     * When the alert fires and re-arms, in plain words.
     */
    public function behaviour(): string
    {
        if ($this->type === self::TYPE_AI_WATCH) {
            return ($this->check_frequency === self::FREQUENCY_WEEKLY ? __('Checked Fridays') : __('Checked each weekday'))
                .' · '.($this->repeat === self::REPEAT_ONCE ? __('Fire once') : __('Every time the answer turns to yes'));
        }

        if ($this->repeat === self::REPEAT_ONCE) {
            return __('Fire once');
        }

        return match ($this->type) {
            self::TYPE_PRICE => __('Every crossing · re-arms past :value', ['value' => $this->formatValue($this->rearmValue())]),
            self::TYPE_PORTFOLIO => __('Every crossing · checked after each close'),
            default => __('Every time the answer turns to yes'),
        };
    }

    /**
     * Why the alert is off, in plain words.
     */
    public function offReasonLabel(): ?string
    {
        if ($this->enabled) {
            return null;
        }

        return match ($this->off_reason) {
            self::OFF_REASON_FIRED_ONCE => __('Fired once on :date', ['date' => $this->last_fired_at?->toFormattedDateString()]),
            self::OFF_REASON_AI_DISABLED => __('AI features are off'),
            self::OFF_REASON_LOST_ACCESS => __('You no longer have access to this portfolio'),
            default => null,
        };
    }

    /**
     * Where the alert is delivered, e.g. "In-app notification, email, webhook".
     */
    public function deliveryLabel(): string
    {
        $channels = [__('In-app notification')];

        if ($this->notify_email) {
            $channels[] = mb_strtolower(__('Email'));
        }

        if ($this->webhook_url) {
            $channels[] = mb_strtolower(__('Webhook'));
        }

        return implode(', ', $channels);
    }
}
