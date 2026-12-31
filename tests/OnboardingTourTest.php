<?php

declare(strict_types=1);

namespace Tests;

use App\Interfaces\MarketData\MarketDataInterface;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use App\Support\OnboardingTour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use RuntimeException;

class OnboardingTourTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs($this->user = User::factory()->create());
    }

    public function test_a_new_user_is_offered_the_tour_only_once(): void
    {
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Want a quick tour of the key features?');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Want a quick tour of the key features?');
    }

    public function test_being_offered_the_tour_creates_nothing(): void
    {
        $this->get(route('dashboard'))->assertOk();

        $this->assertSame(0, Portfolio::count());
    }

    public function test_starting_the_tour_without_a_portfolio_shows_a_sample_portfolio(): void
    {
        $this->get(route('dashboard'))->assertSee('Want a quick tour of the key features?');

        Livewire::test('partials.onboarding-tour')
            ->call('start')
            ->assertReturned(true)
            ->assertRedirect(route('dashboard'));

        $sample = $this->user->portfolios()->sole();

        $this->assertSame('Sample portfolio', $sample->title);
        $this->assertEqualsCanonicalizing(['AAPL', 'MSFT', 'VTI'], $sample->holdings()->pluck('symbol')->all());
        $this->assertGreaterThan(0, $sample->daily_change()->count());

        // the dashboard the user is sent back to runs the tour on the sample
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Sample portfolio')
            ->assertSee('This sample portfolio has a few holdings')
            ->assertDontSee('Want a quick tour of the key features?');
    }

    public function test_starting_the_tour_with_a_portfolio_uses_it_instead_of_a_sample(): void
    {
        $portfolio = Portfolio::factory()->create();

        Livewire::test('partials.onboarding-tour')
            ->assertSee('Open one to see its holdings')
            ->call('start')
            ->assertReturned(false)
            ->assertNoRedirect();

        $this->assertSame([$portfolio->id], $this->user->portfolios()->pluck('portfolios.id')->all());
    }

    public function test_finishing_the_tour_removes_the_sample_portfolio(): void
    {
        Livewire::test('partials.onboarding-tour')->call('start');

        Livewire::test('partials.onboarding-tour', ['running' => true])
            ->call('finish')
            ->assertRedirect(route('dashboard'));

        $this->assertSame(0, Portfolio::count());
        $this->assertSame(0, Transaction::count());

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Create your first portfolio!');
    }

    public function test_finishing_the_tour_leaves_the_users_own_portfolio_alone(): void
    {
        $portfolio = Portfolio::factory()->create();

        Livewire::test('partials.onboarding-tour', ['running' => true])
            ->call('finish')
            ->assertNoRedirect();

        $this->assertTrue($portfolio->fresh()->exists);
    }

    public function test_an_abandoned_sample_portfolio_is_removed_on_the_next_page_load(): void
    {
        // the tour was started, then the user left without finishing it
        app(OnboardingTour::class)->createSamplePortfolio($this->user);

        $this->assertSame(1, Portfolio::count());

        $this->get(route('transaction.index'))->assertOk();

        $this->assertSame(0, Portfolio::count());
    }

    public function test_the_tour_runs_without_a_sample_when_the_sample_cannot_be_priced(): void
    {
        $provider = Mockery::mock(MarketDataInterface::class);
        $provider->shouldReceive('quote')->andThrow(new RuntimeException('No market data'));
        $this->app->instance(MarketDataInterface::class, $provider);

        Livewire::test('partials.onboarding-tour')
            ->call('start')
            ->assertReturned(false)
            ->assertNoRedirect();

        $this->assertSame(0, Portfolio::count());
    }
}
