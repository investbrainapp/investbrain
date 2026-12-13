<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('mark-notifications-read')]
#[Description('Mark notifications in the authenticated user\'s notification bell as read. Pass the notification IDs, or all=true to mark every notification as read.')]
#[IsIdempotent]
class MarkNotificationsReadTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'notification_ids' => ['required_without:all', 'array', 'min:1'],
            'notification_ids.*' => ['string'],
            'all' => ['sometimes', 'boolean'],
        ]);

        $query = $request->user()->unreadNotifications();

        if (! ($validated['all'] ?? false)) {
            $query->whereIn('id', $validated['notification_ids']);
        }

        $marked = $query->update(['read_at' => now()]);

        return Response::text(trans_choice('{0} No unread notifications matched.|{1} Marked :count notification as read.|[2,*] Marked :count notifications as read.', $marked));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'notification_ids' => $schema->array()
                ->items($schema->string())
                ->description('The IDs of the notifications to mark as read.'),

            'all' => $schema->boolean()
                ->description('Mark every unread notification as read.')
                ->default(false),
        ];
    }
}
