<?php

use App\Support\OnboardingTour;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;

new class extends Component
{
    // methods

    /**
     * Whether the tour is showing a sample portfolio, rather than the user's own.
     */
    #[Computed]
    public function usesSample(): bool
    {
        return ! is_null(app(OnboardingTour::class)->samplePortfolio(auth()->user()));
    }

    /**
     * The stops of the tour, in order. A stop without an element is shown in the middle of the page.
     *
     * @return array<int, array{element: string|null, title: string, description: string}>
     */
    #[Computed]
    public function steps(): array
    {
        return [
            [
                'element' => '[data-tour="portfolios"]',
                'title' => __('Portfolios'),
                'description' => $this->usesSample
                    ? __('Everything in Investbrain lives in a portfolio. This sample portfolio has a few holdings so you can see how things look. It is removed when the tour ends.')
                    : __('Everything in Investbrain lives in a portfolio. Open one to see its holdings, or create another from the sidebar.'),
            ],
            [
                'element' => '[data-tour="transactions"]',
                'title' => __('Transactions'),
                'description' => __('Record each buy and sell as a transaction, here or from inside a portfolio. Your holdings, figures and charts are all calculated from your transactions.'),
            ],
            [
                'element' => '[data-tour="figures"]',
                'title' => __('Your figures at a glance'),
                'description' => __('Gains, cost basis, market value and dividends across all your portfolios, shown in your display currency.'),
            ],
            [
                'element' => '[data-tour="chart"]',
                'title' => __('Performance over time'),
                'description' => __('The chart tracks what your portfolios were worth each day. It fills in once you have transactions.'),
            ],
            [
                'element' => '[data-tour="search"]',
                'title' => __('Search'),
                'description' => __('Jump straight to any holding, portfolio or symbol.'),
            ],
            [
                'element' => '[data-tour="notifications"]',
                'title' => __('Notifications and alerts'),
                'description' => __('Alerts tell you when a price or a portfolio crosses a level you set. Create them from Alerts in the sidebar, and they show up here.'),
            ],
            [
                'element' => '[data-tour="account-menu"]',
                'title' => __('Import / Export Data'),
                'description' => __('Coming from a broker or a spreadsheet? Import your transactions from this menu instead of typing them in.'),
            ],
            [
                'element' => null,
                'title' => __('You\'re all set'),
                'description' => $this->usesSample
                    ? __('The sample portfolio is removed when you close this tour. Then create your first portfolio or import your data.')
                    : __('That\'s the tour. Add a transaction to get started.'),
            ],
        ];
    }

    /**
     * The text of the tour's buttons and its progress counter, whose placeholders Driver.js fills in.
     *
     * @return array{progress: string, next: string, back: string, done: string, skip: string}
     */
    #[Computed]
    public function labels(): array
    {
        return [
            'progress' => __(':current of :total', ['current' => '{'.'{current}'.'}', 'total' => '{'.'{total}'.'}']),
            'next' => __('Next'),
            'back' => __('Back'),
            'done' => __('Done'),
            'skip' => __('Skip tour'),
        ];
    }

    /**
     * Ends the tour, removing the sample portfolio if there is one.
     */
    public function finish(OnboardingTour $tour): void
    {
        if ($tour->removeSamplePortfolio(auth()->user())) {
            $this->redirectRoute('dashboard');
        }
    }
}; ?>

<div
    x-data="{
        steps: {{ Js::from($this->steps) }},
        labels: {{ Js::from($this->labels) }},

        async run() {
            const { driver } = await window.loadDriver();

            // on small screens the sidebar is off-screen, so its stops are shown without a highlight
            const visible = (selector) => {
                const element = selector ? document.querySelector(selector) : null;
                const box = element?.getBoundingClientRect();

                return box && box.width > 0 && box.right > 0 && box.left < window.innerWidth;
            };

            const tour = driver({
                showProgress: true,
                progressText: this.labels.progress,
                nextBtnText: this.labels.next,
                prevBtnText: this.labels.back,
                doneBtnText: this.labels.done,
                popoverClass: 'onboarding-tour',
                steps: this.steps.map((step) => ({
                    ...(visible(step.element) ? { element: step.element } : {}),
                    popover: { title: step.title, description: step.description },
                })),
                // the step counter sits beside the title, and every stop but the last offers a way out
                onPopoverRender: (popover, { state }) => {
                    popover.title.append(' ', popover.progress);

                    if (state.activeIndex === this.steps.length - 1) {
                        return;
                    }

                    const skip = document.createElement('button');
                    skip.type = 'button';
                    skip.className = 'onboarding-tour-skip';
                    skip.dataset.test = 'skip-tour';
                    skip.innerText = this.labels.skip;
                    skip.addEventListener('click', () => tour.destroy());

                    popover.footer.prepend(skip);
                },
                onDestroyed: () => $wire.finish(),
            });

            tour.drive();
        },
    }"
    x-init="$nextTick(() => run())"
></div>
