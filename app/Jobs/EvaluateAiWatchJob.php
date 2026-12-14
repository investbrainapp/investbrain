<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Alert\EvaluateAiWatch;
use App\Models\Alert;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Checks one AI watch. Each runs as its own job so a slow AI provider holds up only that watch.
 */
class EvaluateAiWatchJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * The number of seconds the job can run before timing out, allowing for several tool calls.
     *
     * @var int
     */
    public $timeout = 300;

    /**
     * How long a check blocks another of the same watch from being queued, in case it's never processed.
     *
     * @var int
     */
    public $uniqueFor = 3600;

    public function __construct(
        public Alert $alert
    ) {}

    public function uniqueId(): string
    {
        return $this->alert->id;
    }

    public function handle(EvaluateAiWatch $evaluateAiWatch): void
    {
        $evaluateAiWatch->handle($this->alert->load('user', 'portfolio'));
    }
}
