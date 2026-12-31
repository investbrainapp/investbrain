<?php

declare(strict_types=1);

namespace Tests;

use App\Interfaces\MarketData\MarketDataInterface;
use App\Jobs\CreateSamplePortfolioJob;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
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

    public function test_a_new_user_gets_the_tour_only_once(): void
    {
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Skip tour');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Skip tour');
    }

    public function test_a_user_without_a_portfolio_tours_a_sample_portfolio(): void
    {
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Sample portfolio')
            ->assertSee('This sample portfolio has a few holdings');

        $sample = $this->user->portfolios()->sole();

        $this->assertSame('Sample portfolio', $sample->title);
        $this->assertEqualsCanonicalizing(['AAPL', 'MSFT', 'VTI'], $sample->holdings()->pluck('symbol')->all());
        $this->assertGreaterThan(0, $sample->daily_change()->count());
    }

    public function test_a_sample_portfolio_is_made_without_calling_the_provider_once_its_data_is_loaded(): void
    {
        $this->travelTo(now()->setTime(9, 0));
        $this->artisan('refresh:sample-data')->assertSuccessful();

        // later the same day, well past the quote refresh interval
        $this->travelTo(now()->setTime(15, 0));

        $provider = Mockery::mock(MarketDataInterface::class);
        $provider->shouldNotReceive('quote');
        $provider->shouldNotReceive('history');
        $this->app->instance(MarketDataInterface::class, $provider);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('This sample portfolio has a few holdings');

        $sample = $this->user->portfolios()->sole();

        $this->assertEqualsCanonicalizing(['AAPL', 'MSFT', 'VTI'], $sample->holdings()->pluck('symbol')->all());
        $this->assertGreaterThan(0, $sample->daily_change()->count());
    }

    public function test_registering_queues_a_sample_portfolio_for_the_new_user(): void
    {
        Queue::fake();
        auth()->logout();

        $this->post('/register', [
            'name' => 'New User',
            'email' => 'new@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $newUser = User::where('email', 'new@example.com')->sole();

        Queue::assertPushed(CreateSamplePortfolioJob::class, fn (CreateSamplePortfolioJob $job) => $job->user->is($newUser));
    }

    public function test_a_sample_portfolio_made_in_the_background_waits_for_the_tour(): void
    {
        CreateSamplePortfolioJob::dispatchSync($this->user);

        $sample = $this->user->portfolios()->sole();

        // another page first: the sample is still waiting for the tour
        $this->get(route('transaction.index'))->assertOk();

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Skip tour')
            ->assertSee('This sample portfolio has a few holdings');

        $this->assertSame([$sample->id], Portfolio::pluck('id')->all());
    }

    public function test_no_sample_portfolio_is_made_in_the_background_for_a_user_with_a_portfolio(): void
    {
        $portfolio = Portfolio::factory()->create();

        CreateSamplePortfolioJob::dispatchSync($this->user);

        $this->assertSame([$portfolio->id], Portfolio::pluck('id')->all());
    }

    public function test_no_sample_portfolio_is_made_in_the_background_once_the_tour_has_run(): void
    {
        $this->get(route('dashboard'))->assertSee('Skip tour');
        Livewire::test('partials.onboarding-tour')->call('finish');

        CreateSamplePortfolioJob::dispatchSync($this->user);

        $this->assertSame(0, Portfolio::count());
    }

    public function test_a_user_with_a_portfolio_tours_it_instead_of_a_sample(): void
    {
        $portfolio = Portfolio::factory()->create();

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Skip tour')
            ->assertSee('Open one to see its holdings')
            ->assertDontSee('Sample portfolio');

        $this->assertSame([$portfolio->id], $this->user->portfolios()->pluck('portfolios.id')->all());
    }

    public function test_finishing_or_skipping_the_tour_removes_the_sample_portfolio(): void
    {
        $this->get(route('dashboard'))->assertSee('Sample portfolio');

        Livewire::test('partials.onboarding-tour')
            ->call('finish')
            ->assertRedirect(route('dashboard'));

        $this->assertSame(0, Portfolio::count());
        $this->assertSame(0, Transaction::count());

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Skip tour')
            ->assertSee('Create your first portfolio!');
    }

    public function test_finishing_the_tour_leaves_the_users_own_portfolio_alone(): void
    {
        $portfolio = Portfolio::factory()->create();

        Livewire::test('partials.onboarding-tour')
            ->call('finish')
            ->assertNoRedirect();

        $this->assertTrue($portfolio->fresh()->exists);
    }

    public function test_an_abandoned_sample_portfolio_is_removed_on_the_next_page_load(): void
    {
        $this->get(route('dashboard'))->assertSee('Sample portfolio');

        // the user left without finishing the tour
        $this->get(route('transaction.index'))->assertOk();

        $this->assertSame(0, Portfolio::count());
    }

    public function test_the_tour_runs_without_a_sample_when_the_sample_cannot_be_priced(): void
    {
        $provider = Mockery::mock(MarketDataInterface::class);
        $provider->shouldReceive('quote')->andThrow(new RuntimeException('No market data'));
        $this->app->instance(MarketDataInterface::class, $provider);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Skip tour')
            ->assertSee('Create your first portfolio!');

        $this->assertSame(0, Portfolio::count());
    }
}
