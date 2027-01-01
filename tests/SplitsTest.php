<?php

declare(strict_types=1);

namespace Tests;

use App\Interfaces\MarketData\FakeMarketData;
use App\Interfaces\MarketData\MarketDataInterface;
use App\Interfaces\MarketData\Types\Split as SplitData;
use App\Models\Dividend;
use App\Models\Holding;
use App\Models\Portfolio;
use App\Models\Split;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * The fake market data provider reports one split for every symbol: 10-for-1, a year ago.
 */
class SplitsTest extends TestCase
{
    use RefreshDatabase;

    private Portfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());

        $this->portfolio = Portfolio::factory()->create();
    }

    public function test_split_restates_earlier_transactions_instead_of_adding_one(): void
    {
        $this->buy(10, 100, now()->subYears(3));
        $this->holdingHasNotSyncedSplits();

        Split::refreshSplitData('ACME');

        $transaction = Transaction::query()->symbol('ACME')->portfolio($this->portfolio->id)->sole();
        $holding = $this->holding();

        $this->assertEquals(100, $transaction->quantity);
        $this->assertEquals(10, $transaction->cost_basis);
        $this->assertEquals(10, $transaction->cost_basis_base);
        $this->assertEquals(100, $holding->quantity);
        $this->assertEquals(1000, $holding->total_cost_basis);
        $this->assertEquals(10, $holding->average_cost_basis);
    }

    public function test_split_leaves_later_transactions_alone(): void
    {
        $this->buy(10, 100, now()->subYears(3));
        $later = $this->buy(5, 12, now()->subMonths(6));
        $this->holdingHasNotSyncedSplits();

        Split::refreshSplitData('ACME');

        $later->refresh();

        $this->assertEquals(5, $later->quantity);
        $this->assertEquals(12, $later->cost_basis);
        $this->assertEquals(105, $this->holding()->quantity);
    }

    public function test_split_keeps_realized_gains_from_earlier_sales(): void
    {
        $this->buy(10, 100, now()->subYears(3));
        $sale = Transaction::factory()->sell(4)->salePrice(150)->date(now()->subYears(2)->toDateString())
            ->portfolio($this->portfolio->id)->symbol('ACME')->create();
        $this->holdingHasNotSyncedSplits();

        Split::refreshSplitData('ACME');

        $sale->refresh();
        $holding = $this->holding();

        $this->assertEquals(40, $sale->quantity);
        $this->assertEquals(15, $sale->sale_price);
        $this->assertEquals(10, $sale->cost_basis);
        $this->assertEquals(60, $holding->quantity);
        $this->assertEquals(200, $holding->realized_gain_dollars);
    }

    public function test_split_is_not_applied_to_holdings_that_already_synced_it(): void
    {
        $transaction = $this->buy(10, 100, now()->subYears(3));

        Split::refreshSplitData('ACME');

        $this->assertEquals(10, $transaction->refresh()->quantity);
    }

    public function test_split_is_only_applied_once(): void
    {
        $transaction = $this->buy(10, 100, now()->subYears(3));
        $this->holdingHasNotSyncedSplits();

        Split::refreshSplitData('ACME');
        Split::refreshSplitData('ACME');
        Split::syncToTransactions('ACME');

        $this->assertEquals(100, $transaction->refresh()->quantity);
    }

    public function test_transaction_added_after_a_split_is_taken_as_already_adjusted(): void
    {
        $this->buy(10, 100, now()->subYears(3));
        $this->holdingHasNotSyncedSplits();
        Split::refreshSplitData('ACME');

        $added_later = $this->buy(20, 9, now()->subYears(2));

        Split::refreshSplitData('ACME');

        $this->assertEquals(20, $added_later->refresh()->quantity);
        $this->assertEquals(120, $this->holding()->quantity);
    }

    public function test_reverse_split_reduces_shares_and_raises_cost(): void
    {
        // a provider that only gives the split as one rounded number, for a 1-for-3 reverse split
        $this->app->bind(MarketDataInterface::class, fn () => new class extends FakeMarketData
        {
            public function splits(string $symbol, $startDate, $endDate): Collection
            {
                return collect([
                    new SplitData(['symbol' => $symbol, 'date' => now()->subMonths(2), 'split_amount' => 0.3333]),
                ]);
            }
        });

        $transaction = $this->buy(300, 2, now()->subYears(3));
        $this->holdingHasNotSyncedSplits();

        Split::refreshSplitData('ACME');

        $transaction->refresh();
        $holding = $this->holding();

        $this->assertEquals(100, $transaction->quantity);
        $this->assertEquals(6, $transaction->cost_basis);
        $this->assertEquals(100, $holding->quantity);
        $this->assertEquals(600, $holding->total_cost_basis);
    }

    public function test_reverse_split_keeps_fractional_shares(): void
    {
        $transaction = $this->buy(15, 2, now()->subYears(3));
        $this->holdingHasNotSyncedSplits();

        Split::create(['symbol' => 'ACME', 'date' => now()->subMonths(2), 'new_shares' => 1, 'old_shares' => 10]);

        Split::syncToTransactions('ACME');

        $this->assertEquals(1.5, $transaction->refresh()->quantity);
    }

    public function test_split_that_has_not_taken_effect_is_ignored(): void
    {
        $this->app->bind(MarketDataInterface::class, fn () => new class extends FakeMarketData
        {
            public function splits(string $symbol, $startDate, $endDate): Collection
            {
                return collect([
                    new SplitData(['symbol' => $symbol, 'date' => now()->addWeek(), 'new_shares' => 10, 'old_shares' => 1]),
                ]);
            }
        });

        $transaction = $this->buy(10, 100, now()->subYears(3));
        $this->holdingHasNotSyncedSplits();

        Split::refreshSplitData('ACME');

        $this->assertEquals(10, $transaction->refresh()->quantity);
        $this->assertDatabaseCount('splits', 0);
    }

    public function test_dividends_recorded_before_a_split_still_pay_the_same(): void
    {
        $this->buy(10, 100, now()->subYears(3));
        $this->holdingHasNotSyncedSplits();

        // one dollar a share, recorded before the split took effect
        DB::table('dividends')->insert([
            'id' => Str::uuid()->toString(),
            'symbol' => 'ACME',
            'date' => now()->subYears(2)->toDateString(),
            'dividend_amount' => 1,
            'dividend_amount_base' => 1,
            'created_at' => now()->subYears(2),
            'updated_at' => now()->subYears(2),
        ]);
        Dividend::syncHoldings('ACME');

        $this->assertEquals(10, $this->holding()->dividends_earned);

        Split::refreshSplitData('ACME');

        $this->assertEquals(0.1, Dividend::query()->symbol('ACME')->sole()->dividend_amount);
        $this->assertEquals(10, $this->holding()->dividends_earned);
    }

    public function test_reverting_a_split_restores_the_original_transactions(): void
    {
        $transaction = $this->buy(10, 100, now()->subYears(3));
        $this->holdingHasNotSyncedSplits();
        Split::refreshSplitData('ACME');

        $split = Split::query()->where('symbol', 'ACME')->sole();

        $this->artisan('fix:revert-split', ['symbol' => 'ACME', 'date' => $split->date->toDateString()])
            ->assertSuccessful();

        $transaction->refresh();

        $this->assertEquals(10, $transaction->quantity);
        $this->assertEquals(100, $transaction->cost_basis);
        $this->assertEquals(10, $this->holding()->quantity);

        // and it stays reverted
        Split::refreshSplitData('ACME');

        $this->assertEquals(10, $transaction->refresh()->quantity);
    }

    public function test_legacy_split_transactions_are_folded_into_earlier_transactions(): void
    {
        $transaction = $this->buy(10, 100, now()->subYears(3));
        $entered_after_split = $this->buy(50, 11, now()->subYears(2));

        // the column older versions marked their split transactions with, which is dropped once they are converted
        Schema::table('transactions', fn (Blueprint $table) => $table->boolean('split')->default(false));

        // what older versions created for the 10-for-1 split, counting only the first purchase
        $legacy = Transaction::factory()->buy(90)->costBasis(0)->date(now()->subYear()->toDateString())
            ->portfolio($this->portfolio->id)->symbol('ACME')->create(['split' => true]);

        DB::table('transactions')->where('id', $transaction->id)->update(['created_at' => now()->subYears(3)]);
        DB::table('transactions')->where('id', $legacy->id)->update(['created_at' => now()->subYear()]);

        $results = Split::convertLegacySplitTransactions();

        $transaction->refresh();
        $holding = $this->holding();

        $this->assertSame(['converted' => 1, 'skipped' => 0], $results);
        $this->assertDatabaseMissing('transactions', ['id' => $legacy->id]);
        $this->assertEquals(100, $transaction->quantity);
        $this->assertEquals(10, $transaction->cost_basis);
        $this->assertEquals(50, $entered_after_split->refresh()->quantity);
        $this->assertEquals(150, $holding->quantity);
        $this->assertEquals(1550, $holding->total_cost_basis);
    }

    public function test_transaction_form_explains_splits(): void
    {
        $transaction = $this->buy(10, 100, now()->subYears(3));

        // a new transaction dated before the split
        Split::refreshSplitData('ACME');

        Livewire::test('manage-transaction-form', ['portfolio' => $this->portfolio])
            ->set('symbol', 'ACME')
            ->set('date', now()->subYears(2)->toDateString())
            ->assertSee('ACME has split since this date');

        // a transaction that was restated for the split
        $this->holdingHasNotSyncedSplits();
        Split::syncToTransactions('ACME');

        Livewire::test('manage-transaction-form', ['portfolio' => $this->portfolio, 'transaction' => $transaction->refresh()])
            ->assertSee('Quantity and prices were adjusted for stock splits: 1:10');
    }

    private function buy(float $quantity, float $cost_basis, \DateTimeInterface $date): Transaction
    {
        return Transaction::factory()->buy($quantity)->costBasis($cost_basis)->date($date->format('Y-m-d'))
            ->portfolio($this->portfolio->id)->symbol('ACME')->create();
    }

    /**
     * A holding takes its transactions to be split adjusted as of when it was created,
     * so wind that back to before any split.
     */
    private function holdingHasNotSyncedSplits(): void
    {
        Holding::query()->portfolio($this->portfolio->id)->symbol('ACME')->update(['splits_synced_at' => null]);
    }

    private function holding(): Holding
    {
        return Holding::query()->portfolio($this->portfolio->id)->symbol('ACME')->sole();
    }
}
