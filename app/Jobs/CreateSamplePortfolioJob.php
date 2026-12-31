<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Support\OnboardingTour;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Gets the tour's sample portfolio ready for a new user in the background, so their first
 * dashboard doesn't have to wait for it.
 */
class CreateSamplePortfolioJob implements ShouldQueue
{
    use Queueable;

    /**
     * A user deleted before the job runs needs no sample portfolio.
     *
     * @var bool
     */
    public $deleteWhenMissingModels = true;

    public function __construct(
        public User $user
    ) {
        // wait for the user to be committed, so the job can find them
        $this->afterCommit();
    }

    public function handle(OnboardingTour $tour): void
    {
        $tour->prepareSamplePortfolio($this->user);
    }
}
