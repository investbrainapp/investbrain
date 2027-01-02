<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Interfaces\MarketData\MarketDataInterface;
use App\Models\MarketData;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\TestWith;

class TransactionsTest extends ApiTestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Portfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();

        // make user
        $this->user = User::factory()->create();

        // make portfolio
        $this->portfolio = Portfolio::factory()->makeOne();
        $this->portfolio->setOwnerIdAttribute($this->user->id);
        $this->portfolio->save();
    }

    public function test_can_list_transactions()
    {
        $this->actingAs($this->user);

        Transaction::factory(10)->create();

        $this->actingAs($this->user)
            ->getJson(route('api.transaction.index', ['page' => 1, 'itemsPerPage' => 5]))
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'symbol', 'transaction_type', 'portfolio_id', 'date']],
                'meta' => ['current_page', 'last_page', 'total'],
                'links' => ['first', 'last', 'prev', 'next'],
            ]);
    }

    public function test_cannot_list_others_transactions()
    {
        // create transactions with existing user
        $this->actingAs($this->user);
        Transaction::factory(10)->create();

        // Create a new user
        $this->actingAs($user = User::factory()->create());
        Transaction::factory(1)->create();
        $this->actingAs($user)
            ->getJson(route('api.transaction.index', ['page' => 1, 'itemsPerPage' => 5]))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_cannot_access_transactions_when_unauthenticated()
    {
        $this->getJson(route('api.transaction.index'))->assertUnauthorized();
    }

    public function test_can_filter_transactions_by_column()
    {
        $this->actingAs($this->user);
        Transaction::factory(2)->buy()->symbol('AAPL')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('GOOG')->portfolio($this->portfolio->id)->create();

        $response = $this->getJson(route('api.transaction.index', ['filter' => ['symbol' => 'AAPL']]));

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.symbol', 'AAPL')
            ->assertJsonPath('data.1.symbol', 'AAPL');
    }

    public function test_can_filter_transactions_by_a_range_of_dates()
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->symbol('AAPL')->date('2024-01-10')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('GOOG')->date('2024-02-10')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('AMZN')->date('2024-03-10')->portfolio($this->portfolio->id)->create();

        $this->getJson(route('api.transaction.index', ['filter' => ['date_from' => '2024-02-10', 'date_to' => '2024-02-29']]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.symbol', 'GOOG');

        $this->getJson(route('api.transaction.index', ['filter' => ['date_from' => 'last week']]))
            ->assertUnprocessable();
    }

    public function test_can_filter_transactions_by_the_symbols_trading_currency()
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->symbol('AAPL')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('BARC.L')->portfolio($this->portfolio->id)->create();
        MarketData::where('symbol', 'BARC.L')->update(['currency' => 'GBP']);

        $response = $this->getJson(route('api.transaction.index', ['filter' => ['currency' => 'GBP']]));

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.symbol', 'BARC.L')
            ->assertJsonPath('data.0.currency', 'GBP');
    }

    public function test_filter_with_comma_separated_values_matches_any_value()
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->symbol('AAPL')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('GOOG')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('AMZN')->portfolio($this->portfolio->id)->create();

        $response = $this->getJson(route('api.transaction.index', ['filter' => ['symbol' => 'AAPL,GOOG'], 'sort' => 'symbol']));

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.symbol', 'AAPL')
            ->assertJsonPath('data.1.symbol', 'GOOG');
    }

    public function test_filtering_by_another_users_portfolio_returns_no_transactions()
    {
        $otherUser = User::factory()->create();
        $this->actingAs($otherUser);
        $otherTransaction = Transaction::factory()->buy()->create();

        $response = $this->actingAs($this->user)
            ->getJson(route('api.transaction.index', ['filter' => ['portfolio_id' => $otherTransaction->portfolio_id]]));

        $response->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_can_search_transactions()
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy()->symbol('AAPL')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy()->symbol('GOOG')->portfolio($this->portfolio->id)->create();

        $response = $this->getJson(route('api.transaction.index', ['search' => 'AP']));

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.symbol', 'AAPL');
    }

    public function test_can_sort_transactions_descending()
    {
        $this->actingAs($this->user);
        Transaction::factory()->buy(3)->symbol('AAPL')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy(1)->symbol('AAPL')->portfolio($this->portfolio->id)->create();
        Transaction::factory()->buy(2)->symbol('AAPL')->portfolio($this->portfolio->id)->create();

        $response = $this->getJson(route('api.transaction.index', ['sort' => '-quantity']));

        $response->assertOk();
        $this->assertSame([3, 2, 1], array_map('intval', array_column($response->json('data'), 'quantity')));
    }

    #[TestWith(['portfolio_id'])]
    #[TestWith(['symbol; DROP TABLE transactions'])]
    #[TestWith(['market_data.name'])]
    public function test_rejects_sorting_by_a_column_that_is_not_sortable(string $sort)
    {
        $response = $this->actingAs($this->user)
            ->getJson(route('api.transaction.index', ['sort' => $sort]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['sort' => 'The sort field may only contain: symbol, transaction_type, quantity, cost_basis, sale_price, date, created_at, updated_at.']);
    }

    public function test_rejects_filtering_by_a_column_that_is_not_filterable()
    {
        $response = $this->actingAs($this->user)
            ->getJson(route('api.transaction.index', ['filter' => ['cost_basis' => '100']]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['filter' => 'The filter field may only contain: symbol, portfolio_id, transaction_type, currency, split, reinvested_dividend, date_from, date_to.']);
    }

    public function test_rejects_search_that_is_not_a_string()
    {
        $response = $this->actingAs($this->user)
            ->getJson(route('api.transaction.index', ['search' => ['AAPL']]));

        $response->assertUnprocessable()->assertJsonValidationErrors(['search']);
    }

    #[TestWith(['101'])]
    #[TestWith(['-1'])]
    public function test_rejects_items_per_page_outside_allowed_range(string $itemsPerPage)
    {
        $response = $this->actingAs($this->user)
            ->getJson(route('api.transaction.index', ['itemsPerPage' => $itemsPerPage]));

        $response->assertUnprocessable()->assertJsonValidationErrors(['itemsPerPage']);
    }

    public function test_can_create_transaction()
    {
        Artisan::call('db:seed', [
            '--class' => CurrencySeeder::class,
            '--force' => true,
        ]);

        $this->actingAs($this->user);

        $data = [
            'symbol' => 'AAPL',
            'portfolio_id' => $this->portfolio->id,
            'transaction_type' => 'BUY',
            'quantity' => 10,
            'currency' => 'USD',
            'date' => now()->toDateString(),
            'cost_basis' => 150,
        ];

        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), $data)
            ->assertCreated()
            ->assertJsonStructure([
                'id',
                'symbol',
                'portfolio_id',
                'transaction_type',
                'quantity',
                'date',
                'cost_basis',
                'sale_price',
            ]);
    }

    public function test_transactions_cannot_be_dated_before_1970()
    {
        Artisan::call('db:seed', [
            '--class' => CurrencySeeder::class,
            '--force' => true,
        ]);

        $data = [
            'symbol' => 'AAPL',
            'portfolio_id' => $this->portfolio->id,
            'transaction_type' => 'BUY',
            'quantity' => 10,
            'currency' => 'USD',
            'cost_basis' => 150,
        ];

        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), [...$data, 'date' => '1969-12-31'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');

        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), [...$data, 'date' => '1970-01-01'])
            ->assertCreated();
    }

    #[TestWith([1])]
    #[TestWith([100])]
    public function test_selling_from_another_users_portfolio_is_forbidden_whatever_it_holds(int $quantity)
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);
        $this->actingAs($otherUser = User::factory()->create());
        $othersPortfolio = Portfolio::factory()->create();
        Transaction::factory()->buy()->lastYear()->portfolio($othersPortfolio->id)->symbol('AAPL')->create(['quantity' => 5]);

        // whether the sale would fit the other portfolio's holdings mustn't show in the response
        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), [
                'symbol' => 'AAPL',
                'portfolio_id' => $othersPortfolio->id,
                'transaction_type' => 'SELL',
                'quantity' => $quantity,
                'currency' => 'USD',
                'date' => now()->toDateString(),
                'sale_price' => 150,
            ])
            ->assertForbidden();
    }

    public function test_moving_a_transaction_into_another_users_portfolio_is_forbidden_before_validation()
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->sell()->lastMonth()->portfolio($this->portfolio->id)->symbol('AAPL')->create();
        $this->actingAs(User::factory()->create());
        $othersPortfolio = Portfolio::factory()->create();

        $this->actingAs($this->user)
            ->putJson(route('api.transaction.update', ['transaction' => $transaction->id]), [
                'portfolio_id' => $othersPortfolio->id,
                'quantity' => 100,
            ])
            ->assertForbidden();
    }

    public function test_selling_from_an_unknown_portfolio_is_a_validation_error()
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);

        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), [
                'symbol' => 'AAPL',
                'portfolio_id' => '00000000-0000-4000-8000-000000000000',
                'transaction_type' => 'SELL',
                'quantity' => 1,
                'currency' => 'USD',
                'date' => now()->toDateString(),
                'sale_price' => 150,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('portfolio_id');
    }

    public function test_a_portfolio_id_that_is_not_a_string_is_a_validation_error()
    {
        Artisan::call('db:seed', ['--class' => CurrencySeeder::class, '--force' => true]);
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->buy()->lastMonth()->portfolio($this->portfolio->id)->symbol('AAPL')->create();

        $this->postJson(route('api.transaction.store'), [
            'symbol' => 'AAPL',
            'portfolio_id' => [$this->portfolio->id],
            'transaction_type' => 'BUY',
            'quantity' => 1,
            'currency' => 'USD',
            'date' => now()->toDateString(),
            'cost_basis' => 150,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('portfolio_id');

        $this->putJson(route('api.transaction.update', ['transaction' => $transaction->id]), [
            'portfolio_id' => [$this->portfolio->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('portfolio_id');

        $this->assertSame($this->portfolio->id, $transaction->fresh()->portfolio_id);
    }

    #[TestWith(['AA PL'])]
    #[TestWith(["AB'C"])]
    #[TestWith(['ABCDEFGHIJKLMNOPQRSTUVWXYZ'])]
    public function test_malformed_symbols_are_rejected_without_asking_the_provider(string $symbol)
    {
        Artisan::call('db:seed', [
            '--class' => CurrencySeeder::class,
            '--force' => true,
        ]);
        $this->mock(MarketDataInterface::class)->shouldNotReceive('exists');

        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), [
                'symbol' => $symbol,
                'portfolio_id' => $this->portfolio->id,
                'transaction_type' => 'BUY',
                'quantity' => 10,
                'currency' => 'USD',
                'date' => now()->toDateString(),
                'cost_basis' => 150,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('symbol');
    }

    public function test_cannot_create_transaction_without_required_fields()
    {
        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), [
                'portfolio_id' => $this->portfolio->id,
                'symbol' => null,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['symbol']);
    }

    public function test_cannot_sell_more_than_owned()
    {
        Artisan::call('db:seed', [
            '--class' => CurrencySeeder::class,
            '--force' => true,
        ]);

        $this->actingAs($this->user);

        Transaction::factory(5)->buy()->lastYear()->portfolio($this->portfolio->id)->symbol('AAPL')->create();

        $data = [
            'symbol' => 'AAPL',
            'portfolio_id' => $this->portfolio->id,
            'transaction_type' => 'SELL',
            'quantity' => 6,
            'currency' => 'USD',
            'date' => now()->toDateString(),
            'sale_price' => 150,
        ];

        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);
    }

    public function test_cannot_sell_shares_that_a_later_sale_already_used()
    {
        $this->seed(CurrencySeeder::class);
        $this->actingAs($this->user);

        $this->makeTransaction('buy', 10, '2026-02-02');
        $this->makeTransaction('sell', 8, '2026-06-01');

        $data = [
            'symbol' => 'AAPL',
            'portfolio_id' => $this->portfolio->id,
            'transaction_type' => 'SELL',
            'quantity' => 3,
            'currency' => 'USD',
            'date' => '2026-03-02',
            'sale_price' => 150,
        ];

        $this->postJson(route('api.transaction.store'), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity' => 'sold by 2026-06-01']);

        $this->postJson(route('api.transaction.store'), ['quantity' => 2] + $data)->assertCreated();
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[TestWith([['quantity' => 7]])]
    #[TestWith([['date' => '2026-06-02']])]
    #[TestWith([['symbol' => 'GOOG']])]
    #[TestWith([['transaction_type' => 'SELL', 'sale_price' => 100]])]
    public function test_cannot_change_a_buy_that_a_later_sale_depends_on(array $change)
    {
        $this->actingAs($this->user);

        $buy = $this->makeTransaction('buy', 10, '2026-02-02');
        $this->makeTransaction('sell', 8, '2026-06-01');

        $this->putJson(route('api.transaction.update', $buy), $change)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);
    }

    #[TestWith([['quantity' => 8]])]
    #[TestWith([['date' => '2026-06-01']])]
    #[TestWith([['symbol' => 'aapl', 'quantity' => 9]])]
    public function test_can_change_a_buy_that_still_covers_a_later_sale(array $change)
    {
        $this->actingAs($this->user);

        $buy = $this->makeTransaction('buy', 10, '2026-02-02');
        $this->makeTransaction('sell', 8, '2026-06-01');

        $this->putJson(route('api.transaction.update', $buy), $change)->assertOk();
    }

    public function test_cannot_move_a_sale_before_the_shares_were_bought()
    {
        $this->actingAs($this->user);

        $this->makeTransaction('buy', 10, '2026-02-02');
        $sale = $this->makeTransaction('sell', 8, '2026-06-01');

        $this->putJson(route('api.transaction.update', $sale), ['date' => '2026-01-05'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);
    }

    public function test_can_correct_a_holding_that_is_already_oversold()
    {
        $this->actingAs($this->user);

        $buy = $this->makeTransaction('buy', 2, '2026-02-02');
        $this->makeTransaction('sell', 8, '2026-06-01');

        $this->putJson(route('api.transaction.update', $buy), ['quantity' => 5])->assertOk();
    }

    public function test_an_invalid_date_is_a_validation_error_on_the_date()
    {
        $this->actingAs($this->user);

        $buy = $this->makeTransaction('buy', 10, '2026-02-02');

        $this->putJson(route('api.transaction.update', $buy), ['date' => 'not a date'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date'])
            ->assertJsonMissingValidationErrors(['quantity']);
    }

    private function makeTransaction(string $type, float $quantity, string $date): Transaction
    {
        return Transaction::factory()->{$type}($quantity)->date($date)->portfolio($this->portfolio->id)->symbol('AAPL')->create();
    }

    public function test_can_sell_shares_bought_on_the_same_day()
    {
        Artisan::call('db:seed', [
            '--class' => CurrencySeeder::class,
            '--force' => true,
        ]);

        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), [
                'symbol' => 'AAPL',
                'portfolio_id' => $this->portfolio->id,
                'transaction_type' => 'BUY',
                'quantity' => 1,
                'currency' => 'USD',
                'date' => '2026-04-10',
                'cost_basis' => 100,
            ])
            ->assertCreated();

        $this->actingAs($this->user)
            ->postJson(route('api.transaction.store'), [
                'symbol' => 'AAPL',
                'portfolio_id' => $this->portfolio->id,
                'transaction_type' => 'SELL',
                'quantity' => 1,
                'currency' => 'USD',
                'date' => '2026-04-10',
                'sale_price' => 105,
            ])
            ->assertCreated()
            ->assertJsonPath('transaction_type', 'SELL');

        $this->assertDatabaseHas('transactions', [
            'portfolio_id' => $this->portfolio->id,
            'symbol' => 'AAPL',
            'transaction_type' => 'SELL',
            'quantity' => 1,
        ]);
    }

    public function test_can_show_a_transaction()
    {
        $this->actingAs($this->user);

        $transaction = Transaction::factory()->create();

        $this->getJson(route('api.transaction.show', $transaction))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $transaction->id,
            ]);
    }

    public function test_cannot_show_nonexistent_transactions()
    {
        $this->actingAs($this->user)
            ->getJson(route('api.transaction.show', ['transaction' => 999]))
            ->assertNotFound();
    }

    public function test_can_update_a_transaction()
    {
        $this->actingAs($this->user);

        $transaction = Transaction::factory()->create();

        $data = [
            'symbol' => 'ZZZ',
            'transaction_type' => 'BUY',
            'cost_basis' => 200.19,
            'quantity' => 5,
        ];

        $this->actingAs($this->user)
            ->putJson(route('api.transaction.update', $transaction), $data)
            ->assertOk()
            ->assertJsonFragment([
                'symbol' => 'ZZZ',
                'transaction_type' => 'BUY',
                'cost_basis' => 200.19,
                'quantity' => 5,
            ]);
    }

    public function test_shared_user_can_update_transaction()
    {
        // create transaction (and portfolio)
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->buy()->create();

        // share it
        $otherUser = User::factory()->create();
        $transaction->portfolio->share($otherUser->email, true);

        // shared user tries to update it
        $this->actingAs($otherUser)
            ->putJson(route('api.transaction.update', $transaction), ['symbol' => 'ZZZ'])
            ->assertOk()
            ->assertJsonFragment([
                'symbol' => 'ZZZ',
            ]);
    }

    public function test_cannot_update_transaction_without_permission()
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        $otherUser = User::factory()->create();
        $this->actingAs($otherUser)
            ->putJson(route('api.transaction.update', $transaction), ['symbol' => 'AAPL'])
            ->assertForbidden();
    }

    public function test_cannot_move_transaction_into_portfolio_without_full_access()
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        $readOnlyPortfolio = Portfolio::factory()->makeOne();
        $readOnlyPortfolio->setOwnerIdAttribute(User::factory()->create()->id);
        $readOnlyPortfolio->save();
        $readOnlyPortfolio->users()->syncWithoutDetaching([
            $this->user->id => ['full_access' => false, 'owner' => false],
        ]);

        $this->actingAs($this->user)
            ->putJson(route('api.transaction.update', $transaction), ['portfolio_id' => $readOnlyPortfolio->id])
            ->assertForbidden();

        $this->assertEquals($transaction->portfolio_id, $transaction->fresh()->portfolio_id);
    }

    public function test_can_delete_a_transaction()
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        $this->deleteJson(route('api.transaction.destroy', $transaction))
            ->assertNoContent();

        $this->assertDatabaseMissing('transactions', ['id' => $transaction->id]);
    }

    public function test_cannot_delete_transaction_without_permission()
    {
        $this->actingAs($this->user);
        $transaction = Transaction::factory()->create();

        $otherUser = User::factory()->create();
        $this->actingAs($otherUser)
            ->deleteJson(route('api.transaction.destroy', $transaction))
            ->assertForbidden();
    }
}
