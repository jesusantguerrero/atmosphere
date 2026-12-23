<?php

namespace App\Mcp\Concerns;

use App\Events\ShoppingListItemUpdated;
use App\Services\ShoppingListReviewService;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Modules\Plan\Entities\Plan;
use Modules\Plan\Entities\PlanItem;
use Modules\Plan\Entities\PlanTypes;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureException;

/**
 * Shopping list access shared by the MCP shopping tools. Changes broadcast the same event the app's own endpoints
 * do, so a phone showing the list updates live.
 */
trait InteractsWithShoppingLists
{
    protected function shoppingList(Request $request, int $listId): ?Plan
    {
        return Plan::query()->where(['id' => $listId, 'team_id' => $this->teamId($request), 'plan_type_name' => PlanTypes::SHOPPING_LIST])->first();
    }

    protected function itemKey(string $title): string
    {
        return Str::lower(Str::squish(Str::ascii($title)));
    }

    /**
     * @return Collection<int, PlanItem>
     */
    protected function listItems(Plan $plan): Collection
    {
        return PlanItem::query()->without(['fields', 'checklist'])->with('stage')->where('team_id', $plan->team_id)->where('plan_id', $plan->id)->orderBy('order')->get();
    }

    /**
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    protected function distinctNames(array $names): array
    {
        return collect($names)->map(fn (string $name) => Str::squish($name))->filter()->unique(fn (string $name) => $this->itemKey($name))->values()->all();
    }

    protected function createItem(Request $request, Plan $plan, string $title): PlanItem
    {
        $stage = $plan->stages()->first();

        return PlanItem::create([
            'plan_id' => $plan->id,
            'team_id' => $plan->team_id,
            'user_id' => $request->user()->id,
            'stage_id' => $stage->id,
            'title' => $title,
            'state' => PlanItem::STATE_PENDING,
            'order' => ((int) $stage->items()->max('order')) + 1,
        ]);
    }

    protected function notifyShoppingChange(Plan $plan, ?PlanItem $item, string $action): void
    {
        try {
            ShoppingListItemUpdated::dispatch($plan, $item, $action);
        } catch (BroadcastException|MercureException $exception) {
            report($exception);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function presentCart(Plan $plan): ?array
    {
        $session = app(ShoppingListReviewService::class)->activeSession($plan);
        if (! $session) {
            return null;
        }
        $items = collect($session['items']);
        $isInCart = fn (array $item) => in_array($item['id'], $session['purchased_ids'], true);

        return [
            'session_id' => $session['id'],
            'started_at' => $session['started_at'],
            'in_cart' => $items->filter($isInCart)->pluck('title')->values(),
            'still_to_find' => $items->reject($isInCart)->pluck('title')->values(),
        ];
    }

    protected function statusOf(PlanItem $item): string
    {
        return match ($item->state) {
            PlanItem::STATE_BUY => 'in_cart',
            PlanItem::STATE_SKIP => 'have_it',
            default => 'needed',
        };
    }
}
