<?php

namespace App\Mcp\Tools;

use App\Domains\Budget\Data\BudgetAssignData;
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

#[Title('Assign budget')]
#[Name('assign_budget')]
#[Description('Set how much money a category is assigned for a month, like typing in its Assigned box on the Budget screen: amount is the new TOTAL for the month (not an increase), and Ready to Assign goes down by the difference. Find category_id and the current assigned with get_budget. Before calling, confirm the category, month and amount with the user. Returns the category and ready_to_assign before and after.')]
class AssignBudgetTool extends Tool
{
    use InteractsWithTeam;

    public function handle(Request $request, BudgetMovementService $movements, BudgetOverviewService $budget): Response
    {
        if ($denied = $this->denyWithoutWriteAbility($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'category_id' => ['required', 'integer'],
            'month' => ['required', 'date_format:Y-m'],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
        ], [
            'category_id.required' => 'Send category_id: the category from get_budget.',
            'month.required' => 'Send the month as YYYY-MM.',
            'amount.required' => 'Send the amount to assign.',
        ]);

        $teamId = $this->teamId($request);
        $month = "{$validated['month']}-01";
        $category = $budget->findBudgetable($teamId, $validated['category_id'], $month);
        if (! $category) {
            return Response::error('That category is not an open budget category of this household. Call get_budget for the ids.');
        }
        if ($request->user()->cannot('update', $category)) {
            return Response::error('You cannot change the budget of this household.');
        }

        $before = $budget->figures($category, $month);
        $readyBefore = $budget->readyToAssign($teamId, $month);

        $movements->registerAssignment(new BudgetAssignData($teamId, $request->user()->id, $month, $category->id, (float) $validated['amount']));

        return Response::json([
            'month' => $validated['month'],
            'category_id' => $category->id,
            'name' => $category->name,
            'before' => $before,
            'after' => $budget->figures($category, $month),
            'ready_to_assign' => ['before' => $readyBefore, 'after' => $budget->readyToAssign($teamId, $month)],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'category_id' => $schema->integer()->description('Category id from get_budget.')->required(),
            'month' => $schema->string()->description('Month as YYYY-MM.')->required(),
            'amount' => $schema->number()->description('New total assigned to the category for that month.')->required(),
        ];
    }
}
