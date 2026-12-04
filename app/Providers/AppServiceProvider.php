<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\ApiControllers\Controller as ApiController;
use App\Interfaces\MarketData\FallbackInterface;
use App\Interfaces\MarketData\MarketDataInterface;
use App\Interfaces\MarketSentiment\MarketSentimentInterface;
use App\Livewire\Tables\HoldingsTable;
use App\Livewire\Tables\TransactionsTable;
use App\Models\User;
use App\Support\OidcProvider;
use Carbon\CarbonInterval;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\View\TablesRenderHook;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Laravel\Socialite\Facades\Socialite;
use Livewire\Livewire;
use NumberFormatter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            MarketDataInterface::class,
            FallbackInterface::class
        );

        $this->app->bind(MarketSentimentInterface::class, function ($app) {
            $provider = config('investbrain.sentiment_provider');
            $providerClass = config("investbrain.sentiment_interfaces.{$provider}");

            throw_if(blank($providerClass), \RuntimeException::class, "Provider [{$provider}] is not a valid market sentiment interface.");

            return $app->make($providerClass);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        FilamentColor::register([
            'primary' => Color::Stone,
            'gray' => Color::Zinc,
            'info' => Color::Blue,
            'success' => Color::Emerald,
            'warning' => Color::Amber,
            'danger' => Color::Red,
        ]);

        $this->moveFilterIndicatorsIntoTableToolbar();

        JsonResource::withoutWrapping();

        // escape [ ] \ < > in values put into mail Markdown, so text a user wrote (a portfolio title, a name)
        // can't become a link or image in an email sent from this instance
        Markdown::withSecuredEncoding();

        Gate::define('admin', fn (User $user): bool => (bool) $user->admin);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(ApiController::REQUESTS_PER_MINUTE)->by($request->user()?->id ?: $request->ip()));

        Passport::authorizationView('oauth.authorize');

        // tokens issued to OAuth clients (like MCP clients) are short-lived and kept fresh with refresh tokens,
        // which rotate on each use. personal access tokens are unaffected; they use personalAccessTokensExpireIn
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));

        Passport::tokensCan([
            'mcp:use' => __('View and manage your portfolios, transactions, and holdings'),
        ]);

        Socialite::extend('oidc', function (): OidcProvider {
            $config = config('services.oidc');

            return Socialite::buildProvider(OidcProvider::class, $config)
                ->setIssuer((string) $config['issuer']);
        });

        Arr::macro('skipEmptyValues', function (array $array) {

            return Arr::mapWithKeys($array, function (mixed $value, mixed $key) {
                $result = [];
                if (! empty($value)) {
                    $result[$key] = $value;
                }

                return $result;
            });
        });

        Number::macro('currencySymbol', function (?string $currency = null, ?string $locale = null) {

            $currency = $currency ?? Number::defaultCurrency();

            $locale = $locale ?? Number::defaultLocale();

            $formatter = new NumberFormatter($locale."@currency=$currency", NumberFormatter::CURRENCY);

            return $formatter->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
        });
    }

    /**
     * Render the active filter indicators on the toolbar row, beside the filter trigger, instead of in
     * Filament's separate bar below it. Both hooks are stock Filament render hooks.
     */
    protected function moveFilterIndicatorsIntoTableToolbar(): void
    {
        $tables = [HoldingsTable::class, TransactionsTable::class];

        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_GROUPING_SELECTOR_AFTER,
            fn (): View => view('components.ui.table-filter-indicators', [
                'table' => Livewire::current()->getTable(),
            ]),
            scopes: $tables,
        );

        // Filament renders its own indicator bar unless this hook outputs something non-blank.
        FilamentView::registerRenderHook(
            TablesRenderHook::FILTER_INDICATORS,
            fn (): HtmlString => new HtmlString('<!-- filter indicators are rendered in the toolbar -->'),
            scopes: $tables,
        );
    }
}
