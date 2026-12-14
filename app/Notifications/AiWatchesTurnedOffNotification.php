<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class AiWatchesTurnedOffNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $count,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array{title: string, body: string, icon: string, link: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => __('AI watches turned off'),
            'body' => trans_choice(
                'AI features were turned off on this server, so your AI watch was turned off. You can turn it back on from Alerts once AI is available again.|AI features were turned off on this server, so your :count AI watches were turned off. You can turn them back on from Alerts once AI is available again.',
                $this->count,
                ['count' => $this->count],
            ),
            'icon' => 'o-bell-slash',
            'link' => route('alerts.index'),
        ];
    }
}
