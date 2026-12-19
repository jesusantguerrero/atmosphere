<?php

namespace App\Mcp\Tools;

use App\Domains\Budget\Services\BudgetOverviewService;
use App\Mcp\Concerns\InteractsWithTeam;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Budget')]
#[Name('get_budget')]
#[Description('The zero-based budget of a month like the Budget screen: ready_to_assign (income not yet given a job) and, per group and category, assigned (money given to it this month), activity (negative = spent) and available (what is left, rollover included), plus its target if it has one: the target amount is per its frequency, so a weekly target of 5,500 means 5,500 every week, not per month. Use it before assign_budget or move_budget to find category ids and see what each holds. group or category_id only narrow the groups listed; ready_to_assign is always the whole month.')]
#[IsReadOnly]
class GetBudgetTool extends Tool
{
    use InteractsWithTeam;

    public function handle(Request $request, BudgetOverviewService $budget): Response
    {
        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'group' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer'],
        ]);

        $teamId = $this->teamId($request);
        [$month] = $this->monthRange($request, $validated['month'] ?? null);

        $groups = $budget->groups($teamId, $month)
            ->when($validated['group'] ?? null, fn ($groups, string $name) => $groups->filter(fn ($group) => str_contains(mb_strtolower($group->name), mb_strtolower($name))))
            ->map(fn ($group) => [
                'group_id' => $group->id,
                'group' => $group->name,
                'categories' => $group->subCategories
                    ->when($validated['category_id'] ?? null, fn ($categories, int $id) => $categories->where('id', $id))
                    ->map(fn ($category) => [
                        'category_id' => $category->id,
                        'name' => $category->name,
                        ...$budget->figures($category, $month),
                        'target' => $category->budget ? [
                            'type' => $category->budget->target_type,
                            'amount' => (float) $category->budget->amount,
                            'frequency' => $category->budget->frequency ? strtolower($category->budget->frequency) : null,
                        ] : null,
                    ])->values(),
            ])
            ->filter(fn (array $group) => $group['categories']->isNotEmpty())
            ->values();

        return Response::json([
            'month' => substr($month, 0, 7),
            'ready_to_assign' => $budget->readyToAssign($teamId, $month),
            'groups' => $groups,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'month' => $schema->string()->description('Month as YYYY-MM. Defaults to the current month in the household time zone.'),
            'group' => $schema->string()->description('List only the groups whose name contains this text.'),
            'category_id' => $schema->integer()->description('List only this category.'),
        ];
    }
}
