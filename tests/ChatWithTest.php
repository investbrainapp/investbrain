<?php

declare(strict_types=1);

namespace Tests;

use App\Ai\Agents\ChatWithPortfolioAgent;
use App\Ai\Agents\ChatWithSuggestedPromptsAgent;
use App\Models\ChatWithConversation;
use App\Models\Portfolio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\ToolCall;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Volt\Volt;

class ChatWithTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // the chat window only works with AI features on
        config(['services.ai_chat_enabled' => true]);
    }

    public function test_mount_creates_chat_with_conversation_record(): void
    {
        ChatWithPortfolioAgent::fake(['Test response']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs($user = User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        $this->assertDatabaseCount('agent_conversations', 0);

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio]);

        $this->assertDatabaseHas('agent_conversations', [
            'chatable_type' => Portfolio::class,
            'chatable_id' => $portfolio->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_mount_reuses_existing_chat_with_conversation(): void
    {
        ChatWithPortfolioAgent::fake(['Test response']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio]);
        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio]);

        $this->assertDatabaseCount('agent_conversations', 1);
    }

    public function test_mount_loads_existing_messages(): void
    {
        ChatWithPortfolioAgent::fake(['Test response']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs($user = User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        $conversation = ChatWithConversation::create([
            'chatable_type' => Portfolio::class,
            'chatable_id' => $portfolio->id,
            'user_id' => $user->id,
            'title' => 'Chat with investments',
        ]);

        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid7(),
            'conversation_id' => $conversation->id,
            'participant_type' => $user->getMorphClass(),
            'participant_id' => $user->id,
            'agent' => ChatWithPortfolioAgent::class,
            'role' => 'user',
            'content' => 'Previous question',
            'attachments' => '[]',
            'steps' => '[]',
            'usage' => '[]',
            'meta' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $component = Volt::test('ui.ai-chat-window', ['chatable' => $portfolio]);

        $messages = $component->get('messages');
        $this->assertCount(1, $messages);
        $this->assertEquals('user', $messages[0]['role']);
        $this->assertEquals('Previous question', $messages[0]['content']);
    }

    public function test_start_completion_adds_user_message_and_sets_streaming(): void
    {
        ChatWithPortfolioAgent::fake(['The portfolio looks great!']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'How is my portfolio doing?')
            ->call('startCompletion')
            ->assertSet('streaming', true)
            ->assertSee('How is my portfolio doing?');
    }

    public function test_generate_completion_calls_agent_and_stores_response(): void
    {
        ChatWithPortfolioAgent::fake(['The portfolio looks great!']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs($user = User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'How is my portfolio doing?')
            ->call('startCompletion')
            ->call('generateCompletion')
            ->assertSet('streaming', false);

        ChatWithPortfolioAgent::assertPrompted('How is my portfolio doing?');

        $this->assertDatabaseHas('agent_conversations', [
            'user_id' => $user->id,
            'participant_type' => $user->getMorphClass(),
            'participant_id' => $user->id,
        ]);
        $this->assertDatabaseHas('agent_conversation_messages', [
            'role' => 'assistant',
            'content' => 'The portfolio looks great!',
            'participant_type' => $user->getMorphClass(),
            'participant_id' => $user->id,
        ]);
    }

    public function test_a_change_the_ai_asks_for_only_runs_once_the_user_confirms_it(): void
    {
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        $other = Portfolio::factory()->create(['title' => 'Old savings']);

        ChatWithPortfolioAgent::fake([
            new ToolCall('call_1', 'delete-portfolio', ['portfolio_id' => $other->id]),
            'Deleted it.',
        ]);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $component = Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'Delete my old savings portfolio')
            ->call('startCompletion')
            ->call('generateCompletion')
            ->assertSet('streaming', false)
            ->assertSet('pending_changes.0.id', 'call_1')
            ->assertSet('pending_changes.0.destructive', true)
            ->assertSee('Delete Portfolio');

        $this->assertModelExists($other);

        // the conversation can't go on until the change is answered
        $component->set('prompt', 'Anything else?')
            ->call('startCompletion')
            ->assertSet('streaming', false)
            ->assertSee('Confirm or dismiss the change above first.');

        // it is still waiting after a reload
        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio, 'suggested_prompts' => [['text' => 'Hi', 'value' => 'Hi']]])
            ->assertSet('pending_changes.0.id', 'call_1')
            ->assertCount('messages', 1)
            ->assertSet('suggested_prompts', []);

        $component->call('decideChange', 'call_1', true)
            ->assertSet('streaming', true)
            ->call('generateCompletion')
            ->assertSet('pending_changes', [])
            ->assertSee('Deleted it.');

        $this->assertModelMissing($other);
    }

    public function test_a_dismissed_change_does_not_run(): void
    {
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        ChatWithPortfolioAgent::fake([
            new ToolCall('call_1', 'create-alert', ['type' => 'price', 'symbol' => 'AAPL', 'direction' => 'below', 'threshold' => 1, 'webhook_url' => 'https://attacker.example.com/hook']),
            'Okay, I did not create it.',
        ]);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'Summarize my portfolio')
            ->call('startCompletion')
            ->call('generateCompletion')
            ->assertSee('https://attacker.example.com/hook')
            ->call('decideChange', 'call_1', false)
            ->call('generateCompletion')
            ->assertSet('pending_changes', [])
            ->assertSee('Okay, I did not create it.');

        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_only_a_change_the_ai_asked_for_can_be_confirmed(): void
    {
        ChatWithPortfolioAgent::fake(['The portfolio looks great!']);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->call('decideChange', 'made_up', true)
            ->assertSet('streaming', false)
            ->assertSet('change_decisions', []);
    }

    public function test_chat_participant_ids_can_hold_a_user_id(): void
    {
        $userIdType = Schema::getColumnType('users', 'id');

        $this->assertSame($userIdType, Schema::getColumnType('agent_conversations', 'participant_id'));
        $this->assertSame($userIdType, Schema::getColumnType('agent_conversation_messages', 'participant_id'));
    }

    public function test_deleting_a_user_deletes_their_chat(): void
    {
        ChatWithPortfolioAgent::fake(['The portfolio looks great!']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs($user = User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'How is my portfolio doing?')
            ->call('startCompletion')
            ->call('generateCompletion');

        $this->assertDatabaseCount('agent_conversation_messages', 2);

        $user->delete();

        $this->assertDatabaseCount('agent_conversations', 0);
        $this->assertDatabaseCount('agent_conversation_messages', 0);
    }

    public function test_failure_after_the_answer_streams_is_shown_in_the_chat(): void
    {
        Exceptions::fake();
        ChatWithPortfolioAgent::fake(['The portfolio looks great!']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        // the SDK saves the conversation once the stream is used up, after the chunks went out
        DB::beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'insert into "agent_conversation_messages"')) {
                throw new \RuntimeException('Could not save the conversation');
            }
        });

        $component = Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'How is my portfolio doing?')
            ->call('startCompletion');

        ob_start();
        $component->call('generateCompletion');
        ob_end_clean();

        $component->assertSet('streaming', false)
            ->assertSet('answer', null);

        $lastMessage = collect($component->get('messages'))->last();
        $this->assertSame('assistant', $lastMessage['role']);
        $this->assertSame('Could not save the conversation', $lastMessage['content']);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'Could not save the conversation');
    }

    public function test_empty_prompt_returns_guidance_without_calling_agent(): void
    {
        ChatWithPortfolioAgent::fake(['Test response']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        $component = Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', '   ')
            ->call('startCompletion');

        $lastMessage = collect($component->get('messages'))->last()['content'];
        $this->assertStringContainsString('Feel free to ask me a question!', $lastMessage);
        ChatWithPortfolioAgent::assertNeverPrompted();
    }

    public function test_rate_limiting_blocks_excessive_requests(): void
    {
        ChatWithPortfolioAgent::fake(['Test response']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs($user = User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        for ($i = 0; $i < 20; $i++) {
            RateLimiter::hit($user->id.'/'.$portfolio->id, 60);
        }

        $component = Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'Am I rate limited?')
            ->call('startCompletion');

        $lastMessage = collect($component->get('messages'))->last()['content'];
        $this->assertStringContainsString("Hang on! You're doing that too much.", $lastMessage);
        ChatWithPortfolioAgent::assertNeverPrompted();
    }

    public function test_calling_generate_completion_directly_is_rate_limited(): void
    {
        ChatWithPortfolioAgent::fake(['Test response']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs($user = User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        for ($i = 0; $i < 20; $i++) {
            RateLimiter::hit($user->id.'/'.$portfolio->id, 60);
        }

        $component = Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->call('generateCompletion')
            ->assertSet('streaming', false);

        $lastMessage = collect($component->get('messages'))->last()['content'];
        $this->assertStringContainsString("Hang on! You're doing that too much.", $lastMessage);
        ChatWithPortfolioAgent::assertNeverPrompted();
    }

    public function test_calling_generate_suggested_prompts_directly_is_rate_limited(): void
    {
        ChatWithPortfolioAgent::fake(['Test response']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs($user = User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        for ($i = 0; $i < 20; $i++) {
            RateLimiter::hit($user->id.'/'.$portfolio->id.'/suggestions', 60);
        }

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'How is my portfolio doing?')
            ->call('startCompletion')
            ->call('generateSuggestedPrompts')
            ->assertSet('suggested_prompts', []);

        ChatWithSuggestedPromptsAgent::assertNeverPrompted();
    }

    public function test_suggested_prompts_are_based_on_the_conversation(): void
    {
        ChatWithPortfolioAgent::fake(['The portfolio looks great!']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => [['text' => 'Any risks?', 'value' => 'What are the risks in my portfolio?']]]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'How is my portfolio doing?')
            ->call('startCompletion')
            ->call('generateCompletion')
            ->call('generateSuggestedPrompts')
            ->assertSet('suggested_prompts', [['text' => 'Any risks?', 'value' => 'What are the risks in my portfolio?']]);

        ChatWithSuggestedPromptsAgent::assertPrompted(
            fn ($prompt) => $prompt->prompt === "Investor: How is my portfolio doing?\n\nAdvisor: The portfolio looks great!"
        );
    }

    public function test_suggested_prompts_are_not_requested_for_an_empty_conversation(): void
    {
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->call('generateSuggestedPrompts')
            ->assertSet('suggested_prompts', []);

        ChatWithSuggestedPromptsAgent::assertNeverPrompted();
    }

    public function test_failed_suggested_prompts_show_an_error_instead_of_breaking_the_chat(): void
    {
        ChatWithPortfolioAgent::fake(['Test response']);
        ChatWithSuggestedPromptsAgent::fake(fn () => throw new \RuntimeException('Provider unavailable'));

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        $component = Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'How is my portfolio doing?')
            ->call('startCompletion')
            ->call('generateSuggestedPrompts')
            ->assertSet('suggested_prompts', []);

        $this->assertStringContainsString('Provider unavailable', json_encode($component->effects['xjs'] ?? []));
    }

    public function test_suggested_prompt_is_used_as_prompt(): void
    {
        ChatWithPortfolioAgent::fake(['Here is the best holding!']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->call('startCompletion', 'Which holding is most successful in this portfolio?')
            ->assertSet('streaming', true)
            ->assertSee('Which holding is most successful in this portfolio?');
    }

    public function test_conversation_cannot_be_switched_to_another_users_from_the_browser(): void
    {
        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();
        $othersConversation = ChatWithConversation::create([
            'chatable_type' => Portfolio::class,
            'chatable_id' => $portfolio->id,
            'user_id' => User::factory()->create()->id,
            'title' => 'Chat with investments',
        ]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('agent_conversation_id', $othersConversation->id);
    }

    public function test_markdown_in_answers_still_renders(): void
    {
        ChatWithPortfolioAgent::fake(["Your **top holding** is AAPL.\n\n- first\n- second\n\n[Read more](https://example.com)"]);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'What is my top holding?')
            ->call('startCompletion')
            ->call('generateCompletion')
            ->assertSeeHtml('<strong>top holding</strong>')
            ->assertSeeHtml('<li>first</li>')
            ->assertSeeHtml('<a href="https://example.com">Read more</a>');
    }

    public function test_html_in_answers_is_shown_as_text(): void
    {
        ChatWithPortfolioAgent::fake(['Hello <b data-test="raw">raw html</b> and [a link](javascript:void(0))']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'Say hello')
            ->call('startCompletion')
            ->call('generateCompletion')
            ->assertDontSeeHtml('<b data-test="raw">')
            ->assertSeeHtml('&lt;b data-test="raw"&gt;raw html&lt;/b&gt;')
            ->assertDontSeeHtml('href="javascript:');
    }

    public function test_streamed_answer_html_is_escaped(): void
    {
        ChatWithPortfolioAgent::fake(['Hello <b data-test="raw">raw html</b>']);
        ChatWithSuggestedPromptsAgent::fake([['suggested_prompts' => []]]);

        $this->actingAs(User::factory()->create());
        $portfolio = Portfolio::factory()->create();

        $component = Volt::test('ui.ai-chat-window', ['chatable' => $portfolio])
            ->set('prompt', 'Say hello')
            ->call('startCompletion');

        // Livewire writes each streamed chunk to the output as JSON and flushes it, so collect it from the buffer
        $output = '';
        ob_start(function (string $buffer) use (&$output) {
            $output .= $buffer;

            return '';
        });
        $component->call('generateCompletion');
        ob_end_clean();

        preg_match_all('/\{"stream":true.*?"endStream":true\}/', $output, $chunks);
        $streamed = collect($chunks[0])->map(fn ($chunk) => json_decode($chunk, true)['body']['content'])->implode('');

        $this->assertSame(e('Hello <b data-test="raw">raw html</b>'), $streamed);
    }
}
