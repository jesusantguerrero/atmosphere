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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Plan\Entities\Plan;
use Modules\Plan\Entities\PlanItem;
use Modules\Plan\Entities\PlanTypes;

#[Title('Shopping lists')]
#[Name('list_shopping_lists')]
#[Description('The household shopping lists ("lista del súper", "lista de la farmacia") with their items and the carrito: each list has its id (what add_shopping_items, remove_shopping_items and start_shopping_cart expect), its items (id, name, quantity, category, status needed / in_cart / have_it) and, when someone is shopping right now, the open cart with what is already in it and what is still to find. Use it to answer "¿qué falta en la lista?" and before adding items.')]
#[IsReadOnly]
class ListShoppingListsTool extends Tool
{
    use InteractsWithShoppingLists;
    use InteractsWithTeam;

    public function handle(Request $request, ShoppingListReviewService $reviews): Response
    {
        $lists = Plan::query()->where(['team_id' => $this->teamId($request), 'plan_type_name' => PlanTypes::SHOPPING_LIST])->orderBy('id')->get();

        return Response::json([
            'lists' => $lists->map(function (Plan $plan) use ($reviews) {
                $details = $reviews->itemDetails($plan);
                $items = $this->listItems($plan);

                return [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'needed_count' => $items->where('state', PlanItem::STATE_PENDING)->count(),
                    'items' => $items->map(fn (PlanItem $item) => [
                        'id' => $item->id,
                        'name' => $item->title,
                        'quantity' => ($details[$item->id]['quantity'] ?? '') ?: null,
                        'note' => ($details[$item->id]['note'] ?? '') ?: null,
                        'category' => $item->stage?->name,
                        'status' => $this->statusOf($item),
                    ])->values(),
                    'cart' => $this->presentCart($plan),
                ];
            })->values(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->teamSchema($schema);
    }
}
