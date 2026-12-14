<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\EvaluateAiWatchJob;
use App\Models\Alert;
use App\Models\User;
use App\Notifications\AiWatchesTurnedOffNotification;
use App\Support\Ai;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class EvaluateAiWatches extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'alerts:evaluate-ai-watches {--all : Check weekly watches too, whatever the day}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check the AI watches due today, or turn them all off when AI features are off';

    /**
     * The day weekly watches are checked.
     */
    public const WEEKLY_DAY = Carbon::FRIDAY;

    public function handle(): int
    {
        if (! Ai::enabled()) {
            $this->turnOffAiWatches();

            return self::SUCCESS;
        }

        $frequencies = [Alert::FREQUENCY_DAILY];

        if ($this->option('all') || now()->dayOfWeek === self::WEEKLY_DAY) {
            $frequencies[] = Alert::FREQUENCY_WEEKLY;
        }

        $count = 0;

        Alert::enabled()
            ->ofType(Alert::TYPE_AI_WATCH)
            ->whereIn('options->check_frequency', $frequencies)
            ->each(function (Alert $alert) use (&$count) {
                EvaluateAiWatchJob::dispatch($alert);
                $count++;
            });

        $this->line("Queued {$count} AI watch ".Str::plural('check', $count));

        return self::SUCCESS;
    }

    /**
     * Turn off every AI watch, telling each person whose watches were turned off once. They stay off
     * until turned back on by hand, even if AI comes back.
     */
    protected function turnOffAiWatches(): void
    {
        $counts = Alert::enabled()
            ->ofType(Alert::TYPE_AI_WATCH)
            ->toBase()
            ->selectRaw('user_id, count(*) as aggregate')
            ->groupBy('user_id')
            ->pluck('aggregate', 'user_id');

        if ($counts->isEmpty()) {
            return;
        }

        Alert::enabled()
            ->ofType(Alert::TYPE_AI_WATCH)
            ->update(['enabled' => false, 'off_reason' => Alert::OFF_REASON_AI_DISABLED]);

        User::whereIn('id', $counts->keys())->each(
            fn (User $user) => $user->notify(new AiWatchesTurnedOffNotification((int) $counts[$user->id]))
        );

        $this->line('AI features are off, so turned off '.$counts->sum().' '.Str::plural('AI watch', $counts->sum()));
    }
}
