<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Holding;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;

class HoldingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_calculates_cost_basis(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy()->lastYear()->costBasis(200)->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy()->lastMonth()->costBasis(300)->portfolio($portfolio->id)->symbol('AAPL')->create();
        $holding = Holding::query()->getPortfolioMetrics();
        $this->assertEquals(500, $holding->get('total_cost_basis'));
    }

    public function test_display_currency_is_bound_as_a_value_in_portfolio_metrics(): void
    {
        $this->actingAs(User::factory()->create([
            'options' => ['display_currency' => "US'D"],
        ]));

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy()->lastYear()->costBasis(200)->portfolio($portfolio->id)->symbol('AAPL')->create();

        $metrics = Holding::query()->getPortfolioMetrics();

        $this->assertEquals(200, $metrics->get('total_cost_basis'));
    }

    public function test_moving_a_transaction_to_another_portfolio_resyncs_the_holding_it_left(): void
    {
        $this->actingAs(User::factory()->create());

        $from = Portfolio::factory()->create();
        $to = Portfolio::factory()->create();
        Transaction::factory()->buy()->lastYear()->costBasis(100)->portfolio($from->id)->symbol('AAPL')->create();
        $moving = Transaction::factory()->buy()->lastMonth()->costBasis(200)->portfolio($from->id)->symbol('AAPL')->create();

        $moving->update(['portfolio_id' => $to->id]);

        $this->assertEquals(1, Holding::query()->portfolio($from->id)->symbol('AAPL')->first()->quantity);
        $this->assertEquals(1, Holding::query()->portfolio($to->id)->symbol('AAPL')->first()->quantity);
    }

    public function test_moving_a_portfolios_only_transaction_for_a_symbol_removes_the_holding_it_left(): void
    {
        $this->actingAs(User::factory()->create());

        $from = Portfolio::factory()->create();
        $to = Portfolio::factory()->create();
        $moving = Transaction::factory()->buy()->lastYear()->portfolio($from->id)->symbol('AAPL')->create();

        $moving->update(['portfolio_id' => $to->id, 'symbol' => 'MSFT']);

        $this->assertNull(Holding::query()->portfolio($from->id)->symbol('AAPL')->first());
        $this->assertNotNull(Holding::query()->portfolio($to->id)->symbol('MSFT')->first());
    }

    public function test_calculates_cost_basis_after_multiple_sales(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy()->lastYear()->costBasis(200)->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy()->lastMonth()->costBasis(300)->portfolio($portfolio->id)->symbol('AAPL')->create();

        Transaction::factory()->sell()->recent()->costBasis(250)->portfolio($portfolio->id)->symbol('AAPL')->create();
        $holding = Holding::query()->getPortfolioMetrics();
        $this->assertEquals(250, $holding->get('total_cost_basis'));

        Transaction::factory()->sell()->recent()->costBasis(250)->portfolio($portfolio->id)->symbol('AAPL')->create();
        $holding = Holding::query()->getPortfolioMetrics();
        $this->assertEquals(0, $holding->get('total_cost_basis'));
    }

    public function test_calculates_cost_bases_on_same_day_buy_sell_transaction(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory(2)->buy()->lastYear()->costBasis(100)->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory(2)->buy()->lastYear()->costBasis(300)->portfolio($portfolio->id)->symbol('AAPL')->create();

        Transaction::factory()->sell()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->sell()->recent()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $holding = Holding::query()->getPortfolioMetrics();
        $this->assertEquals(400, $holding->get('total_cost_basis'));
    }

    public function test_delete_holding_on_sync_if_no_transactions(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        $transaction = Transaction::factory()->buy()->lastYear()->costBasis(100)->portfolio($portfolio->id)->symbol('AAPL')->create();

        $this->assertDatabaseCount('holdings', 1);

        $transaction->delete();

        $this->assertDatabaseEmpty('holdings');
    }

    public function test_non_member_cannot_view_holding_page(): void
    {
        config()->set('investbrain.sentiment_provider', 'adanos');
        config()->set('adanos.key', 'test-key');
        Http::fake();

        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $this->actingAs(User::factory()->create())
            ->get(route('holding.show', ['portfolio' => $portfolio->id, 'symbol' => 'AAPL']))
            ->assertForbidden();

        Http::assertNothingSent();
    }

    #[TestWith([null, 'test-key'])]
    #[TestWith(['adanos', null])]
    public function test_holding_page_does_not_request_unconfigured_sentiment(?string $provider, ?string $key): void
    {
        config()->set('investbrain.sentiment_provider', $provider);
        config()->set('adanos.key', $key);
        Http::fake();
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $this->get(route('holding.show', ['portfolio' => $portfolio->id, 'symbol' => 'AAPL']))
            ->assertOk()
            ->assertDontSee('Market sentiment');

        Http::assertNothingSent();
    }

    public function test_holding_page_continues_when_sentiment_is_unavailable(): void
    {
        config()->set('investbrain.sentiment_provider', 'adanos');
        config()->set('adanos.key', 'test-key');
        Http::fake(['*' => Http::response([], 503)]);
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $this->get(route('holding.show', ['portfolio' => $portfolio->id, 'symbol' => 'AAPL']))
            ->assertOk()
            ->assertDontSee('Market sentiment');

        Http::assertSentCount(4);
    }

    public function test_holding_page_does_not_display_missing_sentiment_as_zero(): void
    {
        config()->set('investbrain.sentiment_provider', 'adanos');
        config()->set('adanos.key', 'test-key');
        Http::fake([
            '*/reddit/*' => Http::response(['stocks' => [[
                'ticker' => 'AAPL', 'buzz_score' => null, 'bullish_pct' => null, 'mentions' => 4,
            ]]]),
            '*' => Http::response([], 503),
        ]);
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $this->get(route('holding.show', ['portfolio' => $portfolio->id, 'symbol' => 'AAPL']))
            ->assertOk()
            ->assertSee('Market sentiment')
            ->assertSee('Buzz: -')
            ->assertSee('Bullish: -')
            ->assertSee('Mentions: 4');
    }

    public function test_read_only_member_cannot_change_holding_options(): void
    {
        Notification::fake();

        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        $holding = Holding::query()->portfolio($portfolio->id)->symbol('AAPL')->firstOrFail();

        $readOnly = User::factory()->create();
        $portfolio->share($readOnly->email);

        Livewire::actingAs($readOnly)
            ->test('holding-options-form', ['holding' => $holding])
            ->set('reinvest_dividends', true)
            ->call('save')
            ->assertForbidden();

        $this->assertFalse((bool) $holding->fresh()->reinvest_dividends);
    }

    public function test_daily_performance_tracks_shares_owned_and_realized_gains(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(10)->costBasis(100)->date(now()->subDays(4)->toDateString())->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->sell(4)->salePrice(150)->date(now()->subDays(2)->toDateString())->portfolio($portfolio->id)->symbol('AAPL')->create();

        $holding = Holding::query()->portfolio($portfolio->id)->symbol('AAPL')->first();

        $performance = $holding->dailyPerformance(now()->subDays(5), now());

        $this->assertCount(6, $performance);

        $this->assertEquals(0, $performance[now()->subDays(5)->toDateString()]->owned);
        $this->assertEquals(0, $performance[now()->subDays(5)->toDateString()]->cost_basis);

        $this->assertEquals(10, $performance[now()->subDays(3)->toDateString()]->owned);
        $this->assertEquals(1000, $performance[now()->subDays(3)->toDateString()]->cost_basis);
        $this->assertEquals(0, $performance[now()->subDays(3)->toDateString()]->realized_gains);

        $this->assertEquals(6, $performance[now()->toDateString()]->owned);
        $this->assertEquals(600, $performance[now()->toDateString()]->cost_basis);
        $this->assertEquals(200, $performance[now()->toDateString()]->realized_gains);
    }

    public function test_average_cost_basis_starts_over_after_every_share_is_sold(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(3)->costBasis(21.49)->date(now()->subMonths(6)->toDateString())->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy(2)->costBasis(18.48)->date(now()->subMonths(5)->toDateString())->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->sell(5)->salePrice(22.36)->date(now()->subMonth()->toDateString())->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy(20)->costBasis(10.08)->date(now()->subDay()->toDateString())->portfolio($portfolio->id)->symbol('AAPL')->create();

        $holding = Holding::query()->portfolio($portfolio->id)->symbol('AAPL')->sole();

        $this->assertEquals(20, $holding->quantity);
        $this->assertEqualsWithDelta(10.08, $holding->average_cost_basis, 0.0001);
        $this->assertEqualsWithDelta(201.6, $holding->total_cost_basis, 0.0001);
        $this->assertEqualsWithDelta(10.37, $holding->realized_gain_dollars, 0.0001);
        $this->assertEqualsWithDelta(201.6, Holding::query()->portfolio($portfolio->id)->getPortfolioMetrics()->get('total_cost_basis'), 0.0001);
        $this->assertEqualsWithDelta(201.6, $holding->dailyPerformance()[now()->toDateString()]->cost_basis, 0.0001);
    }

    public function test_average_cost_basis_keeps_the_cost_of_shares_left_after_a_partial_sale(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(10)->costBasis(10)->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        $sale = Transaction::factory()->sell(5)->salePrice(12)->sixMonthsAgo()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy(5)->costBasis(20)->lastMonth()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $holding = Holding::query()->portfolio($portfolio->id)->symbol('AAPL')->sole();

        $this->assertEquals(10, $sale->fresh()->cost_basis);
        $this->assertEquals(15, $holding->average_cost_basis);
        $this->assertEquals(150, $holding->total_cost_basis);
        $this->assertEquals(150, Holding::query()->portfolio($portfolio->id)->getPortfolioMetrics()->get('total_cost_basis'));
    }

    public function test_holding_keeps_quantities_smaller_than_a_ten_thousandth(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(0.00012345)->costBasis(90000)->lastMonth()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $holding = Holding::query()->portfolio($portfolio->id)->symbol('AAPL')->sole();

        $this->assertEqualsWithDelta(0.00012345, $holding->quantity, 1e-12);
        $this->assertEqualsWithDelta(0.00012345, $holding->dailyPerformance()[now()->toDateString()]->owned, 1e-12);
    }

    public function test_a_holding_with_a_tiny_quantity_left_is_not_sold_out(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(1)->costBasis(100)->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->sell(0.99996)->salePrice(120)->lastMonth()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $holding = Holding::query()->portfolio($portfolio->id)->symbol('AAPL')->sole();

        $this->assertEqualsWithDelta(0.00004, $holding->quantity, 1e-12);
        $this->assertEqualsWithDelta(0.004, $holding->total_cost_basis, 1e-9);
        $this->assertEqualsWithDelta(100, $holding->average_cost_basis, 1e-6);
    }

    public function test_selling_every_share_bought_in_fractions_sells_out(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        // 0.1 + 0.2 isn't exactly 0.3 in floating point
        Transaction::factory()->buy(0.1)->costBasis(10)->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy(0.2)->costBasis(10)->sixMonthsAgo()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->sell(0.3)->salePrice(12)->lastMonth()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy(1)->costBasis(20)->recent()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $holding = Holding::query()->portfolio($portfolio->id)->symbol('AAPL')->sole();

        $this->assertEquals(1, $holding->quantity);
        $this->assertEqualsWithDelta(20, $holding->average_cost_basis, 1e-9);
        $this->assertEqualsWithDelta(20, Holding::query()->portfolio($portfolio->id)->getPortfolioMetrics()->get('total_cost_basis'), 1e-9);
    }

    public function test_backdated_purchase_updates_the_cost_basis_of_later_sales(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(1)->costBasis(100)->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        $sale = Transaction::factory()->sell(1)->salePrice(400)->recent()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $this->assertEquals(100, $sale->fresh()->cost_basis);

        Transaction::factory()->buy(1)->costBasis(300)->sixMonthsAgo()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $sale->refresh();
        $this->assertEquals(200, $sale->cost_basis);
        $this->assertEquals(200, $sale->cost_basis_base);

        $holding = Holding::query()->portfolio($portfolio->id)->symbol('AAPL')->sole();
        $this->assertEquals(200, $holding->realized_gain_dollars);
        $this->assertEquals(200, $holding->average_cost_basis);
    }

    public function test_fix_cost_basis_command_recalculates_cost_basis_of_sales(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(1)->costBasis(100)->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy(1)->costBasis(300)->sixMonthsAgo()->portfolio($portfolio->id)->symbol('AAPL')->create();
        $sale = Transaction::factory()->sell(1)->salePrice(400)->recent()->portfolio($portfolio->id)->symbol('AAPL')->create();

        Transaction::whereKey($sale->id)->toBase()->update(['cost_basis' => 0]);

        $this->artisan('fix:cost-basis-for-sales', ['--portfolio' => $portfolio->id])->assertSuccessful();

        $this->assertEquals(200, $sale->fresh()->cost_basis);
    }
}
