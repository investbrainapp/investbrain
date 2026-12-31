<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\DividendResource;
use App\Models\Dividend;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-dividends')]
#[Description('List the dividends the authenticated user\'s portfolios received, newest first: one entry per portfolio, symbol and payment date, with the shares owned that day and the amount received in the symbol\'s currency. Can be narrowed to a portfolio, a symbol, or a range of dates.')]
#[IsReadOnly]
class ListDividendsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'portfolio_id' => ['sometimes', 'string'],
            'symbol' => ['sometimes', 'string'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'items_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = Dividend::myDividends()
            ->with(['market_data'])
            ->when(isset($validated['portfolio_id']), fn ($query) => $query->where('transactions.portfolio_id', $validated['portfolio_id']))
            ->when(isset($validated['symbol']), fn ($query) => $query->where('dividends.symbol', strtoupper($validated['symbol'])))
            ->when(isset($validated['date_from']), fn ($query) => $query->whereDate('dividends.date', '>=', $validated['date_from']))
            ->when(isset($validated['date_to']), fn ($query) => $query->whereDate('dividends.date', '<=', $validated['date_to']))
            ->orderByDesc('dividends.date')
            ->orderBy('dividends.symbol')
            ->orderBy('transactions.portfolio_id')
            ->paginate(
                perPage: $validated['items_per_page'] ?? 15,
                page: $validated['page'] ?? 1,
            );

        return Response::text((string) json_encode([
            'data' => DividendResource::collection($paginator->items())->resolve(),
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
                ->description('Only list dividends for this portfolio.'),

            'symbol' => $schema->string()
                ->description('Only list dividends for this ticker symbol, e.g. AAPL.'),

            'date_from' => $schema->string()
                ->description('Only list dividends on or after this date (YYYY-MM-DD).'),

            'date_to' => $schema->string()
                ->description('Only list dividends on or before this date (YYYY-MM-DD).'),

            'page' => $schema->integer()
                ->description('The page number to retrieve.')
                ->default(1),

            'items_per_page' => $schema->integer()
                ->description('Number of items to return per page.')
                ->default(15),
        ];
    }
}
