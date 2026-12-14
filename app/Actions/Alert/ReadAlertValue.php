<?php

declare(strict_types=1);

namespace App\Actions\Alert;

use App\Models\Alert;
use App\Models\DailyChange;
use App\Models\MarketData;
use App\Models\Portfolio;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ReadAlertValue
{
    /**
     * How many days of daily changes to read when working out a portfolio's latest figures.
     */
    protected const DAYS_TO_READ = 10;

    /**
     * The value an alert watches, right now: a symbol's price, or a portfolio figure from its latest
     * daily change, in the alert's user's display currency. Null when there's nothing to read yet.
     */
    public function handle(Alert $alert): ?float
    {
        return match ($alert->type) {
            Alert::TYPE_PRICE => MarketData::find($alert->symbol)?->market_value,
            Alert::TYPE_PORTFOLIO => static::asUser($alert->user, fn () => $this->portfolioValue($alert)),
            default => null,
        };
    }

    protected function portfolioValue(Alert $alert): ?float
    {
        // the daily change query doesn't check access itself, and the portfolio can come from the browser
        if ($alert->portfolio_id && ! Gate::forUser($alert->user)->allows('readOnly', Portfolio::find($alert->portfolio_id))) {
            return null;
        }

        $query = DailyChange::query()
            ->where('daily_change.date', '>=', now()->subDays(self::DAYS_TO_READ)->startOfDay());

        $days = $alert->portfolio_id
            ? $query->portfolio($alert->portfolio_id)->withDailyPerformance()->get()
            : $query->myDailyChanges()->withoutWishlists()->withDailyPerformance()->withMultipleDailyPerformance()->get();

        $today = $days->last();

        if (! $today) {
            return null;
        }

        $marketValue = (float) $today->total_market_value;
        $costBasis = (float) $today->total_cost_basis;

        return match ($alert->metric) {
            Alert::METRIC_MARKET_VALUE => $marketValue,
            Alert::METRIC_MARKET_GAIN => $marketValue - $costBasis,
            Alert::METRIC_MARKET_GAIN_PERCENT => $costBasis > 0 ? ($marketValue - $costBasis) / $costBasis * 100 : null,
            Alert::METRIC_DAY_CHANGE_PERCENT => $this->dayChangePercent($days->slice(-2, 1)->first(), $today),
            default => null,
        };
    }

    /**
     * The change in market value since the day before, leaving out money put in or taken out by
     * buying and selling, as a percentage of the day before's value.
     */
    protected function dayChangePercent(?object $yesterday, object $today): ?float
    {
        if (! $yesterday || $yesterday === $today || (float) $yesterday->total_market_value <= 0) {
            return null;
        }

        $marketMove = ((float) $today->total_market_value - (float) $yesterday->total_market_value)
            - ((float) $today->total_cost_basis - (float) $yesterday->total_cost_basis);

        return $marketMove / (float) $yesterday->total_market_value * 100;
    }

    /**
     * Run a callback as the alert's user, so figures come out in their display currency and tools only
     * see what that user can.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function asUser(User $user, callable $callback): mixed
    {
        $previousUser = Auth::user();

        Auth::setUser($user);

        try {
            return $callback();
        } finally {
            // queue workers are long lived, so don't leak the user into the next job
            $previousUser ? Auth::setUser($previousUser) : Auth::forgetUser();
        }
    }
}
