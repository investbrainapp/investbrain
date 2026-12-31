<x-layouts.app>

        <x-ui.toolbar title="{{ __('Dashboard') }}"></x-ui.toolbar>
    
        @if ($offerTour || $tourIsRunning)
            @livewire('partials.onboarding-tour', ['running' => $tourIsRunning])
        @endif

        <div data-tour="chart">
            @livewire('portfolio-performance-chart', [
                'name' => 'dashboard'
            ])
        </div>

        <div class="grid sm:grid-cols-5 gap-5" data-tour="figures">
            <x-ui.card dense="true" sub-title="{{ __('Market Gain/Loss') }}" class="col-span-5 sm:col-span-1">
                <div class="font-black text-xl"> {{ Number::currency($metrics->get('total_market_gain_dollars', 0)) }} </div>
            </x-ui.card>
            
            <x-ui.card dense="true" sub-title="{{ __('Total Cost Basis') }}" class="col-span-5 sm:col-span-1">
                <div class="font-black text-xl"> {{ Number::currency($metrics->get('total_cost_basis', 0)) }} </div>
            </x-ui.card>
            
            <x-ui.card dense="true" sub-title="{{ __('Total Market Value') }}" class="col-span-5 sm:col-span-1">
                <div class="font-black text-xl"> {{ Number::currency($metrics->get('total_market_value', 0)) }} </div>
            </x-ui.card>
            
            <x-ui.card dense="true" sub-title="{{ __('Realized Gain/Loss') }}" class="col-span-5 sm:col-span-1">
                <div class="font-black text-xl"> {{ Number::currency($metrics->get('realized_gain_dollars', 0)) }} </div>
            </x-ui.card>

            <x-ui.card dense="true" sub-title="{{ __('Dividends Earned') }}" class="col-span-5 sm:col-span-1">
                <div class="font-black text-xl"> {{ Number::currency($metrics->get('total_dividends_earned', 0)) }} </div>
            </x-ui.card>
                
        </div>

        <div class="mt-6 grid md:grid-cols-7 gap-5">

            <x-ui.card title="{{ __('My portfolios') }}" class="md:col-span-4" data-tour="portfolios">

                @if ($user->portfolios->isEmpty())
                    <div class="flex justify-center items-center h-[100px] mb-8">
                        
                        <x-ui.button label="{{ __('Import / Export Data') }}" class="btn-primary btn-outline mr-6" link="{{ route('import-export') }}" />
                        <span>{{ __('or') }}</span>
                        <x-ui.button label="{{ __('Create your first portfolio!') }}" class="btn-primary ml-6" link="{{ route('portfolio.create') }}" />
                        
                    </div>
                @endif
                
                @foreach($user->portfolios as $portfolio)
                    <x-ui.list-item no-separator :item="$portfolio" link="{{ route('portfolio.show', ['portfolio' => $portfolio->id]) }}">
                        <x-slot:value>
                            {{ $portfolio->title }}
                            @if($portfolio->wishlist)
                                <x-ui.badge value="{{ __('Wishlist') }}" class="badge-secondary badge-outline badge-sm ml-2" />
                            @endif
                        </x-slot:value>
                    </x-ui.list-item>
                @endforeach

            </x-ui.card>

            @if ($recentTransactions->isNotEmpty())
            <x-ui.card title="{{ __('Recent activity') }}" class="md:col-span-3">
                    
                @livewire('transactions-list', [
                    'transactions' => $recentTransactions,
                    'showPortfolio' => true,
                    'paginate' => false
                ])

            </x-ui.card>
            @endif

            @if (!$user->portfolios->isEmpty())
            <x-ui.card title="{{ __('Top performers') }}" class="md:col-span-3">

                @livewire('top-performers-list', [
                    'holdings' => $user->holdings
                ])

            </x-ui.card>
            @endif

        </div>
    </div>
    
</x-layouts.app>