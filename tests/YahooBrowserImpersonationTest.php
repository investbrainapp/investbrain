<?php

declare(strict_types=1);

namespace Tests;

use App\Interfaces\MarketData\YahooHttpClientFactory;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

class YahooBrowserImpersonationTest extends TestCase
{
    public function test_turning_impersonation_off_sends_the_user_agent_on_yahoo_requests(): void
    {
        config()->set('investbrain.curl_impersonate', false);

        $request = $this->sendYahooRequest();

        $this->assertSame(YahooHttpClientFactory::USER_AGENT, $request->getHeaderLine('User-Agent'));
    }

    public function test_naming_a_browser_without_curl_impersonate_loaded_sends_the_user_agent_on_yahoo_requests(): void
    {
        if (str_contains(curl_version()['version'], 'IMPERSONATE')) {
            $this->markTestSkipped('PHP is running with curl-impersonate loaded.');
        }

        config()->set('investbrain.curl_impersonate', 'chrome152');

        $request = $this->sendYahooRequest();

        $this->assertSame(YahooHttpClientFactory::USER_AGENT, $request->getHeaderLine('User-Agent'));
    }

    /**
     * Send a request through the Yahoo HTTP client and return the request as it went out.
     */
    private function sendYahooRequest(): RequestInterface
    {
        $sentRequest = null;
        $handler = new MockHandler([function (RequestInterface $request) use (&$sentRequest) {
            $sentRequest = $request;

            return new Response(200);
        }]);

        (new YahooHttpClientFactory($handler(...)))
            ->createHttpClient()
            ->get('https://query1.finance.yahoo.com');

        return $sentRequest;
    }
}
