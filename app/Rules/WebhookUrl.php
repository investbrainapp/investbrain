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
     * Resolves a host name to its IP addresses; replaced in tests.
     *
     * @var (Closure(string): list<string>)|null
     */
    protected static ?Closure $resolver = null;

    /**
     * Whether the URL's host is somewhere alerts may post to.
     */
    public static function isAllowed(string $url): bool
    {
        return static::addressesToConnectTo($url) !== null;
    }

    /**
     * The checked addresses a request to the URL must connect to, so the host can't resolve somewhere
     * else between the check and the request. Null when the URL is blocked, and empty when any address
     * is fine because private addresses aren't blocked.
     *
     * @return list<string>|null
     */
    public static function addressesToConnectTo(string $url): ?array
    {
        if (! config('investbrain.alerts.block_private_webhooks')) {
            return [];
        }

        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');

        if ($host === '' || mb_strtolower($host) === 'localhost') {
            return null;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : static::resolve($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        return $addresses;
    }

    /**
     * Resolve host names with the given callback instead of DNS, or with DNS again when given null.
     *
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        static::$resolver = $resolver;
    }

    /**
     * @return list<string>
     */
    protected static function resolve(string $host): array
    {
        if (static::$resolver) {
            return (static::$resolver)($host);
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }
}
