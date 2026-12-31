<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\PortfolioPerformanceResource;
use App\Models\DailyChange;
use App\Models\Portfolio;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-portfolio-performance')]
#[Description('List a portfolio\'s daily performance history, newest day first: market value, cost basis, unrealized gain, realized gain and dividends earned up to each day, in the user\'s display currency. Can be narrowed to a range of dates.')]
#[IsReadOnly]
class ListPortfolioPerformanceTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'portfolio_id' => ['required', 'string'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'items_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $portfolio = Portfolio::find($validated['portfolio_id']);

        if (! $portfolio) {
            return Response::error('Portfolio not found.');
        }

        Gate::authorize('readOnly', $portfolio);

        $paginator = DailyChange::query()->portfolio($portfolio->id)
            ->withDailyPerformance()
            ->when(isset($validated['date_from']), fn ($query) => $query->whereDate('daily_change.date', '>=', $validated['date_from']))
            ->when(isset($validated['date_to']), fn ($query) => $query->whereDate('daily_change.date', '<=', $validated['date_to']))
            ->reorder()
            ->orderByDesc('daily_change.date')
            ->paginate(
                perPage: $validated['items_per_page'] ?? 15,
                page: $validated['page'] ?? 1,
            );

        return Response::text((string) json_encode([
            'data' => PortfolioPerformanceResource::collection($paginator->items())->resolve(),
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
                ->description('The ID of the portfolio.')
                ->required(),

            'date_from' => $schema->string()
                ->description('Only list days on or after this date (YYYY-MM-DD).'),

            'date_to' => $schema->string()
                ->description('Only list days on or before this date (YYYY-MM-DD).'),

            'page' => $schema->integer()
                ->description('The page number to retrieve.')
                ->default(1),

            'items_per_page' => $schema->integer()
                ->description('Number of items to return per page.')
                ->default(15),
        ];
    }
}
