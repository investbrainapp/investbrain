<?php

declare(strict_types=1);

namespace App\Http\ApiControllers;

use App\Http\ApiControllers\Controller as ApiController;
use App\Http\Resources\PortfolioPerformanceResource;
use App\Models\DailyChange;
use App\Models\Portfolio;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

class PortfolioPerformanceController extends ApiController
{
    public function index(Request $request, Portfolio $portfolio)
    {
        Gate::authorize('readOnly', $portfolio);

        $request->validate([
            'filter.date_from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.date_to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        $days = QueryBuilder::for(DailyChange::query()->portfolio($portfolio->id)->withDailyPerformance()->reorder(), $request)
            ->allowedFilters(
                AllowedFilter::callback('date_from', fn (Builder $query, string $date) => $query->whereDate('daily_change.date', '>=', $date)),
                AllowedFilter::callback('date_to', fn (Builder $query, string $date) => $query->whereDate('daily_change.date', '<=', $date)),
            )
            ->allowedSorts(AllowedSort::field('date', 'daily_change.date'))
            ->defaultSort(AllowedSort::field('-date', 'daily_change.date'))
            ->paginate($this->itemsPerPage($request))
            ->withQueryString();

        return PortfolioPerformanceResource::collection($days);
    }
}
