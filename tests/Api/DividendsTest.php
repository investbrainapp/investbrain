<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Models\Dividend;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

class DividendsTest extends ApiTestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_can_list_dividends_received(): void
    {
        $this->actingAs($this->user);
        $portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy(10)->yearsAgo()->portfolio($portfolio->id)->symbol('ACME')->create();

        // the fake market data provider pays 0.95, 1.89 and 2.11 a share over the last year
        Dividend::refreshDividendData('ACME');

        $response = $this->getJson(route('api.dividend.index'))
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.*.dividend_amount', [2.11, 1.89, 0.95])
            ->assertJsonPath('data.0.portfolio_id', $portfolio->id)
            ->assertJsonPath('data.0.symbol', 'ACME')
            ->assertJsonPath('data.0.currency', 'USD')
            ->assertJsonPath('data.0.date', now()->subMonths(3)->toDateString())
            ->assertJsonPath('data.0.shares_owned', 10);

        $this->assertEqualsWithDelta(21.1, $response->json('data.0.total_received'), 0.0001);
    }

    public function test_dividends_paid_before_shares_were_bought_are_left_out(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy(10)->date(now()->subMonths(4))->symbol('ACME')->create();

        Dividend::refreshDividendData('ACME');

        $this->getJson(route('api.dividend.index'))
            ->assertOk()
            ->assertJsonPath('data.*.dividend_amount', [2.11]);
    }

    public function test_can_filter_dividends_by_portfolio_symbol_and_date(): void
    {
        $this->actingAs($this->user);
        $portfolio = Portfolio::factory()->create();
        $other_portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->yearsAgo()->portfolio($portfolio->id)->symbol('ACME')->create();
        Transaction::factory()->buy()->yearsAgo()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy()->yearsAgo()->portfolio($other_portfolio->id)->symbol('ACME')->create();

        Dividend::refreshDividendData('ACME');
        Dividend::refreshDividendData('AAPL');

        $list = fn (array $filter) => $this->getJson(route('api.dividend.index', ['filter' => $filter]))->assertOk();

        $list([])->assertJsonPath('meta.total', 9);
        $list(['portfolio_id' => $portfolio->id])->assertJsonPath('meta.total', 6);
        $list(['portfolio_id' => $portfolio->id, 'symbol' => 'AAPL'])->assertJsonPath('meta.total', 3);
        $list(['date_from' => now()->subMonths(7)->toDateString(), 'date_to' => now()->subMonths(5)->toDateString()])
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.dividend_amount', 1.89);
    }

    public function test_cannot_list_others_dividends(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->yearsAgo()->symbol('ACME')->create();
        Dividend::refreshDividendData('ACME');

        $this->actingAs(User::factory()->create())
            ->getJson(route('api.dividend.index'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_cannot_list_dividends_when_unauthenticated(): void
    {
        $this->getJson(route('api.dividend.index'))->assertUnauthorized();
    }
}
