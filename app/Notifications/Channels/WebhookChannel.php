<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Rules\WebhookUrl;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Posts a notification as JSON to a URL. The notification provides toWebhook() for the body and
 * webhookUrl() for where to send it.
 */
class WebhookChannel
{
    /**
     * Seconds to wait for the receiving server.
     */
    public const TIMEOUT = 5;

    public function send(object $notifiable, Notification $notification): void
    {
        $url = $notification->webhookUrl();

        if ($url) {
            static::post($url, $notification->toWebhook($notifiable));
        }
    }

    /**
     * Post a JSON body to a webhook URL. Failures are logged, not thrown, so a receiving server that's
     * down doesn't stop the bell or the email.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function post(string $url, array $payload): bool
    {
        // the address a host resolves to can change after the URL was saved, so check again before sending
        if (! WebhookUrl::isAllowed($url)) {
            Log::warning('Skipped an alert webhook to a blocked address.', ['url' => $url]);

            return false;
        }

        try {
            Http::timeout(self::TIMEOUT)
                ->retry(2, 500, throw: false)
                ->withUserAgent(config('app.name').' alerts')
                ->asJson()
                ->post($url, $payload)
                ->throw();

            return true;
        } catch (Throwable $e) {
            Log::warning('An alert webhook failed.', ['url' => $url, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
