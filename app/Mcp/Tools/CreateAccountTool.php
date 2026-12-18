<?php

namespace App\Mcp\Tools;

use App\Domains\Journal\Actions\AccountCreate;
use App\Mcp\Concerns\InteractsWithTeam;
use App\Models\Account;
use App\Models\Setting;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Insane\Journal\Models\Core\AccountDetailType;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Title('Create account')]
#[Name('create_account')]
#[Description('Open an account in the household: a bank, savings or cash account, a credit card, or an off-budget loan or property ("crea la cuenta del préstamo BHD con 433,504.10"). A loan or property counts toward net worth but stays out of the budget; pay a loan down with create_transaction or update_transaction using counter_account_id = the loan. opening_balance is the balance today: for a credit card or loan, what is owed (either sign). Before calling, confirm the name, type, currency and opening balance with the user. Refuses a name already used by an open account and returns its id.')]
class CreateAccountTool extends Tool
{
    use InteractsWithTeam;

    private const TYPES = ['bank', 'savings', 'cash', 'credit_card', 'loan', 'property'];

    public function handle(Request $request, AccountCreate $creator): Response
    {
        if ($denied = $this->denyWithoutWriteAbility($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:'.implode(',', self::TYPES)],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'opening_balance' => ['nullable', 'numeric', 'between:-999999999.99,999999999.99'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'prohibited_unless:type,credit_card'],
            'credit_closing_day' => ['nullable', 'integer', 'between:1,31', 'prohibited_unless:type,credit_card'],
            'credit_payment_days' => ['nullable', 'integer', 'between:0,90', 'prohibited_unless:type,credit_card'],
        ], [
            'type.in' => 'type must be one of: '.implode(', ', self::TYPES).'.',
            'prohibited_unless' => 'Only a credit card takes :attribute.',
        ]);

        $teamId = $this->teamId($request);
        $name = trim($validated['name']);
        $existing = Account::query()->where('team_id', $teamId)->whereNull('closed_at')->where('name', $name)->first();
        if ($existing) {
            return Response::error("The household already has an open account named {$existing->name} (id {$existing->id}); use that one.");
        }

        $detailType = AccountDetailType::query()->where('name', $validated['type'])->whereIn('team_id', [0, $teamId])->orderByDesc('team_id')->first();
        if (! $detailType) {
            return Response::error("Loger has no {$validated['type']} account type set up yet.");
        }

        $settings = Setting::getByTeam($teamId);
        $currencyCode = strtoupper($validated['currency_code'] ?? '') ?: (strtoupper(trim((string) ($settings['team_primary_currency_code'] ?? ''))) ?: 'DOP');

        $account = $creator->create($request->user(), [
            ...collect($validated)->only(['credit_limit', 'credit_closing_day', 'credit_payment_days'])->filter(fn ($value) => $value !== null)->all(),
            'name' => $name,
            'display_id' => Str::slug($name),
            'account_detail_type_id' => $detailType->id,
            'currency_code' => $currencyCode,
            'opening_balance' => $validated['opening_balance'] ?? 0,
        ]);

        return Response::json([
            'id' => $account->id,
            'name' => $account->name,
            'type' => $validated['type'],
            'currency_code' => $account->currency_code,
            'balance' => round((float) Account::query()->findOrFail($account->id)->balance, 2),
            'on_budget' => ! $account->isTracking(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'name' => $schema->string()->description('Name of the account, e.g. "Préstamo BHD 2220".')->required(),
            'type' => $schema->string()->enum(self::TYPES)->description('loan and property are off-budget tracking accounts.')->required(),
            'currency_code' => $schema->string()->description('ISO code, e.g. DOP or USD. Defaults to the household primary currency.'),
            'opening_balance' => $schema->number()->description('Balance today. For a credit card or loan, the amount owed.'),
            'credit_limit' => $schema->number()->description('Credit card only.'),
            'credit_closing_day' => $schema->integer()->description('Credit card only: day of the month the statement closes.'),
            'credit_payment_days' => $schema->integer()->description('Credit card only: days from the closing to the due date.'),
        ];
    }
}
