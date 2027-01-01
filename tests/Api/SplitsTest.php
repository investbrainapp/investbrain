<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Models\Portfolio;
use App\Models\Split;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

class SplitsTest extends ApiTestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_can_list_splits_of_symbols_owned_at_the_time(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->yearsAgo()->symbol('ACME')->create();
        Transaction::factory()->buy()->lastMonth()->symbol('AAPL')->create();

        Split::create(['symbol' => 'ACME', 'date' => now()->subMonths(6), 'new_shares' => 10, 'old_shares' => 1]);
        Split::create(['symbol' => 'AAPL', 'date' => now()->subMonths(6), 'new_shares' => 4, 'old_shares' => 1]);
        Split::create(['symbol' => 'GOOG', 'date' => now()->subMonths(6), 'new_shares' => 20, 'old_shares' => 1]);

        // AAPL split before it was bought, and GOOG was never owned
        $this->getJson(route('api.split.index'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.symbol', 'ACME')
            ->assertJsonPath('data.0.date', now()->subMonths(6)->toDateString())
            ->assertJsonPath('data.0.new_shares', 10)
            ->assertJsonPath('data.0.old_shares', 1);
    }

    public function test_can_filter_splits_by_portfolio_symbol_and_date(): void
    {
        $this->actingAs($this->user);
        $portfolio = Portfolio::factory()->create();
        $other_portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->yearsAgo()->portfolio($portfolio->id)->symbol('ACME')->create();
        Transaction::factory()->buy()->yearsAgo()->portfolio($other_portfolio->id)->symbol('AAPL')->create();

        Split::create(['symbol' => 'ACME', 'date' => now()->subMonths(6), 'new_shares' => 10, 'old_shares' => 1]);
        Split::create(['symbol' => 'ACME', 'date' => now()->subMonths(2), 'new_shares' => 1, 'old_shares' => 2]);
        Split::create(['symbol' => 'AAPL', 'date' => now()->subMonths(6), 'new_shares' => 4, 'old_shares' => 1]);

        $list = fn (array $filter) => $this->getJson(route('api.split.index', ['filter' => $filter]))->assertOk();

        $list([])->assertJsonPath('data.*.new_shares', [1, 4, 10]);
        $list(['portfolio_id' => $other_portfolio->id])->assertJsonPath('data.*.symbol', ['AAPL']);
        $list(['symbol' => 'ACME'])->assertJsonPath('meta.total', 2);
        $list(['date_from' => now()->subMonths(3)->toDateString()])->assertJsonPath('data.*.old_shares', [2]);
        $list(['date_to' => now()->subMonths(3)->toDateString()])->assertJsonPath('meta.total', 2);
    }

    public function test_cannot_list_splits_of_symbols_only_others_own(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->yearsAgo()->symbol('ACME')->create();
        Split::create(['symbol' => 'ACME', 'date' => now()->subMonths(6), 'new_shares' => 10, 'old_shares' => 1]);

        $this->actingAs(User::factory()->create())
            ->getJson(route('api.split.index'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_cannot_list_splits_when_unauthenticated(): void
    {
        $this->getJson(route('api.split.index'))->assertUnauthorized();
    }
}
