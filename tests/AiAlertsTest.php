<?php

declare(strict_types=1);

namespace Tests;

use App\Actions\Alert\CreateAlert;
use App\Actions\Alert\EvaluateAiWatch;
use App\Actions\Alert\EvaluateAlert;
use App\Actions\Alert\UpdateAlert;
use App\Ai\Agents\DraftAlertAgent;
use App\Ai\Agents\EvaluateAlertConditionAgent;
use App\Ai\Agents\WriteAlertMessageAgent;
use App\Jobs\EvaluateAiWatchJob;
use App\Models\Alert;
use App\Models\Portfolio;
use App\Models\User;
use App\Notifications\AiWatchesTurnedOffNotification;
use App\Notifications\AlertTriggeredNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;

class AiAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ai_chat_enabled' => true]);

        $this->actingAs($this->user = User::factory()->create());
    }

    public function test_the_chat_window_is_refused_when_ai_is_off(): void
    {
        config(['services.ai_chat_enabled' => false]);

        $portfolio = Portfolio::factory()->create();

        $this->get(route('portfolio.show', $portfolio))->assertOk()->assertDontSeeLivewire('ui.ai-chat-window');

        Livewire::test('ui.ai-chat-window', ['chatable' => $portfolio])->assertNotFound();
    }

    public function test_an_ai_watch_fires_when_the_answer_turns_to_yes(): void
    {
        Notification::fake();
        EvaluateAlertConditionAgent::fake([
            ['met' => false, 'message' => 'Nothing yet.'],
            ['met' => true, 'message' => 'MSFT cut its dividend to $0.50.'],
            ['met' => true, 'message' => 'MSFT cut its dividend to $0.50.'],
        ]);
        $alert = Alert::factory()->aiWatch()->unchecked()->for($this->user)->create();

        // the first check records the starting answer, then a no-to-yes change fires once
        foreach (range(1, 3) as $check) {
            app(EvaluateAiWatch::class)->handle($alert->refresh());
        }

        Notification::assertSentToTimes($this->user, AlertTriggeredNotification::class, 1);
        Notification::assertSentTo($this->user, AlertTriggeredNotification::class, fn ($notification) => $notification->firing->message === 'MSFT cut its dividend to $0.50.'
            && $notification->firing->written_by_ai
            && $notification->firing->title === 'Any of my holdings announces a dividend cut');
    }

    public function test_an_ai_watch_that_is_already_true_waits_for_it_to_turn_true_again(): void
    {
        Notification::fake();
        EvaluateAlertConditionAgent::fake([['met' => true, 'message' => 'Already true.']]);
        $alert = Alert::factory()->aiWatch()->unchecked()->for($this->user)->create();

        app(EvaluateAiWatch::class)->handle($alert);

        Notification::assertNothingSent();
        $this->assertFalse($alert->fresh()->armed);
    }

    public function test_a_failed_ai_check_leaves_the_watch_as_it_was(): void
    {
        EvaluateAlertConditionAgent::fake(fn () => throw new RuntimeException('Provider down'));
        $alert = Alert::factory()->aiWatch()->for($this->user)->create();

        $this->assertNull(app(EvaluateAiWatch::class)->handle($alert));
        $this->assertFalse($alert->fresh()->was_past);
        $this->assertNull($alert->fresh()->last_checked_at);
    }

    public function test_an_ai_watch_on_a_portfolio_no_longer_shared_turns_off_without_asking_ai(): void
    {
        EvaluateAlertConditionAgent::fake()->preventStrayPrompts();
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        $this->actingAs($this->user);
        $alert = Alert::factory()->aiWatch()->for($this->user)->create(['portfolio_id' => $portfolio->id]);

        app(EvaluateAiWatch::class)->handle($alert);

        $this->assertFalse($alert->fresh()->enabled);
        $this->assertSame(Alert::OFF_REASON_LOST_ACCESS, $alert->fresh()->off_reason);
    }

    public function test_the_scheduled_check_queues_the_watches_due_today(): void
    {
        Bus::fake([EvaluateAiWatchJob::class]);
        $this->travelTo(now()->next('Monday'));
        $daily = Alert::factory()->aiWatch()->for($this->user)->create();
        $weekly = Alert::factory()->aiWatch()->for($this->user)->create(['check_frequency' => Alert::FREQUENCY_WEEKLY]);
        Alert::factory()->aiWatch()->for($this->user)->create(['enabled' => false]);

        Artisan::call('alerts:evaluate-ai-watches');

        Bus::assertDispatchedTimes(EvaluateAiWatchJob::class, 1);
        Bus::assertDispatched(EvaluateAiWatchJob::class, fn ($job) => $job->alert->is($daily));

        $this->travelTo(now()->next('Friday'));
        Artisan::call('alerts:evaluate-ai-watches');

        Bus::assertDispatched(EvaluateAiWatchJob::class, fn ($job) => $job->alert->is($weekly));
    }

    public function test_ai_watches_are_turned_off_with_one_notice_when_ai_is_turned_off(): void
    {
        Notification::fake();
        config(['services.ai_chat_enabled' => false]);
        Alert::factory()->aiWatch()->count(2)->for($this->user)->create();
        $priceAlert = Alert::factory()->for($this->user)->create();

        Artisan::call('alerts:evaluate-ai-watches');

        $this->assertSame(2, Alert::where('off_reason', Alert::OFF_REASON_AI_DISABLED)->where('enabled', false)->count());
        $this->assertTrue($priceAlert->fresh()->enabled);
        Notification::assertSentToTimes($this->user, AiWatchesTurnedOffNotification::class, 1);
        Notification::assertSentTo($this->user, AiWatchesTurnedOffNotification::class, fn ($notification) => $notification->count === 2);

        // they stay off when AI comes back
        config(['services.ai_chat_enabled' => true]);
        Bus::fake([EvaluateAiWatchJob::class]);
        Artisan::call('alerts:evaluate-ai-watches');
        Bus::assertNotDispatched(EvaluateAiWatchJob::class);
    }

    public function test_an_ai_watch_cannot_be_turned_back_on_while_ai_is_off(): void
    {
        config(['services.ai_chat_enabled' => false]);
        $alert = Alert::factory()->aiWatch()->for($this->user)->create(['enabled' => false, 'off_reason' => Alert::OFF_REASON_AI_DISABLED]);

        try {
            app(UpdateAlert::class)->handle($alert, ['enabled' => true]);
            $this->fail('Turning an AI watch on while AI is off should be refused.');
        } catch (ValidationException $e) {
            $this->assertSame('AI features are off on this server, so AI watches can\'t be turned on.', $e->validator->errors()->first('enabled'));
        }
    }

    public function test_an_ai_watch_can_still_be_edited_while_ai_is_off(): void
    {
        config(['services.ai_chat_enabled' => false]);
        $alert = Alert::factory()->aiWatch()->for($this->user)->create();

        $alert = app(UpdateAlert::class)->handle($alert, ['enabled' => false, 'notify_email' => true]);

        $this->assertFalse($alert->enabled);
        $this->assertTrue($alert->notify_email);
    }

    public function test_ai_watches_cannot_be_created_while_ai_is_off(): void
    {
        config(['services.ai_chat_enabled' => false]);

        $this->expectException(ValidationException::class);

        app(CreateAlert::class)->handle(['type' => Alert::TYPE_AI_WATCH, 'prompt' => 'Any of my holdings announces a dividend cut']);
    }

    public function test_creating_an_ai_watch_waits_for_the_first_check(): void
    {
        $alert = app(CreateAlert::class)->handle(['type' => Alert::TYPE_AI_WATCH, 'prompt' => 'Any of my holdings announces a dividend cut']);

        $this->assertSame(Alert::FREQUENCY_DAILY, $alert->check_frequency);
        $this->assertNull($alert->was_past);
        $this->assertSame(1.0, $alert->threshold);
    }

    public function test_each_person_can_have_a_limited_number_of_ai_watches(): void
    {
        config(['investbrain.alerts.ai_watch_limit' => 2]);
        Alert::factory()->aiWatch()->count(2)->for($this->user)->create();

        try {
            app(CreateAlert::class)->handle(['type' => Alert::TYPE_AI_WATCH, 'prompt' => 'Any of my holdings announces a dividend cut']);
            $this->fail('A third AI watch should be refused.');
        } catch (ValidationException $e) {
            $this->assertSame('You can have up to 2 AI watches.', $e->validator->errors()->first('type'));
        }
    }

    public function test_an_ai_written_message_replaces_the_standard_one(): void
    {
        Notification::fake();
        WriteAlertMessageAgent::fake(['AAPL fell to $179.28, below your $185.40 average cost.']);
        $alert = Alert::factory()->for($this->user)->create(['ai_message' => true]);

        $firing = app(EvaluateAlert::class)->handle($alert, 179.28);

        $this->assertSame('AAPL fell to $179.28, below your $185.40 average cost.', $firing->message);
        $this->assertTrue($firing->written_by_ai);
    }

    public function test_the_standard_message_is_used_when_ai_cannot_write_one(): void
    {
        Notification::fake();
        WriteAlertMessageAgent::fake(fn () => throw new RuntimeException('Provider down'));
        $alert = Alert::factory()->for($this->user)->create(['ai_message' => true]);

        $firing = app(EvaluateAlert::class)->handle($alert, 179.28);

        $this->assertSame('AAPL is at $179.28.', $firing->message);
        $this->assertFalse($firing->written_by_ai);
    }

    public function test_the_standard_message_is_used_when_ai_is_off(): void
    {
        Notification::fake();
        config(['services.ai_chat_enabled' => false]);
        WriteAlertMessageAgent::fake()->preventStrayPrompts();
        $alert = Alert::factory()->for($this->user)->create(['ai_message' => true]);

        $firing = app(EvaluateAlert::class)->handle($alert, 179.28);

        $this->assertFalse($firing->written_by_ai);
    }

    public function test_describing_an_alert_fills_in_the_form(): void
    {
        DraftAlertAgent::fake([[
            'type' => Alert::TYPE_PRICE,
            'symbol' => 'aapl',
            'portfolio_id' => null,
            'metric' => null,
            'direction' => Alert::DIRECTION_BELOW,
            'threshold' => 180,
            'prompt' => null,
            'repeat' => Alert::REPEAT_ONCE,
        ]]);

        Livewire::test('alert-form')
            ->set('description', 'Tell me once if Apple drops under 180')
            ->call('draftFromDescription')
            ->assertSet('type', Alert::TYPE_PRICE)
            ->assertSet('symbol', 'AAPL')
            ->assertSet('threshold', 180)
            ->assertSet('repeat', Alert::REPEAT_ONCE);
    }

    public function test_the_alert_form_hides_ai_options_when_ai_is_off(): void
    {
        config(['services.ai_chat_enabled' => false]);

        Livewire::test('alert-form')
            ->assertDontSee('AI watch')
            ->assertDontSee('Describe it')
            ->assertDontSee('Summarize alert using AI');
    }

    public function test_the_alert_form_shows_ai_summaries_as_always_on_for_an_ai_watch(): void
    {
        Livewire::test('alert-form')
            ->assertDontSee('AI watches are always summarized by your configured AI provider.')
            ->call('setType', Alert::TYPE_AI_WATCH)
            ->assertSee('Summarize alert using AI')
            ->assertSee('AI watches are always summarized by your configured AI provider.');
    }

    public function test_the_alert_form_creates_an_ai_watch(): void
    {
        Livewire::test('alert-form')
            ->assertSee('Summarize alert using AI')
            ->call('setType', Alert::TYPE_AI_WATCH)
            ->set('prompt', 'Any of my holdings announces a dividend cut')
            ->set('check_frequency', Alert::FREQUENCY_WEEKLY)
            ->call('save')
            ->assertHasNoErrors();

        $alert = Alert::sole();
        $this->assertSame(Alert::TYPE_AI_WATCH, $alert->type);
        $this->assertSame(Alert::FREQUENCY_WEEKLY, $alert->check_frequency);
        $this->assertSame('Checked Fridays · Every time the answer turns to yes', $alert->behaviour());
    }
}
