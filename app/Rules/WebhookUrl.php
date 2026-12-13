<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An http(s) URL that alerts may post to. Private, loopback and link-local addresses are allowed
 * unless the admin turns on ALERT_WEBHOOKS_BLOCK_PRIVATE, since self-hosters often send alerts to
 * services on their own network.
 */
class WebhookUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! filter_var($value, FILTER_VALIDATE_URL) || ! in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $fail(__('Enter a full web address starting with http:// or https://.'));

            return;
        }

        if (! self::isAllowed($value)) {
            $fail(__('Webhooks to private network addresses are turned off on this server.'));
        }
    }

    /**
     * Whether the URL's host is somewhere alerts may post to.
     */
    public static function isAllowed(string $url): bool
    {
        if (! config('investbrain.alerts.block_private_webhooks')) {
            return true;
        }

        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');

        if ($host === '' || mb_strtolower($host) === 'localhost') {
            return false;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);

        if ($addresses === []) {
            return false;
        }

        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    protected static function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }
}
