<?php

use App\Interfaces\MarketData\MarketDataInterface;
use App\Models\Currency;
use App\Models\MarketData;
use App\Models\Portfolio;
use App\Models\Split;
use App\Models\Transaction;
use App\Rules\QuantityValidationRule;
use App\Rules\SymbolValidationRule;
use App\Traits\Toast;
use App\Traits\WithTrimStrings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component
{
    use Toast;
    use WithTrimStrings;

    // props
    public ?Portfolio $portfolio;

    public ?Transaction $transaction = null;

    public ?string $portfolio_id;

    public string $symbol;

    public string $transaction_type;

    public string $date;

    public float $quantity;

    public ?float $cost_basis;

    public string $cost_basis_type = 'per_share';

    public ?float $sale_price;

    public bool $confirmingTransactionDeletion = false;

    public Collection $currencies;

    public string $currency;

    /**
     * The symbol's price on the transaction date (or its latest price) in the form's currency, used to warn when a per-share cost looks like a total.
     */
    #[Locked]
    public ?float $marketPrice = null;

    // methods
    public function rules()
    {
        return [
            'symbol' => ['required', 'string', new SymbolValidationRule],
            'transaction_type' => 'required|string|in:BUY,SELL',
            'portfolio_id' => 'required|exists:portfolios,id',
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.Transaction::EARLIEST_DATE, 'before_or_equal:'.now()->toDateString()],
            'quantity' => [
                'required',
                'numeric',
                'gt:0',
                new QuantityValidationRule($this->portfolio, $this->symbol, $this->transaction_type, $this->date, $this->transaction),
            ],
            'currency' => ['required', 'exists:currencies,currency'],
            'cost_basis_type' => ['required', 'in:per_share,total'],
            'cost_basis' => 'exclude_if:transaction_type,SELL|min:0|numeric',
            'sale_price' => 'exclude_if:transaction_type,BUY|min:0|numeric',
        ];
    }

    /**
     * Validate the form and convert a total cost basis to the per-share value transactions store.
     *
     * @return array<string, mixed>
     */
    private function validatedTransactionData(): array
    {
        $validated = $this->validate();

        if (
            ($validated['transaction_type'] ?? null) === 'BUY'
            && ($validated['cost_basis_type'] ?? 'per_share') === 'total'
            && isset($validated['cost_basis'])
        ) {
            $validated['cost_basis'] /= $validated['quantity'];
        }

        unset($validated['cost_basis_type']);

        return $validated;
    }

    public function mount()
    {
        $this->currencies = Currency::list();
        $this->currency = auth()->user()->getCurrency();

        if (isset($this->transaction)) {

            $this->currency = $this->transaction->market_data->currency;

            $this->symbol = $this->transaction->symbol;
            $this->transaction_type = $this->transaction->transaction_type;
            $this->portfolio_id = $this->transaction->portfolio_id;
            $this->date = $this->transaction->date->toDateString();
            $this->quantity = $this->transaction->quantity;
            $this->cost_basis = $this->transaction->cost_basis;
            $this->sale_price = $this->transaction->sale_price;

        } else {

            if (isset($this->symbol)) {

                $this->currency = MarketData::getMarketData($this->symbol)?->currency;
            }

            $this->transaction_type = 'BUY';
            $this->portfolio_id = isset($this->portfolio) ? $this->portfolio->id : '';
            $this->date = now()->toDateString();
        }

        $this->refreshMarketPrice();
    }

    public function updatedSymbol(): void
    {
        $this->refreshMarketPrice();
    }

    public function updatedCurrency(): void
    {
        $this->refreshMarketPrice();
    }

    public function updatedDate(): void
    {
        $this->refreshMarketPrice();
    }

    private function refreshMarketPrice(): void
    {
        $this->marketPrice = null;

        $marketData = isset($this->symbol) ? MarketData::find(strtoupper(trim($this->symbol))) : null;

        // the currency isn't validated until save, so only convert into one the form offers
        $isOfferedCurrency = $this->currencies->pluck('currency')->contains($this->currency);

        if (empty($marketData?->currency) || ! $isOfferedCurrency) {
            return;
        }

        $transactionDate = $this->pastTransactionDate();
        $price = ($transactionDate ? $this->closeOn($marketData->symbol, $transactionDate) : null) ?? $marketData->market_value;

        if (empty($price)) {
            return;
        }

        $this->marketPrice = $marketData->currency === $this->currency
            ? $price
            : Currency::convert($price, $marketData->currency, $this->currency, $transactionDate);
    }

    /**
     * The transaction date when it is a valid day before today, otherwise null so the latest price is used.
     */
    private function pastTransactionDate(): ?string
    {
        if (empty($this->date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date)) {
            return null;
        }

        $isPastTradingDay = $this->date >= Transaction::EARLIEST_DATE && $this->date < now()->toDateString();

        return $isPastTradingDay ? $this->date : null;
    }

    /**
     * The symbol's close on the date, or on the last trading day before it, cached because past closes don't change.
     */
    private function closeOn(string $symbol, string $date): ?float
    {
        return cache()->remember("transaction-form-close:{$symbol}:{$date}", now()->addDay(), function () use ($symbol, $date) {
            try {
                $history = app(MarketDataInterface::class)->history($symbol, Carbon::parse($date)->subWeek(), Carbon::parse($date));
            } catch (\Throwable) {
                return null;
            }

            $lastClose = collect($history)
                ->filter(fn ($ohlc, $day) => $day <= $date)
                ->sortKeys()
                ->last();

            return $lastClose?->getClose() ?: null;
        });
    }

    /**
     * Tells the user how stock splits relate to the numbers in the form: either that this transaction was
     * already restated for a split, or that the symbol has split since the date so post-split numbers are expected.
     */
    #[Computed]
    public function splitNotice(): ?string
    {
        $appliedSplits = $this->transaction?->splits ?? collect();

        if ($appliedSplits->isNotEmpty()) {

            return __('Quantity and prices were adjusted for stock splits: :splits', [
                'splits' => $appliedSplits
                    ->map(fn (Split $split) => $split->ratioLabel().' ('.$split->date->format('F j, Y').')')
                    ->join(', '),
            ]);
        }

        if (empty($this->symbol) || ! $this->pastTransactionDate()) {
            return null;
        }

        $symbol = strtoupper(trim($this->symbol));

        $hasSplitSince = Split::where('symbol', $symbol)
            ->whereDate('date', '>', $this->date)
            ->whereDate('date', '<=', now()->toDateString())
            ->exists();

        return $hasSplitSince
            ? __(':symbol has split since this date. Enter the quantity and price as your broker shows them today, already adjusted for splits.', ['symbol' => $symbol])
            : null;
    }

    public function update()
    {
        $this->authorize('fullAccess', $this->transaction->portfolio);

        $validated = $this->validatedTransactionData();

        // moving a transaction also requires full access to the destination portfolio
        $this->authorize('fullAccess', Portfolio::find($validated['portfolio_id']));

        $this->transaction->update($validated);
        $this->transaction->save();

        $this->success(__('Transaction updated'));

        $this->dispatch('toggle-manage-transaction');
        $this->dispatch('transaction-updated');
    }

    public function save()
    {
        if (! isset($this->portfolio)) {
            $this->portfolio = Portfolio::find($this->portfolio_id);
        }

        $this->authorize('fullAccess', $this->portfolio);

        $validated = $this->validatedTransactionData();

        $transaction = $this->portfolio->transactions()->create($validated);
        $transaction->save();

        $this->dispatch('transaction-saved');

        $this->success(__('Transaction created'), redirectTo: route('holding.show', ['portfolio' => $this->portfolio->id, 'symbol' => $transaction->symbol]));
    }

    public function delete()
    {
        $this->authorize('fullAccess', $this->transaction->portfolio);

        $this->transaction->delete();

        $this->success(__('Transaction deleted'), redirectTo: route('holding.show', ['portfolio' => $this->portfolio->id, 'symbol' => $this->symbol]));
    }
}; ?>

<div class="" x-data="{ transaction_type: @entangle('transaction_type') }">
    <x-ui.form wire:submit="{{ $transaction ? 'update' : 'save' }}" class="">

        @if(empty($portfolio))

            <x-ui.select 
                label="{{ __('Portfolio') }}" 
                wire:model="portfolio_id" 
                required 
                :options="auth()->user()->portfolios()->fullAccess()->get()"
                option-label="title" 
                placeholder="Select a portfolio"
            />
        @endif

        <x-ui.input label="{{ __('Symbol') }}" wire:model.live.blur="symbol" required />

        <x-ui.select label="{{ __('Transaction Type') }}" :options="[
            ['id' => 'BUY', 'name' => 'Buy'], 
            ['id' => 'SELL', 'name' => 'Sell']
        ]" wire:model.live="transaction_type" />
        
        <x-ui.datetime label="{{ __('Transaction Date') }}" wire:model.live.debounce.500ms="date" min="{{ \App\Models\Transaction::EARLIEST_DATE }}" required />

        @if($this->splitNotice)
            <div class="text-xs text-gray-400 -mt-2" data-test="split-notice">{{ $this->splitNotice }}</div>
        @endif
        
        <x-ui.input label="{{ __('Quantity') }}" type="number" step="any" wire:model="quantity" required />
        
        @if($transaction_type == 'SELL')
            <x-ui.input 
                label="{{ __('Sale Price') }}" 
                wire:model.number="sale_price" 
                required 
                type="number"
                step="any"
            >
                <x-slot:prepend>
                    
                    <x-ui.select 
                        class="rounded-e-none border-e-0 bg-base-200"
                        icon="o-banknotes"
                        :options="$currencies"
                        option-value="currency"
                        option-label="currency"
                        wire:model="currency"
                        id="currency"
                    />
                </x-slot:prepend>
            </x-ui.input>
        @else
            <div
                x-data="{
                    type: $wire.entangle('cost_basis_type'),
                    money(amount) {
                        try {
                            return new Intl.NumberFormat(document.documentElement.lang || undefined, { style: 'currency', currency: $wire.currency }).format(amount);
                        } catch (e) {
                            return amount.toFixed(2);
                        }
                    },
                    get amount() { return parseFloat($wire.cost_basis) || 0 },
                    get shares() { return parseFloat($wire.quantity) || 0 },
                    get otherValue() {
                        if (! this.amount || ! this.shares) return '';
                        return this.type === 'total'
                            ? @js(__(':amount per share')).replace(':amount', this.money(this.amount / this.shares))
                            : @js(__(':amount total')).replace(':amount', this.money(this.amount * this.shares));
                    },
                    get looksLikeTotal() {
                        return this.type === 'per_share' && $wire.marketPrice > 0 && this.amount > $wire.marketPrice * 1.2;
                    },
                }"
            >
                <div class="flex items-center justify-between">
                    <label for="cost_basis" class="pt-0 label label-text font-semibold">
                        <span>
                            <span x-text="type === 'total' ? @js(__('Total Cost Basis')) : @js(__('Cost Basis Per Share'))">{{ $cost_basis_type === 'total' ? __('Total Cost Basis') : __('Cost Basis Per Share') }}</span>
                            <span class="text-error">*</span>
                        </span>
                    </label>

                    <div class="join" role="group" aria-label="{{ __('Cost basis entry') }}">
                        @foreach (['per_share' => __('Per Share'), 'total' => __('Total')] as $value => $name)
                            <button
                                type="button"
                                class="join-item btn btn-xs font-normal"
                                x-bind:class="type === @js($value) ? 'btn-active' : 'btn-ghost text-base-content/60'"
                                x-bind:aria-pressed="type === @js($value)"
                                x-on:click="type = @js($value)"
                            >{{ $name }}</button>
                        @endforeach
                    </div>
                </div>

                <x-ui.input
                    wire:model.number="cost_basis"
                    required
                    type="number"
                    step="any"
                >
                    <x-slot:prepend>

                        <x-ui.select
                            class="rounded-e-none border-e-0 bg-base-200"
                            icon="o-banknotes"
                            :options="$currencies"
                            option-value="currency"
                            option-label="currency"
                            wire:model.live="currency"
                            id="currency"
                        />
                    </x-slot:prepend>
                </x-ui.input>

                <div class="text-xs text-gray-400 pt-1" x-show="otherValue" x-text="otherValue"></div>

                <div x-show="looksLikeTotal" x-cloak class="alert alert-warning alert-soft rounded-md mt-2 py-2 text-xs">
                    <span>{{ __('That\'s more than 20% above the current price. Did you enter the total cost?') }}</span>
                    <button type="button" class="btn btn-xs" x-on:click="type = 'total'">{{ __('Use total') }}</button>
                </div>
            </div>
        @endif

        <x-slot:actions>
            @if ($transaction)
                <x-ui.button 
                    wire:click="$toggle('confirmingTransactionDeletion')" 
                    wire:loading.attr="disabled"
                    class="btn text-error" 
                    title="{{ __('Delete Transaction') }}"
                    label="{{ __('Delete Transaction') }}"
                />
            @endif

            <x-ui.button 
                label="{{ $transaction ? __('Update') : __('Create') }}" 
                type="submit" 
                icon="o-paper-airplane" 
                class="btn-primary" 
                spinner="{{ $transaction ? 'update' : 'save' }}"
            />
        </x-slot:actions>
    </x-ui.form>

    <x-ui.confirmation-modal wire:model.live="confirmingTransactionDeletion">
        <x-slot name="title">
            {{ __('Delete Transaction') }}
        </x-slot>

        <x-slot name="content">
            {{ __('Are you sure you want to delete this transaction?') }}
        </x-slot>

        <x-slot name="footer">
            <x-ui.button class="btn-outline" wire:click="$toggle('confirmingTransactionDeletion')" wire:loading.attr="disabled">
                {{ __('Cancel') }}
            </x-ui.button>

            <x-ui.button class="ms-3 btn-error text-white" wire:click="delete" wire:loading.attr="disabled">
                {{ __('Delete Transaction') }}
            </x-ui.button>
        </x-slot>
    </x-ui.confirmation-modal>
</div>