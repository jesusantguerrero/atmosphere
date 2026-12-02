<?php

namespace App\Http\Middleware;

use App\Exceptions\UnauthorizedModule;
use Closure;
use Symfony\Component\HttpFoundation\Response;

class EnsureCoreModulePermissions
{
    public function handle($request, Closure $next, $coreModuleName, $guard = null): Response
    {
        if (! auth()->check()) {
            return $next($request);
        }

        // A guest reaches only what was shared with them (GuardGuestAccess), whichever modules the household shows itself.
        $user = auth()->user();
        if ($user->isGuestOf($user->currentTeam)) {
            return $next($request);
        }

        if (! $user->currentTeam->isModuleEnabled($coreModuleName)) {
            throw new UnauthorizedModule;
        }

        return $next($request);
    }
}
