<?php

namespace App\Providers;

use App\BusinessLogic\SmsParser;
use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountMatcher;
use App\Domains\AI\Mcp\Registrar;
use App\Http\Controllers\OAuth\ApproveAuthorizationController;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Currency\Services\ExchangeRates;
use Carbon\CarbonInterval;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use App\BusinessLogic\SmsTemplateDetector;
use App\BusinessLogic\SmsTransactionProcessor;
use App\Contracts\SmsParser as SmsParserContract;
use App\Contracts\SmsTemplateDetector as SmsTemplateDetectorContract;
use App\Contracts\SmsTransactionProcessor as SmsTransactionProcessorContract;
use Inertia\Inertia;
use Laravel\Mcp\Server\Registrar as McpRegistrar;
use Laravel\Sanctum\Sanctum;
use Laravel\Passport\Client;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController as PassportApproveAuthorizationController;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->bind(SmsParserContract::class, SmsParser::class);
        $this->app->bind(SmsTemplateDetectorContract::class, SmsTemplateDetector::class);
        $this->app->bind(SmsTransactionProcessorContract::class, SmsTransactionProcessor::class);

        // One per request or queue job, so a sync of many messages reads the brands (and accounts) once
        $this->app->scoped(BrandMatcher::class);
        $this->app->scoped(AccountMatcher::class);
        // Reads the accounts' currencies and each rate once per request or job
        $this->app->scoped(ExchangeRates::class);

        // AI apps sign in with OAuth (Passport) and talk to the MCP server: Hisabi's scopes in discovery,
        // and an approval that can grant fewer of them than asked ("See only")
        $this->app->singleton(McpRegistrar::class, Registrar::class);
        $this->app->bind(PassportApproveAuthorizationController::class, ApproveAuthorizationController::class);

        // Set before Passport loads its routes: AI apps sign in through the browser, never with a device code
        Passport::$deviceCodeGrantEnabled = false;

        // The glasses' Dashboard widget is fetched by the Even Realities app, which can send query
        // parameters but no headers: that route alone also takes its token from ?token=
        Sanctum::getAccessTokenFromRequestUsing(function (Request $request): ?string {
            $token = $request->bearerToken();

            if (! $token && $request->routeIs('glasses.widget') && is_string($request->query('token'))) {
                $token = $request->query('token');
            }

            return $token;
        });
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // A brand added, renamed, given new aliases or deleted is matched from the next SMS on
        Brand::saved(fn () => $this->app->make(BrandMatcher::class)->forget());
        Brand::deleted(fn () => $this->app->make(BrandMatcher::class)->forget());

        // An account added, given new numbers, or deleted is matched from the next SMS on
        Account::saved(fn () => $this->app->make(AccountMatcher::class)->forget());
        Account::deleted(fn () => $this->app->make(AccountMatcher::class)->forget());
        // ...and its transactions' base amounts read its currency from the next one on
        Account::saved(fn () => $this->app->make(ExchangeRates::class)->forgetAccounts());
        Account::deleted(fn () => $this->app->make(ExchangeRates::class)->forgetAccounts());

        // A brand made inside a rolled-back savepoint (a sync message that lost a race) no longer exists
        Event::listen(TransactionRolledBack::class, fn () => $this->app->make(BrandMatcher::class)->forget());

        // Outside production, a write naming a column that isn't fillable fails loudly instead of being dropped
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        $this->configurePassport();
    }

    /**
     * OAuth for AI apps: what a connection may do, how long its tokens last, and the approval screen.
     */
    private function configurePassport(): void
    {
        Passport::tokensCan([
            'mcp:read' => 'See your money: transactions, brands, categories, budgets and SMS',
            'mcp:write' => 'Change your money: add, edit, tidy and delete',
        ]);
        // An app that asks for no scope is offered both
        Passport::defaultScopes(Registrar::SCOPES);

        // A day's access, renewed with the refresh token until a year goes by unused
        Passport::tokensExpireIn(CarbonInterval::day());
        Passport::refreshTokensExpireIn(CarbonInterval::year());

        Passport::authorizationView(fn (array $parameters) => Inertia::render('OAuth/Authorize', [
            'client' => [
                'name' => $parameters['client']->name,
                // The name is the app's own choice; where this approval sends you back to isn't
                'host' => self::redirectHost($parameters['client'], $parameters['request']),
            ],
            'offered' => ApproveAuthorizationController::offered(array_map(fn (Scope $scope) => $scope->id, $parameters['scopes'])),
            'authToken' => $parameters['authToken'],
            // Signing in just now gave the session a new CSRF token, newer than the page's meta tag
            'csrfToken' => csrf_token(),
            'approveUrl' => route('passport.authorizations.approve'),
            'denyUrl' => route('passport.authorizations.deny'),
        ])
            ->toResponse($parameters['request'])
            // Never inside another site's frame, where Allow could be clicked without seeing what it allows
            ->withHeaders(['Content-Security-Policy' => "frame-ancestors 'none'"]));
    }

    /**
     * The host of the address this request returns to: Passport has already checked it's one the app registered,
     * and an app may register several, so it's this one that counts, not the first.
     */
    private static function redirectHost(Client $client, Request $request): string
    {
        $uri = $request->query('redirect_uri') ?: ($client->redirect_uris[0] ?? '');

        return parse_url($uri, PHP_URL_HOST) ?: $uri;
    }
}
