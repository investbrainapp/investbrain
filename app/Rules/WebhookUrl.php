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
    /**
     * IPv4 ranges that aren't on the public internet, or that a webhook has no business reaching.
     * PHP's own private and reserved flags miss some of these, such as 100.64.0.0/10 and 198.18.0.0/15.
     *
     * @var list<string>
     */
    public const array BLOCKED_IPV4_RANGES = [
        '0.0.0.0/8',          // "this network"
        '10.0.0.0/8',         // private
        '100.64.0.0/10',      // carrier-grade NAT, Tailscale, Alibaba Cloud metadata
        '127.0.0.0/8',        // loopback
        '169.254.0.0/16',     // link-local, cloud metadata
        '172.16.0.0/12',      // private
        '192.0.0.0/24',       // IETF protocol assignments
        '192.0.2.0/24',       // documentation
        '192.88.99.0/24',     // 6to4 relay anycast
        '192.168.0.0/16',     // private
        '198.18.0.0/15',      // benchmarking
        '198.51.100.0/24',    // documentation
        '203.0.113.0/24',     // documentation
        '224.0.0.0/4',        // multicast
        '240.0.0.0/4',        // reserved and broadcast
    ];

    /**
     * IPv6 ranges that aren't on the public internet, or that carry an IPv4 address a request could
     * be routed to (IPv4-mapped, IPv4-compatible, NAT64, 6to4 and Teredo).
     *
     * @var list<string>
     */
    public const array BLOCKED_IPV6_RANGES = [
        '::/8',               // unspecified, loopback, IPv4-mapped and IPv4-compatible
        '64:ff9b::/96',       // NAT64
        '64:ff9b:1::/48',     // local-use NAT64
        '100::/64',           // discard
        '2001::/23',          // IETF protocol assignments, including Teredo
        '2001:db8::/32',      // documentation
        '2002::/16',          // 6to4
        '3fff::/20',          // documentation
        '5f00::/16',          // segment routing
        'fc00::/7',           // unique local
        'fe80::/10',          // link-local
        'fec0::/10',          // site-local
        'ff00::/8',           // multicast
    ];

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

        $name = rtrim(mb_strtolower($host), '.');

        if ($name === '' || $name === 'localhost' || str_ends_with($name, '.localhost')) {
            return null;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : static::resolve($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (! self::isPublicAddress($address)) {
                return null;
            }
        }

        return $addresses;
    }

    /**
     * Whether an IP address is a public one, outside every blocked range.
     */
    public static function isPublicAddress(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false || ! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        $ranges = strlen($packed) === 4 ? self::BLOCKED_IPV4_RANGES : self::BLOCKED_IPV6_RANGES;

        foreach ($ranges as $range) {
            if (self::inRange($packed, $range)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a packed address is in a CIDR range of the same IP version.
     */
    protected static function inRange(string $packed, string $range): bool
    {
        [$network, $bits] = explode('/', $range);
        $network = (string) inet_pton($network);

        if (strlen($network) !== strlen($packed)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);

        if (substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        $remainder = $bits % 8;

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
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
