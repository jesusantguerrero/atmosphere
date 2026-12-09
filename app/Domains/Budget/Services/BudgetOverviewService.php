<?php

namespace App\Domains\Budget\Services;

use App\Domains\AppCore\Models\Category;
use App\Domains\Budget\Data\BudgetReservedNames;
use Illuminate\Support\Collection;

/**
 * The budget month as the Budget screen shows it, for callers that are not the web page itself.
 * Every figure comes from BudgetCategoryService::getBudgetData, the same read the web and mobile use.
 */
class BudgetOverviewService
{
    public function __construct(private BudgetCategoryService $categories) {}

    /**
     * Spending groups with their open categories; Inflow and Ready to Assign are not budgetable.
     *
     * @return Collection<int, Category>
     */
    public function groups(int $teamId, string $month): Collection
    {
        return Category::query()
            ->where('team_id', $teamId)
            ->where('resource_type', 'transactions')
            ->whereNull('parent_id')
            ->whereNotIn('name', [BudgetReservedNames::READY_TO_ASSIGN->value, BudgetReservedNames::INFLOW->value])
            ->orderBy('index')
            ->with(['subCategories' => fn ($query) => $query
                ->where(fn ($query) => $query->whereNull('account_id')
                    ->orWhereDoesntHave('account', fn ($query) => $query->whereNotNull('closed_at')->where('closed_at', '<=', $month)))
                ->orderBy('index'), 'subCategories.budget'])
            ->get();
    }

    public function findBudgetable(int $teamId, int $categoryId, string $month): ?Category
    {
        return $this->groups($teamId, $month)->flatMap->subCategories->firstWhere('id', $categoryId);
    }

    /**
     * @return array{assigned: float, activity: float, available: float}
     */
    public function figures(Category $category, string $month): array
    {
        $data = $this->categories->getBudgetData($category, $month);

        return [
            'assigned' => round((float) $data['budgeted'], 2),
            'activity' => round((float) $data['activity'], 2),
            'available' => round((float) $data['available'], 2),
        ];
    }

    /**
     * Inflow income plus what it carried over, minus everything assigned to every group (credit card payments included).
     */
    public function readyToAssign(int $teamId, string $month): float
    {
        $inflow = $this->inflowCategory($teamId);
        $inflowData = $inflow ? $this->categories->getBudgetData($inflow, $month) : [];

        $assigned = $this->groups($teamId, $month)
            ->flatMap->subCategories
            ->sum(fn (Category $category) => (float) $this->categories->getBudgetData($category, $month)['budgeted']);

        return round((float) ($inflowData['activity'] ?? 0) + (float) ($inflowData['left_from_last_month'] ?? 0) - $assigned, 2);
    }

    public function inflowCategory(int $teamId): ?Category
    {
        return Category::query()
            ->where(['team_id' => $teamId, 'resource_type' => 'transactions', 'name' => BudgetReservedNames::INFLOW->value])
            ->whereNull('parent_id')
            ->first()
            ?->subCategories()->orderBy('index')->first();
    }
}
