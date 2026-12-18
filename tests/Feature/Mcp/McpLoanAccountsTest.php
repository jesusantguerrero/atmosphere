<?php

namespace Tests\Feature\Mcp;

use App\Domains\AppCore\Models\Category;
use App\Domains\Journal\Actions\AccountDetailTypesCreate;
use App\Domains\Transaction\Models\Transaction;
use App\Mcp\Servers\LogerServer;
use App\Mcp\Tools\CreateAccountTool;
use App\Mcp\Tools\CreateTransactionTool;
use App\Mcp\Tools\GetMonthBriefTool;
use App\Models\Account;
use App\Models\Team;
use App\Models\User;
use App\Providers\PassportServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Insane\Journal\Models\Core\AccountDetailType;
use Laravel\Passport\AccessToken;
use Tests\TestCase;

/**
 * A loan from Claude: open it as an off-budget account, then pay it down with
 * payments that keep their budget category but are not spending.
 */
class McpLoanAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const WRITE_SCOPES = [PassportServiceProvider::READ_SCOPE, PassportServiceProvider::WRITE_SCOPE];

    private User $user;

    private Team $team;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        // The starting balance hands the journal extra keys it ignores, as production does.
        Model::preventSilentlyDiscardingAttributes(false);
        app(AccountDetailTypesCreate::class)->create();
        Carbon::setTestNow('2026-12-13 12:00:00');

        $this->user = User::factory()->withPersonalTeam()->create();
        $this->team = $this->user->ownedTeams()->first();
        $this->user->forceFill(['current_team_id' => $this->team->id])->save();
        $this->user = $this->user->fresh();
        $this->bank = Account::forceCreate([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'name' => 'Personal',
            'display_id' => 'personal',
            'currency_code' => 'DOP',
            'account_detail_type_id' => AccountDetailType::where('name', 'bank')->value('id'),
            'balance_type' => 'DEBIT',
            'type' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Model::preventSilentlyDiscardingAttributes(true);
        parent::tearDown();
    }

    public function test_it_opens_a_loan_as_off_budget_debt(): void
    {
        $this->server()->tool(CreateAccountTool::class, ['name' => 'Préstamo BHD 2220', 'type' => 'loan', 'opening_balance' => 433504.10])
            ->assertOk()
            ->assertSee(['"type":"loan"', '"currency_code":"DOP"', '"balance":-433504.1', '"on_budget":false']);

        $loan = Account::query()->where('name', 'Préstamo BHD 2220')->sole();
        $this->assertTrue($loan->isTracking());
        $this->assertEqualsWithDelta(-433504.10, (float) $loan->balance, 0.001);
    }

    public function test_it_opens_a_credit_card_with_its_cycle(): void
    {
        $this->server()->tool(CreateAccountTool::class, ['name' => 'Banesco', 'type' => 'credit_card', 'credit_limit' => 406000, 'credit_closing_day' => 15, 'credit_payment_days' => 26])
            ->assertOk()
            ->assertSee(['"type":"credit_card"', '"on_budget":true']);

        $card = Account::query()->where('name', 'Banesco')->sole();
        $this->assertSame(15, (int) $card->credit_closing_day);
        $this->assertSame(26, (int) $card->credit_payment_days);
    }

    public function test_it_refuses_a_repeated_name_card_fields_on_other_types_and_unknown_types(): void
    {
        $server = $this->server();

        $server->tool(CreateAccountTool::class, ['name' => 'Personal', 'type' => 'bank'])->assertHasErrors(['already has an open account named Personal']);
        $server->tool(CreateAccountTool::class, ['name' => 'Préstamo', 'type' => 'loan', 'credit_limit' => 1000])->assertHasErrors(['Only a credit card']);
        $server->tool(CreateAccountTool::class, ['name' => 'Bitcoin', 'type' => 'crypto'])->assertHasErrors(['type must be one of']);
        $this->assertSame(1, Account::query()->where('team_id', $this->team->id)->count());
    }

    public function test_a_read_only_connection_cannot_open_accounts(): void
    {
        $readOnly = $this->user->withAccessToken(new AccessToken(['oauth_user_id' => $this->user->id, 'oauth_scopes' => [PassportServiceProvider::READ_SCOPE]]));

        LogerServer::actingAs($readOnly)->tool(CreateAccountTool::class, ['name' => 'Préstamo', 'type' => 'loan'])->assertHasErrors(['read-only']);
    }

    public function test_a_loan_payment_keeps_its_category_and_is_left_out_of_spending(): void
    {
        $loan = $this->loan();
        $group = Category::create(['name' => 'Obligaciones', 'team_id' => $this->team->id, 'resource_type' => 'transactions', 'parent_id' => null, 'depth' => 0, 'index' => 0]);
        $loanCategory = Category::create(['name' => 'Loan vehicle 27th', 'team_id' => $this->team->id, 'resource_type' => 'transactions', 'parent_id' => $group->id, 'depth' => 1, 'index' => 0]);
        $food = Category::create(['name' => 'Groceries', 'team_id' => $this->team->id, 'resource_type' => 'transactions', 'parent_id' => $group->id, 'depth' => 1, 'index' => 1]);
        $server = $this->server();

        $server->tool(CreateTransactionTool::class, [
            'type' => 'expense', 'amount' => 970000, 'description' => 'Abono capital', 'date' => '2026-12-09',
            'account_id' => $this->bank->id, 'category_id' => $loanCategory->id, 'counter_account_id' => $loan->id,
        ])->assertOk()->assertSee(['"category":"Loan vehicle 27th"', '"payee":"Préstamo BHD 2220"', '"pays_into":"Préstamo BHD 2220"']);
        $server->tool(CreateTransactionTool::class, [
            'type' => 'expense', 'amount' => 3000, 'description' => 'Supermercado', 'date' => '2026-12-10',
            'account_id' => $this->bank->id, 'category_id' => $food->id,
        ])->assertOk()->assertSee('"pays_into":null');

        $payment = Transaction::query()->where('description', 'Abono capital')->sole();
        $this->assertSame($loan->id, (int) $payment->counter_account_id);
        $this->assertSame($loanCategory->id, (int) $payment->category_id);
        $this->assertEqualsWithDelta(-433504.10 + 970000, (float) $loan->fresh()->balance, 0.001);

        $server->tool(GetMonthBriefTool::class, [])->assertOk()->assertSee('"spent_to_date":3000');
    }

    public function test_a_loan_payment_must_point_at_a_loan_or_property_account(): void
    {
        $loan = $this->loan();
        $savings = Account::forceCreate([
            'team_id' => $this->team->id, 'user_id' => $this->user->id, 'name' => 'BDI', 'display_id' => 'bdi', 'currency_code' => 'DOP',
            'account_detail_type_id' => AccountDetailType::where('name', 'savings')->value('id'), 'balance_type' => 'DEBIT', 'type' => 1,
        ]);
        $group = Category::create(['name' => 'Obligaciones', 'team_id' => $this->team->id, 'resource_type' => 'transactions', 'parent_id' => null, 'depth' => 0, 'index' => 0]);
        $category = Category::create(['name' => 'Loan vehicle 27th', 'team_id' => $this->team->id, 'resource_type' => 'transactions', 'parent_id' => $group->id, 'depth' => 1, 'index' => 0]);
        $payment = ['type' => 'expense', 'amount' => 1000, 'description' => 'Abono', 'account_id' => $this->bank->id, 'category_id' => $category->id];
        $server = $this->server();

        $server->tool(CreateTransactionTool::class, [...$payment, 'counter_account_id' => $savings->id])->assertHasErrors(['open loan or property account']);
        $server->tool(CreateTransactionTool::class, [...$payment, 'counter_account_id' => $this->bank->id])->assertHasErrors(['different account']);
        $server->tool(CreateTransactionTool::class, [...$payment, 'type' => 'income', 'counter_account_id' => $loan->id])->assertHasErrors(['Only an expense']);
        $this->assertSame(0, Transaction::query()->where('description', 'Abono')->count());
    }

    private function loan(): Account
    {
        $this->server()->tool(CreateAccountTool::class, ['name' => 'Préstamo BHD 2220', 'type' => 'loan', 'opening_balance' => 433504.10])->assertOk();

        return Account::query()->where('name', 'Préstamo BHD 2220')->sole();
    }

    private function server(): mixed
    {
        return LogerServer::actingAs($this->user->withAccessToken(new AccessToken(['oauth_user_id' => $this->user->id, 'oauth_scopes' => self::WRITE_SCOPES])));
    }
}
