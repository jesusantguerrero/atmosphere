<?php

namespace Tests\Feature\Mcp;

use App\Events\ShoppingListItemUpdated;
use App\Mcp\Servers\LogerServer;
use App\Mcp\Tools\AddShoppingItemsTool;
use App\Mcp\Tools\ListShoppingListsTool;
use App\Mcp\Tools\RemoveShoppingItemsTool;
use App\Mcp\Tools\StartShoppingCartTool;
use App\Models\User;
use App\Providers\PassportServiceProvider;
use App\Services\ShoppingListReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\AccessToken;
use Modules\Plan\Entities\Plan;
use Modules\Plan\Entities\PlanItem;
use Modules\Plan\Entities\PlanTypes;
use Modules\Plan\Services\PlanService;
use Tests\TestCase;

/**
 * Dictating the household shopping lists and the carrito to Claude while shopping.
 */
class McpShoppingListsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([ShoppingListItemUpdated::class]);
        $this->user = User::factory()->withPersonalTeam()->create();
        $this->user->forceFill(['current_team_id' => $this->user->ownedTeams()->first()->id])->save();
        $this->user = $this->user->fresh();
        $this->plan = app(PlanService::class)->createPlanBoard($this->user->currentTeam, PlanTypes::SHOPPING_LIST, 'Súper');
    }

    public function test_it_lists_the_lists_with_items_and_quantities_and_no_open_cart(): void
    {
        $leche = $this->item('Leche', 'pending');
        $this->item('Arroz', 'skip');
        app(ShoppingListReviewService::class)->saveItemDetails($this->plan, $leche, '2 fundas', 'la light');

        $this->server()->tool(ListShoppingListsTool::class)->assertOk()
            ->assertSee(['"name":"Súper"', '"needed_count":1', '"name":"Leche"', '"quantity":"2 fundas"', '"note":"la light"', '"status":"needed"', '"status":"have_it"', '"cart":null']);
    }

    public function test_it_adds_new_items_and_reuses_existing_ones_ignoring_case_and_accents(): void
    {
        $this->item('Aguacate', 'skip');
        $this->item('Café', 'pending');

        $this->server(write: true)->tool(AddShoppingItemsTool::class, ['list_id' => $this->plan->id, 'items' => ['aguacate', 'CAFE', 'Pan', ' pan ']])->assertOk()
            ->assertSee(['"added":[{', '"name":"Pan"', '"reused":[', '"name":"Aguacate"', '"was":"have_it"', '"name":"Café"', '"was":"needed"']);

        $this->assertSame(3, PlanItem::where('plan_id', $this->plan->id)->count());
        $this->assertSame('pending', PlanItem::where('title', 'Aguacate')->value('state'));
        Event::assertDispatched(ShoppingListItemUpdated::class, fn ($event) => $event->action === 'created' && $event->item->title === 'Pan');
        Event::assertDispatched(ShoppingListItemUpdated::class, fn ($event) => $event->action === 'updated' && $event->item->title === 'Aguacate');
    }

    public function test_adding_an_item_that_is_in_the_open_cart_takes_it_back_out(): void
    {
        $this->item('Leche', 'pending');
        $this->item('Pan', 'pending');
        $this->server(write: true)->tool(StartShoppingCartTool::class, ['list_id' => $this->plan->id, 'items' => ['Leche']])->assertOk();

        $this->server(write: true)->tool(AddShoppingItemsTool::class, ['list_id' => $this->plan->id, 'items' => ['leche']])->assertOk()->assertSee('"was":"in_cart"');

        $this->assertSame([], app(ShoppingListReviewService::class)->activeSession($this->plan)['purchased_ids']);
    }

    public function test_it_removes_items_and_reports_the_names_it_did_not_find(): void
    {
        $this->item('Pan', 'pending');
        $this->item('Leche', 'pending');

        $this->server(write: true)->tool(RemoveShoppingItemsTool::class, ['list_id' => $this->plan->id, 'items' => ['PAN', 'Queso']])->assertOk()
            ->assertSee(['"removed":[{', '"name":"Pan"', '"not_found":["Queso"]']);

        $this->assertSame(['Leche'], PlanItem::where('plan_id', $this->plan->id)->pluck('title')->all());
        Event::assertDispatched(ShoppingListItemUpdated::class, fn ($event) => $event->action === 'deleted');
    }

    public function test_it_starts_the_cart_and_puts_items_in_it_adding_the_ones_missing_from_the_list(): void
    {
        $this->item('Leche', 'pending');
        $this->item('Pan', 'pending');
        $this->item('Arroz', 'skip');

        $this->server(write: true)->tool(StartShoppingCartTool::class, ['list_id' => $this->plan->id, 'items' => ['leche', 'Arroz', 'Aguacates']])->assertOk()
            ->assertSee(['"put_in_cart":[', '"name":"Aguacates","was_on_list":false', '"name":"Leche","was_on_list":true', '"still_to_find":["Pan"]']);

        $session = app(ShoppingListReviewService::class)->activeSession($this->plan);
        $this->assertCount(3, $session['purchased_ids']);
        $this->assertSame('buy', PlanItem::where('title', 'Leche')->value('state'));
        $this->server()->tool(ListShoppingListsTool::class)->assertOk()->assertSee(['"status":"in_cart"', '"session_id":"'.$session['id'].'"']);
    }

    public function test_starting_a_cart_twice_reuses_the_open_one_and_a_cart_can_start_empty(): void
    {
        $this->item('Leche', 'pending');
        $this->server(write: true)->tool(StartShoppingCartTool::class, ['list_id' => $this->plan->id])->assertOk()->assertSee('"put_in_cart":[]');
        $sessionId = app(ShoppingListReviewService::class)->activeSession($this->plan)['id'];

        $this->server(write: true)->tool(StartShoppingCartTool::class, ['list_id' => $this->plan->id, 'items' => ['Leche']])->assertOk()->assertSee('"session_id":"'.$sessionId.'"');
    }

    public function test_a_cart_cannot_start_on_an_empty_list_and_an_item_can_leave_the_cart(): void
    {
        $this->server(write: true)->tool(StartShoppingCartTool::class, ['list_id' => $this->plan->id])->assertHasErrors(['No hay productos pendientes']);

        $this->item('Leche', 'pending');
        $this->server(write: true)->tool(StartShoppingCartTool::class, ['list_id' => $this->plan->id, 'items' => ['Leche']])->assertOk();
        $this->server(write: true)->tool(RemoveShoppingItemsTool::class, ['list_id' => $this->plan->id, 'items' => ['Leche'], 'only_from_cart' => true])->assertOk()
            ->assertSee(['"put_back":[', '"still_to_find":["Leche"]']);

        $this->assertSame('pending', PlanItem::where('title', 'Leche')->value('state'));
    }

    public function test_other_households_lists_are_invisible_and_untouchable(): void
    {
        $this->item('Leche', 'pending');
        $stranger = User::factory()->withPersonalTeam()->create();
        $strangerList = app(PlanService::class)->createPlanBoard($stranger->currentTeam, PlanTypes::SHOPPING_LIST, 'Lista ajena');
        PlanItem::create(['plan_id' => $strangerList->id, 'team_id' => $strangerList->team_id, 'user_id' => $stranger->id, 'stage_id' => $strangerList->stages()->first()->id, 'title' => 'Vino ajeno', 'state' => 'pending', 'order' => 1]);

        $this->server()->tool(ListShoppingListsTool::class)->assertOk()->assertDontSee(['Lista ajena', 'Vino ajeno']);
        foreach ([AddShoppingItemsTool::class, RemoveShoppingItemsTool::class] as $tool) {
            $this->server(write: true)->tool($tool, ['list_id' => $strangerList->id, 'items' => ['Vino ajeno']])->assertHasErrors(['not in this household']);
        }
        $this->server(write: true)->tool(StartShoppingCartTool::class, ['list_id' => $strangerList->id])->assertHasErrors(['not in this household']);

        $this->assertSame(1, PlanItem::where('plan_id', $strangerList->id)->count());
        $this->assertSame('pending', PlanItem::where('title', 'Vino ajeno')->value('state'));
    }

    public function test_read_only_tokens_and_bad_input_are_refused(): void
    {
        $this->item('Leche', 'pending');
        foreach ([AddShoppingItemsTool::class, RemoveShoppingItemsTool::class, StartShoppingCartTool::class] as $tool) {
            $this->server()->tool($tool, ['list_id' => $this->plan->id, 'items' => ['Pan']])->assertHasErrors(['read-only']);
        }
        $this->assertSame(1, PlanItem::where('plan_id', $this->plan->id)->count());

        $this->server(write: true)->tool(AddShoppingItemsTool::class, ['list_id' => $this->plan->id, 'items' => []])->assertHasErrors();
        $this->server(write: true)->tool(AddShoppingItemsTool::class, ['items' => ['Pan']])->assertHasErrors();
        $this->server(write: true)->tool(RemoveShoppingItemsTool::class, ['list_id' => $this->plan->id])->assertHasErrors();
    }

    private function server(bool $write = false): mixed
    {
        $scopes = $write ? [PassportServiceProvider::READ_SCOPE, PassportServiceProvider::WRITE_SCOPE] : [PassportServiceProvider::READ_SCOPE];

        return LogerServer::actingAs($this->user->withAccessToken(new AccessToken(['oauth_user_id' => $this->user->id, 'oauth_scopes' => $scopes])));
    }

    private function item(string $title, string $state): PlanItem
    {
        $stage = $this->plan->stages()->first();

        return PlanItem::create(['plan_id' => $this->plan->id, 'team_id' => $this->plan->team_id, 'user_id' => $this->user->id, 'stage_id' => $stage->id, 'title' => $title, 'state' => $state, 'order' => ((int) $stage->items()->max('order')) + 1]);
    }
}
