<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Models\Holding;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;

class HoldingsTest extends ApiTestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Portfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();

        // make user
        $this->user = User::factory()->create();
    }

    public function test_can_list_holdings()
    {
        $this->actingAs($this->user);

        Transaction::factory(10)->create();

        $this->actingAs($this->user)
            ->getJson(route('api.holding.index', ['page' => 1, 'itemsPerPage' => 5]))
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'symbol', 'portfolio_id', 'total_market_value', 'market_gain_dollars', 'market_gain_percent', 'dividends_earned']],
                'meta' => ['current_page', 'last_page', 'total'],
                'links' => ['first', 'last', 'prev', 'next'],
            ]);
    }

    public function test_listed_holdings_include_performance_values()
    {
        $this->actingAs($this->user);

        Transaction::factory()->buy(10)->costBasis(150)->symbol('AAPL')->create();

        // the fake market data provider prices every symbol at 230.19
        $this->getJson(route('api.holding.index'))
            ->assertOk()
            ->assertJsonPath('data.0.total_market_value', 2301.9)
            ->assertJsonPath('data.0.market_gain_dollars', 801.9)
            ->assertJsonPath('data.0.market_gain_percent', 53.46);
    }

    public function test_can_sort_holdings_by_market_value()
    {
        $this->actingAs($this->user);

        Transaction::factory()->buy(1)->symbol('AAPL')->create();
        Transaction::factory()->buy(3)->symbol('GOOG')->create();
        Transaction::factory()->buy(2)->symbol('MSFT')->create();

        $this->getJson(route('api.holding.index', ['sort' => '-total_market_value']))
            ->assertOk()
            ->assertJsonPath('data.*.symbol', ['GOOG', 'MSFT', 'AAPL']);
    }

    public function test_cannot_list_others_holdings()
    {
        // create transactions with existing user
        $this->actingAs($this->user);
        Transaction::factory(10)->create();

        // Create a new user
        $this->actingAs($user = User::factory()->create());
        Transaction::factory(1)->create();
        $this->actingAs($user)
            ->getJson(route('api.holding.index', ['page' => 1, 'itemsPerPage' => 5]))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_cannot_access_holdings_when_unauthenticated()
    {
        $this->getJson(route('api.holding.index'))->assertUnauthorized();
    }

    public function test_can_filter_holdings_by_portfolio()
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->buy()->symbol('AAPL')->create();
        Transaction::factory()->buy()->symbol('AAPL')->create();

        $response = $this->getJson(route('api.holding.index', ['filter' => ['portfolio_id' => $transaction->portfolio_id]]));

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.portfolio_id', $transaction->portfolio_id);
    }

    public function test_can_show_a_holding()
    {
        $this->actingAs($this->user);

        $transaction = Transaction::factory()->create();

        $holding = Holding::where(['portfolio_id' => $transaction->portfolio->id, 'symbol' => $transaction->symbol])->firstOrFail();

        $this->getJson(route('api.holding.show', ['portfolio' => $transaction->portfolio_id, 'symbol' => $transaction->symbol]))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $holding->id,
            ]);
    }

    public function test_cannot_show_nonexistent_holdings()
    {
        $this->actingAs($this->user)
            ->getJson(route('api.holding.show', ['portfolio' => 'abc-123-foo-BAR', 'symbol' => 'AAPL']))
            ->assertNotFound();
    }

    public function test_can_update_holding_options()
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        $data = [
            'reinvest_dividends' => true,
        ];

        $this->actingAs($this->user)
            ->putJson(route('api.holding.update', ['portfolio' => $transaction->portfolio_id, 'symbol' => $transaction->symbol]), $data)
            ->assertOk()
            ->assertJsonFragment([
                'reinvest_dividends' => true,
            ]);
    }

    public function test_cannot_update_holding_without_permission()
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        $data = [
            'reinvest_dividends' => true,
        ];

        $otherUser = User::factory()->create();
        $this->actingAs($otherUser)
            ->putJson(route('api.holding.update', ['portfolio' => $transaction->portfolio_id, 'symbol' => $transaction->symbol]), $data)
            ->assertForbidden();
    }

    #[TestWith(['AAPL'])]
    #[TestWith(['NOPE'])]
    public function test_updating_a_holding_in_another_users_portfolio_is_forbidden_whether_or_not_it_exists(string $symbol)
    {
        $this->actingAs(User::factory()->create());
        $transaction = Transaction::factory()->create(['symbol' => 'AAPL']);

        $this->actingAs($this->user)
            ->putJson(route('api.holding.update', ['portfolio' => $transaction->portfolio_id, 'symbol' => $symbol]), ['reinvest_dividends' => true])
            ->assertForbidden();
    }
}
