<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Alert;
use App\Models\Holding;
use App\Models\MarketData;
use Illuminate\Console\Command;

class RefreshMarketData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'refresh:market-data
                            {--force : Ignore refresh delay}
                            {--user= : Limit refresh to user\'s holdings}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Refresh market data from market data provider';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $force = $this->option('force') ?? false;

        // get all symbols from market data
        $holdings = Holding::where('quantity', '>', 0)
            ->select(['symbol'])
            ->distinct();

        // and the symbols price alerts watch, which may not be held by anyone
        $alertSymbols = Alert::enabled()
            ->ofType(Alert::TYPE_PRICE)
            ->select(['symbol'])
            ->distinct();

        if ($this->option('user')) {
            $holdings->myHoldings($this->option('user'));
            $alertSymbols->myAlerts($this->option('user'));
        }

        $symbols = $holdings->pluck('symbol')->merge($alertSymbols->pluck('symbol'))->unique();

        foreach ($symbols as $symbol) {
            $this->line('Refreshing '.$symbol);

            try {
                MarketData::getMarketData($symbol, $force);
            } catch (\Throwable $e) {
                $this->line('Could not refresh '.$symbol.' ('.$e->getMessage().')');
            }
        }
    }
}
