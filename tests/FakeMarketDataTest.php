<?php

declare(strict_types=1);

namespace Tests;

use App\Interfaces\MarketData\FakeMarketData;

class FakeMarketDataTest extends TestCase
{
    public function test_history_over_a_weekend_returns_no_days(): void
    {
        $this->travelTo('2026-12-13 12:00:00'); // a Sunday

        $history = (new FakeMarketData)->history('AAPL', now()->subDay(), now());

        $this->assertCount(0, $history);
    }
}
