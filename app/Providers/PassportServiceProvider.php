<?php

namespace App\Providers;

use Carbon\CarbonInterval;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;

/**
 * OAuth for apps that connect to Loger on the user's behalf (Claude Code via MCP).
 */
class PassportServiceProvider extends ServiceProvider
{
    public const READ_SCOPE = 'mcp:read';

    public const WRITE_SCOPE = 'mcp:write';

    public const SCHOOL_READ_SCOPE = 'mcp:school-read';

    public function boot(): void
    {
        Passport::tokensCan([
            self::SCHOOL_READ_SCOPE => 'View school event titles and dates',
            self::READ_SCOPE => 'View your household finances',
            self::WRITE_SCOPE => 'Record and edit transactions, schedule recurring payments, import statements and planner items, and mark payments as paid',
        ]);
        Passport::defaultScopes([self::READ_SCOPE]);
        Passport::tokensExpireIn(CarbonInterval::days(30));
        Passport::refreshTokensExpireIn(CarbonInterval::days(90));

        Passport::authorizationView(fn (array $parameters) => Inertia::render('Auth/OAuthAuthorize', [
            'client' => [
                'id' => $parameters['client']->getKey(),
                'name' => $parameters['client']->name,
            ],
            'scopes' => collect($parameters['scopes'])->map(fn (Scope $scope) => $scope->id)->values(),
            'authToken' => $parameters['authToken'],
            'state' => $parameters['request']->query('state'),
            'csrfToken' => csrf_token(),
            'approveUrl' => route('mcp.oauth.approve'),
            'denyUrl' => route('passport.authorizations.deny'),
        ]));
    }
}
