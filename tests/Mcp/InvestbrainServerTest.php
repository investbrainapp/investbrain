<?php

declare(strict_types=1);

namespace Tests\Mcp;

use App\Interfaces\MarketData\MarketDataInterface;
use App\Mcp\Servers\InvestbrainServer;
use App\Mcp\Tools\CreatePortfolioTool;
use App\Mcp\Tools\CreateTransactionTool;
use App\Mcp\Tools\DeletePortfolioTool;
use App\Mcp\Tools\DeleteTransactionTool;
use App\Mcp\Tools\GetAuthenticatedUserTool;
use App\Mcp\Tools\ListDividendsTool;
use App\Mcp\Tools\ListHoldingsTool;
use App\Mcp\Tools\ListPortfolioPerformanceTool;
use App\Mcp\Tools\ListPortfoliosTool;
use App\Mcp\Tools\ListSplitsTool;
use App\Mcp\Tools\ListTransactionsTool;
use App\Mcp\Tools\ShowHoldingTool;
use App\Mcp\Tools\ShowMarketDataTool;
use App\Mcp\Tools\ShowPortfolioTool;
use App\Mcp\Tools\ShowTransactionTool;
use App\Mcp\Tools\UpdateHoldingTool;
use App\Mcp\Tools\UpdatePortfolioTool;
use App\Mcp\Tools\UpdateTransactionTool;
use App\Models\Dividend;
use App\Models\Holding;
use App\Models\Portfolio;
use App\Models\Split;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InvestbrainServerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Portfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();

        $this->portfolio = Portfolio::factory()->makeOne();
        $this->portfolio->setOwnerIdAttribute($this->user->id);
        $this->portfolio->save();
    }

    public function test_can_get_authenticated_user(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(GetAuthenticatedUserTool::class, [])
            ->assertOk()
            ->assertSee('"email":"'.$this->user->email.'"');
    }

    public function test_can_list_own_portfolios(): void
    {
        $this->actingAs($this->user);
        Portfolio::factory(3)->create();

        $this->actingAs($otherUser = User::factory()->create());
        Portfolio::factory(2)->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(ListPortfoliosTool::class, [])
            ->assertOk()
            ->assertSee('"total":4');
    }

    public function test_can_create_portfolio(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(CreatePortfolioTool::class, ['title' => 'My New Portfolio'])
            ->assertOk()
            ->assertSee('"title":"My New Portfolio"');

        $this->assertDatabaseHas('portfolios', ['title' => 'My New Portfolio']);
    }

    public function test_create_portfolio_requires_title(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(CreatePortfolioTool::class, [])
            ->assertHasErrors();
    }

    public function test_can_show_portfolio(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(ShowPortfolioTool::class, ['portfolio_id' => $this->portfolio->id])
            ->assertOk()
            ->assertSee('"id":"'.$this->portfolio->id.'"');
    }

    public function test_show_portfolio_includes_its_holdings(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy(10)->costBasis(150)->symbol('AAPL')->portfolio($this->portfolio->id)->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(ShowPortfolioTool::class, ['portfolio_id' => $this->portfolio->id])
            ->assertOk()
            ->assertSee('"total_market_value":2301.9');
    }

    public function test_show_portfolio_returns_error_when_not_found(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(ShowPortfolioTool::class, ['portfolio_id' => 'does-not-exist'])
            ->assertHasErrors(['not found']);
    }

    public function test_cannot_show_portfolio_without_access(): void
    {
        $otherUser = User::factory()->create();

        InvestbrainServer::actingAs($otherUser)
            ->tool(ShowPortfolioTool::class, ['portfolio_id' => $this->portfolio->id])
            ->assertHasErrors();
    }

    public function test_can_update_portfolio(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(UpdatePortfolioTool::class, [
                'portfolio_id' => $this->portfolio->id,
                'title' => 'Updated Title',
            ])
            ->assertOk()
            ->assertSee('"title":"Updated Title"');

        $this->assertDatabaseHas('portfolios', ['id' => $this->portfolio->id, 'title' => 'Updated Title']);
    }

    public function test_cannot_update_portfolio_without_access(): void
    {
        $otherUser = User::factory()->create();

        InvestbrainServer::actingAs($otherUser)
            ->tool(UpdatePortfolioTool::class, [
                'portfolio_id' => $this->portfolio->id,
                'title' => 'Updated Title',
            ])
            ->assertHasErrors();
    }

    public function test_can_delete_portfolio(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(DeletePortfolioTool::class, ['portfolio_id' => $this->portfolio->id])
            ->assertOk();

        $this->assertDatabaseMissing('portfolios', ['id' => $this->portfolio->id]);
    }

    public function test_cannot_delete_portfolio_without_access(): void
    {
        $otherUser = User::factory()->create();

        InvestbrainServer::actingAs($otherUser)
            ->tool(DeletePortfolioTool::class, ['portfolio_id' => $this->portfolio->id])
            ->assertHasErrors();

        $this->assertDatabaseHas('portfolios', ['id' => $this->portfolio->id]);
    }

    public function test_can_list_own_transactions(): void
    {
        $this->actingAs($this->user);
        Transaction::factory(3)->create();

        $this->actingAs($otherUser = User::factory()->create());
        Transaction::factory(2)->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(ListTransactionsTool::class, [])
            ->assertOk()
            ->assertSee('"total":3');
    }

    public function test_can_narrow_listed_transactions(): void
    {
        $this->actingAs($this->user);
        $other_portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->symbol('AAPL')->date('2024-01-10')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('GOOG')->date('2024-02-10')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('AAPL')->date('2024-03-10')->portfolio($other_portfolio->id)->create();

        $list = fn (array $arguments) => InvestbrainServer::actingAs($this->user)->tool(ListTransactionsTool::class, $arguments)->assertOk();

        $list(['portfolio_id' => $this->portfolio->id])->assertSee('"total":2');
        $list(['symbol' => 'aapl'])->assertSee('"total":2');
        $list(['portfolio_id' => $this->portfolio->id, 'symbol' => 'AAPL'])->assertSee('"total":1');
        $list(['transaction_type' => 'SELL'])->assertSee('"total":0');
        $list(['date_from' => '2024-02-01', 'date_to' => '2024-02-29'])->assertSee('"total":1')->assertSee('"symbol":"GOOG"');
    }

    public function test_listed_transactions_are_newest_first_on_every_page(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->symbol('AAPL')->date('2024-01-10')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('GOOG')->date('2024-03-10')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('AMZN')->date('2024-02-10')->portfolio($this->portfolio->id)->create();

        $page = fn (int $page) => InvestbrainServer::actingAs($this->user)
            ->tool(ListTransactionsTool::class, ['page' => $page, 'items_per_page' => 1])
            ->assertOk();

        $page(1)->assertSee('"symbol":"GOOG"');
        $page(2)->assertSee('"symbol":"AMZN"');
        $page(3)->assertSee('"symbol":"AAPL"');
    }

    public function test_can_create_transaction(): void
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);

        InvestbrainServer::actingAs($this->user)
            ->tool(CreateTransactionTool::class, [
                'symbol' => 'AAPL',
                'portfolio_id' => $this->portfolio->id,
                'transaction_type' => 'BUY',
                'quantity' => 10,
                'currency' => 'USD',
                'date' => now()->toDateString(),
                'cost_basis' => 150,
            ])
            ->assertOk()
            ->assertSee('"symbol":"AAPL"');

        $this->assertDatabaseHas('transactions', ['symbol' => 'AAPL', 'portfolio_id' => $this->portfolio->id]);
    }

    public function test_create_transaction_requires_symbol(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(CreateTransactionTool::class, [
                'portfolio_id' => $this->portfolio->id,
            ])
            ->assertHasErrors();
    }

    public function test_cannot_sell_more_transaction_quantity_than_owned(): void
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);

        $this->actingAs($this->user);
        Transaction::factory(5)->buy()->lastYear()->portfolio($this->portfolio->id)->symbol('AAPL')->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(CreateTransactionTool::class, [
                'symbol' => 'AAPL',
                'portfolio_id' => $this->portfolio->id,
                'transaction_type' => 'SELL',
                'quantity' => 999,
                'currency' => 'USD',
                'date' => now()->toDateString(),
                'sale_price' => 150,
            ])
            ->assertHasErrors();
    }

    public function test_can_show_transaction(): void
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(ShowTransactionTool::class, ['transaction_id' => $transaction->id])
            ->assertOk()
            ->assertSee('"id":"'.$transaction->id.'"');
    }

    public function test_can_update_transaction(): void
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(UpdateTransactionTool::class, [
                'transaction_id' => $transaction->id,
                'symbol' => 'ZZZ',
            ])
            ->assertOk()
            ->assertSee('"symbol":"ZZZ"');
    }

    public function test_cannot_update_transaction_without_access(): void
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        $otherUser = User::factory()->create();

        InvestbrainServer::actingAs($otherUser)
            ->tool(UpdateTransactionTool::class, [
                'transaction_id' => $transaction->id,
                'symbol' => 'ZZZ',
            ])
            ->assertHasErrors();
    }

    public function test_can_delete_transaction(): void
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(DeleteTransactionTool::class, ['transaction_id' => $transaction->id])
            ->assertOk();

        $this->assertDatabaseMissing('transactions', ['id' => $transaction->id]);
    }

    public function test_can_list_own_holdings(): void
    {
        $this->actingAs($this->user);
        Transaction::factory(3)->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(ListHoldingsTool::class, [])
            ->assertOk();
    }

    public function test_listed_holdings_include_performance_values(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy(10)->costBasis(150)->symbol('AAPL')->portfolio($this->portfolio->id)->create();

        // the fake market data provider prices every symbol at 230.19
        InvestbrainServer::actingAs($this->user)
            ->tool(ListHoldingsTool::class, [])
            ->assertOk()
            ->assertSee('"total_market_value":2301.9')
            ->assertSee('"market_gain_dollars":801.9')
            ->assertSee('"market_gain_percent":53.46,');
    }

    public function test_can_sort_listed_holdings_by_market_value(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy(1)->symbol('AAPL')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy(3)->symbol('GOOG')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy(2)->symbol('MSFT')->portfolio($this->portfolio->id)->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(ListHoldingsTool::class, ['sort' => '-total_market_value', 'items_per_page' => 1])
            ->assertOk()
            ->assertSee('"symbol":"GOOG"')
            ->assertDontSee('"symbol":"AAPL"')
            ->assertDontSee('"symbol":"MSFT"');
    }

    public function test_can_narrow_listed_holdings(): void
    {
        $this->actingAs($this->user);
        $other_portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->symbol('AAPL')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('GOOG')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('AAPL')->portfolio($other_portfolio->id)->create();

        $list = fn (array $arguments) => InvestbrainServer::actingAs($this->user)->tool(ListHoldingsTool::class, $arguments)->assertOk();

        $list([])->assertSee('"total":3');
        $list(['portfolio_id' => $this->portfolio->id])->assertSee('"total":2');
        $list(['symbol' => 'goog'])->assertSee('"total":1')->assertSee('"symbol":"GOOG"');
    }

    public function test_portfolios_include_totals(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy(10)->costBasis(150)->symbol('AAPL')->portfolio($this->portfolio->id)->create();

        // the fake market data provider prices every symbol at 230.19
        foreach ([[ShowPortfolioTool::class, ['portfolio_id' => $this->portfolio->id]], [ListPortfoliosTool::class, []]] as [$tool, $arguments]) {
            InvestbrainServer::actingAs($this->user)
                ->tool($tool, $arguments)
                ->assertOk()
                ->assertSee('"totals":{"currency":"USD","total_cost_basis":1500')
                ->assertSee('"total_market_value":2301.9');
        }
    }

    public function test_can_list_dividends_received(): void
    {
        $this->actingAs($this->user);
        $other_portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy(10)->yearsAgo()->symbol('ACME')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy(10)->yearsAgo()->symbol('AAPL')->portfolio($other_portfolio->id)->create();

        // the fake market data provider pays 0.95, 1.89 and 2.11 a share over the last year
        Dividend::refreshDividendData('ACME');
        Dividend::refreshDividendData('AAPL');

        $list = fn (array $arguments) => InvestbrainServer::actingAs($this->user)->tool(ListDividendsTool::class, $arguments)->assertOk();

        $list([])->assertSee('"total":6');
        $list(['portfolio_id' => $this->portfolio->id, 'items_per_page' => 1])
            ->assertSee('"total":3')
            ->assertSee('"symbol":"ACME"')
            ->assertSee('"dividend_amount":2.11')
            ->assertSee('"shares_owned":10');
        $list(['symbol' => 'aapl', 'date_to' => now()->subMonths(8)->toDateString()])
            ->assertSee('"total":1')
            ->assertSee('"dividend_amount":0.95');
    }

    public function test_cannot_list_others_dividends(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->yearsAgo()->symbol('ACME')->portfolio($this->portfolio->id)->create();
        Dividend::refreshDividendData('ACME');

        InvestbrainServer::actingAs(User::factory()->create())
            ->tool(ListDividendsTool::class, [])
            ->assertOk()
            ->assertSee('"total":0');
    }

    public function test_can_list_splits_of_symbols_owned_at_the_time(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->yearsAgo()->symbol('ACME')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->lastMonth()->symbol('AAPL')->portfolio($this->portfolio->id)->create();

        Split::create(['symbol' => 'ACME', 'date' => now()->subMonths(6), 'new_shares' => 10, 'old_shares' => 1]);
        Split::create(['symbol' => 'AAPL', 'date' => now()->subMonths(6), 'new_shares' => 4, 'old_shares' => 1]);

        InvestbrainServer::actingAs($this->user)
            ->tool(ListSplitsTool::class, [])
            ->assertOk()
            ->assertSee('"total":1')
            ->assertSee('"symbol":"ACME"')
            ->assertSee('"new_shares":10');

        InvestbrainServer::actingAs($this->user)
            ->tool(ListSplitsTool::class, ['date_from' => now()->subMonths(3)->toDateString()])
            ->assertOk()
            ->assertSee('"total":0');
    }

    public function test_can_list_portfolio_performance(): void
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy(10)->costBasis(150)->lastMonth()->symbol('ACME')->portfolio($this->portfolio->id)->create();
        $this->portfolio->syncDailyChanges();

        $days = $this->portfolio->daily_change()->orderByDesc('date')->pluck('date');

        InvestbrainServer::actingAs($this->user)
            ->tool(ListPortfolioPerformanceTool::class, ['portfolio_id' => $this->portfolio->id, 'items_per_page' => 1])
            ->assertOk()
            ->assertSee('"total":'.$days->count())
            ->assertSee('"date":"'.$days->first()->toDateString().'"')
            ->assertSee('"total_cost_basis":1500');

        InvestbrainServer::actingAs($this->user)
            ->tool(ListPortfolioPerformanceTool::class, ['portfolio_id' => $this->portfolio->id, 'date_to' => $days->last()->toDateString()])
            ->assertOk()
            ->assertSee('"total":1');
    }

    public function test_cannot_list_performance_of_others_portfolios(): void
    {
        InvestbrainServer::actingAs(User::factory()->create())
            ->tool(ListPortfolioPerformanceTool::class, ['portfolio_id' => $this->portfolio->id])
            ->assertHasErrors();
    }

    public function test_can_show_holding(): void
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        $holding = Holding::where([
            'portfolio_id' => $transaction->portfolio_id,
            'symbol' => $transaction->symbol,
        ])->firstOrFail();

        InvestbrainServer::actingAs($this->user)
            ->tool(ShowHoldingTool::class, [
                'portfolio_id' => $transaction->portfolio_id,
                'symbol' => $transaction->symbol,
            ])
            ->assertOk()
            ->assertSee('"id":"'.$holding->id.'"');
    }

    public function test_show_holding_returns_error_when_not_found(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(ShowHoldingTool::class, [
                'portfolio_id' => $this->portfolio->id,
                'symbol' => 'ZZZZ',
            ])
            ->assertHasErrors(['not found']);
    }

    public function test_can_update_holding(): void
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        InvestbrainServer::actingAs($this->user)
            ->tool(UpdateHoldingTool::class, [
                'portfolio_id' => $transaction->portfolio_id,
                'symbol' => $transaction->symbol,
                'reinvest_dividends' => true,
            ])
            ->assertOk()
            ->assertSee('"reinvest_dividends":true');
    }

    public function test_cannot_update_holding_without_access(): void
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        $otherUser = User::factory()->create();

        InvestbrainServer::actingAs($otherUser)
            ->tool(UpdateHoldingTool::class, [
                'portfolio_id' => $transaction->portfolio_id,
                'symbol' => $transaction->symbol,
                'reinvest_dividends' => true,
            ])
            ->assertHasErrors();
    }

    #[TestWith(['AAPL'])]
    #[TestWith(['NOPE'])]
    public function test_update_holding_treats_another_users_portfolio_as_not_found(string $symbol): void
    {
        $this->actingAs(User::factory()->create());
        $transaction = Transaction::factory()->create(['symbol' => 'AAPL']);

        InvestbrainServer::actingAs($this->user)
            ->tool(UpdateHoldingTool::class, [
                'portfolio_id' => $transaction->portfolio_id,
                'symbol' => $symbol,
                'reinvest_dividends' => true,
            ])
            ->assertHasErrors(['Portfolio not found.']);
    }

    public function test_can_get_market_data(): void
    {
        InvestbrainServer::actingAs($this->user)
            ->tool(ShowMarketDataTool::class, ['symbol' => 'AAPL'])
            ->assertOk()
            ->assertSee('"symbol":"AAPL"')
            ->assertSee('"currency":"USD"');
    }

    #[TestWith(['AA PL'])]
    #[TestWith(["AA\nPL"])]
    public function test_market_data_rejects_malformed_symbols_without_asking_the_provider(string $symbol): void
    {
        $this->mock(MarketDataInterface::class)->shouldNotReceive('quote');

        InvestbrainServer::actingAs($this->user)
            ->tool(ShowMarketDataTool::class, ['symbol' => $symbol])
            ->assertHasErrors(['This field may only contain letters, numbers and . - ^ = : / _ (no spaces).']);
    }
}
