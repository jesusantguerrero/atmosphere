<?php

namespace Tests\Feature\Finance;

use App\Domains\Budget\Data\BudgetReservedNames;
use App\Domains\Journal\Actions\AccountDetailTypesCreate;
use App\Domains\Transaction\Services\CreditCardReportService;
use App\Models\Account;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Insane\Journal\Models\Core\AccountDetailType;
use Insane\Journal\Models\Core\Category;
use Insane\Journal\Models\Core\Payee;
use Tests\TestCase;

/**
 * Regression: a statement only counted the credits dated exactly on the cut day, so the
 * cashback a bank pays during the cycle never showed as a discount nor lowered the total.
 */
class CreditCardCycleDiscountsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $teamId;

    private int $readyToAssignId;

    private int $groceriesId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-28 12:00:00');
        (new AccountDetailTypesCreate)->create();
        $this->user = User::factory()->withPersonalTeam()->create();
        $this->teamId = $this->user->ownedTeams()->first()->id;
        $this->user->forceFill(['current_team_id' => $this->teamId])->save();
        $this->readyToAssignId = $this->categoryId(BudgetReservedNames::READY_TO_ASSIGN->value);
        $this->groceriesId = $this->categoryId('Cycle groceries');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cashback_credited_during_the_cycle_counts_as_discount(): void
    {
        $card = $this->createCard();
        $this->addLine($card, '2026-10-25', -1, 1000, $this->groceriesId);
        $this->addLine($card, '2026-10-30', 1, 70, $this->readyToAssignId);
        $this->addLine($card, '2026-11-10', 1, 30, $this->readyToAssignId);

        $cycle = $this->cycle($card);

        $this->assertEqualsWithDelta(100, (float) $cycle->discount, 0.001);
        $this->assertEqualsWithDelta(1000, (float) $cycle->subtotal, 0.001);
        $this->assertEqualsWithDelta(900, (float) $cycle->total, 0.001);
    }

    public function test_cashback_on_a_cut_day_belongs_only_to_the_statement_that_closes_that_day(): void
    {
        $card = $this->createCard();
        $this->addLine($card, '2026-09-25', -1, 500, $this->groceriesId);
        $this->addLine($card, '2026-10-20', 1, 40, $this->readyToAssignId);
        $this->addLine($card, '2026-10-25', -1, 1000, $this->groceriesId);
        $this->addLine($card, '2026-11-20', 1, 60, $this->readyToAssignId);
        $this->addLine($card, '2026-11-21', 1, 5, $this->readyToAssignId);

        $this->assertEqualsWithDelta(60, (float) $this->cycle($card)->discount, 0.001);
        $this->assertEqualsWithDelta(40, (float) $this->cycle($card, 1)->discount, 0.001);
    }

    public function test_payments_and_balance_adjustments_are_not_discounts(): void
    {
        $card = $this->createCard();
        $this->addLine($card, '2026-10-25', -1, 1000, $this->groceriesId);
        $this->addLine($card, '2026-11-05', 1, 800, $this->readyToAssignId, ['is_transfer' => true]);
        $this->addLine($card, '2026-11-06', 1, 300, $this->readyToAssignId, ['description' => 'Loger adjustment']);
        $this->addLine($card, '2026-11-07', 1, 200, $this->readyToAssignId, ['payee' => 'Loger adjustment']);
        $this->addLine($card, '2026-11-08', 1, 25, $this->readyToAssignId, ['payee' => 'cashback sirena']);

        $cycle = $this->cycle($card);

        $this->assertEqualsWithDelta(25, (float) $cycle->discount, 0.001);
        $this->assertEqualsWithDelta(975, (float) $cycle->total, 0.001);
    }

    public function test_more_credits_than_purchases_is_not_a_debt(): void
    {
        $card = $this->createCard();
        $this->addLine($card, '2026-10-25', -1, 100, $this->groceriesId);
        $this->addLine($card, '2026-11-10', 1, 400, $this->readyToAssignId);

        $cycle = $this->cycle($card);

        $this->assertEqualsWithDelta(400, (float) $cycle->discount, 0.001);
        $this->assertEqualsWithDelta(0, (float) $cycle->total, 0.001);
    }

    public function test_asking_for_one_card_leaves_the_others_out(): void
    {
        $card = $this->createCard();
        $other = $this->createCard('Other card');
        $this->addLine($card, '2026-10-25', -1, 1000, $this->groceriesId);
        $this->addLine($other, '2026-11-20', 1, 15, $this->readyToAssignId);

        $cycles = app(CreditCardReportService::class)->creditCardCycleByAccount($this->teamId, '2026-11-01', 0, $card->id);

        $this->assertSame([$card->id], $cycles->pluck('id')->all());
    }

    public function test_generated_cycle_shows_the_cashback_in_the_report(): void
    {
        $card = $this->createCard();
        $this->addLine($card, '2026-10-25', -1, 1000, $this->groceriesId);
        $this->addLine($card, '2026-11-10', 1, 30, $this->readyToAssignId);

        $this->artisan('bg:generate-billing-cycles', ['date' => '2026-11'])->assertSuccessful();

        $report = app(CreditCardReportService::class)->getBillingCyclesByCardInPeriod($this->teamId, '2026-11-01', '2026-11-30');
        $this->assertEqualsWithDelta(30, (float) $report['discountTotal'], 0.001);
        $this->assertEqualsWithDelta(970, (float) $report['total'], 0.001);
    }

    private function cycle(Account $card, int $monthsBack = 0): object
    {
        return app(CreditCardReportService::class)
            ->creditCardCycleByAccount($this->teamId, '2026-11-01', $monthsBack)
            ->firstWhere('id', $card->id);
    }

    private function createCard(string $name = 'Visa Gold'): Account
    {
        return Account::create([
            'team_id' => $this->teamId,
            'user_id' => $this->user->id,
            'name' => $name,
            'currency_code' => 'DOP',
            'account_detail_type_id' => AccountDetailType::where('name', AccountDetailType::CREDIT_CARD)->value('id'),
            'credit_closing_day' => 20,
            'credit_limit' => 50000,
        ]);
    }

    private function categoryId(string $name): int
    {
        return Category::query()->where('team_id', $this->teamId)->where('name', $name)->value('id')
            ?? Category::create([
                'team_id' => $this->teamId,
                'user_id' => $this->user->id,
                'name' => $name,
                'display_id' => str($name)->slug('_')->toString(),
                'resource_type' => 'transactions',
            ])->id;
    }

    /**
     * @param  array{is_transfer?: bool, description?: string, payee?: string}  $attributes
     */
    private function addLine(Account $card, string $date, int $type, float $amount, int $categoryId, array $attributes = []): void
    {
        $payeeId = isset($attributes['payee'])
            ? Payee::create(['team_id' => $this->teamId, 'user_id' => $this->user->id, 'name' => $attributes['payee']])->id
            : null;
        $description = $attributes['description'] ?? 'Card movement';
        $transactionId = DB::table('transactions')->insertGetId([
            'team_id' => $this->teamId,
            'user_id' => $this->user->id,
            'account_id' => $card->id,
            'payee_id' => $payeeId,
            'date' => $date,
            'description' => $description,
            'direction' => $type === 1 ? 'DEPOSIT' : 'WITHDRAW',
            'total' => $amount,
            'currency_code' => 'DOP',
            'status' => 'verified',
            'is_transfer' => $attributes['is_transfer'] ?? false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('transaction_lines')->insert([
            'transaction_id' => $transactionId,
            'team_id' => $this->teamId,
            'user_id' => $this->user->id,
            'account_id' => $card->id,
            'category_id' => $categoryId,
            'payee_id' => $payeeId,
            'date' => $date,
            'concept' => $description,
            'type' => $type,
            'amount' => $amount,
            'index' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
