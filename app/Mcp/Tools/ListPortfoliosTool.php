<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\PortfolioResource;
use App\Models\Portfolio;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-portfolios')]
#[Description('List the portfolios belonging to the authenticated user, ordered by title, each with its totals in the user\'s display currency, transactions and holdings.')]
#[IsReadOnly]
class ListPortfoliosTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'items_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = Portfolio::myPortfolios()
            ->with(['users', 'transactions.market_data', 'holdings.market_data'])
            ->orderBy('portfolios.title')
            ->orderBy('portfolios.id')
            ->paginate(
                perPage: $validated['items_per_page'] ?? 15,
                page: $validated['page'] ?? 1,
            );

        Portfolio::loadTotals($paginator->items());

        return Response::text((string) json_encode([
            'data' => PortfolioResource::collection($paginator->items())->resolve(),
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
            'page' => $schema->integer()
                ->description('The page number to retrieve.')
                ->default(1),

            'items_per_page' => $schema->integer()
                ->description('Number of items to return per page.')
                ->default(15),
        ];
    }
}
