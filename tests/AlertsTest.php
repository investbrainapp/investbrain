<?php

declare(strict_types=1);

namespace Tests;

use App\Actions\Alert\CreateAlert;
use App\Actions\Alert\DeleteAlert;
use App\Actions\Alert\EvaluateAlert;
use App\Actions\Alert\ReadAlertValue;
use App\Actions\Alert\UpdateAlert;
use App\Jobs\EvaluatePortfolioAlertsJob;
use App\Livewire\Tables\AlertsTable;
use App\Models\Alert;
use App\Models\MarketData;
use App\Models\Portfolio;
use App\Models\User;
use App\Notifications\AlertTriggeredNotification;
use App\Notifications\Channels\WebhookChannel;
use App\Rules\WebhookUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;

class AlertsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs($this->user = User::factory()->create());
    }

    protected function tearDown(): void
    {
        WebhookUrl::resolveUsing(null);

        parent::tearDown();
    }

    protected function setPrice(string $symbol, float $price): void
    {
        MarketData::getMarketData($symbol)->update(['market_value' => $price]);
    }

    protected function evaluate(Alert $alert, float $value): void
    {
        app(EvaluateAlert::class)->handle($alert->refresh(), $value);
    }

    public function test_the_first_check_waits_for_a_crossing_even_when_already_past_the_line(): void
    {
        Notification::fake();
        $alert = Alert::factory()->unchecked()->for($this->user)->create(['threshold' => 180, 'direction' => Alert::DIRECTION_BELOW]);

        $this->evaluate($alert, 175);

        Notification::assertNothingSent();
        $this->assertFalse($alert->fresh()->armed);
    }

    public function test_fires_when_the_value_crosses_the_line(): void
    {
        Notification::fake();
        $alert = Alert::factory()->for($this->user)->create(['threshold' => 180, 'direction' => Alert::DIRECTION_BELOW]);

        $this->evaluate($alert, 179.28);

        Notification::assertSentTo($this->user, AlertTriggeredNotification::class, function (AlertTriggeredNotification $notification) {
            return $notification->firing->title === 'AAPL fell below $180.00'
                && $notification->firing->message === 'AAPL is at $179.28.'
                && $notification->via($this->user) === ['database'];
        });
        $this->assertSame(1, $alert->firings()->count());
    }

    public function test_does_not_fire_again_while_the_value_stays_past_the_line(): void
    {
        Notification::fake();
        $alert = Alert::factory()->for($this->user)->create(['threshold' => 180, 'direction' => Alert::DIRECTION_BELOW]);

        $this->evaluate($alert, 179);
        $this->travel(1)->day();
        $this->evaluate($alert, 175);
        $this->evaluate($alert, 170);

        Notification::assertSentToTimes($this->user, AlertTriggeredNotification::class, 1);
    }

    public function test_a_price_alert_re_arms_only_after_moving_back_past_the_buffer(): void
    {
        Notification::fake();
        $alert = Alert::factory()->for($this->user)->create(['threshold' => 180, 'direction' => Alert::DIRECTION_BELOW]);

        $this->evaluate($alert, 179);
        $this->travel(1)->day();

        // back above $180 but inside the 1% buffer, so dipping again doesn't count
        $this->evaluate($alert, 181);
        $this->evaluate($alert, 179);
        Notification::assertSentToTimes($this->user, AlertTriggeredNotification::class, 1);

        // past $181.80, so the next dip fires
        $this->evaluate($alert, 182);
        $this->evaluate($alert, 179);
        Notification::assertSentToTimes($this->user, AlertTriggeredNotification::class, 2);
    }

    public function test_a_price_alert_fires_at_most_once_a_day(): void
    {
        Notification::fake();
        $alert = Alert::factory()->for($this->user)->create(['threshold' => 180, 'direction' => Alert::DIRECTION_BELOW]);

        $this->evaluate($alert, 179);
        $this->evaluate($alert, 185);
        $this->evaluate($alert, 179);

        Notification::assertSentToTimes($this->user, AlertTriggeredNotification::class, 1);
    }

    public function test_a_fire_once_alert_turns_itself_off(): void
    {
        Notification::fake();
        $alert = Alert::factory()->once()->for($this->user)->create(['threshold' => 180, 'direction' => Alert::DIRECTION_BELOW]);

        $this->evaluate($alert, 179);

        $alert->refresh();
        $this->assertFalse($alert->enabled);
        $this->assertSame(Alert::OFF_REASON_FIRED_ONCE, $alert->off_reason);
        $this->assertStringStartsWith('Fired once on', $alert->offReasonLabel());
    }

    public function test_a_price_change_checks_the_alerts_on_that_symbol(): void
    {
        Notification::fake();
        $this->setPrice('AAPL', 200);
        Alert::factory()->for($this->user)->create(['symbol' => 'AAPL', 'threshold' => 180, 'direction' => Alert::DIRECTION_BELOW]);

        $this->setPrice('AAPL', 179);

        Notification::assertSentTo($this->user, AlertTriggeredNotification::class);
    }

    public function test_market_data_refresh_includes_symbols_only_alerts_watch(): void
    {
        Alert::factory()->for($this->user)->create(['symbol' => 'TSLA']);

        Artisan::call('refresh:market-data');

        $this->assertNotNull(MarketData::find('TSLA'));
    }

    public function test_capturing_daily_changes_checks_portfolio_alerts(): void
    {
        Bus::fake([EvaluatePortfolioAlertsJob::class]);

        Artisan::call('capture:daily-change');

        Bus::assertDispatched(EvaluatePortfolioAlertsJob::class);
    }

    public function test_a_portfolio_market_value_alert_fires_after_the_close_that_crosses_it(): void
    {
        Notification::fake();
        $portfolio = Portfolio::factory()->create(['title' => 'Retirement']);
        $portfolio->daily_change()->create(['date' => now()->subDay(), 'total_market_value' => 900]);
        Alert::factory()->portfolio(Alert::METRIC_MARKET_VALUE, $portfolio->id)->unchecked()->for($this->user)->create(['threshold' => 1000]);

        (new EvaluatePortfolioAlertsJob)->handle(app(EvaluateAlert::class));
        Notification::assertNothingSent();

        $portfolio->daily_change()->create(['date' => now(), 'total_market_value' => 1100]);
        (new EvaluatePortfolioAlertsJob)->handle(app(EvaluateAlert::class));

        Notification::assertSentTo($this->user, AlertTriggeredNotification::class, fn ($notification) => $notification->firing->title === 'Retirement market value rose above $1,000.00');
    }

    public function test_a_day_change_alert_uses_the_change_since_the_previous_close(): void
    {
        $portfolio = Portfolio::factory()->create();
        $portfolio->daily_change()->create(['date' => now()->subDay(), 'total_market_value' => 1000]);
        $portfolio->daily_change()->create(['date' => now(), 'total_market_value' => 950]);
        $alert = Alert::factory()->portfolio(Alert::METRIC_DAY_CHANGE_PERCENT, $portfolio->id)->for($this->user)->create();

        $this->assertEqualsWithDelta(-5.0, app(ReadAlertValue::class)->handle($alert), 0.0001);
    }

    public function test_losing_access_to_the_portfolio_turns_the_alert_off(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $portfolio = Portfolio::factory()->create();
        $this->actingAs($this->user);
        $alert = Alert::factory()->portfolio(Alert::METRIC_MARKET_VALUE, $portfolio->id)->for($this->user)->create();

        (new EvaluatePortfolioAlertsJob)->handle(app(EvaluateAlert::class));

        $this->assertSame(Alert::OFF_REASON_LOST_ACCESS, $alert->fresh()->off_reason);
        $this->assertFalse($alert->fresh()->enabled);
    }

    public function test_creating_an_alert_records_where_the_value_starts(): void
    {
        $this->setPrice('AAPL', 175);

        $alert = app(CreateAlert::class)->handle([
            'type' => Alert::TYPE_PRICE,
            'symbol' => 'aapl',
            'direction' => Alert::DIRECTION_BELOW,
            'threshold' => 180,
        ]);

        $this->assertSame('AAPL', $alert->symbol);
        $this->assertSame($this->user->id, $alert->user_id);
        $this->assertTrue($alert->was_past);
        $this->assertFalse($alert->armed);
    }

    public function test_a_price_alert_needs_a_symbol_and_a_positive_level(): void
    {
        $this->expectException(ValidationException::class);

        app(CreateAlert::class)->handle(['type' => Alert::TYPE_PRICE, 'direction' => Alert::DIRECTION_BELOW, 'threshold' => -5]);
    }

    public function test_cannot_watch_a_portfolio_without_access_to_it(): void
    {
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        $this->actingAs($this->user);

        $this->expectException(AuthorizationException::class);

        app(CreateAlert::class)->handle([
            'type' => Alert::TYPE_PORTFOLIO,
            'portfolio_id' => $portfolio->id,
            'metric' => Alert::METRIC_MARKET_VALUE,
            'direction' => Alert::DIRECTION_ABOVE,
            'threshold' => 1000,
        ]);
    }

    public function test_cannot_change_or_delete_someone_elses_alert(): void
    {
        $alert = Alert::factory()->create();

        try {
            app(UpdateAlert::class)->handle($alert, ['threshold' => 1]);
            $this->fail('Updating another user\'s alert should be refused.');
        } catch (AuthorizationException) {
        }

        $this->expectException(AuthorizationException::class);
        app(DeleteAlert::class)->handle($alert);
    }

    public function test_turning_an_alert_back_on_starts_it_fresh(): void
    {
        $this->setPrice('AAPL', 175);
        $alert = Alert::factory()->once()->for($this->user)->create([
            'enabled' => false,
            'off_reason' => Alert::OFF_REASON_FIRED_ONCE,
            'armed' => false,
            'was_past' => false,
        ]);

        $alert = app(UpdateAlert::class)->handle($alert, ['enabled' => true]);

        $this->assertTrue($alert->enabled);
        $this->assertNull($alert->off_reason);
        // already below $180, so it waits for the price to go back up and cross again
        $this->assertTrue($alert->was_past);
        $this->assertFalse($alert->armed);
    }

    public function test_a_webhook_alert_posts_its_payload(): void
    {
        Http::fake();
        $alert = Alert::factory()->for($this->user)->create(['webhook_url' => 'https://hooks.example.com/alerts']);

        $this->evaluate($alert, 179.28);

        Http::assertSent(fn ($request) => $request->url() === 'https://hooks.example.com/alerts'
            && $request['event'] === 'price.triggered'
            && $request['alert_id'] === $alert->id
            && $request['title'] === 'AAPL fell below $180.00'
            && $request['value'] === 179.28
            && $request['written_by_ai'] === false);
    }

    public function test_webhooks_to_private_addresses_are_allowed_unless_blocked(): void
    {
        $data = [
            'type' => Alert::TYPE_PRICE,
            'symbol' => 'AAPL',
            'direction' => Alert::DIRECTION_BELOW,
            'threshold' => 180,
            'webhook_url' => 'http://192.168.1.20:8123/api/webhook/investbrain',
        ];

        $this->assertNotNull(app(CreateAlert::class)->handle($data)->webhook_url);

        config(['investbrain.alerts.block_private_webhooks' => true]);
        Http::fake();

        $this->assertFalse(WebhookChannel::post($data['webhook_url'], ['event' => 'test']));
        Http::assertNothingSent();

        $this->expectException(ValidationException::class);
        app(CreateAlert::class)->handle($data);
    }

    #[TestWith(['100.64.0.1'])]
    #[TestWith(['100.100.100.200'])]
    #[TestWith(['198.18.0.1'])]
    #[TestWith(['::ffff:127.0.0.1'])]
    #[TestWith(['::ffff:a9fe:a9fe'])]
    #[TestWith(['64:ff9b::a9fe:a9fe'])]
    #[TestWith(['2002:a9fe:a9fe::1'])]
    #[TestWith(['2001:0:4136:e378:8000:63bf:3fff:fdd2'])]
    #[TestWith(['fd00:ec2::254'])]
    public function test_blocked_webhooks_cover_internal_addresses_php_lets_through(string $address): void
    {
        config(['investbrain.alerts.block_private_webhooks' => true]);
        WebhookUrl::resolveUsing(fn (string $host) => [$address]);

        $this->assertFalse(WebhookUrl::isAllowed('https://hooks.example.com/alerts'));
        $this->assertFalse(WebhookUrl::isAllowed('http://'.(str_contains($address, ':') ? '['.$address.']' : $address).'/alerts'));
    }

    public function test_blocked_webhooks_still_allow_public_addresses(): void
    {
        config(['investbrain.alerts.block_private_webhooks' => true]);
        WebhookUrl::resolveUsing(fn (string $host) => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']);

        $this->assertTrue(WebhookUrl::isAllowed('https://hooks.example.com/alerts'));
        $this->assertTrue(WebhookUrl::isAllowed('https://100.128.0.1/alerts'));
        $this->assertFalse(WebhookUrl::isAllowed('https://hooks.localhost/alerts'));
    }

    public function test_a_webhook_redirect_is_not_followed_or_counted_as_delivered(): void
    {
        $options = null;
        Http::fake(function ($request, array $requestOptions) use (&$options) {
            $options = $requestOptions;

            return Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']);
        });

        $this->assertFalse(WebhookChannel::post('https://hooks.example.com/alerts', ['event' => 'test']));
        $this->assertFalse($options['allow_redirects']);
        Http::assertSentCount(1);
    }

    public function test_a_blocked_private_webhook_connects_only_to_the_checked_address(): void
    {
        config(['investbrain.alerts.block_private_webhooks' => true]);
        WebhookUrl::resolveUsing(fn (string $host) => $host === 'rebind.example.com' ? ['10.0.0.5'] : ['93.184.216.34']);
        $options = null;
        Http::fake(function ($request, array $requestOptions) use (&$options) {
            $options = $requestOptions;

            return Http::response();
        });

        $this->assertTrue(WebhookChannel::post('https://hooks.example.com/alerts', ['event' => 'test']));
        $this->assertSame(['hooks.example.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);

        // a host that resolves to a private address is refused before any request
        $this->assertFalse(WebhookChannel::post('https://rebind.example.com/alerts', ['event' => 'test']));
        Http::assertSentCount(1);
    }

    public function test_the_alert_form_does_not_show_figures_for_a_portfolio_the_user_cannot_see(): void
    {
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        $portfolio->daily_change()->create(['date' => now(), 'total_market_value' => 123456.78]);
        $this->actingAs($this->user);

        Livewire::test('alert-form')
            ->call('setType', Alert::TYPE_PORTFOLIO)
            ->set('portfolio_id', $portfolio->id)
            ->set('metric', Alert::METRIC_MARKET_VALUE)
            ->assertDontSee('123,456.78')
            ->assertSee('Checked after each daily close.');
    }

    public function test_the_alerts_page_lists_the_users_alerts(): void
    {
        Alert::factory()->for($this->user)->create(['symbol' => 'NVDA', 'direction' => Alert::DIRECTION_ABOVE, 'threshold' => 150]);
        Alert::factory()->create(['symbol' => 'MSFT']);

        $this->get(route('alerts.index'))
            ->assertOk()
            ->assertSeeLivewire('tables.alerts-table')
            ->assertSeeLivewire('alert-form')
            ->assertSee('NVDA rises above $150.00')
            ->assertDontSee('MSFT');
    }

    public function test_alert_settings_are_stored_in_options(): void
    {
        $alert = Alert::factory()->for($this->user)->create([
            'direction' => Alert::DIRECTION_ABOVE,
            'threshold' => '150.5',
            'notify_email' => 1,
            'webhook_url' => 'https://hooks.example.com/alerts',
        ]);

        $this->assertSame(
            ['direction' => 'above', 'threshold' => 150.5, 'repeat' => 'every_crossing', 'notify_email' => true, 'webhook_url' => 'https://hooks.example.com/alerts'],
            $alert->fresh()->options,
        );

        $alert->update(['webhook_url' => null, 'notify_email' => false]);
        $alert = $alert->fresh();

        $this->assertArrayNotHasKey('webhook_url', $alert->options);
        $this->assertNull($alert->webhook_url);
        $this->assertFalse($alert->notify_email);
        $this->assertSame(150.5, $alert->threshold);
        $this->assertFalse($alert->ai_message);
    }

    public function test_the_alerts_table_shows_only_alerts_that_are_on_by_default(): void
    {
        $on = Alert::factory()->for($this->user)->create();
        $off = Alert::factory()->for($this->user)->create(['enabled' => false]);

        Livewire::test(AlertsTable::class)
            ->assertCanSeeTableRecords([$on])
            ->assertCanNotSeeTableRecords([$off])
            ->removeTableFilter('enabled')
            ->assertCanSeeTableRecords([$on, $off]);
    }

    public function test_the_alerts_table_says_when_filters_hide_every_alert(): void
    {
        Livewire::test(AlertsTable::class)->assertSee('No alerts yet');

        Alert::factory()->for($this->user)->create(['enabled' => false]);

        Livewire::test(AlertsTable::class)
            ->assertSee('No alerts match these filters')
            ->assertDontSee('No alerts yet');
    }

    public function test_the_alerts_table_asks_before_deleting_an_alert(): void
    {
        $alert = Alert::factory()->for($this->user)->create();

        $table = Livewire::test(AlertsTable::class)
            ->callTableAction('delete', $alert)
            ->assertSet('confirmingAlertDeletion', true)
            ->assertSet('deletingAlertId', $alert->id);

        $this->assertModelExists($alert);

        $table->call('deleteAlert')
            ->assertSet('confirmingAlertDeletion', false)
            ->assertSet('deletingAlertId', null);

        $this->assertModelMissing($alert);
    }

    public function test_the_alerts_table_filters_by_where_alerts_are_delivered(): void
    {
        $bellOnly = Alert::factory()->for($this->user)->create();
        $email = Alert::factory()->for($this->user)->create(['notify_email' => true]);
        $webhook = Alert::factory()->for($this->user)->create(['webhook_url' => 'https://hooks.example.com/alerts']);

        Livewire::test(AlertsTable::class)
            ->filterTable('delivers_to', 'email')
            ->assertCanSeeTableRecords([$email])
            ->assertCanNotSeeTableRecords([$bellOnly, $webhook])
            ->filterTable('delivers_to', 'webhook')
            ->assertCanSeeTableRecords([$webhook])
            ->assertCanNotSeeTableRecords([$bellOnly, $email]);
    }

    public function test_the_alert_form_creates_an_alert(): void
    {
        $this->setPrice('AAPL', 200);

        Livewire::test('alert-form')
            ->set('symbol', 'AAPL')
            ->set('direction', Alert::DIRECTION_BELOW)
            ->set('threshold', 180)
            ->set('notify_email', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('alert-saved');

        $alert = Alert::sole();
        $this->assertSame('AAPL falls below $180.00', $alert->description());
        $this->assertTrue($alert->notify_email);
    }

    public function test_the_alert_form_warns_when_the_value_is_already_past_the_line(): void
    {
        $this->setPrice('AAPL', 175);

        Livewire::test('alert-form', ['symbol' => 'AAPL'])
            ->set('threshold', 180)
            ->assertSee('already past this line');
    }
}
