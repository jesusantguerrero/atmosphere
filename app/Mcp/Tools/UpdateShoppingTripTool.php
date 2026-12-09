<?php

namespace App\Mcp\Tools;

use App\Domains\Transaction\Models\Transaction;
use App\Mcp\Concerns\InteractsWithTeam;
use App\Models\Setting;
use App\Services\ShoppingListReviewService;
use App\Services\ShoppingVisitLinker;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Modules\Plan\Entities\FieldValue;
use Modules\Plan\Entities\Plan;

#[Title('Update shopping trip')]
#[Name('update_shopping_trip')]
#[Description('Correct a finished shopping trip from its receipt: the total paid ("fueron 4,752.63, no 6,000"), the day it was paid, its note, or the charge that paid for it (transaction_id from list_transactions; null unlinks it). Find trip_id with list_shopping_trips. Send only the fields that change. Before calling, show the user the trip as it is and as it will be, and wait for their confirmation.')]
class UpdateShoppingTripTool extends Tool
{
    use InteractsWithTeam;

    public function handle(Request $request, ShoppingListReviewService $reviews, ShoppingVisitLinker $linker): Response
    {
        if ($denied = $this->denyWithoutWriteAbility($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'trip_id' => ['required', 'uuid'],
            'total' => ['sometimes', 'numeric', 'gt:0', 'max:999999999.99'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'transaction_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $teamId = $this->teamId($request);
        $row = FieldValue::query()
            ->where(['team_id' => $teamId, 'entity_type' => Plan::class, 'resource' => 'plan', 'field_name' => 'shopping_visit_'.$validated['trip_id']])
            ->first(['entity_id', 'value']);
        $visit = $row ? (json_decode($row->value, true) ?: []) : [];
        $plan = $row ? Plan::query()->where('team_id', $teamId)->find($row->entity_id) : null;
        if (! $plan || empty($visit['completed_at'])) {
            return Response::error('That trip is not in this household. Call list_shopping_trips for the trip ids.');
        }

        $changes = collect($validated)->except('trip_id');
        if ($changes->isEmpty()) {
            return Response::error('Nothing to change: send total, date, note or transaction_id.');
        }
        $transactionId = $changes->get('transaction_id');
        if ($transactionId !== null) {
            if (! Transaction::query()->where('team_id', $teamId)->whereKey($transactionId)->exists()) {
                return Response::error('That transaction is not in this household. Call list_transactions for the ids.');
            }
            if ((int) ($visit['transaction_id'] ?? 0) !== (int) $transactionId && $linker->linkedTransactionIds($teamId)->contains((int) $transactionId)) {
                return Response::error('That transaction already paid for another trip. Unlink it there first (transaction_id null).');
            }
        }

        $timezone = Setting::getByTeam($teamId)['team_timezone'] ?? 'America/Santo_Domingo';
        $updated = $reviews->correctVisit($plan, $validated['trip_id'], $changes->all(), $timezone);

        return Response::json(ListShoppingTripsTool::present($updated, Carbon::parse($updated['completed_at'])->setTimezone($timezone)->format('Y-m-d'), $plan->name));
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'trip_id' => $schema->string()->description('Trip id from list_shopping_trips.')->required(),
            'total' => $schema->number()->description('New positive total paid, in the trip currency.'),
            'date' => $schema->string()->description('Day the trip was paid, YYYY-MM-DD.'),
            'note' => $schema->string()->description('New note; empty clears it.'),
            'transaction_id' => $schema->integer()->description('The charge that paid for the trip, from list_transactions. null unlinks it.'),
        ];
    }
}
