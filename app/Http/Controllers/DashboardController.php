<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Holding;
use App\Support\OnboardingTour;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * Display the specified resource.
     */
    public function show(Request $request, OnboardingTour $tour)
    {
        // new users are offered the tour once; it then runs here after they choose to start it
        $tourIsRunning = $request->session()->has(OnboardingTour::SESSION_KEY);
        $offerTour = $tour->shouldBeOffered($request->user());

        if ($offerTour) {
            $tour->markAsSeen($request->user());
        }

        // the top performers list shows each holding's market data and portfolio
        $user = $request->user()->load(['portfolios', 'holdings.market_data', 'holdings.portfolio']);

        // the recent activity card only shows the latest five
        $recentTransactions = $user->transactions()
            ->with(['market_data', 'portfolio'])
            ->orderByDesc('transactions.date')
            ->orderByDesc('transactions.created_at')
            ->limit(5)
            ->get();

        // get portfolio metrics
        $metrics = cache()->tags(['metrics-'.$user->id])->remember(
            'dashboard-metrics-'.$user->id,
            10,
            function () {
                return Holding::query()
                    ->myHoldings()
                    ->withoutWishlists()
                    ->getPortfolioMetrics();
            }
        );

        return view('dashboard', compact('user', 'metrics', 'recentTransactions', 'offerTour', 'tourIsRunning'));
    }
}
