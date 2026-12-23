<?php

use App\Models\Portfolio;
use App\Models\Transaction;
use App\Traits\Toast;
use Illuminate\Support\Collection;
use Livewire\Volt\Component;
use Livewire\Attributes\Locked;

new class extends Component 
{
    use Toast;

    // props
    public Collection $transactions;

    public ?Portfolio $portfolio;

    public ?Transaction $editingTransaction;

    #[Locked]
    public bool $shouldGoToHolding = true;

    #[Locked]
    public bool $showPortfolio = false;

    #[Locked]
    public bool $paginate = true;

    #[Locked]
    public int $perPage = 5;

    #[Locked]
    public int $offset = 0;

    protected $listeners = [
        'transaction-updated' => '$refresh',
        'transaction-saved' => '$refresh',
    ];

    // methods
    /**
     * Livewire restores the portfolio and its transactions from the page without checking access, so check it again on every later
     * request: a member removed from the portfolio mustn't keep reading it from a page they left open.
     */
    public function hydrate(): void
    {
        if (isset($this->portfolio)) {
            $this->authorize('readOnly', $this->portfolio);
        }

        // the dashboard lists transactions from several portfolios
        $this->transactions = $this->transactions->whereIn('portfolio_id', Portfolio::idsForUser(auth()->id())->pluck('portfolio_id'));
    }

    public function showTransactionDialog($transactionId)
    {
        if (! auth()->user()->can('fullAccess', $this->portfolio)) {
            $this->error(__('You do not have permission to manage transactions for this portfolio'));

            return;
        }

        $this->editingTransaction = $this->portfolio->transactions()->findOrFail($transactionId);
        $this->dispatch('toggle-manage-transaction');
    }

    public function goToHolding($holding)
    {
        return $this->redirect(route('holding.show', ['portfolio' => $holding['portfolio_id'], 'symbol' => $holding['symbol']]), navigate: true);
    }

    public function updateOffset($amount = 0)
    {
        $this->offset = $this->offset + $amount;
    }
}; ?>

<div class="">

    @foreach($transactions->sortByDesc('date')->slice($offset)->take($perPage) as $transaction)

        <x-ui.list-item 
            no-separator 
            :item="$transaction" 
            class="cursor-pointer"
            x-data="{ loading: false, timeout: null }"
            :key="$transaction->id"
            @click="
                if ($wire.shouldGoToHolding) {

                    {{-- Js::from is what @js outputs; Blade doesn't run directives inside a component's attributes --}}
                    $wire.goToHolding({{ \Illuminate\Support\Js::from($transaction->only(['portfolio_id', 'symbol'])) }})
                    
                    return;
                }
                timeout = setTimeout(() => { loading = true }, 200);
                $wire.showTransactionDialog('{{ $transaction->id }}').then(() => {
                    clearTimeout(timeout);
                    loading = false;
                })
            "
        >
            <x-slot:value class="flex items-center">
                <x-ui.badge 
                    :value="$transaction->split
                        ? 'SPLIT'
                        : ($transaction->reinvested_dividend
                            ? 'REINVEST' 
                            : $transaction->transaction_type)" 
                    class="{{ $transaction->transaction_type == 'BUY' 
                        ? 'badge-success' 
                        : 'badge-error' }} badge-sm mr-3" 
                />
                {{ $transaction->symbol }} 
                ({{ $transaction->quantity }} 
                @ {{ Number::currency(
                    $transaction->transaction_type == 'BUY' 
                        ? $transaction->cost_basis
                        : $transaction->sale_price,
                    $transaction->market_data?->currency
                ) }})

                <x-ui.loading x-show="loading" x-cloak class="text-gray-400 ml-2" />
            </x-slot:value>
            <x-slot:sub-value>
                @if($showPortfolio)
                <span title="{{ __('Portfolio') }}">{{ $transaction->portfolio->title }} </span>
                &middot;
                @endif
                <span title="{{ __('Transaction Date') }}">{{ $transaction->date->format('F j, Y') }} </span>
            </x-slot:sub-value>
        </x-ui.list-item>

    @endforeach

    @if ($paginate && count($transactions) > $perPage)
        <div class="flex justify-between">
            
            <span>
                @if($offset > 0)
                <x-ui.button 
                    class="btn btn-sm btn-ghost text-secondary"
                    wire:click="updateOffset(-{{ $perPage }})"
                >
                    {!! __('pagination.previous') !!}
                </x-ui.button>
                @endif
            </span>

            <span>
                @if(count($transactions) - $offset >  $offset)
                <x-ui.button 
                    class="btn btn-sm btn-ghost text-secondary"
                    wire:click="updateOffset({{ $perPage }})"
                >
                    {!! __('pagination.next') !!}
                </x-ui.button>
                @endif
            </span>
            
        </div>
    @endif

    <x-ui.modal 
        key="manage-transaction"
        title="{{ __('Manage Transaction') }}"
    >
        @livewire('manage-transaction-form', [
            'portfolio' => $portfolio, 
            'transaction' => $editingTransaction, 
        ], key($editingTransaction?->id.rand()))

    </x-ui.modal>
</div>
