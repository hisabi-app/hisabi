<?php

namespace App\Domains\AI\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * The owner as an AI app sees them over MCP: the same `users` row, signed in with a Passport token.
 * App\Models\User keeps Sanctum's HasApiTokens for the SMS sync token, and PHP can't take both traits
 * on one class (their methods and `$accessToken` collide), so Passport gets this sibling model.
 */
class McpUser extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    protected $table = 'users';

    protected $hidden = [
        'password',
        'remember_token',
    ];
}
