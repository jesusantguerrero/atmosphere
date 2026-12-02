<?php

namespace Tests\Feature;

use App\Domains\LogerProfile\Models\LogerProfile;
use App\Domains\LogerProfile\Services\ProfileWorkspaceService;
use App\Models\Team;
use App\Models\TeamMemberGrant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Plan\Entities\Plan;
use Modules\Plan\Entities\PlanItem;
use Modules\Plan\Entities\PlanTypes;
use Modules\Plan\Services\PlanService;
use Tests\TestCase;

class GuestWebShoppingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $guest;

    private Team $team;

    private LogerProfile $dianita;

    private Plan $houseList;

    private Plan $babyList;

    private Plan $pharmacyList;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->team = $this->owner->ownedTeams()->first();
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();
        $this->guest = User::factory()->create();
        $this->team->users()->attach($this->guest, ['role' => TeamMemberGrant::GUEST_ROLE]);
        $this->guest->forceFill(['current_team_id' => $this->team->id])->save();
        $this->dianita = LogerProfile::create(['team_id' => $this->team->id, 'user_id' => $this->owner->id, 'name' => 'Dianita']);
        $this->houseList = app(PlanService::class)->createPlanBoard($this->team, PlanTypes::SHOPPING_LIST, 'Súper');
        $this->babyList = app(PlanService::class)->createPlanBoard($this->team, PlanTypes::SHOPPING_LIST, 'Bebé');
        $this->pharmacyList = app(PlanService::class)->createPlanBoard($this->team, PlanTypes::SHOPPING_LIST, 'Farmacia');
        app(ProfileWorkspaceService::class)->link($this->dianita, $this->babyList, 'plan');
        app(ProfileWorkspaceService::class)->link($this->dianita, $this->pharmacyList, 'plan');
    }

    private function grant(string $access): void
    {
        TeamMemberGrant::create(['team_id' => $this->team->id, 'user_id' => $this->guest->id, 'loger_profile_id' => $this->dianita->id, 'access' => $access]);
    }

    private function item(Plan $plan, string $title): PlanItem
    {
        return PlanItem::create([
            'plan_id' => $plan->id, 'team_id' => $plan->team_id, 'user_id' => $this->owner->id,
            'stage_id' => $plan->stages()->first()->id, 'title' => $title, 'state' => PlanItem::STATE_PENDING, 'order' => 0,
        ]);
    }

    private function listCount(): int
    {
        return Plan::query()->where('team_id', $this->team->id)->where('plan_type_name', PlanTypes::SHOPPING_LIST)->count();
    }

    public function test_a_guest_shops_only_the_lists_of_their_profiles_on_the_web(): void
    {
        $this->item($this->babyList, 'Pañales');
        $lists = $this->listCount();

        $this->actingAs($this->guest)->get('/shopping')->assertRedirect(route('guest.home'));

        $this->grant(TeamMemberGrant::ACCESS_READ);
        $this->actingAs($this->guest)->get('/shopping')->assertOk()
            ->assertInertia(fn ($page) => $page->component('ShoppingList/Index')
                ->where('activeListId', $this->babyList->id)
                ->where('plan.stages.0.items.0.title', 'Pañales')
                ->has('lists', 2)
                ->where('lists.0.id', $this->babyList->id)
                ->where('guest.hasShoppingLists', true));
        $this->actingAs($this->guest)->get('/shopping?plan='.$this->pharmacyList->id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('activeListId', $this->pharmacyList->id));
        $this->actingAs($this->guest)->get('/shopping?plan='.$this->houseList->id)->assertForbidden();
        $this->actingAs($this->guest)->getJson('/shopping/lists')->assertOk()->assertJsonCount(2, 'lists');

        $this->actingAs($this->guest)->postJson("/shopping/{$this->babyList->id}/items", ['title' => 'Toallitas'])->assertCreated();
        $this->actingAs($this->guest)->postJson("/shopping/{$this->houseList->id}/items", ['title' => 'Arroz'])->assertForbidden();
        $this->actingAs($this->guest)->postJson('/shopping/lists', ['name' => 'Mía'])->assertForbidden();
        $this->actingAs($this->guest)->postJson("/shopping/{$this->babyList->id}/share")->assertForbidden();
        $this->actingAs($this->guest)->postJson("/shopping/{$this->babyList->id}/sessions/start")->assertForbidden();
        $this->assertSame($lists, $this->listCount());
    }

    public function test_a_guest_checks_everything_and_moves_an_item_only_to_their_own_lists(): void
    {
        $this->grant(TeamMemberGrant::ACCESS_READ);
        $diapers = $this->item($this->babyList, 'Pañales');
        $wipes = $this->item($this->babyList, 'Toallitas');

        $this->actingAs($this->guest)->postJson("/shopping/{$this->babyList->id}/check-all")->assertOk()
            ->assertJsonPath('plan.stages.0.items.0.state', PlanItem::STATE_BUY);
        $this->assertSame(PlanItem::STATE_BUY, $wipes->fresh()->state);

        $this->actingAs($this->guest)->patchJson("/shopping/{$this->babyList->id}/items/{$diapers->id}", ['title' => 'Pañales talla 2'])->assertOk();
        $this->assertSame('Pañales talla 2', $diapers->fresh()->title);

        $this->actingAs($this->guest)->patchJson("/shopping/{$this->babyList->id}/items/{$diapers->id}", ['plan_id' => $this->houseList->id])->assertForbidden();
        $this->actingAs($this->guest)->patchJson("/shopping/{$this->babyList->id}/items/{$diapers->id}", ['plan_id' => $this->pharmacyList->id])->assertOk()
            ->assertJsonCount(1, 'plan.stages.0.items');
        $this->assertSame($this->pharmacyList->id, (int) $diapers->fresh()->stage->plan_id);
    }

    public function test_an_owner_moves_an_item_to_any_list_and_checks_everything_on_the_web(): void
    {
        $rice = $this->item($this->houseList, 'Arroz');

        $this->actingAs($this->owner)->patchJson("/shopping/{$this->houseList->id}/items/{$rice->id}", ['plan_id' => $this->babyList->id, 'title' => 'Arroz integral'])->assertOk();
        $this->assertSame($this->babyList->id, (int) $rice->fresh()->stage->plan_id);
        $this->assertSame('Arroz integral', $rice->fresh()->title);

        $this->actingAs($this->owner)->postJson("/shopping/{$this->babyList->id}/check-all")->assertOk();
        $this->assertSame(PlanItem::STATE_BUY, $rice->fresh()->state);
        $this->actingAs($this->owner)->get('/shopping')->assertOk()
            ->assertInertia(fn ($page) => $page->has('lists', $this->listCount())->where('guest', null));
    }
}
