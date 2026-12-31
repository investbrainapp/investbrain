<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PortfolioPerformanceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'date' => date_format($this->date, 'Y-m-d'),
            'currency' => $request->user()?->getCurrency() ?? auth()->user()->getCurrency(),
            'total_market_value' => $this->total_market_value,
            'total_cost_basis' => $this->total_cost_basis,
            'total_market_gain' => $this->total_market_gain,
            'realized_gain_dollars' => $this->realized_gain_dollars,
            'total_dividends_earned' => $this->total_dividends_earned,
        ];
    }
}
