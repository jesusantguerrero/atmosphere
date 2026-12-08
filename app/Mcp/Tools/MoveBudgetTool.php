<?php

namespace App\Mcp\Tools;

use App\Domains\AppCore\Models\Category;
use App\Domains\Budget\Data\BudgetMovementData;
use App\Domains\Budget\Data\BudgetReservedNames;
use App\Domains\Budget\Services\BudgetMovementService;
use App\Domains\Budget\Services\BudgetOverviewService;
use App\Mcp\Concerns\InteractsWithTeam;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Title('Move budget')]
#[Name('move_budget')]
#[Description('Move money between categories for a month, like the Move money action of the Budget screen: from_category_id and to_category_id are budget categories from get_budget; leave from_category_id empty to take it from Ready to Assign, or to_category_id empty to send it back to Ready to Assign. A category source can only give what it has available: the amount moved is capped at that and returned. Before calling, confirm the categories, month and amount with the user. Returns before and after of each side and ready_to_assign.')]
class MoveBudgetTool extends Tool
{
    use InteractsWithTeam;

    public function handle(Request $request, BudgetMovementService $movements, BudgetOverviewService $budget): Response
    {
        if ($denied = $this->denyWithoutWriteAbility($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'from_category_id' => ['nullable', 'integer', 'different:to_category_id'],
            'to_category_id' => ['nullable', 'integer'],
            'month' => ['required', 'date_format:Y-m'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'],
        ], [
            'month.required' => 'Send the month as YYYY-MM.',
            'amount.required' => 'Send the amount to move.',
            'from_category_id.different' => 'Source and destination must be different.',
        ]);
        if (empty($validated['from_category_id']) && empty($validated['to_category_id'])) {
            return Response::error('Send from_category_id, to_category_id or both; Ready to Assign cannot move to itself.');
        }

        $teamId = $this->teamId($request);
        $month = "{$validated['month']}-01";
        $user = $request->user();

        $source = $this->resolve($budget, $teamId, $validated['from_category_id'] ?? null, $month);
        $destination = $this->resolve($budget, $teamId, $validated['to_category_id'] ?? null, $month);
        if ($source === false || $destination === false) {
            return Response::error('A category is not an open budget category of this household. Call get_budget for the ids.');
        }
        foreach (array_filter([$source, $destination]) as $category) {
            if ($user->cannot('update', $category)) {
                return Response::error('You cannot change the budget of this household.');
            }
        }

        $readyBefore = $budget->readyToAssign($teamId, $month);
        $sourceBefore = $source ? $budget->figures($source, $month) : null;
        $destinationBefore = $destination ? $budget->figures($destination, $month) : null;

        $movement = $source
            ? $movements->registerMovement($this->movement($teamId, $user->id, $source->id, $destination?->id ?? $this->readyToAssignId($teamId, $user->id), $month, $validated['amount']))
            : $movements->registerMovement($this->movement($teamId, $user->id, $budget->inflowCategory($teamId)?->id, $destination->id, $month, $validated['amount']), false, true);

        if (! $movement) {
            return Response::error('Nothing moved: the source category has no money available this month.');
        }

        return Response::json([
            'month' => $validated['month'],
            'amount_moved' => round((float) $movement->amount, 2),
            'from' => $this->side($source, $sourceBefore, $budget, $month),
            'to' => $this->side($destination, $destinationBefore, $budget, $month),
            'ready_to_assign' => ['before' => $readyBefore, 'after' => $budget->readyToAssign($teamId, $month)],
        ]);
    }

    private function resolve(BudgetOverviewService $budget, int $teamId, ?int $categoryId, string $month): Category|false|null
    {
        return $categoryId ? ($budget->findBudgetable($teamId, $categoryId, $month) ?? false) : null;
    }

    private function readyToAssignId(int $teamId, int $userId): int
    {
        return Category::findOrCreateByName(['team_id' => $teamId, 'user_id' => $userId], BudgetReservedNames::READY_TO_ASSIGN->value);
    }

    private function movement(int $teamId, int $userId, ?int $sourceId, int $destinationId, string $month, float|int|string $amount): BudgetMovementData
    {
        return new BudgetMovementData(null, $teamId, $userId, $sourceId, $destinationId, 'movement', $month, (float) $amount);
    }

    /**
     * @param  array{assigned: float, activity: float, available: float}|null  $before
     * @return array<string, mixed>|null
     */
    private function side(?Category $category, ?array $before, BudgetOverviewService $budget, string $month): ?array
    {
        return $category ? [
            'category_id' => $category->id,
            'name' => $category->name,
            'before' => $before,
            'after' => $budget->figures($category, $month),
        ] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'from_category_id' => $schema->integer()->description('Category that gives the money (id from get_budget). Leave empty to take it from Ready to Assign.'),
            'to_category_id' => $schema->integer()->description('Category that receives the money (id from get_budget). Leave empty to send it back to Ready to Assign.'),
            'month' => $schema->string()->description('Month as YYYY-MM.')->required(),
            'amount' => $schema->number()->description('Positive amount to move.')->required(),
        ];
    }
}
