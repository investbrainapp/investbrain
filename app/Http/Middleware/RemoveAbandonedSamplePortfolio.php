<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\OnboardingTour;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RemoveAbandonedSamplePortfolio
{
    public function __construct(private readonly OnboardingTour $tour) {}

    /**
     * Removes the tour's sample portfolio when the user loads another page without finishing the tour,
     * for example after closing the tab part-way through. A sample waiting for a tour that hasn't
     * started yet is left alone.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $request->user() && ! $this->tour->shouldBeOffered($request->user())) {
            $this->tour->removeSamplePortfolio($request->user());
        }

        return $next($request);
    }
}
