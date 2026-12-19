<?php

use App\Domains\AI\Mcp\HisabiServer;
use App\Http\Middleware\TouchAccessToken;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Middleware\CheckTokenForAnyScope;

// OAuth discovery and client registration, so an AI app connects with only the address
Route::middleware('throttle:20,1')->group(fn () => Mcp::oauthRoutes());

// The MCP server for AI apps: a Passport token with Hisabi's scopes (mcp:use alone isn't enough),
// noting when each connection was last used for Settings → AI apps
Mcp::web('/mcp', HisabiServer::class)
    ->middleware(['auth:api', CheckTokenForAnyScope::using('mcp:read', 'mcp:write'), 'throttle:mcp', TouchAccessToken::class]);
