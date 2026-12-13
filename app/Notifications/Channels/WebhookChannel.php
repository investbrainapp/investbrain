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
     * Redirects aren't followed, since a redirect could send the request somewhere the URL check never
     * saw. When private addresses are blocked, the connection is pinned to the address that was checked.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function post(string $url, array $payload): bool
    {
        // the address a host resolves to can change after the URL was saved, so check again before sending
        $addresses = WebhookUrl::addressesToConnectTo($url);

        if ($addresses === null) {
            Log::warning('Skipped an alert webhook to a blocked address.', ['url' => $url]);

            return false;
        }

        $request = Http::timeout(self::TIMEOUT)
            ->retry(2, 500, throw: false)
            ->withoutRedirecting()
            ->withUserAgent(config('app.name').' alerts')
            ->asJson();

        if ($addresses !== [] && ($pin = static::pinnedAddress($url, $addresses[0])) !== null) {
            $request = $request->withOptions(['curl' => [CURLOPT_RESOLVE => [$pin]]]);
        }

        try {
            $response = $request->post($url, $payload);
        } catch (Throwable $e) {
            Log::warning('An alert webhook failed.', ['url' => $url, 'error' => $e->getMessage()]);

            return false;
        }

        // a redirect isn't followed, so it isn't a delivery either
        if (! $response->successful()) {
            Log::warning('An alert webhook failed.', ['url' => $url, 'status' => $response->status()]);

            return false;
        }

        return true;
    }

    /**
     * The cURL resolve entry that makes the URL's host connect to the given address, e.g.
     * "hooks.example.com:443:93.184.216.34". Null when the host is already an address.
     */
    protected static function pinnedAddress(string $url, string $address): ?string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return null;
        }

        $port = parse_url($url, PHP_URL_PORT) ?? (parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80);

        return $host.':'.$port.':'.(filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '['.$address.']' : $address);
    }
}
