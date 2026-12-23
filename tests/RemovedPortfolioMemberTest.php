<?php

declare(strict_types=1);

namespace Tests;

use App\Livewire\Tables\HoldingsTable;
use App\Models\Alert;
use App\Models\Holding;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

class RemovedPortfolioMemberTest extends TestCase
{
    use RefreshDatabase;

    protected User $member;

    protected Portfolio $portfolio;

    protected Holding $holding;

    protected function setUp(): void
    {
        parent::setUp();

        Auth::login(User::factory()->create());
        $this->portfolio = Portfolio::factory()->create(['title' => 'Secret Fund', 'wishlist' => false]);
        Transaction::factory()->buy()->lastYear()->portfolio($this->portfolio->id)->symbol('AAPL')->create();
        $this->holding = Holding::where('portfolio_id', $this->portfolio->id)->firstOrFail();

        $this->member = User::factory()->create();
        $this->portfolio->share($this->member->email);

        $this->actingAs($this->member);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function portfolioComponents(): array
    {
        return [
            'holdings table' => [HoldingsTable::class, '$refresh'],
            'transactions list' => ['transactions-list', '$refresh'],
            'performance chart' => ['portfolio-performance-chart', 'changeScope'],
            'share form' => ['share-portfolio-form', '$refresh'],
            'manage form' => ['manage-portfolio-form', '$refresh'],
            'holding market data' => ['holding-market-data', '$refresh'],
            'holding dividends' => ['holding-dividends-list', '$refresh'],
            'AI chat' => ['ui.ai-chat-window', '$refresh'],
        ];
    }

    #[DataProvider('portfolioComponents')]
    public function test_member_removed_from_portfolio_cannot_keep_reading_it_from_an_open_page(string $component, string $action): void
    {
        config(['services.ai_chat_enabled' => true]);

        $arguments = $action === 'changeScope' ? ['1M'] : [];

        $page = Livewire::withoutLazyLoading()
            ->test($component, $this->componentProps($component))
            ->call($action, ...$arguments)
            ->assertOk();

        $this->portfolio->unShare($this->member->id);

        $page->call($action, ...$arguments)->assertForbidden();
    }

    public function test_dashboard_lists_drop_a_portfolio_the_member_was_removed_from(): void
    {
        $transactions = Livewire::test('transactions-list', [
            'transactions' => $this->member->transactions()->get(),
            'showPortfolio' => true,
            'paginate' => false,
        ])->assertSee('Secret Fund');

        $topPerformers = Livewire::test('top-performers-list', [
            'holdings' => $this->member->holdings,
        ])->assertSee('Secret Fund');

        $this->portfolio->unShare($this->member->id);

        $transactions->call('$refresh')->assertDontSee('Secret Fund');
        $topPerformers->call('$refresh')->assertDontSee('Secret Fund');
    }

    public function test_alert_stops_showing_the_portfolio_title_once_the_member_is_removed(): void
    {
        $alert = Alert::factory()->portfolio(portfolioId: $this->portfolio->id)->for($this->member)->create();

        $this->assertSame('Secret Fund', $alert->subject());

        $this->portfolio->unShare($this->member->id);

        $this->assertSame(__('A portfolio you can no longer see'), $alert->fresh()->subject());
    }

    /**
     * @return array<string, mixed>
     */
    protected function componentProps(string $component): array
    {
        return match ($component) {
            'holding-market-data', 'holding-dividends-list' => ['holding' => $this->holding],
            'ui.ai-chat-window' => ['chatable' => $this->portfolio],
            'transactions-list' => ['portfolio' => $this->portfolio, 'transactions' => $this->portfolio->transactions],
            default => ['portfolio' => $this->portfolio],
        };
    }
}
