<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Alert;
use App\Models\AlertFiring;
use App\Notifications\Channels\WebhookChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AlertTriggeredNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Alert $alert,
        public AlertFiring $firing,
    ) {}

    /**
     * The bell always, plus email and a webhook when the alert asks for them.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return array_values(array_filter([
            'database',
            $this->alert->notify_email ? 'mail' : null,
            $this->alert->webhook_url ? WebhookChannel::class : null,
        ]));
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->firing->title)
            ->line($this->firing->message)
            ->action(__('View your alerts'), route('alerts.index'));
    }

    /**
     * @return array{title: string, body: string, icon: string, link: string|null, alert_id: string, written_by_ai: bool}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->firing->title,
            'body' => $this->firing->message,
            'icon' => 'o-bell-alert',
            'link' => route('alerts.index'),
            'alert_id' => $this->alert->id,
            'written_by_ai' => $this->firing->written_by_ai,
        ];
    }

    /**
     * The JSON body posted to the alert's webhook.
     *
     * @return array<string, mixed>
     */
    public function toWebhook(object $notifiable): array
    {
        return [
            'event' => $this->alert->type.'.triggered',
            'alert_id' => $this->alert->id,
            'title' => $this->firing->title,
            'message' => $this->firing->message,
            'written_by_ai' => $this->firing->written_by_ai,
            'value' => $this->firing->value,
            'threshold' => $this->alert->threshold,
            'url' => route('alerts.index'),
            'fired_at' => $this->firing->fired_at->toIso8601String(),
        ];
    }

    public function webhookUrl(): ?string
    {
        return $this->alert->webhook_url;
    }
}
