<?php

namespace App\Mcp\Concerns;

use App\Mcp\HouseholdAccess;
use App\Models\Setting;
use App\Models\User;
use App\Providers\PassportServiceProvider;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use LogicException;

/**
 * Team context shared by the Loger MCP tools: every tool works on the token
 * owner's current household, or the one named by team_id, in its time zone.
 */
trait InteractsWithTeam
{
    protected function teamId(Request $request): int
    {
        $user = $request->user();
        $requested = $request->get('team_id');

        if ($requested === null || $requested === '') {
            return (int) $user->current_team_id;
        }

        $team = HouseholdAccess::find($user, $requested);
        if (! $team) {
            throw ValidationException::withMessages(['team_id' => 'You do not belong to that household. Call list_teams for the ids.']);
        }

        // ScopedCallTool makes the requested household the current one for the call; without it the domain actions would write elsewhere.
        if ((int) $team->id !== (int) $user->current_team_id) {
            throw new LogicException('team_id needs the Loger server to scope the call.');
        }

        return (int) $team->id;
    }

    /**
     * @return array<string, mixed>
     */
    protected function teamSchema(JsonSchema $schema): array
    {
        return [
            'team_id' => $schema->integer()->description('Household id from list_teams. Defaults to the current household.'),
        ];
    }

    protected function today(Request $request): Carbon
    {
        return Carbon::now($this->timezone($request))->startOfDay();
    }

    protected function timezone(Request $request): string
    {
        return Setting::getByTeam($this->teamId($request))['team_timezone'] ?? 'America/Santo_Domingo';
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function monthRange(Request $request, ?string $month): array
    {
        $start = $month ? Carbon::createFromFormat('Y-m-d', "{$month}-01")->startOfDay() : $this->today($request)->startOfMonth();

        return [$start->format('Y-m-d'), $start->copy()->endOfMonth()->format('Y-m-d')];
    }

    /**
     * Read tools only need `mcp:read`; tools that change data also need the `mcp:write` scope.
     */
    protected function denyWithoutWriteAbility(Request $request): ?Response
    {
        /** @var User $user */
        $user = $request->user();

        return $user->tokenCan(PassportServiceProvider::WRITE_SCOPE) ? null : Response::error('This connection is read-only. Reconnect Loger from Claude Code and allow recording transactions.');
    }
}
