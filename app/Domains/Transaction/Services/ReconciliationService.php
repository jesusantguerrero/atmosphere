<?php

namespace App\Domains\Transaction\Services;

use App\Domains\AppCore\Models\Category;
use App\Domains\Budget\Data\BudgetReservedNames;
use App\Domains\Transaction\Data\ReconciliationParamsData;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Models\TransactionLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Insane\Journal\Models\Accounting\Reconciliation;
use Insane\Journal\Models\Accounting\ReconciliationEntry;
use Insane\Journal\Models\Core\Account;
use Insane\Journal\Models\Core\AccountDetailType;
use Insane\Journal\Models\Core\Payee;
use Insane\Journal\Models\Core\Transaction as CoreTransaction;

class ReconciliationService
{
    /**
     * @param  array<int, int>  $reconciliationIds
     * @return Collection<int, float>
     */
    public function pendingDifferences(array $reconciliationIds): Collection
    {
        if ($reconciliationIds === []) {
            return collect();
        }

        return Reconciliation::query()
            ->whereKey($reconciliationIds)
            ->where('status', Reconciliation::STATUS_PENDING)
            ->select(['id', 'amount'])
            ->addSelect(['ledger_balance' => TransactionLine::query()
                ->selectRaw('COALESCE(SUM(transaction_lines.amount * transaction_lines.type), 0)')
                ->join('transactions', 'transactions.id', 'transaction_lines.transaction_id')
                ->where('transactions.status', CoreTransaction::STATUS_VERIFIED)
                ->whereColumn('transaction_lines.account_id', 'reconciliations.account_id')
                ->whereColumn('transaction_lines.date', '<=', 'reconciliations.date'),
            ])
            ->get()
            ->mapWithKeys(fn (Reconciliation $reconciliation): array => [
                $reconciliation->id => (float) $reconciliation->ledger_balance - (float) $reconciliation->amount,
            ]);
    }

    /**
     * Account balance as of a given date (verified lines only). Reconciling
     * against the CURRENT balance made any reconciliation dated in the past —
     * a statement from two months ago, say — report a meaningless difference.
     */
    public function balanceAsOf(Account $account, string $date): float
    {
        return (float) $account->transactionLines()
            ->join('transactions', 'transactions.id', 'transaction_lines.transaction_id')
            ->where('transactions.status', CoreTransaction::STATUS_VERIFIED)
            ->where('transaction_lines.date', '<=', $date)
            ->sum(DB::raw('amount * type'));
    }

    /**
     * The cross-account hub: one row per account with its latest reconciliation (date, status, leftover
     * difference) and how many verified movements are still unreconciled, most stale first (never reconciled on
     * top, then the longest since the last one). Same figures as the web's hub page.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function hubRows(int $teamId): Collection
    {
        $today = now()->format('Y-m-d');
        $accounts = Account::getByDetailTypes($teamId, AccountDetailType::ALL)
            ->reject(fn (Account $account) => $account->closed_at !== null)
            ->values()
            ->load('detailType');
        $pendingDifferences = $this->pendingDifferences($accounts
            ->pluck('reconciliationLast')
            ->filter(fn ($reconciliation) => $reconciliation?->status === Reconciliation::STATUS_PENDING)
            ->pluck('id')->all());

        // One grouped COUNT: verified lines up to today not yet attached to any reconciliation entry.
        $unreconciled = DB::table('transaction_lines')
            ->join('transactions', 'transactions.id', 'transaction_lines.transaction_id')
            ->leftJoin('reconciliation_entries', 'reconciliation_entries.transaction_line_id', 'transaction_lines.id')
            ->where('transactions.status', CoreTransaction::STATUS_VERIFIED)
            ->whereNull('reconciliation_entries.id')
            ->where('transactions.date', '<=', $today)
            ->whereIn('transaction_lines.account_id', $accounts->pluck('id')->all())
            ->groupBy('transaction_lines.account_id')
            ->selectRaw('transaction_lines.account_id as account_id, COUNT(*) as cnt')
            ->pluck('cnt', 'account_id');

        return $accounts->map(function ($account) use ($unreconciled, $pendingDifferences) {
            $last = $account->reconciliationLast;
            $lastDate = $last?->date ? Carbon::parse($last->date) : null;

            return [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->detailType?->name,
                'balance' => (float) $account->balance,
                'currency_code' => $account->currency_code,
                'last_id' => $last?->id,
                'last_date' => $lastDate?->format('Y-m-d'),
                'last_status' => $last?->status,
                'last_difference' => $last ? $pendingDifferences->get($last->id, (float) $last->difference) : null,
                'days_since' => $lastDate ? (int) $lastDate->startOfDay()->diffInDays(now()->startOfDay()) : null,
                'unreconciled_count' => (int) ($unreconciled[$account->id] ?? 0),
            ];
        })
            ->sortByDesc(fn ($row) => $row['days_since'] === null ? PHP_INT_MAX : $row['days_since'])
            ->values();
    }

    public function listHistoryOf(Account $account)
    {
        return Reconciliation::where([
            'team_id' => $account->team_id,
            'account_id' => $account->id,
        ])
            ->addSelect([
                'total_transactions' => ReconciliationEntry::selectRaw('COUNT(id)')->whereColumn('reconciliation_id', 'reconciliations.id'),
                'matched_transactions' => ReconciliationEntry::selectRaw('COUNT(id)')->whereColumn('reconciliation_id', 'reconciliations.id')->where('matched', true),
            ])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
    }

    public function create(Account $account, ReconciliationParamsData $params): Reconciliation
    {
        return DB::transaction(function () use ($account, $params): Reconciliation {
            $transactions = $account->transactionsToReconcile(null, $params->date);

            if ($dateReconciliation = $this->getByDate($account->team_id, $account->id, $params->date)) {
                $this->update($dateReconciliation, $params);

                return $dateReconciliation;
            }

            $diff = round($this->balanceAsOf($account, $params->date) - $params->balance, 2);
            $reconciliation = Reconciliation::create([
                'user_id' => $params->user_id,
                'team_id' => $account->team_id,
                'account_id' => $account->id,
                'date' => $params->date,
                'amount' => $params->balance,
                'difference' => $diff,
                'status' => $diff ? Reconciliation::STATUS_PENDING : Reconciliation::STATUS_COMPLETED,
            ]);

            $reconciliation->createEntries($transactions->toArray());

            return $reconciliation;
        });
    }

    public function update(Reconciliation $reconciliation, ReconciliationParamsData $params): Reconciliation
    {
        return DB::transaction(function () use ($reconciliation, $params): Reconciliation {
            $wasCompleted = $reconciliation->status === Reconciliation::STATUS_COMPLETED;
            $extraTransactions = $reconciliation->account->transactionsToReconcile(null, $reconciliation->date);
            $diff = round($this->balanceAsOf($reconciliation->account, $reconciliation->date) - $params->balance, 2);

            $reconciliation->update([
                'amount' => $params->balance,
                'difference' => $diff,
                'status' => $diff ? Reconciliation::STATUS_PENDING : Reconciliation::STATUS_COMPLETED,
            ]);

            if (count($extraTransactions)) {
                $reconciliation->addEntries($extraTransactions->toArray());
            }

            if ($wasCompleted || $reconciliation->status === Reconciliation::STATUS_COMPLETED) {
                $reconciliation->checkStatus();
            }

            return $reconciliation;
        });
    }

    public function isLatestOfAccount(Reconciliation $reconciliation): bool
    {
        $latest = Reconciliation::query()
            ->where(['team_id' => $reconciliation->team_id, 'account_id' => $reconciliation->account_id])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first(['id']);

        return $latest?->id === $reconciliation->id;
    }

    /** Puts a completed reconciliation back in progress: nothing stays matched and the difference is recomputed. */
    public function reopen(Reconciliation $reconciliation): Reconciliation
    {
        return DB::transaction(function () use ($reconciliation): Reconciliation {
            $reconciliation->update([
                'status' => Reconciliation::STATUS_PENDING,
                'difference' => round($this->balanceAsOf($reconciliation->account, $reconciliation->date) - (float) $reconciliation->amount, 2),
            ]);
            $reconciliation->checkStatus();

            return $reconciliation;
        });
    }

    /** Moves a pending reconciliation to another date, rebuilding its entries for the new range and keeping the matches that still apply. */
    public function changeDate(Reconciliation $reconciliation, string $date): Reconciliation
    {
        return DB::transaction(function () use ($reconciliation, $date): Reconciliation {
            $keptMatchedLineIds = $reconciliation->entries()->where('matched', true)->pluck('transaction_line_id');

            $reconciliation->update(['date' => $date]);
            $reconciliation->entries()->delete();
            $reconciliation->createEntries($reconciliation->account->transactionsToReconcile(null, $date)->toArray());
            $reconciliation->entries()->whereIn('transaction_line_id', $keptMatchedLineIds)->update(['matched' => true]);
            $reconciliation->update([
                'difference' => round($this->balanceAsOf($reconciliation->account, $date) - (float) $reconciliation->amount, 2),
            ]);

            return $reconciliation;
        });
    }

    public function delete(Reconciliation $reconciliation): Reconciliation
    {
        return DB::transaction(function () use ($reconciliation): Reconciliation {
            $entries = $reconciliation->entries()->select(['id', 'transaction_line_id'])->get();

            TransactionLine::whereIn('id', $entries->pluck('transaction_line_id'))
                ->update([
                    'matched' => false,
                ]);

            $reconciliation->entries()->whereIn('id', $entries->pluck('id'))->delete();

            $reconciliation->delete();

            return $reconciliation;
        });
    }

    /**
     * Book a "plug" transaction equal to the leftover difference so the account
     * ledger agrees with the statement, then close the reconciliation. This is
     * the escape hatch for a gap the user can't track down line by line.
     *
     * The difference is recomputed from the balance the user is currently
     * looking at ($params->balance) so the plug always matches the on-screen
     * number, never a stale stored value. The plug is dated at the statement
     * date (not today) so balanceAsOf() genuinely reconciles and the next
     * month's reconciliation builds on a correct balance.
     *
     * Completion goes through syncTransactions()/addEntries() — NOT the vendor
     * Reconciliation::addEntry(), which references an undefined $items and never
     * recomputes the difference, so completing through it was unreliable.
     */
    public function saveAdjustment(Reconciliation $reconciliation, ReconciliationParamsData $params): Reconciliation
    {
        return DB::transaction(function () use ($reconciliation, $params) {
            $diff = round($this->balanceAsOf($reconciliation->account, $reconciliation->date) - $params->balance, 2);

            if (abs($diff) >= 0.005) {
                Transaction::createTransaction([
                    'team_id' => $reconciliation->team_id,
                    'user_id' => $reconciliation->user_id,
                    'account_id' => $reconciliation->account_id,
                    // Resolved here instead of letting the journal create it from a `payee_label`: that key (like
                    // `items`) is not a column, and outside production the model refuses unknown attributes.
                    'payee_id' => Payee::findOrCreateByName(['team_id' => $reconciliation->team_id, 'user_id' => $reconciliation->user_id], 'Loger adjustment')->id,
                    'date' => Carbon::parse($reconciliation->date)->format('Y-m-d'),
                    'currency_code' => $reconciliation->account->currency_code,
                    'category_id' => Category::findOrCreateByName($reconciliation, BudgetReservedNames::READY_TO_ASSIGN->value),
                    'description' => 'Loger adjustment',
                    'direction' => $diff > 0 ? Transaction::DIRECTION_CREDIT : Transaction::DIRECTION_DEBIT,
                    'status' => Transaction::STATUS_VERIFIED,
                    'total' => abs($diff),
                ]);
            }

            // Record the (now matched) statement balance and close it out. Rebuild
            // entries from the current unreconciled lines — which now include the
            // plug — with status already completed, so every entry/line is marked
            // matched by checkStatus().
            $reconciliation->update([
                'amount' => $params->balance,
                'difference' => 0,
                'status' => Reconciliation::STATUS_COMPLETED,
            ]);

            $this->syncTransactions($reconciliation);

            return $reconciliation;
        });
    }

    public function checkLine(Reconciliation $reconciliation, ReconciliationEntry $line, bool $matched = false)
    {
        $reconciliation->entries()->where('id', $line->id)->update([
            'matched' => $matched,
        ]);

        return $reconciliation;
    }

    public function syncTransactions(Reconciliation $reconciliation): Reconciliation
    {
        $extraTransactions = $reconciliation->account->transactionsToReconcile(null, $reconciliation->date);
        $reconciliation->addEntries($extraTransactions->toArray());
        $reconciliation->update([
            'difference' => round($this->balanceAsOf($reconciliation->account, $reconciliation->date) - (float) $reconciliation->amount, 2),
        ]);

        if ($reconciliation->status === Reconciliation::STATUS_COMPLETED) {
            $reconciliation->checkStatus();
        }

        return $reconciliation;
    }

    public function checkOpenReconciliation(Account $account, Transaction|CoreTransaction $transaction): void
    {
        $pendingReconciliations = Reconciliation::where([
            'account_id' => $account->id,
            'status' => Reconciliation::STATUS_PENDING,
        ])
            ->where('date', '>=', $transaction->date)
            ->get();

        foreach ($pendingReconciliations as $pendingReconciliation) {
            $this->syncTransactions($pendingReconciliation);
        }
    }

    public function getByDate($teamId, $accountId, $date)
    {
        return Reconciliation::where([
            'team_id' => $teamId,
            'account_id' => $accountId,
            'date' => $date,
        ])
            ->first();
    }
}
