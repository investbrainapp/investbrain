<?php

declare(strict_types=1);

namespace App\Interfaces\MarketData;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Scheb\YahooFinanceApi\HttpClient\HttpClientFactoryInterface;

/**
 * Builds the HTTP client for Yahoo Finance requests, matched to curl-impersonate when it imitates a browser.
 */
class YahooHttpClientFactory implements HttpClientFactoryInterface
{
    public const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/116.0.0.0 Safari/537.36';

    /**
     * @param  Closure|null  $handler  Guzzle handler to send requests with, instead of choosing one (curl) automatically
     */
    public function __construct(private readonly ?Closure $handler = null) {}

    public function createHttpClient(): ClientInterface
    {
        $handlerStack = HandlerStack::create($this->handler);

        if (! $this->isImpersonatingBrowser()) {
            return new Client(['handler' => $handlerStack, 'headers' => ['User-Agent' => self::USER_AGENT]]);
        }

        // curl-impersonate sends the browser's own User-Agent, so drop Guzzle's default one. Guzzle also pins HTTP/1.1
        // by default, which a real browser never offers, so ask for HTTP/2 to keep the TLS fingerprint intact.
        $handlerStack->push(Middleware::mapRequest(fn (RequestInterface $request) => $request->withoutHeader('User-Agent')));

        return new Client(['handler' => $handlerStack, 'version' => 2.0]);
    }

    /**
     * Whether investbrain.curl_impersonate names a browser and PHP's curl is curl-impersonate, which imitates it.
     */
    public function isImpersonatingBrowser(): bool
    {
        $browser = config('investbrain.curl_impersonate');

        if (! is_string($browser) || in_array(strtolower(trim($browser)), ['', 'false', '0', 'off', 'no'], true)) {
            return false;
        }

        return str_contains(curl_version()['version'], 'IMPERSONATE');
    }
}
