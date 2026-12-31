<?php

use App\Support\OnboardingTour;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component
{
    // props

    /**
     * Whether the tour starts as soon as the page loads, instead of asking first.
     */
    #[Locked]
    public bool $running = false;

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
                'description' => __('Record each buy and sell as a transaction, here or from inside a portfolio. Your holdings, figures and charts are all worked out from your transactions.'),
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
     * @return array{progress: string, next: string, back: string, done: string}
     */
    #[Computed]
    public function labels(): array
    {
        return [
            'progress' => __(':current of :total', ['current' => '{'.'{current}'.'}', 'total' => '{'.'{total}'.'}']),
            'next' => __('Next'),
            'back' => __('Back'),
            'done' => __('Done'),
        ];
    }

    /**
     * Starts the tour. A user with no portfolio gets a sample one first, and the dashboard reloads to show it.
     * Returns whether the page is reloading.
     */
    public function start(OnboardingTour $tour): bool
    {
        $user = auth()->user();

        if ($user->portfolios()->exists() || is_null($tour->createSamplePortfolio($user))) {
            return false;
        }

        session()->flash(OnboardingTour::SESSION_KEY, true);

        $this->redirectRoute('dashboard');

        return true;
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
        asking: {{ Js::from(! $running) }},
        starting: false,
        steps: {{ Js::from($this->steps) }},
        labels: {{ Js::from($this->labels) }},

        async start() {
            this.starting = true;

            if (await $wire.start()) {
                return;
            }

            this.asking = false;
            this.run();
        },

        skip() {
            this.asking = false;
        },

        async run() {
            const { driver } = await window.loadDriver();

            // on small screens the sidebar is off-screen, so its stops are shown without a highlight
            const visible = (selector) => {
                const element = selector ? document.querySelector(selector) : null;
                const box = element?.getBoundingClientRect();

                return box && box.width > 0 && box.right > 0 && box.left < window.innerWidth;
            };

            driver({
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
                onDestroyed: () => $wire.finish(),
            }).drive();
        },
    }"
    x-init="if (! asking) { $nextTick(() => run()) }"
>
    @unless ($running)
    <template x-teleport="body">
        <div
            class="modal modal-open"
            role="dialog"
            aria-modal="true"
            aria-labelledby="onboarding-tour-title"
            x-show="asking"
            x-cloak
            @keydown.escape.window="if (asking && ! starting) { skip() }"
        >
            <div class="modal-box">
                <h3 id="onboarding-tour-title" class="text-lg font-bold">{{ __('Welcome to :app', ['app' => config('app.name')]) }}</h3>

                <p class="py-4">{{ __('Want a quick tour of the key features? It takes about a minute.') }}</p>

                <div class="modal-action">
                    <button type="button" class="btn btn-ghost" data-test="skip-tour" @click="skip()" :disabled="starting">{{ __('Skip') }}</button>

                    <button type="button" class="btn btn-primary" data-test="start-tour" @click="start()" :disabled="starting">
                        <span class="loading loading-spinner loading-sm" x-show="starting" x-cloak></span>
                        {{ __('Start the tour') }}
                    </button>
                </div>
            </div>
        </div>
    </template>
    @endunless
</div>
