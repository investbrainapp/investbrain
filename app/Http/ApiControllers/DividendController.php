<?php

declare(strict_types=1);

namespace App\Http\ApiControllers;

use App\Http\ApiControllers\Controller as ApiController;
use App\Http\Resources\DividendResource;
use App\Models\Dividend;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

class DividendController extends ApiController
{
    public function index(Request $request)
    {
        $request->validate([
            'filter.date_from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.date_to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        $dividends = QueryBuilder::for(Dividend::myDividends()->with(['market_data']), $request)
            ->allowedFilters(
                AllowedFilter::exact('symbol', 'dividends.symbol', false),
                AllowedFilter::exact('portfolio_id', 'transactions.portfolio_id', false),
                AllowedFilter::callback('date_from', fn (Builder $query, string $date) => $query->whereDate('dividends.date', '>=', $date)),
                AllowedFilter::callback('date_to', fn (Builder $query, string $date) => $query->whereDate('dividends.date', '<=', $date)),
            )
            ->allowedSorts(AllowedSort::field('date', 'dividends.date'), AllowedSort::field('symbol', 'dividends.symbol'), 'total_received')
            ->defaultSort(AllowedSort::field('-date', 'dividends.date'))
            ->orderBy('dividends.symbol')
            ->orderBy('transactions.portfolio_id')
            ->paginate($this->itemsPerPage($request))
            ->withQueryString();

        return DividendResource::collection($dividends);
    }
}
