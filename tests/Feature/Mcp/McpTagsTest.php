<?php

namespace Tests\Feature\Mcp;

use App\Domains\AppCore\Models\Category;
use App\Domains\AppCore\Models\Label;
use App\Domains\Journal\Actions\AccountDetailTypesCreate;
use App\Domains\Transaction\Models\Transaction;
use App\Mcp\Servers\LogerServer;
use App\Mcp\Tools\CreateTransactionTool;
use App\Mcp\Tools\ListTagsTool;
use App\Mcp\Tools\ListTransactionsTool;
use App\Mcp\Tools\UpdateTransactionTool;
use App\Mcp\TransactionTags;
use App\Models\Account;
use App\Models\Team;
use App\Models\User;
use App\Providers\PassportServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Insane\Journal\Models\Core\AccountDetailType;
use Laravel\Passport\AccessToken;
use Tests\TestCase;

/**
 * Reading and setting the tags the household puts on transactions, as the web form does.
 */
class McpTagsTest extends TestCase
{
    use RefreshDatabase;

    private const READ_SCOPES = [PassportServiceProvider::READ_SCOPE];

    private const WRITE_SCOPES = [PassportServiceProvider::READ_SCOPE, PassportServiceProvider::WRITE_SCOPE];

    protected function setUp(): void
    {
        parent::setUp();
        app(AccountDetailTypesCreate::class)->create();
    }

    public function test_update_replaces_the_tags_and_creates_the_ones_that_do_not_exist(): void
    {
        [$user, $team, $account, $category] = $this->household();
        $transaction = $this->transaction($user, $account, $category, 'Gasolina');
        $this->tag($team, $user, 'Combustible');

        $this->server($user)->tool(UpdateTransactionTool::class, ['transaction_id' => $transaction->id, 'tags' => ['combustible', 'Carro', 'carro']])
            ->assertOk()->assertSee(['"tags":["Carro","Combustible"]']);

        $this->assertSame(1, Label::query()->where('team_id', $team->id)->whereRaw('lower(name) = ?', ['combustible'])->count());
        $this->assertSame(2, Label::query()->where('team_id', $team->id)->count());

        $this->server($user)->tool(UpdateTransactionTool::class, ['transaction_id' => $transaction->id, 'tags' => ['Carro']])
            ->assertOk()->assertSee(['"tags":["Carro"]']);
        $this->assertSame(['Carro'], TransactionTags::namesOf($transaction->fresh('lines.labels'))->all());

        $this->server($user)->tool(UpdateTransactionTool::class, ['transaction_id' => $transaction->id, 'tags' => []])
            ->assertOk()->assertSee(['"tags":[]']);
    }

    public function test_updating_other_fields_keeps_the_tags_the_transaction_has(): void
    {
        [$user, $team, $account, $category] = $this->household();
        $transaction = $this->transaction($user, $account, $category, 'Gasolina');
        $this->server($user)->tool(UpdateTransactionTool::class, ['transaction_id' => $transaction->id, 'tags' => ['Combustible']])->assertOk();

        $this->server($user)->tool(UpdateTransactionTool::class, ['transaction_id' => $transaction->id, 'description' => 'Gasolina Shell'])
            ->assertOk()->assertSee(['Gasolina Shell', '"tags":["Combustible"]']);
    }

    public function test_create_transaction_accepts_tags(): void
    {
        [$user, , $account, $category] = $this->household();

        $this->server($user)->tool(CreateTransactionTool::class, ['type' => 'expense', 'amount' => 1500, 'description' => 'Gasolina', 'account_id' => $account->id, 'category_id' => $category->id, 'tags' => ['Combustible']])
            ->assertOk()->assertSee(['"tags":["Combustible"]']);

        $created = Transaction::query()->where('description', 'Gasolina')->sole();
        $this->assertSame(['Combustible'], TransactionTags::namesOf($created)->all());
    }

    public function test_list_transactions_shows_tags_and_filters_by_tag(): void
    {
        [$user, , $account, $category] = $this->household();
        $fuel = $this->transaction($user, $account, $category, 'Gasolina');
        $this->transaction($user, $account, $category, 'Cambio de aceite');
        $this->server($user)->tool(UpdateTransactionTool::class, ['transaction_id' => $fuel->id, 'tags' => ['Combustible']])->assertOk();

        $this->server($user)->tool(ListTransactionsTool::class)->assertOk()
            ->assertSee(['Gasolina', 'Cambio de aceite', '"tags":["Combustible"]']);

        $this->server($user)->tool(ListTransactionsTool::class, ['tag' => 'combustible'])->assertOk()
            ->assertSee(['Gasolina', '"total":1'])->assertDontSee('Cambio de aceite');
    }

    public function test_list_tags_shows_the_tags_in_use_with_their_transaction_count(): void
    {
        [$user, $team, $account, $category] = $this->household();
        $this->transaction($user, $account, $category, 'Gasolina');
        $oil = $this->transaction($user, $account, $category, 'Aceite');
        $this->server($user)->tool(UpdateTransactionTool::class, ['transaction_id' => $oil->id, 'tags' => ['Combustible', 'Mantenimiento']])->assertOk();
        $this->tag($team, $user, 'Sin usar');

        $this->server($user)->tool(ListTagsTool::class)->assertOk()
            ->assertSee(['"name":"Combustible"', '"name":"Mantenimiento"', '"transactions":1'])->assertDontSee('Sin usar');
    }

    public function test_tags_of_another_household_are_neither_visible_nor_reused(): void
    {
        [$user, $team, $account, $category] = $this->household();
        [$stranger, $strangerTeam, $strangerAccount, $strangerCategory] = $this->household('Ajena');
        $strangerTransaction = $this->transaction($stranger, $strangerAccount, $strangerCategory, 'Gasolina ajena');
        $this->server($stranger)->tool(UpdateTransactionTool::class, ['transaction_id' => $strangerTransaction->id, 'tags' => ['Secreta']])->assertOk();
        $mine = $this->transaction($user, $account, $category, 'Gasolina');

        $this->server($user)->tool(ListTagsTool::class)->assertOk()->assertDontSee('Secreta');
        $this->server($user)->tool(ListTransactionsTool::class, ['tag' => 'Secreta'])->assertOk()->assertDontSee('Gasolina ajena')->assertSee('"total":0');
        $this->server($user)->tool(UpdateTransactionTool::class, ['transaction_id' => $strangerTransaction->id, 'tags' => ['Mia']])->assertHasErrors(['not in this household']);

        $this->server($user)->tool(UpdateTransactionTool::class, ['transaction_id' => $mine->id, 'tags' => ['Secreta']])->assertOk();
        $this->assertSame(1, Label::query()->where('team_id', $team->id)->where('name', 'Secreta')->count());
        $this->assertSame(1, Label::query()->where('team_id', $strangerTeam->id)->where('name', 'Secreta')->count());
        $this->assertSame(['Secreta'], TransactionTags::namesOf($strangerTransaction->fresh('lines.labels'))->all());
    }

    public function test_a_read_only_token_cannot_write_tags(): void
    {
        [$user, , $account, $category] = $this->household();
        $transaction = $this->transaction($user, $account, $category, 'Gasolina');

        $readOnly = LogerServer::actingAs($user->withAccessToken(new AccessToken(['oauth_user_id' => $user->id, 'oauth_scopes' => self::READ_SCOPES])));
        $readOnly->tool(UpdateTransactionTool::class, ['transaction_id' => $transaction->id, 'tags' => ['Combustible']])->assertHasErrors(['read-only']);
        $readOnly->tool(CreateTransactionTool::class, ['type' => 'expense', 'amount' => 10, 'description' => 'Otra', 'account_id' => $account->id, 'category_id' => $category->id, 'tags' => ['Combustible']])->assertHasErrors(['read-only']);

        $this->assertSame(0, Label::query()->count());
    }

    private function server(User $user): mixed
    {
        return LogerServer::actingAs($user->withAccessToken(new AccessToken(['oauth_user_id' => $user->id, 'oauth_scopes' => self::WRITE_SCOPES])));
    }

    /**
     * @return array{User, Team, Account, Category}
     */
    private function household(string $accountName = 'Popular'): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $group = Category::create(['name' => 'Casa', 'team_id' => $team->id, 'resource_type' => 'transactions', 'parent_id' => null, 'depth' => 0, 'index' => 0]);
        $category = Category::create(['name' => 'Carro', 'team_id' => $team->id, 'resource_type' => 'transactions', 'parent_id' => $group->id, 'depth' => 1, 'index' => 0]);
        $account = Account::create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'name' => $accountName,
            'display_id' => str($accountName)->slug('_')->value(),
            'currency_code' => 'DOP',
            'account_detail_type_id' => AccountDetailType::where('name', 'bank')->value('id'),
            'balance_type' => 'DEBIT',
            'type' => 1,
        ]);

        return [$user->fresh(), $team, $account, $category];
    }

    private function tag(Team $team, User $user, string $name): Label
    {
        return Label::query()->create(['team_id' => $team->id, 'user_id' => $user->id, 'name' => $name]);
    }

    private function transaction(User $user, Account $account, Category $category, string $description): Transaction
    {
        $transaction = Transaction::create([
            'team_id' => $account->team_id,
            'user_id' => $user->id,
            'account_id' => $account->id,
            'category_id' => $category->id,
            'date' => '2026-12-06',
            'description' => $description,
            'total' => 1500,
            'direction' => Transaction::DIRECTION_CREDIT,
            'currency_code' => 'DOP',
            'status' => Transaction::STATUS_VERIFIED,
        ]);
        $transaction->createLines([], $transaction->toArray());

        return $transaction;
    }
}
