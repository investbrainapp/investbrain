<?php

declare(strict_types=1);

namespace Tests;

use App\Models\DailyChange;
use App\Models\Holding;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_loads_for_a_user_with_an_unsupported_stored_locale(): void
    {
        $this->actingAs(User::factory()->create([
            'options' => ['display_currency' => 'USD', 'locale' => 'en/US'],
        ]));

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_user_has_portfolios(): void
    {
        $this->actingAs($user = User::factory()->create());

        Portfolio::factory(5)->create();

        $this->assertCount(5, $user->portfolios);
    }

    public function test_user_has_transactions(): void
    {
        $this->actingAs($user = User::factory()->create());

        Transaction::factory(10)->create();

        $this->assertCount(10, $user->transactions);
    }

    public function test_user_has_holdings(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory(5)->symbol('AAPL')->portfolio($portfolio->id)->create();

        $this->assertCount(1, $user->holdings);
    }

    public function test_user_has_dashboard_metrics(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory(5)->buy()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        $transaction = Transaction::factory()->sell()->lastMonth()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $metrics = Holding::query()
            ->myHoldings()
            ->getPortfolioMetrics();

        $this->assertEqualsWithDelta(
            $transaction->sale_price - $transaction->cost_basis,
            $metrics->get('realized_gain_dollars', 0),
            0.01
        );
    }

    public function test_recent_activity_shows_the_five_latest_transactions(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        $transactions = collect(range(1, 8))->map(fn (int $daysAgo) => Transaction::factory()
            ->buy()
            ->date(now()->subDays($daysAgo)->toDateString())
            ->portfolio($portfolio->id)
            ->symbol('AAPL')
            ->create());

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('recentTransactions', fn ($recent) => $recent->pluck('id')->all() === $transactions->take(5)->pluck('id')->all());
    }

    public function test_dashboard_includes_portfolios_shared_with_the_user_but_not_other_users_portfolios(): void
    {
        Notification::fake();
        $day = now()->subWeek()->startOfWeek()->toDateString();

        $this->actingAs(User::factory()->create());
        $shared = Portfolio::factory()->create();
        $sharedTransaction = Transaction::factory()->buy()->lastYear()->portfolio($shared->id)->symbol('AAPL')->create();

        $this->actingAs(User::factory()->create());
        $otherUsers = Portfolio::factory()->create();
        Transaction::factory()->buy()->lastYear()->portfolio($otherUsers->id)->symbol('MSFT')->create();

        $this->actingAs($member = User::factory()->create());
        $shared->share($member->email);
        $own = Portfolio::factory()->create();
        $ownTransaction = Transaction::factory()->buy()->lastYear()->portfolio($own->id)->symbol('GOOG')->create();

        DailyChange::insert([
            ['date' => $day, 'portfolio_id' => $shared->id, 'total_market_value' => 100],
            ['date' => $day, 'portfolio_id' => $otherUsers->id, 'total_market_value' => 1000],
            ['date' => $day, 'portfolio_id' => $own->id, 'total_market_value' => 10],
        ]);

        $this->assertEqualsCanonicalizing(
            [$sharedTransaction->id, $ownTransaction->id],
            Transaction::query()->myTransactions()->pluck('transactions.id')->all()
        );
        $this->assertEqualsCanonicalizing(['AAPL', 'GOOG'], Holding::query()->myHoldings()->pluck('holdings.symbol')->all());
        $this->assertEquals([[$day, 110.0]], $this->dashboardChartMarketValues());
    }

    public function test_dashboard_metrics_and_performance_chart_leave_out_wishlists(): void
    {
        $day = now()->subWeek()->startOfWeek()->toDateString();

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        $wishlist = Portfolio::factory()->create(['wishlist' => true]);
        Transaction::factory()->buy()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy()->lastYear()->portfolio($wishlist->id)->symbol('MSFT')->create();

        DailyChange::insert([
            ['date' => $day, 'portfolio_id' => $portfolio->id, 'total_market_value' => 100],
            ['date' => $day, 'portfolio_id' => $wishlist->id, 'total_market_value' => 1000],
        ]);

        $this->assertEquals(
            Holding::query()->portfolio($portfolio->id)->getPortfolioMetrics()->all(),
            Holding::query()->myHoldings()->withoutWishlists()->getPortfolioMetrics()->all()
        );
        $this->assertEquals([[$day, 100.0]], $this->dashboardChartMarketValues());
    }

    /**
     * Market value points of the dashboard's all time performance chart, which combines the user's portfolios
     *
     * @return array<int, array{0: string, 1: float}>
     */
    private function dashboardChartMarketValues(): array
    {
        return Livewire::withoutLazyLoading()
            ->test('portfolio-performance-chart', ['scope' => 'ALL'])
            ->get('chartSeries')['series'][1]['data'];
    }
}
