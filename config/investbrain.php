<?php

declare(strict_types=1);
use App\Interfaces\MarketData\AlpacaMarketData;
use App\Interfaces\MarketData\AlphaVantageMarketData;
use App\Interfaces\MarketData\FakeMarketData;
use App\Interfaces\MarketData\FinnhubMarketData;
use App\Interfaces\MarketData\TwelveDataMarketData;
use App\Interfaces\MarketData\YahooMarketData;

return [

    'refresh' => env('MARKET_DATA_REFRESH', 30), // minutes

    'provider' => env('MARKET_DATA_PROVIDER', 'yahoo'),

    'curl_impersonate' => env('CURL_IMPERSONATE'), // browser for curl-impersonate to imitate, e.g. chrome152 (the Docker image's default); false turns it off

    'interfaces' => [
        'yahoo' => YahooMarketData::class,
        'alphavantage' => AlphaVantageMarketData::class,
        'alpaca' => AlpacaMarketData::class,
        'finnhub' => FinnhubMarketData::class,
        'twelvedata' => TwelveDataMarketData::class,
        'fake' => FakeMarketData::class,
    ],

    'version' => env('VERSION'), // set by the Docker image at build time

    'daily_change_time_of_day' => env('DAILY_CHANGE_TIME', '23:00'),

    'base_currency' => env('BASE_CURRENCY', 'USD'),

    'currency_aliases' => [
        'RMB' => ['alias_of' => 'CNY', 'label' => 'Chinese Yuan (Renminbi)', 'adjustment' => 1],
        'GBX' => ['alias_of' => 'GBP', 'label' => 'British Sterling Pence', 'adjustment' => 100],
        'ZAC' => ['alias_of' => 'ZAR', 'label' => 'South Africa Rand Cent', 'adjustment' => 100],
    ],

    'alerts' => [
        'block_private_webhooks' => (bool) env('ALERT_WEBHOOKS_BLOCK_PRIVATE', false),
        'ai_watch_limit' => (int) env('ALERT_AI_WATCH_LIMIT', 10), // refuse webhook URLs on private, loopback or link-local addresses
    ],
];
