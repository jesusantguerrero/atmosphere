<?php

namespace App\Mcp\Methods;

use App\Mcp\HouseholdAccess;
use App\Models\User;
use Generator;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * Domain actions read the household from `$user->current_team_id`, so a tool call that names a
 * team_id runs with that team as the user's current one in memory, and gets the real one back
 * when it ends. The attribute is kept clean so nothing saves the override.
 */
class ScopedCallTool extends CallTool
{
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $user = auth()->user();
        $arguments = $request->params['arguments'] ?? [];
        $team = $user instanceof User && is_array($arguments) ? HouseholdAccess::find($user, $arguments['team_id'] ?? null) : null;

        if (! $team || (int) $team->id === (int) $user->current_team_id) {
            return parent::handle($request, $context);
        }

        $homeTeamId = $user->current_team_id;
        $this->pinCurrentTeam($user, $team->id);

        try {
            return parent::handle($request, $context);
        } finally {
            $this->pinCurrentTeam($user, $homeTeamId);
        }
    }

    private function pinCurrentTeam(User $user, mixed $teamId): void
    {
        $user->forceFill(['current_team_id' => $teamId])->syncOriginalAttribute('current_team_id');
        $user->unsetRelation('currentTeam');
    }
}
