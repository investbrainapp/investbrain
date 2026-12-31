<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\OnboardingTour;
use Illuminate\Console\Command;
use Throwable;

class RefreshSampleData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'refresh:sample-data';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Load market data for the welcome tour\'s sample portfolio ahead of time';

    /**
     * Execute the console command.
     */
    public function handle(OnboardingTour $tour): int
    {
        try {
            $tour->loadSampleMarketData(refreshQuotes: true);
        } catch (Throwable $e) {
            $this->line('Could not load sample data ('.$e->getMessage().')');

            return self::FAILURE;
        }

        $this->line('Sample data loaded');

        return self::SUCCESS;
    }
}
