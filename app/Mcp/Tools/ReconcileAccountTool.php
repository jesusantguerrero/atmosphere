<?php

namespace App\Mcp\Tools;

use App\Domains\Transaction\Data\ReconciliationParamsData;
use App\Domains\Transaction\Services\ReconciliationService;
use App\Mcp\Concerns\InteractsWithTeam;
use App\Models\Account;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Insane\Journal\Models\Accounting\Reconciliation;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Title('Reconcile account')]
#[Name('reconcile_account')]
#[Description('Reconcile one account against the balance the bank shows ("concilia Personal en RD$100,440.95"). Send the balance from the bank app or statement and the date it is as of (defaults to today). When Loger has the same balance on that date the reconciliation is completed and its movements are marked reconciled; otherwise it stays pending with the difference (Loger minus bank), so look for the missing or wrong movements with list_transactions, fix them and call it again with the same date. Confirm the account, balance and date with the user before calling.')]
class ReconcileAccountTool extends Tool
{
    use InteractsWithTeam;

    public function handle(Request $request, ReconciliationService $reconciliations): Response
    {
        if ($denied = $this->denyWithoutWriteAbility($request)) {
            return $denied;
        }

        $teamId = $this->teamId($request);
        $today = $this->today($request)->format('Y-m-d');
        $validated = $request->validate([
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('team_id', $teamId)->whereNull('closed_at')],
            'balance' => ['required', 'numeric', 'min:-999999999.99', 'max:999999999.99'],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
        ], [
            'account_id.exists' => 'That account is not an open account of this household. Call list_accounts_and_categories for the ids.',
            'date.before_or_equal' => 'The date cannot be in the future: send the date the bank balance is as of.',
        ]);

        $account = Account::query()->where('team_id', $teamId)->findOrFail($validated['account_id']);
        $date = $validated['date'] ?? $today;

        $reconciliation = $reconciliations->create($account, new ReconciliationParamsData(
            account_id: $account->id,
            balance: (float) $validated['balance'],
            date: $date,
            user_id: $request->user()->id,
        ))->refresh();

        $completed = $reconciliation->status === Reconciliation::STATUS_COMPLETED;

        return Response::json([
            'reconciliation_id' => $reconciliation->id,
            'account' => $account->name,
            'date' => $date,
            'bank_balance' => round((float) $reconciliation->amount, 2),
            'loger_balance' => round($reconciliations->balanceAsOf($account, $date), 2),
            'difference' => round((float) $reconciliation->difference, 2),
            'status' => $reconciliation->status,
            'movements' => $reconciliation->entries()->count(),
            'next' => $completed
                ? 'Reconciled: Loger matches the bank on this date.'
                : 'Pending: Loger and the bank differ by the difference. Find the missing or wrong movements up to this date, fix them and call reconcile_account again with the same date.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'account_id' => $schema->integer()->description('Account id from list_accounts_and_categories or list_reconciliations.')->required(),
            'balance' => $schema->number()->description('Balance the bank shows, in the account currency. A credit card owed balance is negative (e.g. -30848.17).')->required(),
            'date' => $schema->string()->description('YYYY-MM-DD the bank balance is as of. Defaults to today.'),
        ];
    }
}
