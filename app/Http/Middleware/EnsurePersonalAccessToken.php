<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

class EnsurePersonalAccessToken
{
    /**
     * Only let personal access tokens through, so tokens granted to OAuth clients (like MCP clients)
     * can't be used beyond what the user consented to.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->token();

        if ($token instanceof AccessToken && $token->oauth_client_id !== null) {
            $client = Passport::client()->newQuery()->find($token->oauth_client_id);

            abort_unless($client?->hasGrantType('personal_access'), 403);
        }

        return $next($request);
    }
}
