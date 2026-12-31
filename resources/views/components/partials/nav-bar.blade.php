<?php

use App\Models\DatabaseNotification;
use App\Support\VersionCheck;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;

new class extends Component
{
    /**
     * How many notifications the bell lists.
     */
    public const BELL_LIMIT = 10;

    // props

    /**
     * The component's listeners.
     *
     * @var array
     */
    protected $listeners = [
        'refresh-navigation-menu' => '$refresh',
    ];

    // methods

    /**
     * The user's latest notifications, newest first.
     *
     * @return Collection<int, DatabaseNotification>
     */
    #[Computed]
    public function recentNotifications(): Collection
    {
        return auth()->user()->notifications()->limit(self::BELL_LIMIT)->get();
    }

    #[Computed]
    public function unreadCount(): int
    {
        return auth()->user()->unreadNotifications()->count() + ($this->updateNotification ? 1 : 0);
    }

    /**
     * Mark a notification as read and follow its link, if it has one.
     */
    public function openNotification(string $notificationId): void
    {
        $notification = auth()->user()->notifications()->findOrFail($notificationId);

        $notification->markAsRead();

        if ($link = $notification->data['link'] ?? null) {
            $this->redirect($link, navigate: true);
        }
    }

    public function markAllAsRead(): void
    {
        auth()->user()->unreadNotifications()->update(['read_at' => now()]);
    }

    /**
     * @return array{icon: string, title: string, body: string, link: string}|null
     */
    #[Computed]
    public function updateNotification(): ?array
    {
        $versionCheck = app(VersionCheck::class);

        if (! $versionCheck->visibleTo(auth()->user()) || ! $versionCheck->updateAvailable()) {
            return null;
        }

        return [
            'icon' => 'o-arrow-up-circle',
            'title' => __('Update available'),
            'body' => __(':app :latest is now available.', [
                'app' => config('app.name'),
                'latest' => $versionCheck->latest(),
            ]).' '.trans_choice('{1} You are :count version behind.|[2,*] You are :count versions behind.', $versionCheck->versionsBehind()),
            'link' => VersionCheck::RELEASES_URL,
        ];
    }

}; ?>

{{-- poll so new notifications reach the bell without a page load --}}
<nav wire:poll.60s class="z-10 p-5 ml-0 md:ml-68 md:border-0 border-b border-zinc-200 dark:border-zinc-800">
    
    <div class="flex flex-wrap justify-between items-center">

        <div class="flex">
            <x-ui.button
                aria-controls="drawer-navigation"
                title="{{ __('Toggle Sidebar') }}"
                class="btn-circle btn-ghost btn-sm block md:hidden"
                icon="o-bars-3"
                @click="sideBarOpen = true"
            />

            <div class="ml-3 w-8 hidden sm:block md:hidden"> <x-ui.logo /> </div>
        </div>
    
        <div data-tour="search">
            <x-ui.button 
                @click.stop="$dispatch('toggle-spotlight')"
                class="btn-sm btn-ghost bg-base-300 flex-1 justify-start md:flex-none border-none"
            >
                <x-slot:label>
                    <span class="flex items-center text-gray-400">
                        <x-ui.icon name="o-magnifying-glass" class="mr-2" />
                        <span class=" truncate hidden sm:block">
                            @lang('Click or press :key to search', ['key' => '<kbd class="kbd kbd-sm text-gray-400" x-data x-text="/Mac|iPhone|iPad/.test(navigator.userAgent) ? \'⌘K\' : \'Ctrl K\'">Ctrl K</kbd>'])
                        </span>
                        <span class=" truncate block sm:hidden">
                            @lang('Click to search')
                        </span>
                    </span>
                </x-slot:label>
            </x-ui.button>

            <x-ui.spotlight
                search-text="{{ __('Search holdings, portfolios, or anything else...') }}"
                no-results-text="{{ __('Darn! Nothing found for that search.') }}"
            />
        </div>

        <div class="flex flex-0 items-center gap-4">

            <div data-tour="notifications">
            <x-ui.dropdown id="notifications">
                <x-slot:trigger>
                    <x-ui.button
                        title="{{ __('Notifications') }}"
                        icon="o-bell"
                        class="btn-circle btn-ghost btn-sm relative"
                    >
                        @if ($this->unreadCount > 0)
                            <span
                                aria-label="{{ trans_choice('{1} :count unread notification|[2,*] :count unread notifications', $this->unreadCount) }}"
                                class="absolute -top-1 -right-1 min-w-4 h-4 px-1 rounded-full bg-warning text-warning-content text-[10px] font-semibold leading-4 text-center"
                            >{{ $this->unreadCount > 9 ? '9+' : $this->unreadCount }}</span>
                        @endif
                    </x-ui.button>
                </x-slot:trigger>

                <div class="w-80 whitespace-normal">
                    <div class="flex items-center justify-between px-3 py-2">
                        <span class="font-semibold">{{ __('Notifications') }}</span>

                        @if ($this->recentNotifications->whereNull('read_at')->isNotEmpty())
                            <button type="button" wire:click="markAllAsRead" class="link link-hover text-xs">{{ __('Mark all read') }}</button>
                        @endif
                    </div>

                    @if ($update = $this->updateNotification)
                        <li class="my-0.5">
                            <a
                                href="{{ $update['link'] }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="flex items-start gap-3"
                            >
                                <x-ui.icon :name="$update['icon']" class="w-5 h-5 mt-0.5 shrink-0 text-warning" />
                                <span class="flex-1 min-w-0">
                                    <span class="block font-medium">{{ $update['title'] }}</span>
                                    <span class="block text-xs text-base-content/60">{{ $update['body'] }}</span>
                                </span>
                            </a>
                        </li>
                    @endif

                    @foreach ($this->recentNotifications as $notification)
                        <li class="my-0.5" wire:key="bell-{{ $notification->id }}">
                            <button
                                type="button"
                                wire:click="openNotification('{{ $notification->id }}')"
                                @class(['flex items-start gap-3 text-left', 'bg-base-200' => $notification->unread()])
                            >
                                <x-ui.icon :name="$notification->data['icon'] ?? 'o-bell'" @class(['w-5 h-5 mt-0.5 shrink-0', 'text-warning' => $notification->unread(), 'text-base-content/50' => $notification->read()]) />
                                <span class="flex-1 min-w-0">
                                    <span class="block font-medium">{{ $notification->data['title'] ?? '' }}</span>
                                    <span class="block text-xs text-base-content/60">{{ $notification->data['body'] ?? '' }}</span>
                                    <span class="block text-xs text-base-content/50 mt-0.5">{{ $notification->created_at->diffForHumans() }}</span>
                                </span>
                                @if ($notification->unread())
                                    <span class="sr-only">{{ __('Unread') }}</span>
                                    <span aria-hidden="true" class="w-2 h-2 mt-1.5 rounded-full bg-warning shrink-0"></span>
                                @endif
                            </button>
                        </li>
                    @endforeach

                    @if (! $this->updateNotification && $this->recentNotifications->isEmpty())
                        <div class="px-3 py-6 text-center text-sm text-base-content/60">{{ __('Nothing but dust and cobwebs.') }}</div>
                    @endif

                    <li class="mt-1 border-t border-base-200 pt-1">
                        <a href="{{ route('notifications.index') }}" wire:navigate class="justify-center text-sm">{{ __('View all notifications') }}</a>
                    </li>
                </div>
            </x-ui.dropdown>
            </div>

            <x-ui.button 
                title="{{ __('Documentation') }}"
                icon="o-book-open"
                class="btn-circle btn-ghost btn-sm"
                link="https://github.com/investbrainapp/investbrain/tree/main/docs"
                external
            >
            </x-ui.button>

            <x-ui.button 
                title="{{ __('We\'re open source!') }}"
                class="btn-circle btn-ghost btn-sm"
                link="https://github.com/investbrainapp/investbrain"
                external
            >
                <x-social.github-icon />
            </x-ui.button>

            <x-ui.theme-selector
                id="theme-selector"
                title="{{ __('Toggle Theme') }}" 
                class="btn-circle btn-ghost btn-sm" 
            />
        </div>
    </div>
</nav>


