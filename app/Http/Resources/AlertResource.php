<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Alert;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Alert
 */
class AlertResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'description' => $this->description(),
            'symbol' => $this->symbol,
            'portfolio_id' => $this->portfolio_id,
            'metric' => $this->type === Alert::TYPE_PORTFOLIO ? $this->metric : null,
            'direction' => $this->type === Alert::TYPE_AI_WATCH ? null : $this->direction,
            'threshold' => $this->type === Alert::TYPE_AI_WATCH ? null : $this->threshold,
            'prompt' => $this->prompt,
            'check_frequency' => $this->check_frequency,
            'repeat' => $this->repeat,
            'notify_email' => $this->notify_email,
            'webhook_url' => $this->webhook_url,
            'ai_message' => $this->ai_message,
            'enabled' => $this->enabled,
            'off_reason' => $this->off_reason,
            'last_value' => $this->type === Alert::TYPE_AI_WATCH ? null : $this->last_value,
            'last_checked_at' => $this->last_checked_at,
            'last_fired_at' => $this->last_fired_at,
            'created_at' => $this->created_at,
            'recent_firings' => $this->whenLoaded('firings', fn () => $this->firings->map->only(['title', 'message', 'written_by_ai', 'value', 'fired_at'])),
        ];
    }
}
