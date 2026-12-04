<?php

declare(strict_types=1);

namespace Tests;

use App\Interfaces\MarketSentiment\AdanosMarketSentiment;
use App\Interfaces\MarketSentiment\MarketSentimentInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class AdanosMarketSentimentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-08-24 12:00:00 UTC');
        config()->set('adanos.key', 'test-key');
        config()->set('investbrain.sentiment_provider', 'adanos');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_normalizes_available_sentiment_sources(): void
    {
        Http::fake([
            '*/reddit/*' => Http::response(['stocks' => [[
                'ticker' => 'AAPL',
                'buzz_score' => 72.4,
                'bullish_pct' => 61,
                'mentions' => 120,
            ]]]),
            '*/x/*' => Http::response([], 503),
            '*/news/*' => Http::response(['stocks' => [[
                'ticker' => 'AAPL',
                'buzz_score' => 48,
                'bullish_pct' => 54,
                'mentions' => 37,
            ]]]),
            '*/polymarket/*' => Http::response(['stocks' => [[
                'ticker' => 'AAPL',
                'buzz_score' => 31.2,
                'bullish_pct' => 58,
                'trade_count' => 512,
            ]]]),
        ]);

        $sentiment = app(MarketSentimentInterface::class)->sentiment('aapl');

        $this->assertSame(['reddit', 'news', 'polymarket'], $sentiment->keys()->all());
        $this->assertSame(72.4, $sentiment['reddit']['buzz_score']);
        $this->assertSame(120, $sentiment['reddit']['activity']);
        $this->assertSame('trades', $sentiment['polymarket']['activity_label']);

        Http::assertSentCount(4);
        foreach (['reddit', 'x', 'news', 'polymarket'] as $source) {
            Http::assertSent(fn ($request) => str_starts_with($request->url(), "https://api.adanos.com/{$source}/stocks/v1/compare?")
                && $request->hasHeader('X-API-Key', 'test-key')
                && $request['tickers'] === 'AAPL'
                && $request['from'] === '2026-08-18'
                && $request['to'] === '2026-08-24'
                && ! isset($request['days']));
        }
    }

    public function test_it_keeps_healthy_sources_when_one_connection_fails(): void
    {
        Http::fake([
            '*/x/*' => Http::failedConnection(),
            '*' => Http::response(['stocks' => [[
                'ticker' => 'AAPL', 'buzz_score' => 72.4, 'bullish_pct' => 61,
                'mentions' => 120, 'trade_count' => 512,
            ]]]),
        ]);

        $sentiment = app(MarketSentimentInterface::class)->sentiment('AAPL');

        $this->assertSame(['reddit', 'news', 'polymarket'], $sentiment->keys()->all());
        $this->assertSame(120, $sentiment['reddit']['activity']);
        $this->assertSame(512, $sentiment['polymarket']['activity']);
    }

    public function test_it_preserves_missing_metrics_and_real_zeroes(): void
    {
        Http::fake([
            '*/reddit/*' => Http::response(['stocks' => [[
                'ticker' => 'AAPL', 'buzz_score' => null, 'bullish_pct' => null, 'mentions' => 4,
            ]]]),
            '*/news/*' => Http::response(['stocks' => [[
                'ticker' => 'AAPL', 'buzz_score' => 0, 'bullish_pct' => 0, 'mentions' => 0,
            ]]]),
            '*/polymarket/*' => Http::response(['stocks' => [['ticker' => 'AAPL']]]),
            '*' => Http::response([], 503),
        ]);

        $sentiment = app(MarketSentimentInterface::class)->sentiment('AAPL');

        $this->assertSame([
            'buzz_score' => null, 'bullish_pct' => null, 'activity' => 4, 'activity_label' => 'mentions',
        ], $sentiment['reddit']);
        $this->assertSame([
            'buzz_score' => 0.0, 'bullish_pct' => 0, 'activity' => 0, 'activity_label' => 'mentions',
        ], $sentiment['news']);
        $this->assertSame([
            'buzz_score' => null, 'bullish_pct' => null, 'activity' => null, 'activity_label' => 'trades',
        ], $sentiment['polymarket']);
    }

    public function test_it_requires_a_key_before_requesting_data(): void
    {
        config()->set('adanos.key', null);
        Http::fake();

        $this->expectException(RuntimeException::class);

        try {
            app(MarketSentimentInterface::class)->sentiment('AAPL');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_it_reuses_the_cached_result(): void
    {
        Http::fake(['*' => Http::response(['stocks' => [['ticker' => 'AAPL']]])]);

        $provider = app(AdanosMarketSentiment::class);
        $provider->sentiment('AAPL');
        $provider->sentiment('AAPL');

        Http::assertSentCount(4);
    }

    public function test_it_keeps_seven_utc_days_when_the_clock_advances_past_midnight(): void
    {
        $clock = Carbon::parse('2026-08-24 23:59:58 UTC');
        Carbon::setTestNow(function () use ($clock): Carbon {
            $instant = $clock->copy();
            $clock->addSecond();

            return $instant;
        });
        Http::fake(['https://api.adanos.com/*/stocks/v1/compare*' => Http::response([
            'stocks' => [['ticker' => 'AAPL', 'buzz_score' => 1, 'bullish_pct' => 0, 'mentions' => 1, 'trade_count' => 1]],
        ])]);

        app(MarketSentimentInterface::class)->sentiment('AAPL');

        Http::assertSentCount(4);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('2026-08-18', $request['from']);
            $this->assertSame('2026-08-24', $request['to']);
        }
    }

    public function test_it_fails_when_no_source_returns_sentiment(): void
    {
        Http::fake(['*' => Http::response([], 503)]);

        $this->expectException(RuntimeException::class);

        app(AdanosMarketSentiment::class)->sentiment('AAPL');
    }

    public function test_it_rejects_invalid_symbols_before_requesting_data(): void
    {
        Http::fake();
        $rejected = false;

        try {
            app(AdanosMarketSentiment::class)->sentiment('AAPL,MSFT');
        } catch (InvalidArgumentException) {
            $rejected = true;
        }

        $this->assertTrue($rejected);
        Http::assertNothingSent();
    }
}
