<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\NotificationResource;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-notifications')]
#[Description('List the notifications in the authenticated user\'s notification bell, newest first, such as triggered alerts and import results.')]
#[IsReadOnly]
class ListNotificationsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'unread_only' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'items_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ($validated['unread_only'] ?? false)
            ? $request->user()->unreadNotifications()
            : $request->user()->notifications();

        $paginator = $query->paginate(
            perPage: $validated['items_per_page'] ?? 15,
            page: $validated['page'] ?? 1,
        );

        return Response::text((string) json_encode([
            'data' => NotificationResource::collection($paginator->items())->resolve(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'unread_total' => $request->user()->unreadNotifications()->count(),
            ],
        ]));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'unread_only' => $schema->boolean()
                ->description('Only list notifications that have not been read.')
                ->default(false),

            'page' => $schema->integer()
                ->description('The page number to retrieve.')
                ->default(1),

            'items_per_page' => $schema->integer()
                ->description('Number of items to return per page.')
                ->default(15),
        ];
    }
}
