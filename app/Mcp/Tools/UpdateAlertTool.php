<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Alert\UpdateAlert;
use App\Http\Resources\AlertResource;
use App\Models\Alert;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update-alert')]
#[Description('Change one of the authenticated user\'s alerts, or turn it on or off. Only the fields given change. Turning an alert back on, or changing what it watches, starts it fresh: it fires on the next crossing.')]
#[IsIdempotent]
class UpdateAlertTool extends Tool
{
    public function handle(Request $request, UpdateAlert $action): Response
    {
        $validated = $request->validate([
            'alert_id' => ['required', 'string'],
        ]);

        $alert = Alert::myAlerts()->find($validated['alert_id']);

        if (! $alert) {
            return Response::error('Alert not found.');
        }

        $alert = $action->handle($alert, collect($request->all())->except(['alert_id', 'type'])->all());

        return Response::text((string) json_encode(AlertResource::make($alert->load(['portfolio', 'marketData', 'user']))->resolve()));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'alert_id' => $schema->string()
                ->description('The ID of the alert to change.')
                ->required(),

            'enabled' => $schema->boolean()
                ->description('Turn the alert on (true) or off (false).'),

            ...CreateAlertTool::alertFields($schema),
        ];
    }
}
