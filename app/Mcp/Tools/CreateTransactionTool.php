<?php

namespace App\Mcp\Tools;

use App\Domains\Journal\Actions\TransactionCreate;
use App\Domains\Transaction\Models\Transaction;
use App\Mcp\Concerns\InteractsWithTeam;
use App\Mcp\TransactionTags;
use App\Models\Account;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Insane\Journal\Models\Core\Payee;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Title('Create transaction')]
#[Name('create_transaction')]
#[Description('Record a verified expense or income ("registra RD$2,400 de Claro en Teléfono"). Get account_id and category_id from list_accounts_and_categories first; an expense needs a category; optionally tag it (see list_tags). To pay down a loan or property account, send counter_account_id = that account: the expense keeps its category for the budget but does not count as spending. The same transaction sent twice within two minutes is not duplicated.')]
class CreateTransactionTool extends Tool
{
    use InteractsWithTeam;

    private const DUPLICATE_WINDOW_MINUTES = 2;

    public function handle(Request $request, TransactionCreate $creator): Response
    {
        if ($denied = $this->denyWithoutWriteAbility($request)) {
            return $denied;
        }

        $teamId = $this->teamId($request);
        $validated = $request->validate([
            'type' => ['required', 'in:expense,income'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'],
            'description' => ['required', 'string', 'max:255'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('team_id', $teamId)->whereNull('closed_at')],
            'category_id' => ['required_if:type,expense', 'nullable', 'integer', Rule::exists('categories', 'id')->where('team_id', $teamId)->where('resource_type', 'transactions')->whereNotNull('parent_id')],
            'payee_name' => ['nullable', 'string', 'max:191'],
            'counter_account_id' => ['nullable', 'integer', 'prohibited_unless:type,expense', 'different:account_id'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:60'],
        ], [
            'category_id.required_if' => 'An expense needs a category_id.',
            'counter_account_id.prohibited_unless' => 'Only an expense pays into a loan or property account.',
            'counter_account_id.different' => 'The loan or property account must be a different account than account_id.',
        ]);

        $user = $request->user();
        $account = Account::query()->where('team_id', $teamId)->findOrFail($validated['account_id']);
        $trackingAccount = isset($validated['counter_account_id'])
            ? Account::query()->where('accounts.team_id', $teamId)->whereNull('accounts.closed_at')->byDetailTypes(Account::TRACKING_TYPES)->find($validated['counter_account_id'])
            : null;
        if (isset($validated['counter_account_id']) && ! $trackingAccount) {
            return Response::error('counter_account_id must be an open loan or property account of this household. Call list_accounts_and_categories for the ids, or create_account to open one.');
        }
        $date = $validated['date'] ?? $this->today($request)->format('Y-m-d');
        $direction = $validated['type'] === 'income' ? Transaction::DIRECTION_DEBIT : Transaction::DIRECTION_CREDIT;

        $duplicate = Transaction::query()
            ->where('team_id', $teamId)
            ->where('account_id', $account->id)
            ->where('direction', $direction)
            ->where('date', $date)
            ->where('total', $validated['amount'])
            ->where('description', $validated['description'])
            ->where('created_at', '>=', now()->subMinutes(self::DUPLICATE_WINDOW_MINUTES))
            ->latest('id')
            ->first();
        if ($duplicate) {
            return Response::json([...$this->present($duplicate), 'duplicate' => true]);
        }

        $payeeName = filled($validated['payee_name'] ?? null) ? trim($validated['payee_name']) : $trackingAccount?->name;
        $payeeId = $payeeName
            ? Payee::firstOrCreate(['team_id' => $teamId, 'name' => $payeeName], ['user_id' => $user->id])->id
            : null;

        $transaction = $creator->create($user, [
            'account_id' => $account->id,
            'counter_account_id' => $trackingAccount?->id,
            'date' => $date,
            'description' => $validated['description'],
            'total' => $validated['amount'],
            'currency_code' => $account->currency_code,
            'direction' => $direction,
            'status' => Transaction::STATUS_VERIFIED,
            'category_id' => $validated['category_id'] ?? null,
            'payee_id' => $payeeId,
        ]);

        if (! empty($validated['tags'])) {
            TransactionTags::sync($transaction, TransactionTags::resolveIds($teamId, $user->id, $validated['tags']));
        }

        return Response::json([...$this->present(Transaction::query()->findOrFail($transaction->id)), 'duplicate' => false]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Transaction $transaction): array
    {
        $transaction->loadMissing(['account:id,name', 'category:id,name', 'payee:id,name', 'counterAccount', 'lines.labels:labels.id,labels.name']);

        return [
            'id' => $transaction->id,
            'date' => substr((string) $transaction->date, 0, 10),
            'description' => $transaction->description,
            'total' => round((float) (string) $transaction->total, 2),
            'type' => $transaction->direction === Transaction::DIRECTION_DEBIT ? 'income' : 'expense',
            'account' => $transaction->account?->name,
            'category' => $transaction->category?->name,
            'payee' => $transaction->payee?->name,
            'pays_into' => $transaction->counterAccount?->isTracking() ? $transaction->counterAccount->name : null,
            'tags' => TransactionTags::namesOf($transaction)->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'type' => $schema->string()->enum(['expense', 'income'])->required(),
            'amount' => $schema->number()->description('Positive amount in the account currency.')->required(),
            'description' => $schema->string()->description('What it was, e.g. "Claro internet".')->required(),
            'date' => $schema->string()->description('YYYY-MM-DD. Defaults to today in the household time zone.'),
            'account_id' => $schema->integer()->description('Account the money left from or arrived to.')->required(),
            'category_id' => $schema->integer()->description('Budget category. Required for expenses.'),
            'payee_name' => $schema->string()->description('Who was paid or who paid. Created if new.'),
            'counter_account_id' => $schema->integer()->description('Loan or property account this expense pays into, e.g. a loan installment. Defaults the payee to that account name.'),
            'tags' => $schema->array()->items($schema->string())->description('Tag names, e.g. ["combustible"]. Reuse the names from list_tags; new names are created.'),
        ];
    }
}
