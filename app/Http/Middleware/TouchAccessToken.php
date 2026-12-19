<?php

namespace App\Http\Middleware;

use App\Domains\AI\Services\AiAppService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Notes when an AI app last used its connection, for "used 5 minutes ago" in Settings → AI apps.
 * Passport doesn't record it, so the access token's updated_at stands in (see AiAppService::touch()).
 */
class TouchAccessToken
{
    public function __construct(
        private readonly AiAppService $apps
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof AccessToken && is_string($id = $token->oauth_access_token_id)) {
            $this->apps->touch($id);
        }

        return $next($request);
    }
}
