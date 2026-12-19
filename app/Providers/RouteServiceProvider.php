<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip());
        });

        // Asking Claude on the kiosk costs money on every call (a question is a transcription and an answer)
        RateLimiter::for('kiosk-ask', function (Request $request) {
            $key = optional($request->user())->id ?: $request->ip();

            return [
                Limit::perMinute(20)->by("minute:{$key}"),
                Limit::perDay(300)->by("day:{$key}"),
            ];
        });

        // An AI app over MCP, per connection: plenty for a conversation, not for a runaway loop
        RateLimiter::for('mcp', function (Request $request) {
            $connection = $request->user()?->currentAccessToken()?->oauth_client_id;

            return Limit::perMinute(120)->by($connection ? "client:{$connection}" : ($request->user()?->getAuthIdentifier() ?: $request->ip()));
        });

        // OAuth client registration is open to anyone with no account: cap it per IP so a script can't
        // grow oauth_clients forever
        RateLimiter::for('mcp-register', function (Request $request) {
            return [
                Limit::perMinute(5)->by('min:'.$request->ip()),
                Limit::perDay(20)->by('day:'.$request->ip()),
            ];
        });
    }
}
