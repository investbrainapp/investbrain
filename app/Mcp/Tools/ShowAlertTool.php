<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\AlertResource;
use App\Models\Alert;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('show-alert')]
#[Description('Show one of the authenticated user\'s alerts, with the last few times it fired.')]
#[IsReadOnly]
class ShowAlertTool extends Tool
{
    /**
     * How many recent firings to include.
     */
    public const RECENT_FIRINGS = 5;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'alert_id' => ['required', 'string'],
        ]);

        $alert = Alert::myAlerts()
            ->with(['portfolio', 'marketData', 'user', 'firings' => fn ($query) => $query->limit(self::RECENT_FIRINGS)])
            ->find($validated['alert_id']);

        if (! $alert) {
            return Response::error('Alert not found.');
        }

        return Response::text((string) json_encode(AlertResource::make($alert)->resolve()));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'alert_id' => $schema->string()
                ->description('The ID of the alert.')
                ->required(),
        ];
    }
}
