<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireMcpScope
{
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        foreach ($scopes as $scope) {
            if ($request->user()?->tokenCan($scope)) {
                return $next($request);
            }
        }

        abort(403, 'The token does not grant access to this MCP server.');
    }
}
