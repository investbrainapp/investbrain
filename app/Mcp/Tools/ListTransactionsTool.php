<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Resources\TransactionResource;
use App\Models\Transaction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-transactions')]
#[Description('List the transactions belonging to the authenticated user, newest first. Can be narrowed to a portfolio, a symbol, buys or sells, or a range of dates.')]
#[IsReadOnly]
class ListTransactionsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'portfolio_id' => ['sometimes', 'string'],
            'symbol' => ['sometimes', 'string'],
            'transaction_type' => ['sometimes', Rule::in(['BUY', 'SELL'])],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'items_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = Transaction::myTransactions()
            ->with(['market_data'])
            ->when(isset($validated['portfolio_id']), fn ($query) => $query->where('transactions.portfolio_id', $validated['portfolio_id']))
            ->when(isset($validated['symbol']), fn ($query) => $query->where('transactions.symbol', strtoupper($validated['symbol'])))
            ->when(isset($validated['transaction_type']), fn ($query) => $query->where('transactions.transaction_type', $validated['transaction_type']))
            ->when(isset($validated['date_from']), fn ($query) => $query->whereDate('transactions.date', '>=', $validated['date_from']))
            ->when(isset($validated['date_to']), fn ($query) => $query->whereDate('transactions.date', '<=', $validated['date_to']))
            ->orderByDesc('transactions.date')
            ->orderByDesc('transactions.created_at')
            ->orderBy('transactions.id')
            ->paginate(
                perPage: $validated['items_per_page'] ?? 15,
                page: $validated['page'] ?? 1,
            );

        return Response::text((string) json_encode([
            'data' => TransactionResource::collection($paginator->items())->resolve(),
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
                ->description('Only list transactions in this portfolio.'),

            'symbol' => $schema->string()
                ->description('Only list transactions for this ticker symbol, e.g. AAPL.'),

            'transaction_type' => $schema->string()
                ->enum(['BUY', 'SELL'])
                ->description('Only list buys or only list sells.'),

            'date_from' => $schema->string()
                ->description('Only list transactions on or after this date (YYYY-MM-DD).'),

            'date_to' => $schema->string()
                ->description('Only list transactions on or before this date (YYYY-MM-DD).'),

            'page' => $schema->integer()
                ->description('The page number to retrieve.')
                ->default(1),

            'items_per_page' => $schema->integer()
                ->description('Number of items to return per page.')
                ->default(15),
        ];
    }
}
