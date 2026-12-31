<?php

declare(strict_types=1);

namespace App\Http\ApiControllers;

use App\Http\ApiControllers\Controller as ApiController;
use App\Http\Resources\SplitResource;
use App\Models\Split;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

class SplitController extends ApiController
{
    public function index(Request $request)
    {
        $request->validate([
            'filter.portfolio_id' => ['sometimes', 'string'],
            'filter.date_from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.date_to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        $splits = QueryBuilder::for(Split::mySplits(), $request)
            ->allowedFilters(
                AllowedFilter::exact('symbol', 'splits.symbol', false),
                AllowedFilter::callback('portfolio_id', fn (Builder $query, string $portfolioId) => $query->mySplits($portfolioId)),
                AllowedFilter::callback('date_from', fn (Builder $query, string $date) => $query->whereDate('splits.date', '>=', $date)),
                AllowedFilter::callback('date_to', fn (Builder $query, string $date) => $query->whereDate('splits.date', '<=', $date)),
            )
            ->allowedSorts('date', 'symbol')
            ->defaultSort(AllowedSort::field('-date'))
            ->orderBy('splits.symbol')
            ->paginate($this->itemsPerPage($request))
            ->withQueryString();

        return SplitResource::collection($splits);
    }
}
