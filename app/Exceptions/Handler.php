<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use League\OAuth2\Server\Exception\OAuthServerException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        // An invalid, expired or revoked bearer token on /mcp is expected input from the open internet,
        // not an error: without this, every scripted "Bearer x" logs a full stack trace
        OAuthServerException::class,
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // AI apps don't follow a redirect to the login page: they need the 401 (with its WWW-Authenticate
        // header, which starts OAuth) or 403, whatever they send as Accept
        $this->shouldRenderJsonWhen(fn ($request) => $request->is('mcp', 'oauth/token', 'oauth/register') || $request->expectsJson());
    }
}
