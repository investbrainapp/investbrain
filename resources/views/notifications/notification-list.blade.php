<?php

use Livewire\Volt\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    /**
     * How many notifications each page lists.
     */
    public const PER_PAGE = 20;

    // methods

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

        $this->dispatch('refresh-navigation-menu');
    }

    public function with(): array
    {
        return [
            'notifications' => auth()->user()->notifications()->paginate(self::PER_PAGE),
            'hasUnread' => auth()->user()->unreadNotifications()->exists(),
        ];
    }
}; ?>

<div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
    <x-ui.toolbar title="{{ __('Notifications') }}">
        <x-ui.flex-spacer />

        @if ($hasUnread)
            <x-ui.button wire:click="markAllAsRead" class="btn-sm btn-outline" label="{{ __('Mark all read') }}" />
        @endif
    </x-ui.toolbar>

    <x-ui.card>
        @forelse ($notifications as $notification)
            <button
                type="button"
                wire:key="notification-{{ $notification->id }}"
                wire:click="openNotification('{{ $notification->id }}')"
                @class([
                    'w-full flex items-start gap-3 text-left p-3 rounded-lg hover:bg-base-200 cursor-pointer',
                    'bg-base-200/60' => $notification->unread(),
                ])
            >
                <x-ui.icon :name="$notification->data['icon'] ?? 'o-bell'" @class(['w-5 h-5 mt-0.5 shrink-0', 'text-warning' => $notification->unread(), 'text-base-content/50' => $notification->read()]) />
                <span class="flex-1 min-w-0">
                    <span class="block font-medium">{{ $notification->data['title'] ?? '' }}</span>
                    <span class="block text-sm text-base-content/70">{{ $notification->data['body'] ?? '' }}</span>
                    <span class="block text-xs text-base-content/50 mt-1">{{ $notification->created_at->diffForHumans() }}</span>
                </span>
                @if ($notification->unread())
                    <span class="sr-only">{{ __('Unread') }}</span>
                    <span aria-hidden="true" class="w-2 h-2 mt-2 rounded-full bg-warning shrink-0"></span>
                @endif
            </button>
        @empty
            <div class="py-10 text-center text-base-content/60">{{ __('Nothing but dust and cobwebs.') }}</div>
        @endforelse

        <div class="mt-4">
            {{ $notifications->links() }}
        </div>
    </x-ui.card>
</div>
