<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\HoldingResource;
use App\Models\Holding;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-holdings')]
#[Description('List the holdings belonging to the authenticated user, ordered by symbol unless a sort is given. Can be narrowed to a portfolio or a symbol. Market value and gains are in each holding\'s own currency.')]
#[IsReadOnly]
class ListHoldingsTool extends Tool
{
    /**
     * @var list<string>
     */
    protected const SORTS = [
        'total_market_value', '-total_market_value',
        'market_gain_dollars', '-market_gain_dollars',
        'market_gain_percent', '-market_gain_percent',
    ];

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'portfolio_id' => ['sometimes', 'string'],
            'symbol' => ['sometimes', 'string'],
            'sort' => ['sometimes', 'string', Rule::in(self::SORTS)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'items_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = Holding::myHoldings()
            ->with(['market_data'])
            ->withMarketData()
            ->withPerformance()
            ->when(isset($validated['portfolio_id']), fn ($query) => $query->where('holdings.portfolio_id', $validated['portfolio_id']))
            ->when(isset($validated['symbol']), fn ($query) => $query->where('holdings.symbol', strtoupper($validated['symbol'])))
            ->when(isset($validated['sort']), fn ($query) => $query->orderBy(ltrim($validated['sort'], '-'), str_starts_with($validated['sort'], '-') ? 'desc' : 'asc'))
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

            'sort' => $schema->string()
                ->enum(self::SORTS)
                ->description('Order by market value or gain instead of symbol. Prefix with - for largest first, e.g. -total_market_value.'),

            'page' => $schema->integer()
                ->description('The page number to retrieve.')
                ->default(1),

            'items_per_page' => $schema->integer()
                ->description('Number of items to return per page.')
                ->default(15),
        ];
    }
}
