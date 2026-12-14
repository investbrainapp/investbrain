<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Alert\DeleteAlert;
use App\Models\Alert;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('delete-alert')]
#[Description('Permanently delete one of the authenticated user\'s alerts and its history. To stop it for now, turn it off with update-alert instead.')]
#[IsDestructive]
#[IsIdempotent]
class DeleteAlertTool extends Tool
{
    public function handle(Request $request, DeleteAlert $action): Response
    {
        $validated = $request->validate([
            'alert_id' => ['required', 'string'],
        ]);

        $alert = Alert::myAlerts()->find($validated['alert_id']);

        if (! $alert) {
            return Response::error('Alert not found.');
        }

        $action->handle($alert);

        return Response::text('Alert deleted.');
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'alert_id' => $schema->string()
                ->description('The ID of the alert to delete.')
                ->required(),
        ];
    }
}
