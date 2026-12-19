<?php

namespace Tests\Feature\Mcp;

use App\Domains\AppCore\Models\Category;
use App\Domains\Budget\Data\BudgetAssignData;
use App\Domains\Budget\Models\BudgetMonth;
use App\Domains\Budget\Models\BudgetTarget;
use App\Domains\Budget\Services\BudgetMovementService;
use App\Domains\Budget\Services\BudgetRolloverService;
use App\Domains\Journal\Actions\AccountDetailTypesCreate;
use App\Mcp\Servers\LogerServer;
use App\Mcp\Tools\AssignBudgetTool;
use App\Mcp\Tools\GetBudgetTool;
use App\Mcp\Tools\MoveBudgetTool;
use App\Models\Account;
use App\Models\Team;
use App\Models\User;
use App\Providers\PassportServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Insane\Journal\Models\Core\AccountDetailType;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\AccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The zero-based budget from Claude: Ready to Assign, what each category holds, assigning and moving money.
 */
class McpBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const WRITE_SCOPES = [PassportServiceProvider::READ_SCOPE, PassportServiceProvider::WRITE_SCOPE];

    private User $user;

    private Team $team;

    private Category $loan;

    private Category $rent;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        app(AccountDetailTypesCreate::class)->create();
        Carbon::setTestNow('2026-11-09 12:00:00');

        $this->user = User::factory()->withPersonalTeam()->create();
        $this->team = $this->user->ownedTeams()->first();
        $this->user->forceFill(['current_team_id' => $this->team->id])->save();
        $this->user = $this->user->fresh();

        $group = Category::create(['name' => 'Casa', 'team_id' => $this->team->id, 'resource_type' => 'transactions', 'parent_id' => null, 'depth' => 0, 'index' => 50]);
        $this->loan = Category::create(['name' => 'Loan vehicle 27th', 'team_id' => $this->team->id, 'resource_type' => 'transactions', 'parent_id' => $group->id, 'depth' => 1, 'index' => 0]);
        $this->rent = Category::create(['name' => 'Apartamento', 'team_id' => $this->team->id, 'resource_type' => 'transactions', 'parent_id' => $group->id, 'depth' => 1, 'index' => 1]);

        $this->recordIncome(100000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_get_budget_matches_what_the_budget_screen_computes(): void
    {
        $this->assign($this->rent, 30000);
        $this->spend($this->rent, 4200);

        $web = $this->mobileBudget();
        $webRent = collect($web['groups'])->flatMap(fn ($group) => $group['children'])->firstWhere('id', $this->rent->id);
        $this->assertEquals(70000, $web['ready_to_assign']);

        $payload = $this->read(GetBudgetTool::class, ['month' => '2026-11']);
        $this->assertEquals(70000, $payload['ready_to_assign']);
        $rent = collect($payload['groups'])->flatMap(fn ($group) => $group['categories'])->firstWhere('category_id', $this->rent->id);
        $this->assertEquals($webRent['budgeted'], $rent['assigned']);
        $this->assertEquals($webRent['activity'], $rent['activity']);
        $this->assertEquals($webRent['available'], $rent['available']);
        $this->assertEquals(25800, $rent['available']);
        $this->assertEquals(-4200, $rent['activity']);

        $names = collect($payload['groups'])->pluck('group')->all();
        $this->assertNotContains('Inflow', $names);
        $this->assertNotContains('Ready to Assign', $names);

        $narrowed = $this->read(GetBudgetTool::class, ['group' => 'casa', 'category_id' => $this->loan->id]);
        $this->assertSame([$this->loan->id], collect($narrowed['groups'])->flatMap(fn ($group) => $group['categories'])->pluck('category_id')->all());
        $this->assertEquals(70000, $narrowed['ready_to_assign']);
    }

    public function test_get_budget_tells_how_often_each_target_repeats(): void
    {
        BudgetTarget::create(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'category_id' => $this->rent->id, 'target_type' => BudgetTarget::TYPE_SPENDING, 'amount' => 5500, 'frequency' => 'WEEKLY']);

        $payload = $this->read(GetBudgetTool::class, ['month' => '2026-11']);
        $categories = collect($payload['groups'])->flatMap(fn ($group) => $group['categories']);

        $this->assertSame(['type' => BudgetTarget::TYPE_SPENDING, 'amount' => 5500, 'frequency' => 'weekly'], $categories->firstWhere('category_id', $this->rent->id)['target']);
        $this->assertNull($categories->firstWhere('category_id', $this->loan->id)['target']);
    }

    public function test_assign_budget_sets_the_category_total_and_lowers_ready_to_assign(): void
    {
        $result = $this->write(AssignBudgetTool::class, ['category_id' => $this->loan->id, 'month' => '2026-11', 'amount' => 60000]);

        $this->assertEquals(0, $result['before']['assigned']);
        $this->assertEquals(60000, $result['after']['assigned']);
        $this->assertEquals(60000, $result['after']['available']);
        $this->assertEquals(100000, $result['ready_to_assign']['before']);
        $this->assertEquals(40000, $result['ready_to_assign']['after']);
        $this->assertEquals(40000, $this->mobileBudget()['ready_to_assign']);

        $again = $this->write(AssignBudgetTool::class, ['category_id' => $this->loan->id, 'month' => '2026-11', 'amount' => 45000]);
        $this->assertEquals(60000, $again['before']['assigned']);
        $this->assertEquals(45000, $again['after']['assigned']);
        $this->assertEquals(55000, $again['ready_to_assign']['after']);
    }

    public function test_move_budget_moves_between_categories_and_to_and_from_ready_to_assign(): void
    {
        $this->assign($this->rent, 20000);

        $moved = $this->write(MoveBudgetTool::class, ['from_category_id' => $this->rent->id, 'to_category_id' => $this->loan->id, 'month' => '2026-11', 'amount' => 5000]);
        $this->assertEquals(5000, $moved['amount_moved']);
        $this->assertEquals(20000, $moved['from']['before']['assigned']);
        $this->assertEquals(15000, $moved['from']['after']['available']);
        $this->assertEquals(5000, $moved['to']['after']['assigned']);
        $this->assertEquals(80000, $moved['ready_to_assign']['after']);

        $back = $this->write(MoveBudgetTool::class, ['from_category_id' => $this->rent->id, 'month' => '2026-11', 'amount' => 3000]);
        $this->assertEquals(12000, $back['from']['after']['assigned']);
        $this->assertNull($back['to']);
        $this->assertEquals(83000, $back['ready_to_assign']['after']);

        $funded = $this->write(MoveBudgetTool::class, ['to_category_id' => $this->loan->id, 'month' => '2026-11', 'amount' => 10000]);
        $this->assertEquals(15000, $funded['to']['after']['assigned']);
        $this->assertEquals(73000, $funded['ready_to_assign']['after']);
        $this->assertEquals(73000, $this->mobileBudget()['ready_to_assign']);

        $capped = $this->write(MoveBudgetTool::class, ['from_category_id' => $this->rent->id, 'to_category_id' => $this->loan->id, 'month' => '2026-11', 'amount' => 99999]);
        $this->assertEquals(12000, $capped['amount_moved']);
    }

    public function test_it_rejects_other_households_categories_reserved_ones_and_bad_moves(): void
    {
        $other = User::factory()->withPersonalTeam()->create();
        $foreignGroup = Category::create(['name' => 'Otra', 'team_id' => $other->ownedTeams()->first()->id, 'resource_type' => 'transactions', 'parent_id' => null, 'depth' => 0, 'index' => 0]);
        $foreign = Category::create(['name' => 'Ajena', 'team_id' => $foreignGroup->team_id, 'resource_type' => 'transactions', 'parent_id' => $foreignGroup->id, 'depth' => 1, 'index' => 0]);
        $inflowChild = Category::where(['team_id' => $this->team->id, 'display_id' => 'ready_to_assign'])->firstOrFail();

        $server = $this->server(self::WRITE_SCOPES);
        $server->tool(AssignBudgetTool::class, ['category_id' => $foreign->id, 'month' => '2026-11', 'amount' => 100])->assertHasErrors(['not an open budget category']);
        $server->tool(AssignBudgetTool::class, ['category_id' => $inflowChild->id, 'month' => '2026-11', 'amount' => 100])->assertHasErrors(['not an open budget category']);
        $server->tool(AssignBudgetTool::class, ['category_id' => $this->loan->id, 'month' => 'noviembre', 'amount' => 100])->assertHasErrors();
        $server->tool(AssignBudgetTool::class, ['category_id' => $this->loan->id, 'month' => '2026-11', 'amount' => -5])->assertHasErrors();
        $server->tool(MoveBudgetTool::class, ['from_category_id' => $this->loan->id, 'to_category_id' => $foreign->id, 'month' => '2026-11', 'amount' => 100])->assertHasErrors(['not an open budget category']);
        $server->tool(MoveBudgetTool::class, ['from_category_id' => $this->loan->id, 'to_category_id' => $this->loan->id, 'month' => '2026-11', 'amount' => 100])->assertHasErrors();
        $server->tool(MoveBudgetTool::class, ['month' => '2026-11', 'amount' => 100])->assertHasErrors(['Ready to Assign']);
        $server->tool(MoveBudgetTool::class, ['from_category_id' => $this->loan->id, 'to_category_id' => $this->rent->id, 'month' => '2026-11', 'amount' => 100])->assertHasErrors(['no money available']);
        $server->tool(GetBudgetTool::class, ['category_id' => $foreign->id])->assertOk()->assertDontSee('Ajena');

        $this->assertSame(0, BudgetMonth::where('category_id', $foreign->id)->count());
    }

    public function test_a_read_only_connection_cannot_assign_or_move(): void
    {
        $server = $this->server([PassportServiceProvider::READ_SCOPE]);

        $server->tool(AssignBudgetTool::class, ['category_id' => $this->loan->id, 'month' => '2026-11', 'amount' => 500])->assertHasErrors(['read-only']);
        $server->tool(MoveBudgetTool::class, ['to_category_id' => $this->loan->id, 'month' => '2026-11', 'amount' => 500])->assertHasErrors(['read-only']);
        $server->tool(GetBudgetTool::class, ['month' => '2026-11'])->assertOk()->assertSee('ready_to_assign');

        $this->assertEquals(0, BudgetMonth::where(['category_id' => $this->loan->id])->sum('budgeted'));
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function write(string $tool, array $arguments): array
    {
        return $this->payload($this->server(self::WRITE_SCOPES)->tool($tool, $arguments));
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function read(string $tool, array $arguments): array
    {
        return $this->payload($this->server([PassportServiceProvider::READ_SCOPE])->tool($tool, $arguments));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(TestResponse $response): array
    {
        $response->assertOk();
        $content = (fn () => $this->content())->call($response);

        return json_decode($content[0] ?? '', true) ?? [];
    }

    /**
     * @param  list<string>  $scopes
     */
    private function server(array $scopes): mixed
    {
        return LogerServer::actingAs($this->user->withAccessToken(new AccessToken(['oauth_user_id' => $this->user->id, 'oauth_scopes' => $scopes])));
    }

    /**
     * @return array<string, mixed>
     */
    private function mobileBudget(): array
    {
        Sanctum::actingAs($this->user);

        return $this->getJson('/api/mobile/budget?month=2026-11')->assertOk()->json();
    }

    private function assign(Category $category, float $amount): void
    {
        app(BudgetMovementService::class)->registerAssignment(new BudgetAssignData($this->team->id, $this->user->id, '2026-11-01', $category->id, $amount));
    }

    private function recordIncome(float $total): void
    {
        $account = Account::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'name' => 'Popular',
            'display_id' => 'popular',
            'currency_code' => 'DOP',
            'account_detail_type_id' => AccountDetailType::where('name', 'bank')->value('id'),
            'balance_type' => 'DEBIT',
            'type' => 1,
        ]);
        $this->account = $account;

        $this->recordLine(Category::where(['team_id' => $this->team->id, 'display_id' => 'ready_to_assign'])->firstOrFail(), 1, $total);
    }

    private function spend(Category $category, float $total): void
    {
        $this->recordLine($category, -1, $total);
    }

    private function recordLine(Category $category, int $type, float $amount): void
    {
        $transactionId = DB::table('transactions')->insertGetId([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
            'category_id' => $category->id,
            'date' => '2026-11-03',
            'description' => $type > 0 ? 'Salario' : 'Pago',
            'direction' => $type > 0 ? 'DEPOSIT' : 'WITHDRAW',
            'total' => $amount,
            'currency_code' => 'DOP',
            'status' => 'verified',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('transaction_lines')->insert([
            'transaction_id' => $transactionId,
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
            'category_id' => $category->id,
            'date' => '2026-11-03',
            'type' => $type,
            'amount' => $amount,
            'anchor' => 1,
            'index' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(BudgetRolloverService::class)->startFrom($this->team->id, '2026-11', 1, true);
    }
}
