<?php

namespace App\Domains\AI\Mcp;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Mcp\Server\Registrar as McpRegistrar;

/**
 * laravel/mcp's routes, advertising Hisabi's own scopes in the OAuth discovery documents
 * instead of its single `mcp:use`, so an AI app asks for what the approval screen offers.
 */
class Registrar extends McpRegistrar
{
    public const SCOPES = ['mcp:read', 'mcp:write'];

    public function oauthRoutes(string $oauthPrefix = 'oauth', bool $registration = true): void
    {
        parent::oauthRoutes($oauthPrefix, $registration);

        // The discovery routes again, replacing laravel/mcp's: a cached route (install.sh caches them) brings its
        // closure back in the class it was written in, so theirs would answer with laravel/mcp's scopes, not these
        Router::get('/.well-known/oauth-protected-resource', static fn () => response()->json(self::protectedResourceMetadata('')))
            ->name('mcp.oauth.protected-resource');

        Router::get('/.well-known/oauth-authorization-server', static fn () => response()->json(self::authorizationServerMetadata($oauthPrefix)))
            ->name('mcp.oauth.authorization-server');

        Router::get('/.well-known/oauth-protected-resource/{path}', static function (Route $route) {
            $path = $route->parameter('path');

            return response()->json(self::protectedResourceMetadata(is_string($path) ? $path : ''));
        })
            ->where('path', '.*')
            ->name('mcp.oauth.protected-resource.nested');

        Router::get('/.well-known/oauth-authorization-server/{path}', static fn () => response()->json(self::authorizationServerMetadata($oauthPrefix)))
            ->where('path', '.*')
            ->name('mcp.oauth.authorization-server.nested');

        if ($registration) {
            // Registration again, replacing laravel/mcp's: a client registers with no account at all, so on top
            // of routes/ai.php's 20-a-minute (left for discovery), cap it per IP or a script fills the disk
            Router::post("{$oauthPrefix}/register", OAuthRegisterController::class)
                ->name('mcp.oauth.register')
                ->middleware('throttle:mcp-register');
        }
    }

    protected static function authorizationServerMetadata(string $oauthPrefix): array
    {
        return [...parent::authorizationServerMetadata($oauthPrefix), 'scopes_supported' => self::SCOPES];
    }

    protected static function protectedResourceMetadata(string $path): array
    {
        return [...parent::protectedResourceMetadata($path), 'scopes_supported' => self::SCOPES];
    }
}
