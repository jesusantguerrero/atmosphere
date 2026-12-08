<?php

namespace App\Mcp;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The households a token owner may reach from MCP. Guests only get what a grant opens on the
 * web, which MCP does not model, so a guest keeps their current household and nothing else.
 */
class HouseholdAccess
{
    /**
     * @return Collection<int, Team>
     */
    public static function teams(User $user): Collection
    {
        return $user->allTeams()
            ->filter(fn (Team $team) => (int) $team->id === (int) $user->current_team_id || ! $user->isGuestOf($team))
            ->values();
    }

    public static function find(User $user, mixed $teamId): ?Team
    {
        if (! is_numeric($teamId)) {
            return null;
        }

        return self::teams($user)->first(fn (Team $team) => (int) $team->id === (int) $teamId);
    }
}
