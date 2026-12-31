<?php

declare(strict_types=1);

use App\Http\ApiControllers\DividendController;
use App\Http\ApiControllers\ExportController;
use App\Http\ApiControllers\HoldingController;
use App\Http\ApiControllers\MarketDataController;
use App\Http\ApiControllers\PortfolioController;
use App\Http\ApiControllers\PortfolioPerformanceController;
use App\Http\ApiControllers\SplitController;
use App\Http\ApiControllers\TransactionController;
use App\Http\ApiControllers\UserController;
use App\Http\Middleware\EnsurePersonalAccessToken;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:api', EnsurePersonalAccessToken::class, 'throttle:api'])->name('api.')->group(function () {

    // user
    Route::get('/me', [UserController::class, 'me'])->name('me');

    // portfolio
    Route::apiResource('/portfolio', PortfolioController::class);

    // transaction
    Route::apiResource('/transaction', TransactionController::class);

    // holding
    Route::get('/holding', [HoldingController::class, 'index'])->name('holding.index');
    Route::get('/holding/{portfolio}/{symbol}', [HoldingController::class, 'show'])->name('holding.show')->scopeBindings();
    Route::put('/holding/{portfolio}/{symbol}', [HoldingController::class, 'update'])->name('holding.update')->scopeBindings();

    // portfolio performance history
    Route::get('/portfolio/{portfolio}/performance', [PortfolioPerformanceController::class, 'index'])->name('portfolio.performance');

    // dividends received and splits of owned symbols
    Route::get('/dividend', [DividendController::class, 'index'])->name('dividend.index');
    Route::get('/split', [SplitController::class, 'index'])->name('split.index');

    // market data
    Route::get('/market-data/{symbol}', [MarketDataController::class, 'show'])->name('market-data.show');

    // backup export
    Route::post('/export', [ExportController::class, 'store'])->name('export.store');
    Route::get('/export/{backupExport}', [ExportController::class, 'show'])->name('export.show');
    Route::get('/export/{backupExport}/download', [ExportController::class, 'download'])->name('export.download');
});
