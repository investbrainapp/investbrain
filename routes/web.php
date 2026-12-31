<?php

declare(strict_types=1);

use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\ConnectedAccountController;
use App\Http\Controllers\ConnectionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExportDownloadController;
use App\Http\Controllers\HoldingController;
use App\Http\Controllers\InvitedOnboardingController;
use App\Http\Controllers\PortfolioController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\UserProfileController;
use App\Http\Middleware\RemoveAbandonedSamplePortfolio;
use App\Support\Spotlight;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::middleware(['auth', 'web', RemoveAbandonedSamplePortfolio::class])->group(function () {

    Route::get('/dashboard', [DashboardController::class, 'show'])->name('dashboard');

    Route::view('/import-export', 'import-export.show')
        ->name('import-export');

    Route::get('/import-export/exports/{backupExport}', ExportDownloadController::class)
        ->name('import-export.download');

    Route::get('/portfolio/create', [PortfolioController::class, 'create'])->name('portfolio.create');
    Route::get('/portfolio/{portfolio}', [PortfolioController::class, 'show'])->name('portfolio.show');

    Route::get('/portfolio/{portfolio}/{symbol}', [HoldingController::class, 'show'])->name('holding.show');

    Route::get('/transactions', [TransactionController::class, 'index'])->name('transaction.index');

    Route::view('/alerts', 'alerts.index')->name('alerts.index');

    Route::view('/notifications', 'notifications.index')->name('notifications.index');

    Route::view('/provider-health', 'provider-health.index')
        ->middleware('can:admin')
        ->name('provider-health');

    Route::get('/spotlight', function (Request $request) {
        return app()->make(Spotlight::class)->search($request);
    })->name('spotlight');

    Route::get('/user/profile', [UserProfileController::class, 'show'])->name('profile.show');

    Route::get('/user/connections', [ConnectionController::class, 'index'])
        ->name('connections.index');

    Route::get('/user/api-tokens', [ApiTokenController::class, 'index'])
        ->name('api-tokens.index');
});

// Invited onboarding
Route::get('invite/{portfolio}/{user}', InvitedOnboardingController::class)->name('invited_onboarding')->scopeBindings();

// social login routes
Route::get('auth/verify/{connected_account}', [ConnectedAccountController::class, 'verify'])->middleware('signed')->name('oauth.verify_connected_account');

Route::get('auth/{provider}', [ConnectedAccountController::class, 'redirectToProvider'])->name('oauth.redirect');
Route::get('auth/{provider}/callback', [ConnectedAccountController::class, 'handleProviderCallback'])->name('oauth.callback');
