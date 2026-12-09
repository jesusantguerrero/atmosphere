<?php

namespace App\Mcp\Tools;

use App\Mcp\HouseholdAccess;
use App\Models\Setting;
use App\Models\Team;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Households')]
#[Name('list_teams')]
#[IsReadOnly]
#[Description('The households (teams) the token owner belongs to, with their primary currency and which one is current. Pass a household team_id to any other tool to work on it instead of the current one ("registra en la casa en dólares").')]
class ListTeamsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $user = $request->user();

        return Response::json([
            'teams' => HouseholdAccess::teams($user)->map(fn (Team $team) => [
                'team_id' => $team->id,
                'name' => $team->name,
                'currency_code' => strtoupper(trim((string) (Setting::getByTeam($team->id)['team_primary_currency_code'] ?? ''))) ?: 'DOP',
                'current' => (int) $team->id === (int) $user->current_team_id,
            ])->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
