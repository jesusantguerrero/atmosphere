<?php

namespace Tests\Feature\Mcp;

use App\Domains\Journal\Actions\AccountDetailTypesCreate;
use App\Domains\Transaction\Models\Transaction;
use App\Mcp\Servers\LogerServer;
use App\Mcp\Tools\DeleteTransactionTool;
use App\Models\Account;
use App\Models\Team;
use App\Models\User;
use App\Providers\PassportServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Insane\Journal\Models\Core\AccountDetailType;
use Insane\Journal\Models\Core\TransactionLine;
use Laravel\Passport\AccessToken;
use Tests\TestCase;

/**
 * Deleting a duplicate from Claude: a preview with a token first, and only that token deletes.
 */
class McpDeleteTransactionTest extends TestCase
{
    use RefreshDatabase;

    private const WRITE_SCOPES = [PassportServiceProvider::READ_SCOPE, PassportServiceProvider::WRITE_SCOPE];

    protected function setUp(): void
    {
        parent::setUp();
        app(AccountDetailTypesCreate::class)->create();
    }

    public function test_a_transaction_is_deleted_only_with_the_token_of_its_preview(): void
    {
        [$user, $account] = $this->household();
        $duplicate = $this->transaction($user, $account, ['description' => 'Hetzner Online GmbH', 'total' => 94.86, 'currency_code' => 'USD', 'direction' => Transaction::DIRECTION_DEBIT]);
        $kept = $this->transaction($user, $account, ['description' => 'Hetzner Online GmbH (US$94.86 x 60.40)', 'total' => 5729.54]);

        $token = DeleteTransactionTool::token($duplicate->fresh());
        $this->server($user)->tool(DeleteTransactionTool::class, ['transaction_id' => $duplicate->id])->assertOk()
            ->assertSee(['"preview":true', '"total":94.86', '"currency_code":"USD"', '"direction":"income"', '"token":"'.$token.'"']);
        $this->assertTrue(Transaction::query()->whereKey($duplicate->id)->exists());

        $this->server($user)->tool(DeleteTransactionTool::class, ['transaction_id' => $kept->id, 'token' => $token])->assertHasErrors(['does not match']);
        $this->server($user)->tool(DeleteTransactionTool::class, ['transaction_id' => $duplicate->id, 'token' => $token])->assertOk()->assertSee('"deleted":true');

        $this->assertFalse(Transaction::query()->whereKey($duplicate->id)->exists());
        $this->assertSame(0, TransactionLine::query()->where('transaction_id', $duplicate->id)->count());
        $this->assertTrue(Transaction::query()->whereKey($kept->id)->exists());
    }

    public function test_a_stale_token_another_household_or_a_read_only_connection_deletes_nothing(): void
    {
        [$user, $account] = $this->household();
        $transaction = $this->transaction($user, $account);
        $token = DeleteTransactionTool::token($transaction->fresh());
        $transaction->forceFill(['total' => 4300])->save();
        [$stranger] = $this->household();

        $this->server($user)->tool(DeleteTransactionTool::class, ['transaction_id' => $transaction->id, 'token' => $token])->assertHasErrors(['does not match']);
        $this->server($stranger)->tool(DeleteTransactionTool::class, ['transaction_id' => $transaction->id])->assertHasErrors(['not in this household']);
        LogerServer::actingAs($user->withAccessToken(new AccessToken(['oauth_user_id' => $user->id, 'oauth_scopes' => [PassportServiceProvider::READ_SCOPE]])))
            ->tool(DeleteTransactionTool::class, ['transaction_id' => $transaction->id])
            ->assertHasErrors(['read-only']);

        $this->assertTrue(Transaction::query()->whereKey($transaction->id)->exists());
    }

    private function server(User $user): mixed
    {
        return LogerServer::actingAs($user->withAccessToken(new AccessToken(['oauth_user_id' => $user->id, 'oauth_scopes' => self::WRITE_SCOPES])));
    }

    /**
     * @return array{User, Account}
     */
    private function household(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        return [$user->fresh(), $this->account($team, $user)];
    }

    private function account(Team $team, User $user): Account
    {
        return Account::forceCreate([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'name' => 'BHD Visa Mi Pais',
            'display_id' => 'bhd_visa_mi_pais',
            'currency_code' => 'DOP',
            'account_detail_type_id' => AccountDetailType::where('name', 'bank')->value('id'),
            'balance_type' => 'DEBIT',
            'type' => 1,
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
            'date' => '2026-08-29',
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
