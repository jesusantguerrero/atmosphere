<?php

namespace Tests\Feature\Finance;

use App\Domains\Journal\Actions\AccountDetailTypesCreate;
use App\Models\Account;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Insane\Journal\Models\Core\AccountDetailType;
use Insane\Journal\Models\Core\Transaction;
use Tests\TestCase;

class StartingBalanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        // The listener hands the journal extra keys it ignores, as production does.
        Model::preventSilentlyDiscardingAttributes(false);
        (new AccountDetailTypesCreate)->create();
        $this->user = User::factory()->withPersonalTeam()->create();
        $this->team = $this->user->ownedTeams()->first();
        $this->user->forceFill(['current_team_id' => $this->team->id])->save();
    }

    protected function tearDown(): void
    {
        Model::preventSilentlyDiscardingAttributes(true);
        parent::tearDown();
    }

    public function test_a_loan_opens_as_debt_whatever_sign_was_typed(): void
    {
        foreach ([433504.10, -433504.10] as $opening) {
            $loan = $this->account('loan', $opening);

            $this->assertEqualsWithDelta(-433504.10, (float) $loan->fresh()->balance, 0.001, "opening {$opening}");
            $this->assertNull($this->startingBalance($loan)->category_id);
        }
    }

    public function test_a_credit_card_opens_as_debt_whatever_sign_was_typed(): void
    {
        foreach ([30000, -30000] as $opening) {
            $card = $this->account('credit_card', $opening);

            $this->assertEqualsWithDelta(-30000, (float) $card->fresh()->balance, 0.001, "opening {$opening}");
        }
    }

    public function test_a_bank_account_keeps_the_sign_typed(): void
    {
        $bank = $this->account('bank', 12500);
        $overdrawn = $this->account('bank', -800);

        $this->assertEqualsWithDelta(12500, (float) $bank->fresh()->balance, 0.001);
        $this->assertNotNull($this->startingBalance($bank)->category_id);
        $this->assertEqualsWithDelta(-800, (float) $overdrawn->fresh()->balance, 0.001);
        $this->assertNull($this->startingBalance($overdrawn)->category_id);
    }

    public function test_a_property_opens_as_an_asset_outside_the_budget(): void
    {
        $property = $this->account('property', 2500000);

        $this->assertEqualsWithDelta(2500000, (float) $property->fresh()->balance, 0.001);
        $this->assertNull($this->startingBalance($property)->category_id);
    }

    private function account(string $detailType, float $opening): Account
    {
        return Account::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'name' => "{$detailType} {$opening}",
            'currency_code' => 'DOP',
            'account_detail_type_id' => AccountDetailType::where('name', $detailType)->value('id'),
            'opening_balance' => $opening,
        ]);
    }

    private function startingBalance(Account $account): Transaction
    {
        return Transaction::where('account_id', $account->id)->where('description', 'Starting Balance')->sole();
    }
}
