<?php

namespace Tests\Feature\Mcp;

use App\Domains\Journal\Actions\AccountDetailTypesCreate;
use App\Domains\Transaction\Models\Transaction;
use App\Mcp\Servers\LogerServer;
use App\Mcp\Tools\ListReconciliationsTool;
use App\Mcp\Tools\ReconcileAccountTool;
use App\Models\Account;
use App\Models\Team;
use App\Models\User;
use App\Providers\PassportServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Insane\Journal\Models\Accounting\Reconciliation;
use Insane\Journal\Models\Core\AccountDetailType;
use Laravel\Passport\AccessToken;
use Tests\TestCase;

/**
 * Reconciling from Claude: which accounts are behind, and closing one against the balance the bank shows.
 */
class McpReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const WRITE_SCOPES = [PassportServiceProvider::READ_SCOPE, PassportServiceProvider::WRITE_SCOPE];

    protected function setUp(): void
    {
        parent::setUp();
        app(AccountDetailTypesCreate::class)->create();
        Carbon::setTestNow('2026-12-07 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_matching_bank_balance_completes_the_reconciliation_and_the_hub_shows_it(): void
    {
        [$user, $team] = $this->household();
        $personal = $this->account($team, $user, 'Personal');
        $checking = $this->account($team, $user, 'Checking');
        $this->transaction($user, $personal, ['description' => 'Compra Divisas', 'total' => 117200, 'direction' => Transaction::DIRECTION_DEBIT]);
        $this->transaction($user, $personal, ['description' => 'Ropa de Diana', 'total' => 5000]);
        $this->transaction($user, $checking, ['description' => 'Para semana', 'total' => 1200, 'direction' => Transaction::DIRECTION_DEBIT]);

        $this->server($user)->tool(ListReconciliationsTool::class)->assertOk()
            ->assertSee(['"account":"Personal"', '"balance":112200', '"last_reconciled_on":null', '"unreconciled_movements":1']);

        $this->server($user)->tool(ReconcileAccountTool::class, ['account_id' => $personal->id, 'balance' => 112200])->assertOk()
            ->assertSee(['"date":"2026-12-07"', '"bank_balance":112200', '"loger_balance":112200', '"difference":0', '"status":"completed"', '"movements":2']);

        $reconciliation = Reconciliation::query()->where('account_id', $personal->id)->sole();
        $this->assertSame(Reconciliation::STATUS_COMPLETED, $reconciliation->status);
        $this->assertSame(2, $reconciliation->entries()->where('matched', true)->count());

        $this->server($user)->tool(ListReconciliationsTool::class)->assertOk()
            ->assertSee(['"account":"Checking"', '"last_reconciled_on":"2026-12-07","last_status":"completed","last_difference":0,"days_since":0,"unreconciled_movements":0']);
    }

    public function test_a_different_balance_stays_pending_and_reconciling_the_same_date_again_completes_it(): void
    {
        [$user, $team] = $this->household();
        $personal = $this->account($team, $user, 'Personal');
        $this->transaction($user, $personal, ['description' => 'Compra Divisas', 'total' => 117200, 'direction' => Transaction::DIRECTION_DEBIT, 'date' => '2026-12-01']);

        $this->server($user)->tool(ReconcileAccountTool::class, ['account_id' => $personal->id, 'balance' => 112200, 'date' => '2026-12-05'])->assertOk()
            ->assertSee(['"loger_balance":117200', '"difference":5000', '"status":"pending"', 'Pending:']);

        $this->transaction($user, $personal, ['description' => 'Ropa de Diana', 'total' => 5000, 'date' => '2026-12-04']);

        $this->server($user)->tool(ReconcileAccountTool::class, ['account_id' => $personal->id, 'balance' => 112200, 'date' => '2026-12-05'])->assertOk()
            ->assertSee(['"difference":0', '"status":"completed"']);
        $this->assertSame(1, Reconciliation::query()->where('account_id', $personal->id)->count());
    }

    public function test_a_credit_card_reconciles_with_the_balance_list_accounts_shows(): void
    {
        [$user, $team] = $this->household();
        $card = $this->account($team, $user, 'BHD Visa Gold', [
            'account_detail_type_id' => AccountDetailType::where('name', AccountDetailType::CREDIT_CARD)->value('id'),
            'balance_type' => 'CREDIT',
        ]);
        $this->transaction($user, $card, ['description' => 'Amazon', 'total' => 2406.15]);

        $this->server($user)->tool(ListReconciliationsTool::class)->assertOk()->assertSee('"balance":-2406.15');
        $this->server($user)->tool(ReconcileAccountTool::class, ['account_id' => $card->id, 'balance' => -2406.15])->assertOk()
            ->assertSee(['"difference":0', '"status":"completed"']);
    }

    public function test_a_future_date_another_household_or_a_read_only_connection_reconciles_nothing(): void
    {
        [$user, $team] = $this->household();
        $personal = $this->account($team, $user, 'Personal');
        [$stranger, $strangerTeam] = $this->household();
        $strangerAccount = $this->account($strangerTeam, $stranger, 'Ajena');

        $this->server($user)->tool(ReconcileAccountTool::class, ['account_id' => $personal->id, 'balance' => 0, 'date' => '2026-12-08'])->assertHasErrors(['cannot be in the future']);
        $this->server($user)->tool(ReconcileAccountTool::class, ['account_id' => $strangerAccount->id, 'balance' => 0])->assertHasErrors(['not an open account of this household']);
        LogerServer::actingAs($user->withAccessToken(new AccessToken(['oauth_user_id' => $user->id, 'oauth_scopes' => [PassportServiceProvider::READ_SCOPE]])))
            ->tool(ReconcileAccountTool::class, ['account_id' => $personal->id, 'balance' => 0])
            ->assertHasErrors(['read-only']);

        $this->assertSame(0, Reconciliation::query()->count());
        $this->server($user)->tool(ListReconciliationsTool::class)->assertOk()->assertDontSee('Ajena');
    }

    public function test_a_closed_card_is_not_listed_as_behind(): void
    {
        [$user, $team] = $this->household();
        $this->account($team, $user, 'Personal');
        $this->account($team, $user, 'Caribe cancelada', ['closed_at' => '2026-11-20']);

        $this->server($user)->tool(ListReconciliationsTool::class)->assertOk()
            ->assertSee('"account":"Personal"')
            ->assertDontSee('Caribe cancelada');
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function transaction(User $user, Account $account, array $attributes = []): Transaction
    {
        $transaction = Transaction::create([
            'team_id' => $account->team_id,
            'user_id' => $user->id,
            'account_id' => $account->id,
            'date' => '2026-12-06',
            'description' => 'Tienda',
            'total' => 4200,
            'direction' => Transaction::DIRECTION_CREDIT,
            'currency_code' => 'DOP',
            'status' => Transaction::STATUS_VERIFIED,
            ...$attributes,
        ]);
        $transaction->createLines([], $transaction->toArray());

        return $transaction;
    }
}
