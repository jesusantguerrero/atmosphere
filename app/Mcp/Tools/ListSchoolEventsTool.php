<?php

namespace App\Mcp\Tools;

use App\Domains\AppCore\Models\Planner;
use App\Domains\LogerProfile\Services\ProfileWorkspaceService;
use App\Models\Setting;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Upcoming school events')]
#[Name('list_school_events')]
#[Description('Read school planner entries for one profile in the current household. Requires a profile ID configured by the user. Returns titles and dates, never costs, notes, transactions or other calendar entries.')]
#[IsReadOnly]
class ListSchoolEventsTool extends Tool
{
    public function handle(Request $request, ProfileWorkspaceService $workspace): Response
    {
        // Do not accept team_id from this server, even if sent outside the published schema.
        $user = $request->user();
        $teamId = (int) $user->current_team_id;

        if (! $teamId || ! $user->currentTeam || ! $user->belongsToTeam($user->currentTeam) || $user->isGuestOf($user->currentTeam)) {
            return Response::error('This tool is only available to members of the current household.');
        }

        $validated = $request->validate([
            'profile_id' => ['required', 'integer', Rule::exists('loger_profiles', 'id')->where('team_id', $teamId)],
            'days' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);
        $today = Carbon::now(
            Setting::getByTeam($teamId)['team_timezone'] ?? 'America/Santo-Domingo'
        )->startOfDay();
        $start = $today->toDateString();
        $end = $today->copy()->addDays((int) ($validated['days'] ?? 7) - 1)->toDateString();

        $events = Planner::query()
            ->where('team_id', $teamId)
            ->whereIn('id', $workspace->eventIdsFor($teamId, [(int) $validated['profile_id']]))
            ->where('source', 'school')
            ->whereNull('dateable_type')
            ->where('status', '!=', Planner::STATUS_CANCELLED)
            ->whereDate('date', '<=', $end)
            ->where(fn ($query) => $query->whereDate('date', '>=', $start)->orWhereDate('end_date', '>=', $start))
            ->orderBy('date')->orderBy('id')
            ->get(['name', 'date', 'end_date'])
            ->map(fn (Planner $event) => [
                'title' => $event->name,
                'date' => $event->date->toDateString(),
                'end_date' => $event->end_date?->toDateString(),
            ]);

        return Response::json(['from' => $start, 'through' => $end, 'events' => $events]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'profile_id' => $schema->integer()->required()->description('ID of the household profile selected by the user in Loger.'),
            'days' => $schema->integer()->min(1)->max(30)->description('Calendar days including today; defaults to 7.'),
        ];
    }
}
