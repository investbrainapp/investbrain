<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Models\Holding;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

class PortfolioPerformanceTest extends ApiTestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_can_list_a_portfolios_daily_performance_newest_first(): void
    {
        $this->actingAs($this->user);
        $portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy(10)->costBasis(150)->lastMonth()->portfolio($portfolio->id)->symbol('ACME')->create();
        $portfolio->syncDailyChanges();

        $days = $portfolio->daily_change()->orderByDesc('date')->get();
        $holding = Holding::query()->portfolio($portfolio->id)->symbol('ACME')->withMarketData()->withPerformance()->first();

        $this->getJson(route('api.portfolio.performance', ['portfolio' => $portfolio->id]))
            ->assertOk()
            ->assertJsonPath('meta.total', $days->count())
            ->assertJsonPath('data.0.date', $days->first()->date->toDateString())
            ->assertJsonPath('data.0.currency', 'USD')
            ->assertJsonPath('data.0.total_cost_basis', 1500)
            ->assertJsonPath('data.0.total_market_value', $holding->total_market_value)
            ->assertJsonPath('data.0.total_market_gain', $holding->total_market_value - 1500)
            ->assertJsonStructure(['data' => [['realized_gain_dollars', 'total_dividends_earned']], 'links', 'meta']);
    }

    public function test_can_filter_and_sort_performance_by_date(): void
    {
        $this->actingAs($this->user);
        $portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->lastMonth()->portfolio($portfolio->id)->symbol('ACME')->create();
        $portfolio->syncDailyChanges();

        $dates = $portfolio->daily_change()->orderBy('date')->pluck('date')->map->toDateString();

        $this->getJson(route('api.portfolio.performance', [
            'portfolio' => $portfolio->id,
            'sort' => 'date',
            'filter' => ['date_from' => $dates[2], 'date_to' => $dates[4]],
        ]))
            ->assertOk()
            ->assertJsonPath('data.*.date', [$dates[2], $dates[3], $dates[4]]);
    }

    public function test_cannot_list_performance_of_others_portfolios(): void
    {
        $this->actingAs($this->user);
        $portfolio = Portfolio::factory()->create();

        $this->actingAs(User::factory()->create())
            ->getJson(route('api.portfolio.performance', ['portfolio' => $portfolio->id]))
            ->assertForbidden();
    }

    public function test_cannot_list_performance_when_unauthenticated(): void
    {
        $this->actingAs($this->user);
        $portfolio = Portfolio::factory()->create();
        $this->app['auth']->forgetGuards();

        $this->getJson(route('api.portfolio.performance', ['portfolio' => $portfolio->id]))->assertUnauthorized();
    }
}
