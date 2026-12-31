<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PortfolioResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // a portfolio always comes with its transactions and holdings, and each gives its market data currency
        $this->resource->loadMissing(['transactions.market_data', 'holdings.market_data']);

        return [
            'id' => $this->id,
            'title' => $this->title,
            'notes' => $this->notes,
            'wishlist' => $this->wishlist,
            'owner' => UserResource::make($this->owner),
            'totals' => $this->resource->totals(),
            'transactions' => TransactionResource::collection($this->transactions),
            'holdings' => HoldingResource::collection($this->holdings),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
