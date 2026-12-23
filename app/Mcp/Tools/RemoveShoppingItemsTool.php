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

#[Title('Remove shopping items')]
#[Name('remove_shopping_items')]
#[Description('Take items off a shopping list ("quita el pan de la lista") or, with only_from_cart true, just out of the carrito back to needed ("saca la leche del carrito, no la llevé"). Items are matched by name ignoring case and accents; names not on the list are reported as not_found. Find list_id with list_shopping_lists. Before calling, confirm the list and the items with the user.')]
class RemoveShoppingItemsTool extends Tool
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
            'only_from_cart' => ['nullable', 'boolean'],
        ]);

        $plan = $this->shoppingList($request, (int) $validated['list_id']);
        if (! $plan) {
            return Response::error('That list is not in this household. Call list_shopping_lists for the list ids.');
        }

        $onlyFromCart = (bool) ($validated['only_from_cart'] ?? false);
        $existing = $this->listItems($plan)->keyBy(fn (PlanItem $item) => $this->itemKey($item->title));
        $changed = [];
        $notFound = [];
        foreach ($this->distinctNames($validated['items']) as $name) {
            $item = $existing->get($this->itemKey($name));
            if (! $item) {
                $notFound[] = $name;

                continue;
            }
            $changed[] = ['id' => $item->id, 'name' => $item->title];
            if ($onlyFromCart) {
                $item->setState(PlanItem::STATE_PENDING);
                $reviews->updateSessionCart($plan, $item->fresh());
                $this->notifyShoppingChange($plan, $item->fresh(), 'updated');

                continue;
            }
            $snapshot = $item->replicate();
            $snapshot->id = $item->id;
            $item->delete();
            $this->notifyShoppingChange($plan, $snapshot, 'deleted');
        }

        return Response::json([
            'list' => ['id' => $plan->id, 'name' => $plan->name],
            $onlyFromCart ? 'put_back' : 'removed' => $changed,
            'not_found' => $notFound,
            'cart' => $this->presentCart($plan),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'list_id' => $schema->integer()->description('Shopping list id from list_shopping_lists.')->required(),
            'items' => $schema->array()->items($schema->string())->description('Item names as they are on the list.')->required(),
            'only_from_cart' => $schema->boolean()->description('true: keep the items on the list and only take them out of the carrito (back to needed). Default false removes them from the list.'),
        ];
    }
}
