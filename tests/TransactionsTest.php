<?php

declare(strict_types=1);

namespace Tests;

use App\Interfaces\MarketData\MarketDataInterface;
use App\Interfaces\MarketData\Types\Ohlc;
use App\Models\Holding;
use App\Models\MarketData;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use App\Rules\QuantityValidationRule;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Js;
use Livewire\Livewire;

class TransactionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_create_a_transaction(): void
    {
        $this->actingAs($user = User::factory()->create());

        $transaction = Transaction::factory()->create();

        $this->assertNotNull($transaction);
    }

    public function test_sales_calculate_cost_basis(): void
    {
        $this->actingAs($user = User::factory()->create());

        Transaction::factory(5)->buy()->lastYear()->symbol('AAPL')->create();

        $transaction = Transaction::factory()->sell()->lastMonth()->symbol('AAPL')->create();

        $this->assertNotNull($transaction->cost_basis);
    }

    public function test_purchases_dont_have_sale_price(): void
    {
        $this->actingAs($user = User::factory()->create());

        $transaction = Transaction::factory()->buy()->create();

        $this->assertNull($transaction->sale_price);
    }

    public function test_transaction_synced_to_holding(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory(5)->buy()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        $transaction = Transaction::factory()->sell()->lastMonth()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $this->assertDatabaseHas('holdings', [
            'portfolio_id' => $portfolio->id,
            'symbol' => 'AAPL',
            'quantity' => 4,
        ]);

        $holding = Holding::where([
            'portfolio_id' => $portfolio->id,
            'symbol' => 'AAPL',
        ])->first();

        $this->assertEqualsWithDelta(
            $holding->realized_gain_dollars,
            $transaction->sale_price - $transaction->cost_basis,
            0.01
        );
    }

    public function test_cannot_sell_more_than_owned(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory(5)->buy()->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        $sale_transaction = Transaction::factory()->sell(6)->lastMonth()->portfolio($portfolio->id)->symbol('AAPL')->make();

        $rule = new QuantityValidationRule($portfolio, $sale_transaction->symbol, 'SELL', $sale_transaction->date, $sale_transaction);

        $failed = false;
        $rule->validate('quantity', $sale_transaction->quantity, function () use (&$failed) {
            $failed = true;
        });

        $this->assertTrue($failed, 'Not permitted to sell more than owned.');
    }

    public function test_cannot_sell_a_fraction_of_a_ten_thousandth_more_than_owned(): void
    {
        $this->actingAs(User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(0.00012345)->date('2026-04-10')->portfolio($portfolio->id)->symbol('AAPL')->create();

        $rule = new QuantityValidationRule($portfolio, 'AAPL', 'SELL', '2026-04-10', null);

        $failures = [];
        foreach ([0.00012345, 0.00012346] as $quantity) {
            $rule->validate('quantity', $quantity, function () use (&$failures, $quantity) {
                $failures[] = $quantity;
            });
        }

        $this->assertSame([0.00012346], $failures);
    }

    public function test_can_sell_shares_bought_on_the_same_day(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(5)->date('2026-04-10')->portfolio($portfolio->id)->symbol('AAPL')->create();

        $rule = new QuantityValidationRule($portfolio, 'AAPL', 'SELL', '2026-04-10', null);

        $failed = false;
        $rule->validate('quantity', 5, function () use (&$failed) {
            $failed = true;
        });

        $this->assertFalse($failed, 'Same-day purchases should count toward the available quantity.');
    }

    public function test_cannot_sell_more_than_bought_on_the_same_day(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        Transaction::factory()->buy(5)->date('2026-04-10')->portfolio($portfolio->id)->symbol('AAPL')->create();

        $rule = new QuantityValidationRule($portfolio, 'AAPL', 'SELL', '2026-04-10', null);

        $failed = false;
        $rule->validate('quantity', 6, function () use (&$failed) {
            $failed = true;
        });

        $this->assertTrue($failed, 'Not permitted to sell more than owned.');
    }

    public function test_my_transactions_keeps_earlier_constraints_and_eager_loads(): void
    {
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->portfolio($portfolio->id)->symbol('AAPL')->create();
        Transaction::factory()->buy()->portfolio($portfolio->id)->symbol('MSFT')->create();

        $query = Transaction::with('portfolio')->where('symbol', 'AAPL')->myTransactions();

        $this->assertSame(['AAPL'], $query->pluck('symbol')->all());
        $this->assertArrayHasKey('portfolio', $query->getEagerLoads());
    }

    public function test_transactions_list_passes_the_holding_to_javascript_safely(): void
    {
        $this->actingAs($user = User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        // a quote in the symbol used to end the JavaScript string in the click handler
        $transaction = Transaction::factory()->buy()->portfolio($portfolio->id)->symbol("AB'C")->create();

        Livewire::test('transactions-list', ['portfolio' => $portfolio, 'transactions' => $portfolio->transactions()->get()])
            ->assertSeeHtml('$wire.goToHolding('.Js::from($transaction->only(['portfolio_id', 'symbol']))->toHtml().')');
    }

    public function test_transaction_form_rejects_dates_before_1970(): void
    {
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Livewire::test('manage-transaction-form', ['portfolio' => $portfolio])
            ->set('symbol', 'AAPL')
            ->set('transaction_type', 'BUY')
            ->set('date', '1969-12-31')
            ->set('quantity', 1)
            ->set('cost_basis', 100)
            ->set('currency', 'USD')
            ->call('save')
            ->assertHasErrors(['date' => 'after_or_equal']);

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transaction_form_converts_total_cost_basis_to_per_share(): void
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        MarketData::create(['symbol' => 'AAPL', 'currency' => 'USD']);

        Livewire::test('manage-transaction-form', ['portfolio' => $portfolio])
            ->set('symbol', 'AAPL')
            ->set('transaction_type', 'BUY')
            ->set('date', now()->toDateString())
            ->set('quantity', 4)
            ->set('cost_basis', 400)
            ->set('cost_basis_type', 'total')
            ->set('currency', 'USD')
            ->call('save')
            ->assertHasNoErrors();

        $transaction = Transaction::first();
        $this->assertNotNull($transaction);
        $this->assertEqualsWithDelta(100, $transaction->cost_basis, 0.000001);
    }

    public function test_transaction_form_converts_total_cost_basis_when_updating(): void
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        $transaction = Transaction::factory()->buy()->portfolio($portfolio->id)->symbol('AAPL')->create(['quantity' => 5, 'cost_basis' => 10]);

        Livewire::test('manage-transaction-form', ['portfolio' => $portfolio, 'transaction' => $transaction])
            ->set('cost_basis', 600)
            ->set('cost_basis_type', 'total')
            ->call('update')
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta(120, $transaction->fresh()->cost_basis, 0.000001);
    }

    public function test_transaction_form_knows_the_stored_market_price_to_warn_about_totals(): void
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        MarketData::create(['symbol' => 'AAPL', 'currency' => 'USD', 'market_value' => 230.19]);

        Livewire::test('manage-transaction-form', ['portfolio' => $portfolio])
            ->set('currency', 'USD')
            ->assertSet('marketPrice', null)
            ->set('symbol', 'aapl')
            ->assertSet('marketPrice', 230.19)
            ->set('symbol', 'NOTSTORED')
            ->assertSet('marketPrice', null);

        $this->assertNull(MarketData::find('NOTSTORED'));
    }

    public function test_transaction_form_compares_against_the_close_on_the_transaction_date(): void
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        MarketData::create(['symbol' => 'AAPL', 'currency' => 'USD', 'market_value' => 230.19]);

        $this->mock(MarketDataInterface::class)
            ->shouldReceive('history')
            ->once()
            ->andReturn(collect([
                '2024-03-07' => new Ohlc(['symbol' => 'AAPL', 'date' => '2024-03-07', 'close' => 169.00]),
                '2024-03-08' => new Ohlc(['symbol' => 'AAPL', 'date' => '2024-03-08', 'close' => 170.73]),
                '2024-03-11' => new Ohlc(['symbol' => 'AAPL', 'date' => '2024-03-11', 'close' => 172.75]),
            ]));

        // a Sunday uses the Friday before it
        Livewire::test('manage-transaction-form', ['portfolio' => $portfolio])
            ->set('currency', 'USD')
            ->set('symbol', 'AAPL')
            ->assertSet('marketPrice', 230.19)
            ->set('date', '2024-03-10')
            ->assertSet('marketPrice', 170.73)
            ->set('date', now()->toDateString())
            ->assertSet('marketPrice', 230.19);
    }

    public function test_transaction_form_falls_back_to_the_latest_price_when_history_fails(): void
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        MarketData::create(['symbol' => 'AAPL', 'currency' => 'USD', 'market_value' => 230.19]);

        $this->mock(MarketDataInterface::class)
            ->shouldReceive('history')
            ->andThrow(new \Exception('Could not get market data'));

        Livewire::test('manage-transaction-form', ['portfolio' => $portfolio])
            ->set('currency', 'USD')
            ->set('symbol', 'AAPL')
            ->set('date', '2024-03-10')
            ->assertSet('marketPrice', 230.19);
    }

    public function test_transaction_form_ignores_a_currency_it_does_not_offer(): void
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        MarketData::create(['symbol' => 'AAPL', 'currency' => 'USD', 'market_value' => 230.19]);

        Livewire::test('manage-transaction-form', ['portfolio' => $portfolio])
            ->set('symbol', 'AAPL')
            ->set('currency', 'NOTACURRENCY')
            ->assertSet('marketPrice', null);
    }

    public function test_transaction_form_rejects_symbols_the_import_would_reject(): void
    {
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Livewire::test('manage-transaction-form', ['portfolio' => $portfolio])
            ->set('symbol', 'AA PL')
            ->set('transaction_type', 'BUY')
            ->set('date', now()->toDateString())
            ->set('quantity', 1)
            ->set('cost_basis', 100)
            ->set('currency', 'USD')
            ->call('save')
            ->assertHasErrors('symbol')
            ->assertSee('This field may only contain letters, numbers and . - ^ = : / _ (no spaces).');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transactions_list_cannot_open_a_transaction_from_another_portfolio(): void
    {
        [$member, $ownPortfolio, $readOnlyTransaction] = $this->createReadOnlyMemberWithOwnPortfolio();

        Livewire::actingAs($member)
            ->test('transactions-list', ['portfolio' => $ownPortfolio, 'transactions' => $ownPortfolio->transactions])
            ->call('showTransactionDialog', $readOnlyTransaction->id)
            ->assertNotFound();
    }

    public function test_cannot_delete_a_read_only_transaction_through_own_portfolio_form(): void
    {
        [$member, $ownPortfolio, $readOnlyTransaction] = $this->createReadOnlyMemberWithOwnPortfolio();

        Livewire::actingAs($member)
            ->test('manage-transaction-form', ['portfolio' => $ownPortfolio, 'transaction' => $readOnlyTransaction])
            ->call('delete')
            ->assertForbidden();

        $this->assertModelExists($readOnlyTransaction);
    }

    public function test_cannot_move_a_transaction_into_a_read_only_portfolio_through_the_form(): void
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);

        [$member, $ownPortfolio, $readOnlyTransaction] = $this->createReadOnlyMemberWithOwnPortfolio();

        $ownTransaction = Transaction::factory()->buy()->lastYear()->portfolio($ownPortfolio->id)->symbol('AAPL')->create();

        Livewire::actingAs($member)
            ->test('manage-transaction-form', ['portfolio' => $ownPortfolio, 'transaction' => $ownTransaction])
            ->set('portfolio_id', $readOnlyTransaction->portfolio_id)
            ->call('update')
            ->assertForbidden();

        $this->assertEquals($ownPortfolio->id, $ownTransaction->fresh()->portfolio_id);
    }

    /**
     * Create a user who has read-only access to someone else's portfolio and owns a portfolio of their own.
     *
     * @return array{0: User, 1: Portfolio, 2: Transaction}
     */
    private function createReadOnlyMemberWithOwnPortfolio(): array
    {
        Notification::fake();

        $this->actingAs(User::factory()->create());
        $readOnlyPortfolio = Portfolio::factory()->create();
        $readOnlyTransaction = Transaction::factory()->buy()->lastYear()->portfolio($readOnlyPortfolio->id)->symbol('AAPL')->create();

        $this->actingAs($member = User::factory()->create());
        $readOnlyPortfolio->share($member->email);
        $ownPortfolio = Portfolio::factory()->create();

        return [$member, $ownPortfolio, $readOnlyTransaction];
    }

    public function test_gain_dollars_uses_sale_price_for_sales_and_market_value_otherwise(): void
    {
        $this->actingAs($user = User::factory()->create());

        $portfolio = Portfolio::factory()->create();

        $purchase = Transaction::factory()->buy(2)->costBasis(100)->lastYear()->portfolio($portfolio->id)->symbol('AAPL')->create();
        $sale = Transaction::factory()->sell(1)->salePrice(250)->recent()->portfolio($portfolio->id)->symbol('AAPL')->create();

        $gains = Transaction::query()->myTransactions()->addSelect(['transactions.*'])->withGainDollars()->pluck('gain_dollars', 'id');

        $this->assertEqualsWithDelta($purchase->market_data->market_value - 100, $gains[$purchase->id], 0.01);
        $this->assertEqualsWithDelta(250 - $sale->fresh()->cost_basis, $gains[$sale->id], 0.01);
        $this->assertEquals($gains->all(), $user->transactions->pluck('gain_dollars', 'id')->all());
    }
}
