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
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Title('Start shopping cart')]
#[Name('start_shopping_cart')]
#[Description('Start shopping on a list (open its carrito) and optionally put items in it ("estoy en el súper, mete leche y pan al carrito"). If a cart is already open on the list it is reused. Items are matched by name ignoring case and accents; one that is not on the list yet is added to it first. Finishing the trip (total, store) stays in the app. Find list_id with list_shopping_lists. Before calling, confirm the list and the items with the user.')]
class StartShoppingCartTool extends Tool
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
            'items' => ['nullable', 'array', 'max:100'],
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
        $names = $this->distinctNames($validated['items'] ?? []);
        $createdIds = [];
        foreach ($names as $name) {
            $item = $existing->get($this->itemKey($name));
            if (! $item) {
                $item = $this->createItem($request, $plan, $name);
                $existing->put($this->itemKey($name), $item);
                $createdIds[] = $item->id;
                $this->notifyShoppingChange($plan, $item, 'created');
            } elseif ($item->state === PlanItem::STATE_SKIP) {
                $item->setState(PlanItem::STATE_PENDING);
            }
        }

        try {
            $reviews->startSession($plan, $request->user()->id);
        } catch (HttpException $exception) {
            return Response::error($exception->getMessage() ?: 'The cart could not be started.');
        }

        $inCart = [];
        foreach ($names as $name) {
            $item = $existing->get($this->itemKey($name));
            $item->setState(PlanItem::STATE_BUY);
            $reviews->updateSessionCart($plan, $item->fresh());
            $this->notifyShoppingChange($plan, $item->fresh(), 'updated');
            $inCart[] = ['id' => $item->id, 'name' => $item->title, 'was_on_list' => ! in_array($item->id, $createdIds, true)];
        }

        return Response::json(['list' => ['id' => $plan->id, 'name' => $plan->name], 'put_in_cart' => $inCart, 'cart' => $this->presentCart($plan)]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'list_id' => $schema->integer()->description('Shopping list id from list_shopping_lists.')->required(),
            'items' => $schema->array()->items($schema->string())->description('Item names to put in the cart right away, e.g. ["Leche", "Pan"]. Omit to just open the cart.'),
        ];
    }
}
