<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Alert\EvaluateAlert;
use App\Models\Alert;
use App\Models\MarketData;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Checks every enabled price alert on a symbol against its latest price. Runs after a price changes;
 * while one is waiting for a symbol, dispatching another does nothing.
 */
class EvaluatePriceAlertsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * How long a waiting check blocks another from being queued, in case it's never processed.
     *
     * @var int
     */
    public $uniqueFor = 600;

    public function __construct(
        public string $symbol
    ) {}

    public function uniqueId(): string
    {
        return $this->symbol;
    }

    public function handle(EvaluateAlert $evaluateAlert): void
    {
        $price = MarketData::find($this->symbol)?->market_value;

        if ($price === null) {
            return;
        }

        Alert::enabled()
            ->ofType(Alert::TYPE_PRICE)
            ->where('symbol', $this->symbol)
            ->with(['user', 'marketData'])
            ->each(fn (Alert $alert) => $evaluateAlert->handle($alert, $price));
    }
}
