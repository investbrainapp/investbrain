<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\SplitResource;
use App\Models\Split;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-splits')]
#[Description('List the stock splits of symbols the authenticated user already owned when the split happened, newest first. Each split gives new_shares for every old_shares: 10 and 1 is a 10-for-1 split, 1 and 10 is a 1-for-10 reverse split. Can be narrowed to a portfolio, a symbol, or a range of dates.')]
#[IsReadOnly]
class ListSplitsTool extends Tool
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

        $paginator = Split::mySplits($validated['portfolio_id'] ?? null)
            ->when(isset($validated['symbol']), fn ($query) => $query->where('splits.symbol', strtoupper($validated['symbol'])))
            ->when(isset($validated['date_from']), fn ($query) => $query->whereDate('splits.date', '>=', $validated['date_from']))
            ->when(isset($validated['date_to']), fn ($query) => $query->whereDate('splits.date', '<=', $validated['date_to']))
            ->orderByDesc('splits.date')
            ->orderBy('splits.symbol')
            ->paginate(
                perPage: $validated['items_per_page'] ?? 15,
                page: $validated['page'] ?? 1,
            );

        return Response::text((string) json_encode([
            'data' => SplitResource::collection($paginator->items())->resolve(),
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
                ->description('Only list splits for this portfolio.'),

            'symbol' => $schema->string()
                ->description('Only list splits for this ticker symbol, e.g. AAPL.'),

            'date_from' => $schema->string()
                ->description('Only list splits on or after this date (YYYY-MM-DD).'),

            'date_to' => $schema->string()
                ->description('Only list splits on or before this date (YYYY-MM-DD).'),

            'page' => $schema->integer()
                ->description('The page number to retrieve.')
                ->default(1),

            'items_per_page' => $schema->integer()
                ->description('Number of items to return per page.')
                ->default(15),
        ];
    }
}
