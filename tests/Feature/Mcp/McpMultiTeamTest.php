<?php

namespace Tests\Feature\Mcp;

use App\Domains\Journal\Actions\AccountDetailTypesCreate;
use App\Domains\Transaction\Models\Transaction;
use App\Mcp\Servers\LogerServer;
use App\Mcp\Tools\CreateTransactionTool;
use App\Mcp\Tools\ListAccountsAndCategoriesTool;
use App\Mcp\Tools\ListTeamsTool;
use App\Models\Account;
use App\Models\Setting;
use App\Models\Team;
use App\Models\User;
use App\Providers\PassportServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Insane\Journal\Models\Core\AccountDetailType;
use Laravel\Passport\AccessToken;
use Tests\TestCase;

/**
 * One token reaching every household the owner belongs to, without switching team on the web.
 */
class McpMultiTeamTest extends TestCase
{
    use RefreshDatabase;

    private const WRITE_SCOPES = [PassportServiceProvider::READ_SCOPE, PassportServiceProvider::WRITE_SCOPE];

    protected function setUp(): void
    {
        parent::setUp();
        app(AccountDetailTypesCreate::class)->create();
    }

    public function test_list_teams_shows_every_household_and_marks_the_current_one(): void
    {
        [$user, $dop] = $this->household();
        $usd = $this->secondHousehold($user, 'Casa USD');
        Setting::create(['team_id' => $usd->id, 'name' => 'team_primary_currency_code', 'value' => 'USD']);

        $this->server($user)->tool(ListTeamsTool::class)->assertOk()
            ->assertSee([
                "\"team_id\":{$dop->id}", '"currency_code":"DOP"', '"current":true',
                "\"team_id\":{$usd->id}", '"name":"Casa USD"', '"currency_code":"USD"', '"current":false',
            ]);
    }

    public function test_a_read_tool_with_team_id_shows_that_household_only(): void
    {
        [$user, $dop] = $this->household();
        $usd = $this->secondHousehold($user, 'Casa USD');
        $this->account($dop, $user, 'Popular DOP');
        $this->account($usd, $user, 'Chase USD', ['currency_code' => 'USD']);

        $this->server($user)->tool(ListAccountsAndCategoriesTool::class, ['team_id' => $usd->id])->assertOk()
            ->assertSee('Chase USD')->assertDontSee('Popular DOP');

        $this->server($user)->tool(ListAccountsAndCategoriesTool::class)->assertOk()
            ->assertSee('Popular DOP')->assertDontSee('Chase USD');
    }

    public function test_a_write_tool_with_team_id_writes_into_that_household_without_switching_the_current_one(): void
    {
        [$user, $dop] = $this->household();
        $usd = $this->secondHousehold($user, 'Casa USD');
        $dopAccount = $this->account($dop, $user, 'Popular DOP');
        $usdAccount = $this->account($usd, $user, 'Chase USD', ['currency_code' => 'USD']);
        $server = $this->server($user);

        $server->tool(CreateTransactionTool::class, ['team_id' => $usd->id, 'type' => 'income', 'amount' => 50, 'description' => 'Pago USD', 'account_id' => $usdAccount->id])
            ->assertOk()->assertSee('Pago USD');

        $created = Transaction::query()->where('description', 'Pago USD')->sole();
        $this->assertSame($usd->id, (int) $created->team_id);
        $this->assertSame($dop->id, (int) $user->fresh()->current_team_id);
        $this->assertSame($dop->id, (int) $user->current_team_id);
        $this->assertFalse($user->isDirty('current_team_id'));

        $server->tool(CreateTransactionTool::class, ['type' => 'income', 'amount' => 70, 'description' => 'Pago DOP', 'account_id' => $dopAccount->id])->assertOk();
        $this->assertSame($dop->id, (int) Transaction::query()->where('description', 'Pago DOP')->sole()->team_id);

        $server->tool(CreateTransactionTool::class, ['type' => 'income', 'amount' => 70, 'description' => 'Cruzado', 'account_id' => $usdAccount->id])->assertHasErrors();
        $this->assertSame(0, Transaction::query()->where('description', 'Cruzado')->count());
    }

    public function test_a_team_the_user_does_not_belong_to_is_refused_and_nothing_is_written(): void
    {
        [$user, $team] = $this->household();
        [$stranger, $strangerTeam] = $this->household();
        $strangerAccount = $this->account($strangerTeam, $stranger, 'Ajena');

        $this->server($user)->tool(CreateTransactionTool::class, ['team_id' => $strangerTeam->id, 'type' => 'income', 'amount' => 50, 'description' => 'Intruso', 'account_id' => $strangerAccount->id])
            ->assertHasErrors(['You do not belong to that household']);
        $this->server($user)->tool(ListAccountsAndCategoriesTool::class, ['team_id' => $strangerTeam->id])->assertHasErrors(['list_teams']);

        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame($team->id, (int) $user->fresh()->current_team_id);
    }

    public function test_a_guest_cannot_reach_a_household_where_they_are_only_a_guest(): void
    {
        [$guest, $own] = $this->household();
        [$owner, $shared] = $this->household();
        $shared->users()->attach($guest, ['role' => 'guest']);
        $this->account($shared, $owner, 'Compartida');

        $this->server($guest)->tool(ListTeamsTool::class)->assertOk()->assertDontSee("\"team_id\":{$shared->id}");
        $this->server($guest)->tool(ListAccountsAndCategoriesTool::class, ['team_id' => $shared->id])->assertHasErrors(['You do not belong to that household']);
        $this->assertSame($own->id, (int) $guest->fresh()->current_team_id);
    }

    public function test_an_editor_member_can_reach_a_household_they_were_invited_to(): void
    {
        [$user] = $this->household();
        [$owner, $shared] = $this->household();
        $shared->users()->attach($user, ['role' => 'editor']);
        $this->account($shared, $owner, 'Compartida');

        $this->server($user)->tool(ListAccountsAndCategoriesTool::class, ['team_id' => $shared->id])->assertOk()->assertSee('Compartida');
    }

    private function server(User $user): mixed
    {
        return LogerServer::actingAs($user->withAccessToken(new AccessToken(['oauth_user_id' => $user->id, 'oauth_scopes' => self::WRITE_SCOPES])));
    }

    /**
     * @return array{User, Team}
     */
    private function household(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        return [$user->fresh(), $team];
    }

    private function secondHousehold(User $user, string $name): Team
    {
        return $user->ownedTeams()->create(['name' => $name, 'personal_team' => false]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function account(Team $team, User $user, string $name, array $attributes = []): Account
    {
        return Account::forceCreate([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'name' => $name,
            'display_id' => str($name)->slug('_')->value(),
            'currency_code' => 'DOP',
            'account_detail_type_id' => AccountDetailType::where('name', 'bank')->value('id'),
            'balance_type' => 'DEBIT',
            'type' => 1,
            ...$attributes,
        ]);
    }
}
