<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\MarketData;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The tour of key features a new user gets once, on their first visit to the dashboard.
 *
 * A user with no portfolio tours a sample portfolio, which is removed when the tour ends. The sample
 * is made in the background when the account is created, or on the dashboard if it isn't ready by then.
 *
 * The sample's market data is loaded ahead of time, when the app starts and then daily, so making a
 * sample doesn't normally call the market data provider.
 */
class OnboardingTour
{
    /**
     * User option holding when the tour was offered.
     */
    public const SEEN_OPTION = 'onboarding_tour_seen_at';

    /**
     * User option holding the ID of the sample portfolio, until the tour ends.
     */
    public const SAMPLE_OPTION = 'sample_portfolio_id';

    /**
     * What the sample portfolio buys: shares, how many months ago, and the cost as a fraction of today's price.
     *
     * @var array<string, array{quantity: int, months_ago: int, cost: float}>
     */
    private const SAMPLE_HOLDINGS = [
        'AAPL' => ['quantity' => 10, 'months_ago' => 9, 'cost' => 0.82],
        'MSFT' => ['quantity' => 5, 'months_ago' => 6, 'cost' => 0.91],
        'VTI' => ['quantity' => 8, 'months_ago' => 3, 'cost' => 0.96],
    ];

    public function shouldBeOffered(User $user): bool
    {
        return is_null(Arr::get($user->options, self::SEEN_OPTION));
    }

    public function markAsSeen(User $user): void
    {
        $user->setOption(self::SEEN_OPTION, now()->toIso8601String())->save();
    }

    public function samplePortfolio(User $user): ?Portfolio
    {
        $id = Arr::get($user->options, self::SAMPLE_OPTION);

        return $id ? Portfolio::find($id) : null;
    }

    /**
     * Stores the quotes and close history the sample portfolio is built from. What is already stored
     * is reused; quotes older than the usual refresh interval are only fetched again when asked.
     */
    public function loadSampleMarketData(bool $refreshQuotes = false): void
    {
        foreach (self::SAMPLE_HOLDINGS as $symbol => $holding) {
            if ($refreshQuotes || ! MarketData::whereKey($symbol)->exists()) {
                MarketData::getMarketData($symbol);
            }

            MarketData::preloadHistory($symbol, $this->sampleBuyDate($holding['months_ago']));
        }
    }

    private function sampleBuyDate(int $monthsAgo): string
    {
        return now()->subMonths($monthsAgo)->toDateString();
    }

    /**
     * Makes sure a user who is due the tour and has no portfolio has a sample portfolio, and returns it.
     * Returns null when they need none or it can't be made.
     *
     * The background job and the dashboard can both ask at once, so only one of them creates the sample
     * and the other waits for it.
     */
    public function prepareSamplePortfolio(User $user): ?Portfolio
    {
        try {
            return Cache::lock('sample-portfolio-'.$user->id, 30)->block(15, function () use ($user) {
                $user->refresh();

                if (! $this->shouldBeOffered($user)) {
                    return null;
                }

                if ($sample = $this->samplePortfolio($user)) {
                    return $sample;
                }

                return $user->portfolios()->exists() ? null : $this->createSamplePortfolio($user);
            });
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * Creates a sample portfolio with a few holdings and their performance history.
     * Returns null, leaving nothing behind, when the holdings can't be priced.
     */
    public function createSamplePortfolio(User $user): ?Portfolio
    {
        try {
            // a no-op when the data was loaded ahead of time
            $this->loadSampleMarketData();

            $portfolio = DB::transaction(function () use ($user) {
                Portfolio::$owner_id = $user->id;

                $portfolio = Portfolio::create([
                    'title' => __('Sample portfolio'),
                    'notes' => __('A few example holdings for the tour. This portfolio is removed when the tour ends.'),
                ]);

                foreach (self::SAMPLE_HOLDINGS as $symbol => $holding) {
                    $price = MarketData::find($symbol)?->market_value;

                    if (! $price) {
                        throw new RuntimeException("The sample portfolio can't be priced: no market value for {$symbol}.");
                    }

                    Transaction::create([
                        'portfolio_id' => $portfolio->id,
                        'symbol' => $symbol,
                        'transaction_type' => 'BUY',
                        'quantity' => $holding['quantity'],
                        'cost_basis' => round($price * $holding['cost'], 2),
                        'date' => $this->sampleBuyDate($holding['months_ago']),
                    ]);
                }

                // the chart reads the daily history, which is otherwise filled in later by a queued job
                $portfolio->syncDailyChanges();

                return $portfolio;
            });
        } catch (Throwable $exception) {
            report($exception);

            $portfolio = null;
        } finally {
            Portfolio::$owner_id = null;
        }

        if ($portfolio) {
            $user->setOption(self::SAMPLE_OPTION, $portfolio->id)->save();
        }

        $this->forgetCachedFigures($user);

        return $portfolio;
    }

    /**
     * Removes the user's sample portfolio, if they have one. Returns whether there was one to remove.
     */
    public function removeSamplePortfolio(User $user): bool
    {
        if (! Arr::has($user->options ?? [], self::SAMPLE_OPTION)) {
            return false;
        }

        $this->samplePortfolio($user)?->delete();

        $user->options = Arr::except($user->options, self::SAMPLE_OPTION);
        $user->save();

        $this->forgetCachedFigures($user);

        return true;
    }

    /**
     * The dashboard caches its figures and chart for a few seconds, which would outlive the sample portfolio.
     */
    private function forgetCachedFigures(User $user): void
    {
        cache()->tags(['metrics-'.$user->id])->flush();

        foreach (['1M', '3M', 'YTD', '1Y', '3Y', 'ALL'] as $scope) {
            cache()->forget('graph-'.$scope.'-'.$user->id);
        }
    }
}
