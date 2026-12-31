<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\HoldingResource;
use App\Models\Holding;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-holdings')]
#[Description('List the holdings belonging to the authenticated user, ordered by symbol. Can be narrowed to a portfolio or a symbol.')]
#[IsReadOnly]
class ListHoldingsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'portfolio_id' => ['sometimes', 'string'],
            'symbol' => ['sometimes', 'string'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'items_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = Holding::myHoldings()
            ->with(['market_data'])
            ->withMarketData()
            ->withPerformance()
            ->when(isset($validated['portfolio_id']), fn ($query) => $query->where('holdings.portfolio_id', $validated['portfolio_id']))
            ->when(isset($validated['symbol']), fn ($query) => $query->where('holdings.symbol', strtoupper($validated['symbol'])))
            ->orderBy('holdings.symbol')
            ->orderBy('holdings.id')
            ->paginate(
                perPage: $validated['items_per_page'] ?? 15,
                page: $validated['page'] ?? 1,
            );

        return Response::text((string) json_encode([
            'data' => HoldingResource::collection($paginator->items())->resolve(),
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
            'portfolio_id' => $schema->string()
                ->description('Only list holdings in this portfolio.'),

            'symbol' => $schema->string()
                ->description('Only list holdings of this ticker symbol, e.g. AAPL.'),

            'page' => $schema->integer()
                ->description('The page number to retrieve.')
                ->default(1),

            'items_per_page' => $schema->integer()
                ->description('Number of items to return per page.')
                ->default(15),
        ];
    }
}
