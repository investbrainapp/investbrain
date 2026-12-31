<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Split;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class RevertSplit extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'fix:revert-split
                                {symbol : The symbol the split was recorded for}
                                {date : The date of the split (YYYY-MM-DD)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Undoes a split that was applied to transactions by mistake';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $split = Split::where(['symbol' => strtoupper($this->argument('symbol'))])
            ->whereDate('date', Carbon::parse($this->argument('date'))->toDateString())
            ->first();

        if (is_null($split)) {

            $this->error('No split was found for that symbol and date.');

            return self::FAILURE;
        }

        $restored = $split->revert();

        $this->info("Restored {$restored} transactions to what they were before the {$split->ratioLabel()} split.");

        return self::SUCCESS;
    }
}
