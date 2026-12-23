<?php

use App\Ai\Agents\ChatWithHoldingAgent;
use App\Ai\Agents\ChatWithPortfolioAgent;
use App\Ai\Agents\ChatWithSuggestedPromptsAgent;
use App\Mcp\Servers\InvestbrainServer;
use App\Models\ChatWithConversation;
use App\Models\Holding;
use App\Models\Portfolio;
use App\Support\Ai;
use App\Traits\Toast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Livewire\Attributes\Async;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component
{
    use Toast;

    // props
    public Model $chatable;

    #[Locked]
    public array $suggested_prompts = [];

    #[Locked]
    public array $messages = [];

    public ?string $prompt = null;

    #[Locked]
    public ?string $answer = null;

    #[Locked]
    public bool $streaming = false;

    #[Locked]
    public ?string $agent_conversation_id = null;

    /**
     * Changes the AI asked to make, which wait for the user to confirm or dismiss them.
     *
     * @var list<array{id: string, title: string, arguments: list<array{label: string, value: string}>, destructive: bool}>
     */
    #[Locked]
    public array $pending_changes = [];

    /**
     * The user's answer to each pending change, by tool call ID: true to confirm, false to dismiss.
     *
     * @var array<string, bool>
     */
    #[Locked]
    public array $change_decisions = [];

    // methods
    public function mount(): void
    {
        abort_unless(Ai::enabled(), 404);

        $chatWith = ChatWithConversation::firstOrCreate(
            [
                'chatable_type' => $this->chatable::class,
                'chatable_id' => $this->chatable->id,
                'user_id' => auth()->id(),
            ],
            ['title' => 'Chat with investments']
        );

        $this->agent_conversation_id = $chatWith->id;

        $this->messages = $chatWith->messages()
            ->orderBy('id', 'desc')
            ->limit(20)
            ->get(['role', 'content', 'created_at'])
            // a turn that paused for approval before saying anything is saved with no text
            ->filter(fn ($m) => filled($m->content))
            ->map(fn ($m) => ['role' => $m->role, 'content' => $m->content, 'created_at' => $m->created_at])
            ->reverse()
            ->values()
            ->toArray();

        $store = app(ConversationStore::class);

        if ($store instanceof ResolvesPendingApprovals) {
            $this->pending_changes = $this->presentChanges($store->pendingApprovalsFor($this->agent_conversation_id));
        }

        // a suggested prompt can't be sent until the pending change is answered
        if ($this->pending_changes !== []) {
            $this->suggested_prompts = [];
        }
    }

    /**
     * Livewire restores the chat's portfolio or holding from the page without checking access, so check it again on
     * every later request: a member removed from the portfolio mustn't keep asking the AI about it.
     */
    public function hydrate(): void
    {
        $this->authorize('readOnly', $this->chatable instanceof Holding ? $this->chatable->portfolio : $this->chatable);
    }

    public function startCompletion(?string $suggestedPrompt = null): void
    {
        if ($this->streaming) {
            return;
        }

        // prevent spam (the attempt is counted in generateCompletion, where the model is called)
        if ($this->isRateLimited()) {
            $this->addRateLimitedMessage();

            return;
        }

        // the paused turn has to be answered before the conversation can go on
        if ($this->pending_changes !== []) {
            array_push($this->messages, ['role' => 'assistant', 'content' => __('Confirm or dismiss the change above first.'), 'created_at' => now()]);
            $this->js('scrollChatWindow(250)');

            return;
        }

        if ($suggestedPrompt) {
            $this->prompt = $suggestedPrompt;
            $this->suggested_prompts = [];
        }

        if (empty(trim($this->prompt ?? ''))) {
            $this->resetPrompt();

            array_push($this->messages, ['role' => 'assistant', 'content' => __('Feel free to ask me a question!'), 'created_at' => now()]);
            $this->js('scrollChatWindow(250)');

            return;
        }

        array_push($this->messages, ['role' => 'user', 'content' => $this->prompt, 'created_at' => now()]);
        $this->js('scrollChatWindow(250)');

        $this->resetPrompt();

        $this->streaming = true;
        $this->js('$wire.generateCompletion()');
    }

    /**
     * Confirm or dismiss a change the AI asked to make. Once every pending change has an answer, the
     * paused turn resumes: confirmed changes run, and the AI is told the others were dismissed.
     */
    public function decideChange(string $id, bool $confirmed): void
    {
        if ($this->streaming || ! in_array($id, array_column($this->pending_changes, 'id'), true)) {
            return;
        }

        $this->change_decisions[$id] = $confirmed;

        if (count($this->change_decisions) < count($this->pending_changes)) {
            return;
        }

        $this->streaming = true;
        $this->js('$wire.generateCompletion()');
    }

    public function generateCompletion(): void
    {
        // the client can call this directly, so check here too in case AI was turned off since the page loaded
        if (! Ai::enabled()) {
            $this->resetPrompt();

            return;
        }

        // counted here rather than in startCompletion, since the client can call this directly
        if (! $this->attempt()) {
            $this->addRateLimitedMessage();
            $this->resetPrompt();

            return;
        }

        $input = $this->change_decisions !== []
            ? Decisions::from(array_map(
                fn (bool $confirmed): Decision => $confirmed ? Decision::approve() : Decision::reject('The investor dismissed this change, so it was not made.'),
                $this->change_decisions,
            ))
            : (end($this->messages)['content'] ?? '');

        $pendingApprovals = [];

        // the stream is lazy, so the provider is called and the conversation is saved while it's iterated. Once the
        // first chunk is streamed the headers are sent, and an exception escaping from here would leave Livewire
        // with an empty response, so anything thrown is caught and shown in the chat instead
        try {
            $agent = $this->makeAgent()->continue($this->agent_conversation_id, auth()->user());
            $stream = $agent->stream($input);

            $this->stream(to: 'answer', content: '', replace: true);

            foreach ($stream as $event) {
                if ($event instanceof TextDelta) {
                    // wire:stream inserts chunks as HTML, so escape them; the saved answer is rendered as escaped markdown below
                    $this->stream(to: 'answer', content: e($event->delta), replace: false);
                    $this->answer .= $event->delta;
                }

                if ($event instanceof ToolApprovalRequest) {
                    $pendingApprovals = [...$pendingApprovals, ...$event->pendingApprovals->all()];
                }
                $this->js('scrollChatWindow()');
            }
        } catch (Throwable $e) {
            report($e);

            array_push($this->messages, ['role' => 'assistant', 'content' => $e->getMessage(), 'created_at' => now()]);
            $this->resetPrompt();
            $this->change_decisions = [];

            $store = app(ConversationStore::class);
            $this->pending_changes = $store instanceof ResolvesPendingApprovals
                ? $this->presentChanges($store->pendingApprovalsFor($this->agent_conversation_id))
                : [];

            return;
        }

        if (filled($this->answer)) {
            array_push($this->messages, ['role' => 'assistant', 'content' => $this->answer, 'created_at' => now()]);
        }

        $this->pending_changes = $this->presentChanges($pendingApprovals);
        $this->change_decisions = [];

        $this->resetPrompt();

        if ($this->pending_changes === []) {
            $this->js('$wire.generateSuggestedPrompts()');
        } else {
            $this->suggested_prompts = [];
        }
    }

    #[Async]
    public function generateSuggestedPrompts(): void
    {
        if (! Ai::enabled() || empty($this->messages) || ! $this->attempt('suggestions')) {
            $this->suggested_prompts = [];

            return;
        }

        try {
            $agent = ChatWithSuggestedPromptsAgent::make(messages: array_slice($this->messages, -3));
            $response = $agent->prompt($agent->conversation());

            $this->suggested_prompts = $response->toArray()['suggested_prompts'] ?? [];
        } catch (Exception $e) {
            $this->suggested_prompts = [];
            $this->error($e->getMessage());
        }
    }

    public function resetPrompt(): void
    {
        $this->answer = null;
        $this->prompt = null;
        $this->streaming = false;
    }

    protected function isRateLimited(): bool
    {
        return RateLimiter::tooManyAttempts($this->rateLimitKey(), 20);
    }

    /**
     * Count a model call against the rate limit; false when the limit is already used up.
     */
    protected function attempt(string $action = 'completion'): bool
    {
        return RateLimiter::attempt($this->rateLimitKey($action), 20, fn () => true, 60);
    }

    protected function rateLimitKey(string $action = 'completion'): string
    {
        return auth()->id().'/'.$this->chatable->id.($action === 'completion' ? '' : '/'.$action);
    }

    protected function addRateLimitedMessage(): void
    {
        array_push($this->messages, [
            'role' => 'assistant',
            'content' => __('Hang on! You\'re doing that too much.'),
            'created_at' => now(),
        ]);
        $this->js('scrollChatWindow(250)');
    }

    /**
     * Describe the changes the AI asked to make, for the confirm cards.
     *
     * @param  array<int, PendingApproval>  $approvals
     * @return list<array{id: string, title: string, arguments: list<array{label: string, value: string}>, destructive: bool}>
     */
    protected function presentChanges(array $approvals): array
    {
        $tools = collect(InvestbrainServer::TOOLS)->keyBy(fn (string $tool): string => app($tool)->name());

        return array_values(array_map(fn (PendingApproval $approval): array => [
            'id' => $approval->id,
            'title' => Str::headline($approval->tool),
            'arguments' => array_map(fn (string $key, mixed $value): array => [
                'label' => Str::headline($key),
                'value' => match (true) {
                    $value === null || $value === '' => '—',
                    is_bool($value) => $value ? __('Yes') : __('No'),
                    is_scalar($value) => (string) $value,
                    default => (string) json_encode($value),
                },
            ], array_keys($approval->arguments), $approval->arguments),
            'destructive' => $tools->has($approval->tool)
                && (new ReflectionClass($tools[$approval->tool]))->getAttributes(IsDestructive::class) !== [],
        ], $approvals));
    }

    private function makeAgent(): Agent
    {
        return match (true) {
            $this->chatable instanceof Portfolio => new ChatWithPortfolioAgent($this->chatable),
            $this->chatable instanceof Holding => new ChatWithHoldingAgent($this->chatable),
        };
    }
}; ?>

<div
    x-data="{
        open: false,
        async scrollChatWindow(delay = 0) {
            await new Promise(resolve => setTimeout(resolve, delay));
            this.$refs.chatWindow.scrollBy({
                top: this.$refs.chatWindow.scrollHeight,
                behavior: 'smooth'
            });
        }
    }"
    class="fixed z-50 bottom-8 right-8"
>
    {{-- toggle button --}}
    <x-ui.button
        x-show="!open"
        @click="$dispatch('toggle-ai-chat')"
        @keyup.escape.window="open = false"
        class="flex btn btn-circle md:btn-lg btn-primary"
    >
        <x-slot:label>
            <x-ui.icon name="o-sparkles" class="w-6 h-6 md:w-8 md:h-8"></x-ui.icon>
        </x-slot:label>
    </x-ui.button>

    {{-- popup --}}
    <div
        x-on:toggle-ai-chat.window="open = !open"
        x-show="open"
        x-trap="open"
        x-bind:inert="!open"
        x-transition:enter="transition ease-out duration-300"
        x-transition:enter-start="opacity-0 transform translate-y-full"
        x-transition:enter-end="opacity-100 transform translate-y-0"
        x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100 transform translate-y-0"
        x-transition:leave-end="opacity-0 transform translate-y-full"
        x-cloak
        key="ai-chat"
        class="fixed bg-base-300 shadow-2xl rounded-none md:rounded-lg
                inset-0 h-screen w-full md:inset-auto md:right-6
                md:bottom-6 md:w-[32rem] md:h-[46rem]"
    >
        <div
            class="absolute inset-0 flex flex-col overflow-hidden p-4"
            x-intersect="scrollChatWindow()"
        >
            <div class="flex grow-0 justify-between items-center pb-4 ">
                <h2 class="text-lg text-bold select-none">{{ __('AI Chat') }}</h2>
                <x-ui.button
                    icon="o-x-mark"
                    class="absolute top-5 right-4 btn-ghost btn-circle btn-sm"
                    title="{{ __('Close') }}"
                    @click="open = false"
                />
            </div>

            {{-- chat window --}}
            <div class="grow overflow-hidden overflow-y-scroll ai-chat" x-ref="chatWindow">

                <div class="flex gap-3 mb-5 flex-1">
                    <span class="
                        flex
                        rounded-full
                        w-10 h-10
                        border border-gray-600
                        dark:border-gray-400
                        text-gray-600
                        dark:text-gray-400
                        bg-slate-200
                        dark:bg-slate-800
                    ">
                        <x-ui.icon name="o-sparkles" class="h-auto p-1 w-10" />
                    </span>
                    <p class="leading-relaxed w-full">
                        <span class="block font-bold">AI</span> {{ __('Hi, how can I help?') }}

                    </p>
                </div>

                @foreach($messages as $message)

                    <div class="flex gap-3 mb-5 flex-1">

                    @if ($message['role'] == 'user')
                        
                        <span class="relative flex shrink-0 overflow-hidden rounded-full w-10 h-10">

                            <x-ui.avatar :image="auth()->user()->profile_photo_url" class="!w-10" />

                        </span>
                        <p class="leading-relaxed">
                            <span class="block font-bold" title="{{ $message['created_at'] }}">{{ __('You') }} </span> {{ $message['content'] }}
                        </p>
                        
                    @else
                        
                        <span class="
                            flex
                            rounded-full
                            w-10 h-10
                            border border-gray-600
                            dark:border-gray-400
                            text-gray-600
                            dark:text-gray-400
                            bg-slate-200
                            dark:bg-slate-800
                        ">
                            <x-ui.icon name="o-sparkles" class="h-auto p-1 w-10" />
                        </span>
                        <div class="leading-relaxed" >
                            <span class="block font-bold" title="{{ $message['created_at'] }}">AI </span> {!! Str::markdown($message['content'], ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
                        </div>
                        
                    @endif

                    </div>

                @endforeach

                @if($streaming)
                    <div class="flex gap-3 mb-10 flex-1">
                        <span class="
                            flex
                            rounded-full
                            w-10 h-10
                            border border-gray-600
                            dark:border-gray-400
                            text-gray-600
                            dark:text-gray-400
                            bg-slate-200
                            dark:bg-slate-800
                        ">
                            <x-ui.icon name="o-sparkles" class="h-auto p-1 w-10" />
                        </span>
                        <p class="leading-relaxed" >
                            <span class="block font-bold ">AI </span> <span wire:stream="answer">{{ $answer }}</span>
                        </p>
                    </div>
                @endif

                @foreach($pending_changes as $change)
                    <div class="mb-5 rounded-lg border p-3 {{ $change['destructive'] ? 'border-error' : 'border-warning' }}" wire:key="change-{{ $change['id'] }}">
                        <p class="text-sm mb-2">{{ __('The AI wants to make this change. It only happens if you confirm it.') }}</p>
                        <p class="font-bold">{{ $change['title'] }}</p>
                        <dl class="text-sm my-2 break-all">
                            @foreach($change['arguments'] as $argument)
                                <div class="flex gap-2">
                                    <dt class="text-secondary shrink-0">{{ $argument['label'] }}:</dt>
                                    <dd>{{ $argument['value'] }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        @if($change['destructive'])
                            <p class="text-sm text-error mb-2">{{ __('This permanently deletes data.') }}</p>
                        @endif
                        @if(array_key_exists($change['id'], $change_decisions))
                            <p class="text-sm text-secondary">{{ $change_decisions[$change['id']] ? __('Confirmed') : __('Dismissed') }}</p>
                        @else
                            <div class="flex gap-2">
                                <x-ui.button
                                    class="btn-sm {{ $change['destructive'] ? 'btn-error' : 'btn-primary' }}"
                                    wire:click="decideChange(@js($change['id']), true)"
                                    spinner
                                >{{ __('Confirm') }}</x-ui.button>
                                <x-ui.button
                                    class="btn-sm btn-ghost"
                                    wire:click="decideChange(@js($change['id']), false)"
                                    spinner
                                >{{ __('Dismiss') }}</x-ui.button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- prompt input --}}
            <div class="mt-3 grow-0">
                <form wire:submit.prevent>
                    
                    <div class="">
                        @foreach($suggested_prompts as $prompt)
                        <x-ui.button
                            class="btn-xs btn-primary btn-outline mr-1 mb-2"
                            wire:click="startCompletion('{{ addslashes($prompt['value']) }}')"
                        >{{ $prompt['text'] }}</x-ui.button>
                        @endforeach

                    </div>
                    

                    <div class="flex justify-between align-bottom space-x-2 mt-1">

                        <div class="w-full">

                            <x-ui.textarea
                                wire:model="prompt"
                                class="h-18 resize-none bg-base-200"
                                placeholder="{{ __('Have a question? AI might be able to help...') }}"
                                wire:keydown.enter.prevent="startCompletion"
                                autofocus
                                @toggle-ai-chat.window="setTimeout(() => $el.focus(), 250)"
                                x-trap="true"
                            ></x-ui.textarea>
                            
                        </div>
                        <x-ui.button
                            spinner="startCompletion, generateCompletion"
                            wire:click.prevent="startCompletion"
                            class="btn btn-ghost h-32"
                            icon="o-paper-airplane"
                        ></x-ui.button>

                    </div>

                    <div class="w-full mt-2">
                        <p class="text-xs text-secondary leading-tight select-none">{{ __('Advice generated by AI may contain errors. Use at your own risk. Always consult a licensed investment advisor.') }} </p>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>