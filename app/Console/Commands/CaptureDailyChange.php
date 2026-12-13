<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\EvaluatePortfolioAlertsJob;
use App\Models\Holding;
use App\Models\Portfolio;
use Illuminate\Console\Command;

class CaptureDailyChange extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'capture:daily-change';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Capture summary of daily change for user\'s holdings';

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
        // the market value of every portfolio's holdings in one query, rather than one query per portfolio
        $marketValues = Holding::query()
            ->withPortfolioMetrics(config('investbrain.base_currency'))
            ->get()
            ->groupBy('portfolio_id')
            ->map->sum('total_market_value');

        Portfolio::query()->without('users')->get(['id', 'title'])->each(function ($portfolio) use ($marketValues) {

            $this->line('Capturing daily change for '.$portfolio->title);

            $portfolio->daily_change()->create([
                'date' => now(),
                'total_market_value' => $marketValues->get($portfolio->id, 0),
            ]);
        });

        // portfolio alerts are checked once per close, against the figures just captured
        EvaluatePortfolioAlertsJob::dispatch();
    }
}
