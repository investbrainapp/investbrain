<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ImportSucceededNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct() {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->greeting('Woot! 🎉')
            ->subject('Your Investbrain import was successful!')
            ->line('Just a heads up that your Investbrain import succeeded! Your portfolios, transactions, and daily changes are now available in your account.')
            ->action('Get Started', route('dashboard'));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array{title: string, body: string, icon: string, link: string|null}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => __('Import finished'),
            'body' => __('Your portfolios, transactions and daily changes are now available.'),
            'icon' => 'o-arrow-down-tray',
            'link' => route('import-export'),
        ];
    }
}
