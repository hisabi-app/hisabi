<?php

namespace App\Http\Controllers\OAuth;

use App\Domains\AI\Mcp\Registrar;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController as PassportApproveAuthorizationController;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's approval, granting only what the owner chose on the approval screen: "See and change"
 * (mcp:read and mcp:write) or "See only" (mcp:read). Never more than the app asked for, and
 * choosing nothing is a no.
 */
class ApproveAuthorizationController extends PassportApproveAuthorizationController
{
    public function approve(Request $request, ResponseInterface $psrResponse): Response
    {
        $authRequest = $this->getAuthRequestFromSession($request);

        $requested = array_map(fn (ScopeEntityInterface $scope) => $scope->getIdentifier(), $authRequest->getScopes());
        $chosen = array_values(array_intersect(self::offered($requested), array_filter(Arr::wrap($request->input('scopes')), 'is_string')));
        // Changing comes with seeing, so a connection is always one of the two choices on the screen
        $granted = in_array('mcp:write', $chosen, true) ? Registrar::SCOPES : $chosen;

        $authRequest->setScopes(array_map(fn (string $id) => new Scope($id), $granted));
        $authRequest->setAuthorizationApproved($granted !== []);

        return $this->withErrorHandling(fn () => $this->convertResponse(
            $this->server->completeAuthorizationRequest($authRequest, $psrResponse)
        ), $authRequest->getGrantTypeId() === 'implicit');
    }

    /**
     * What the approval screen offers for the scopes an app asked for: "See only" when it asked to read
     * and not to change, otherwise both choices (an app that names neither, asking for no scope or only
     * laravel/mcp's mcp:use, is offered both too).
     *
     * @param  array<int, string>  $requested
     * @return array<int, string>
     */
    public static function offered(array $requested): array
    {
        return in_array('mcp:read', $requested, true) && ! in_array('mcp:write', $requested, true)
            ? ['mcp:read']
            : Registrar::SCOPES;
    }
}
