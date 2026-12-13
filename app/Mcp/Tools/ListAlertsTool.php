<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\AlertResource;
use App\Models\Alert;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-alerts')]
#[Description('List the authenticated user\'s alerts: price alerts, portfolio alerts, and AI watches, newest first.')]
#[IsReadOnly]
class ListAlertsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'type' => ['sometimes', Rule::in([Alert::TYPE_PRICE, Alert::TYPE_PORTFOLIO, Alert::TYPE_AI_WATCH])],
            'enabled' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'items_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = Alert::myAlerts()
            ->with(['portfolio', 'marketData', 'user'])
            ->when(isset($validated['type']), fn ($query) => $query->ofType($validated['type']))
            ->when(isset($validated['enabled']), fn ($query) => $query->where('enabled', $validated['enabled']))
            ->latest()
            ->paginate(
                perPage: $validated['items_per_page'] ?? 15,
                page: $validated['page'] ?? 1,
            );

        return Response::text((string) json_encode([
            'data' => AlertResource::collection($paginator->items())->resolve(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()
                ->enum([Alert::TYPE_PRICE, Alert::TYPE_PORTFOLIO, Alert::TYPE_AI_WATCH])
                ->description('Only list alerts of this type.'),

            'enabled' => $schema->boolean()
                ->description('Only list alerts that are on (true) or off (false).'),

            'page' => $schema->integer()
                ->description('The page of results to return.')
                ->default(1),

            'items_per_page' => $schema->integer()
                ->description('How many alerts to return per page, up to 100.')
                ->default(15),
        ];
    }
}
