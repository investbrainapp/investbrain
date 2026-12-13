<?php

use App\Actions\Alert\CreateAlert;
use App\Actions\Alert\ReadAlertValue;
use App\Actions\Alert\UpdateAlert;
use App\Models\Alert;
use App\Models\Holding;
use App\Models\MarketData;
use App\Notifications\Channels\WebhookChannel;
use App\Rules\SymbolValidationRule;
use App\Rules\WebhookUrl;
use App\Traits\Toast;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Number;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new class extends Component
{
    use Toast;

    // props
    public ?string $alertId = null;

    public string $type = Alert::TYPE_PRICE;

    public string $symbol = '';

    public ?string $portfolio_id = null;

    public string $metric = Alert::METRIC_MARKET_GAIN_PERCENT;

    public string $direction = Alert::DIRECTION_BELOW;

    public $threshold = null;

    public string $repeat = Alert::REPEAT_EVERY_CROSSING;

    public bool $notify_email = false;

    public bool $use_webhook = false;

    public string $webhook_url = '';

    /**
     * What the form starts with on this page, e.g. the holding's symbol.
     *
     * @var array{symbol: string|null, portfolio_id: string|null}
     */
    public array $defaults = ['symbol' => null, 'portfolio_id' => null];

    // methods
    public function mount(?string $symbol = null, ?string $portfolioId = null): void
    {
        $this->defaults = ['symbol' => $symbol, 'portfolio_id' => $portfolioId];

        $this->startNew();
    }

    /**
     * Clear the form for a new alert, starting from what this page is about.
     */
    #[On('new-alert')]
    public function startNew(): void
    {
        $this->resetValidation();
        $this->reset(['alertId', 'symbol', 'portfolio_id', 'threshold', 'repeat', 'notify_email', 'use_webhook', 'webhook_url']);

        $this->type = $this->defaults['portfolio_id'] && ! $this->defaults['symbol'] ? Alert::TYPE_PORTFOLIO : Alert::TYPE_PRICE;
        $this->symbol = (string) $this->defaults['symbol'];
        $this->portfolio_id = $this->defaults['portfolio_id'];
        $this->metric = Alert::METRIC_MARKET_GAIN_PERCENT;
        $this->direction = $this->type === Alert::TYPE_PRICE ? Alert::DIRECTION_BELOW : Alert::DIRECTION_ABOVE;
    }

    #[On('edit-alert')]
    public function edit(string $alertId): void
    {
        $alert = Alert::findOrFail($alertId);

        $this->authorize('manage', $alert);

        $this->resetValidation();
        $this->alertId = $alert->id;
        $this->type = $alert->type;
        $this->symbol = (string) $alert->symbol;
        $this->portfolio_id = $alert->portfolio_id;
        $this->metric = $alert->type === Alert::TYPE_PORTFOLIO ? $alert->metric : Alert::METRIC_MARKET_GAIN_PERCENT;
        $this->direction = $alert->direction ?? Alert::DIRECTION_BELOW;
        $this->threshold = $alert->threshold;
        $this->repeat = $alert->repeat;
        $this->notify_email = $alert->notify_email;
        $this->use_webhook = (bool) $alert->webhook_url;
        $this->webhook_url = (string) $alert->webhook_url;

        $this->dispatch('open-alert-form');
    }

    public function setType(string $type): void
    {
        if (! in_array($type, CreateAlert::allowedTypes(), true)) {
            return;
        }

        $this->type = $type;
        $this->threshold = null;
        $this->resetValidation();
    }

    public function useThreshold(float $value): void
    {
        $this->threshold = round($value, 2);
    }

    /**
     * The fields to save, in the shape CreateAlert and UpdateAlert take.
     *
     * @return array<string, mixed>
     */
    protected function alertData(): array
    {
        return [
            'type' => $this->type,
            ...($this->type === Alert::TYPE_PRICE ? ['symbol' => $this->symbol] : []),
            ...($this->type === Alert::TYPE_PORTFOLIO ? ['portfolio_id' => $this->portfolio_id ?: null, 'metric' => $this->metric] : []),
            'direction' => $this->direction,
            'threshold' => $this->threshold,
            'repeat' => $this->repeat,
            'notify_email' => $this->notify_email,
            'webhook_url' => $this->use_webhook ? $this->webhook_url : null,
        ];
    }

    public function save(CreateAlert $createAlert, UpdateAlert $updateAlert): void
    {
        $this->alertId
            ? $updateAlert->handle(Alert::findOrFail($this->alertId), $this->alertData())
            : $createAlert->handle($this->alertData());

        $this->success($this->alertId ? __('Alert saved') : __('Alert created'));

        $this->dispatch('alert-saved');
        $this->dispatch('close-alert-form');

        $this->startNew();
    }

    public function sendTestWebhook(): void
    {
        $this->validate(['webhook_url' => ['required', 'string', 'max:2048', new WebhookUrl]]);

        if (! RateLimiter::attempt('alert-webhook-test:'.auth()->id(), 5, fn () => true)) {
            $this->error(__('Too many requests. Try again in a minute.'));

            return;
        }

        $sent = WebhookChannel::post($this->webhook_url, [
            'event' => 'test',
            'title' => __('Test alert from :app', ['app' => config('app.name')]),
            'message' => __('Your webhook is set up. Alerts will be posted here.'),
            'written_by_ai' => false,
            'url' => route('alerts.index'),
            'fired_at' => now()->toIso8601String(),
        ]);

        $sent
            ? $this->success(__('Test sent'))
            : $this->error(__('The test could not be delivered. Check the address and that the server accepts POST requests.'));
    }

    /**
     * A transient alert from the form, to read values and describe it.
     */
    protected function draft(): Alert
    {
        return (new Alert)->forceFill([
            ...CreateAlert::normalize($this->alertData()),
            'user_id' => auth()->id(),
            'metric' => $this->type === Alert::TYPE_PRICE ? Alert::METRIC_PRICE : $this->metric,
            'threshold' => is_numeric($this->threshold) ? (float) $this->threshold : null,
        ])->setRelation('user', auth()->user());
    }

    #[Computed]
    public function marketData(): ?MarketData
    {
        $symbol = mb_strtoupper(trim($this->symbol));

        if ($this->type !== Alert::TYPE_PRICE || $symbol === '' || mb_strlen($symbol) > SymbolValidationRule::MAX_LENGTH || ! preg_match(SymbolValidationRule::PATTERN, $symbol)) {
            return null;
        }

        // only symbols already known: looking up each partial symbol as it's typed would save junk rows
        if (! MarketData::whereKey($symbol)->exists()) {
            return null;
        }

        try {
            return MarketData::getMarketData($symbol);
        } catch (Throwable) {
            return MarketData::find($symbol);
        }
    }

    /**
     * Quick picks for a price alert's level.
     *
     * @return Collection<int, array{label: string, value: float}>
     */
    #[Computed]
    public function priceSuggestions(): Collection
    {
        $marketData = $this->marketData;

        if (! $marketData?->market_value) {
            return collect();
        }

        $averageCost = Holding::myHoldings()->symbol($marketData->symbol)->where('quantity', '>', 0)->value('average_cost_basis');

        return collect([
            $averageCost ? ['label' => __('Your average cost :value', ['value' => Number::currency($averageCost, $marketData->currency)]), 'value' => (float) $averageCost] : null,
            ['label' => __('10% below now'), 'value' => $marketData->market_value * 0.9],
            ['label' => __('10% above now'), 'value' => $marketData->market_value * 1.1],
            $marketData->fifty_two_week_low ? ['label' => __('52 week low :value', ['value' => Number::currency($marketData->fifty_two_week_low, $marketData->currency)]), 'value' => $marketData->fifty_two_week_low] : null,
            $marketData->fifty_two_week_high ? ['label' => __('52 week high :value', ['value' => Number::currency($marketData->fifty_two_week_high, $marketData->currency)]), 'value' => $marketData->fifty_two_week_high] : null,
        ])->filter()->values();
    }

    /**
     * Where the watched value is now, and whether it's already past the line, for the hint under the fields.
     */
    #[Computed]
    public function currentValueHint(): ?string
    {
        $draft = $this->draft();

        if ($draft->type === Alert::TYPE_PRICE) {
            $value = $this->marketData?->market_value;
        } else {
            $value = app(ReadAlertValue::class)->handle($draft);
        }

        if ($value === null) {
            return $draft->type === Alert::TYPE_PORTFOLIO
                ? __('Checked after each daily close.')
                : null;
        }

        $now = __(':what is at :value now.', ['what' => $draft->type === Alert::TYPE_PRICE ? $draft->symbol : Alert::metricLabel($draft->metric), 'value' => $draft->formatValue($value)]);

        if ($draft->threshold !== null && $draft->isPast($value)) {
            return $now.' '.__('It\'s already past this line, so the alert fires the next time it crosses.');
        }

        return $now;
    }

    #[Computed]
    public function summary(): string
    {
        $draft = $this->draft();

        $channels = [__('notify me in the bell')];

        if ($this->notify_email) {
            $channels[] = __('by email');
        }

        if ($this->use_webhook) {
            $channels[] = __('by webhook');
        }

        $condition = $draft->threshold === null || ($draft->type === Alert::TYPE_PRICE && $draft->symbol === '')
            ? __('When it crosses your line')
            : __('When :condition', ['condition' => $draft->description()]);

        return $condition.', '.Arr::join($channels, ', ', ' '.__('and').' ').', '.($this->repeat === Alert::REPEAT_ONCE ? __('once.') : __('every crossing.'));
    }

    public function with(): array
    {
        return [
            'portfolios' => auth()->user()->portfolios()->orderBy('title')->get(['portfolios.id', 'portfolios.title']),
            'metrics' => collect(Alert::PORTFOLIO_METRICS)->map(fn ($metric) => ['id' => $metric, 'name' => Alert::metricLabel($metric)])->all(),
        ];
    }
}; ?>

<div>
    <x-ui.form wire:submit="save">

        <fieldset class="space-y-2">
            <legend class="text-xs font-semibold uppercase tracking-wide text-base-content/60 mb-2">{{ __('1 · Watch for') }}</legend>

            <div class="grid grid-cols-2 gap-2">
                @foreach ([Alert::TYPE_PRICE => __('A symbol crosses a price'), Alert::TYPE_PORTFOLIO => __('Gain, value or day change')] as $option => $description)
                    <button
                        type="button"
                        wire:click="setType('{{ $option }}')"
                        aria-pressed="{{ $type === $option ? 'true' : 'false' }}"
                        @class([
                            'flex flex-col items-start gap-1 rounded-lg border p-3 text-left cursor-pointer',
                            'border-primary bg-primary/10' => $type === $option,
                            'border-base-300 hover:bg-base-200' => $type !== $option,
                        ])
                    >
                        <span class="font-semibold">{{ Alert::typeLabel($option) }}</span>
                        <span class="text-xs text-base-content/60">{{ $description }}</span>
                    </button>
                @endforeach
            </div>
        </fieldset>

        <div class="rounded-lg bg-base-200 p-4 space-y-3">
            @if ($type === Alert::TYPE_PRICE)
                <div class="grid sm:grid-cols-3 gap-3">
                    <x-ui.input label="{{ __('Symbol') }}" wire:model.live.debounce.500ms="symbol" required />

                    <x-ui.select
                        label="{{ __('Price') }}"
                        wire:model.live="direction"
                        :options="[
                            ['id' => Alert::DIRECTION_ABOVE, 'name' => __('Rises above')],
                            ['id' => Alert::DIRECTION_BELOW, 'name' => __('Falls below')],
                        ]"
                    />

                    <x-ui.input
                        label="{{ $this->marketData?->currency ? __('Amount (:currency)', ['currency' => $this->marketData->currency]) : __('Amount') }}"
                        wire:model.live.debounce.500ms="threshold"
                        type="number"
                        step="any"
                        min="0"
                        required
                    />
                </div>

                @if ($this->priceSuggestions->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-xs text-base-content/60">{{ __('Use:') }}</span>
                        @foreach ($this->priceSuggestions as $suggestion)
                            <button type="button" wire:click="useThreshold({{ $suggestion['value'] }})" class="btn btn-xs btn-outline btn-secondary rounded-full font-normal">
                                {{ $suggestion['label'] }}
                            </button>
                        @endforeach
                    </div>
                @endif
            @else
                <div class="grid sm:grid-cols-2 gap-3">
                    <x-ui.select
                        label="{{ __('Portfolio') }}"
                        wire:model.live="portfolio_id"
                        :options="$portfolios"
                        option-label="title"
                        placeholder="{{ __('All portfolios') }}"
                    />

                    <x-ui.select
                        label="{{ __('Measure') }}"
                        wire:model.live="metric"
                        :options="$metrics"
                    />

                    <x-ui.select
                        label="{{ __('Direction') }}"
                        wire:model.live="direction"
                        :options="[
                            ['id' => Alert::DIRECTION_ABOVE, 'name' => __('Rises above')],
                            ['id' => Alert::DIRECTION_BELOW, 'name' => __('Falls below')],
                        ]"
                    />

                    <x-ui.input
                        label="{{ in_array($metric, [Alert::METRIC_MARKET_GAIN_PERCENT, Alert::METRIC_DAY_CHANGE_PERCENT]) ? __('Percent') : __('Amount (:currency)', ['currency' => auth()->user()->getCurrency()]) }}"
                        wire:model.live.debounce.500ms="threshold"
                        type="number"
                        step="any"
                        required
                    />
                </div>
            @endif

            @if ($this->currentValueHint)
                <p class="text-xs text-base-content/60">{{ $this->currentValueHint }}</p>
            @endif
        </div>

        <fieldset class="space-y-2">
            <legend class="text-xs font-semibold uppercase tracking-wide text-base-content/60 mb-2">{{ __('2 · After it fires') }}</legend>

            <div class="grid grid-cols-2 gap-2">
                @foreach ([Alert::REPEAT_ONCE => [__('Fire once'), __('Then the alert turns itself off')], Alert::REPEAT_EVERY_CROSSING => [__('Every crossing'), __('Re-arms after it moves back past the line')]] as $option => [$label, $description])
                    <button
                        type="button"
                        wire:click="$set('repeat', '{{ $option }}')"
                        aria-pressed="{{ $repeat === $option ? 'true' : 'false' }}"
                        @class([
                            'flex flex-col items-start gap-1 rounded-lg border p-3 text-left cursor-pointer',
                            'border-primary bg-primary/10' => $repeat === $option,
                            'border-base-300 hover:bg-base-200' => $repeat !== $option,
                        ])
                    >
                        <span class="font-semibold">{{ $label }}</span>
                        <span class="text-xs text-base-content/60">{{ $description }}</span>
                    </button>
                @endforeach
            </div>
        </fieldset>

        <fieldset class="space-y-3">
            <legend class="text-xs font-semibold uppercase tracking-wide text-base-content/60 mb-2">{{ __('3 · Then') }}</legend>

            <x-ui.toggle label="{{ __('Show in-app notification') }}" checked disabled right />

            <x-ui.toggle label="{{ __('Email me') }}" wire:model.live="notify_email" right />

            <x-ui.toggle label="{{ __('Send a webhook') }}" wire:model.live="use_webhook" right tooltip="{{ __('Posts JSON to Discord, Slack, ntfy, Home Assistant and similar services.') }}" />

            @if ($use_webhook)
                <div class="flex items-end gap-2">
                    <div class="flex-1">
                        <x-ui.input label="{{ __('Webhook URL') }}" wire:model="webhook_url" type="url" placeholder="https://" required />
                    </div>
                    <x-ui.button label="{{ __('Send test') }}" wire:click="sendTestWebhook" class="btn-outline" spinner="sendTestWebhook" />
                </div>
            @endif
        </fieldset>

        <div>
            <label class="pt-0 label label-text font-semibold">
                <span>{{ __('Summary') }}</span>
            </label>

            <div class="border-primary border rounded-md px-4 py-3">
                <p class="text-sm text-base-content/80">{{ $this->summary }}</p>
            </div>
        </div>

        <x-slot:actions>
            <x-ui.button
                label="{{ $alertId ? __('Save alert') : __('Create alert') }}"
                type="submit"
                icon="o-bell-alert"
                class="btn-primary"
                spinner="save"
            />
        </x-slot:actions>
    </x-ui.form>
</div>
