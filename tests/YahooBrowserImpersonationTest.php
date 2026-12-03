<?php

declare(strict_types=1);

namespace Tests;

use App\Interfaces\MarketData\YahooMarketData;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Scheb\YahooFinanceApi\HttpClient\GuzzleHttpClientFactory;

class YahooBrowserImpersonationTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('CURL_IMPERSONATE');

        parent::tearDown();
    }

    public function test_turning_impersonation_off_keeps_the_user_agent_on_yahoo_requests(): void
    {
        putenv('CURL_IMPERSONATE=false');
        config()->set('investbrain.curl_impersonate', false);

        new YahooMarketData;

        $this->assertSame('investbrain-test', $this->userAgentSentByYahooClient());
    }

    public function test_naming_a_browser_without_curl_impersonate_loaded_keeps_the_user_agent_on_yahoo_requests(): void
    {
        if (str_contains(curl_version()['version'], 'IMPERSONATE')) {
            $this->markTestSkipped('PHP is running with curl-impersonate loaded.');
        }

        putenv('CURL_IMPERSONATE=chrome152');
        config()->set('investbrain.curl_impersonate', 'chrome152');

        new YahooMarketData;

        $this->assertSame('investbrain-test', $this->userAgentSentByYahooClient());
    }

    /**
     * Send a request through the Yahoo library's HTTP client and return the User-Agent it sent.
     */
    private function userAgentSentByYahooClient(): string
    {
        $sentRequest = null;
        $handler = HandlerStack::create(new MockHandler([function (RequestInterface $request) use (&$sentRequest) {
            $sentRequest = $request;

            return new Response(200);
        }]));

        (new GuzzleHttpClientFactory(['handler' => $handler, 'headers' => ['User-Agent' => 'investbrain-test']]))
            ->createHttpClient()
            ->get('https://query1.finance.yahoo.com');

        return $sentRequest->getHeaderLine('User-Agent');
    }
}
