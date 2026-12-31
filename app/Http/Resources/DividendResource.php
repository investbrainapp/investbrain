<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DividendResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'portfolio_id' => $this->portfolio_id,
            'symbol' => $this->symbol,
            'date' => date_format($this->date, 'Y-m-d'),
            'currency' => $this->market_data?->currency,
            'dividend_amount' => $this->dividend_amount,
            'shares_owned' => $this->shares_owned,
            'total_received' => $this->total_received,
        ];
    }
}
