<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\InteractsWithShoppingLists;
use App\Mcp\Concerns\InteractsWithTeam;
use App\Services\ShoppingListReviewService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Modules\Plan\Entities\PlanItem;

#[Title('Add shopping items')]
#[Name('add_shopping_items')]
#[Description('Add items to a shopping list ("agrega leche y pan a la lista del súper"). Find list_id with list_shopping_lists. An item already on the list (same name ignoring case and accents) is not duplicated: it goes back to needed, even if it was in the cart or marked as already had. Returns what was added and what was reused. Before calling, confirm the list and the items with the user.')]
class AddShoppingItemsTool extends Tool
{
    use InteractsWithShoppingLists;
    use InteractsWithTeam;

    public function handle(Request $request, ShoppingListReviewService $reviews): Response
    {
        if ($denied = $this->denyWithoutWriteAbility($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'list_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['required', 'string', 'max:255'],
        ]);

        $plan = $this->shoppingList($request, (int) $validated['list_id']);
        if (! $plan) {
            return Response::error('That list is not in this household. Call list_shopping_lists for the list ids.');
        }
        if (! $plan->stages()->exists()) {
            return Response::error('That list has no categories to put items in.');
        }

        $existing = $this->listItems($plan)->keyBy(fn (PlanItem $item) => $this->itemKey($item->title));
        $added = [];
        $reused = [];
        foreach ($this->distinctNames($validated['items']) as $name) {
            $item = $existing->get($this->itemKey($name));
            if (! $item) {
                $item = $this->createItem($request, $plan, $name);
                $added[] = ['id' => $item->id, 'name' => $item->title];
                $this->notifyShoppingChange($plan, $item, 'created');

                continue;
            }
            $reused[] = ['id' => $item->id, 'name' => $item->title, 'was' => $this->statusOf($item)];
            if ($item->state !== PlanItem::STATE_PENDING) {
                $item->setState(PlanItem::STATE_PENDING);
                $reviews->updateSessionCart($plan, $item->fresh());
                $this->notifyShoppingChange($plan, $item->fresh(), 'updated');
            }
        }

        return Response::json(['list' => ['id' => $plan->id, 'name' => $plan->name], 'added' => $added, 'reused' => $reused, 'cart' => $this->presentCart($plan)]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'list_id' => $schema->integer()->description('Shopping list id from list_shopping_lists.')->required(),
            'items' => $schema->array()->items($schema->string())->description('Item names, one per product, e.g. ["Leche", "Pan", "Aguacates"].')->required(),
        ];
    }
}
