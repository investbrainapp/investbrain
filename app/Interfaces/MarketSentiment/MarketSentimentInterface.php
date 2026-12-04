<?php

declare(strict_types=1);

namespace App\Interfaces\MarketSentiment;

use Illuminate\Support\Collection;

interface MarketSentimentInterface
{
    /**
     * @return Collection<string, array{buzz_score: ?float, bullish_pct: ?int, activity: ?int, activity_label: string}>
     */
    public function sentiment(string $symbol): Collection;
}
