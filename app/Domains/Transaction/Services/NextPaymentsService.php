<?php

namespace App\Domains\Transaction\Services;

use App\Domains\Budget\Models\BudgetTarget;
use App\Domains\Budget\Services\LoanReminderService;
use App\Domains\Transaction\Models\BillingCycle;
use App\Domains\Transaction\Models\NextPaymentDismissal;
use App\Domains\Transaction\Models\Transaction;
use App\Models\Account;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Insane\Journal\Models\Core\AccountDetailType;

class NextPaymentsService
{
    public function getNextPayments(int $teamId, ?string $date = null): Collection
    {
        $currentDate = $date ? Carbon::parse($date) : Carbon::now();
        $endDate = $currentDate->copy()->addMonths(2)->endOfMonth();

        // Items the user dismissed for a given month ("ya lo pagué en otra
        // cuenta"), keyed by synthetic payment id + period. Recurring items
        // reappear the next month on their own.
        $dismissed = NextPaymentDismissal::where('team_id', $teamId)
            ->get()
            ->map(fn ($d) => $d->payment_key.'|'.$d->period)
            ->flip();

        return $this->withoutPaid($teamId, collect([
            ...$this->getUnpaidBudgetCategories($teamId, $currentDate, $endDate),
            ...$this->getUpcomingCreditCardPayments($teamId, $currentDate, $endDate),
            ...$this->getPlannedTransactions($teamId, $currentDate, $endDate),
        ]), $currentDate->format('Y-m-d'))
            ->reject(function ($payment) use ($dismissed) {
                $period = substr((string) ($payment['due_date'] ?? ''), 0, 7);

                return $dismissed->has(($payment['id'] ?? '').'|'.$period);
            })
            ->sortBy('due_date')
            ->values();
    }

    /**
     * Drop budget reminders and planned payments that a verified transaction
     * already paid, however it was recorded (see PaymentMatcher).
     *
     * @param  Collection<int, array<string, mixed>>  $payments
     * @return Collection<int, array<string, mixed>>
     */
    private function withoutPaid(int $teamId, Collection $payments, string $today): Collection
    {
        $matcher = app(PaymentMatcher::class);
        $items = $payments
            ->filter(fn (array $payment) => isset($payment['due_date'])
                && ($payment['type'] === 'planned_transaction'
                    || ($payment['type'] === 'budget_category' && ($payment['metadata']['target_type'] ?? null) !== BudgetTarget::TYPE_LOAN)))
            ->map(fn (array $payment) => [
                'id' => $payment['id'],
                'total' => (float) $payment['total'],
                'due_date' => $payment['due_date'],
                'direction' => $payment['direction'] ?? Transaction::DIRECTION_CREDIT,
                'keys' => [
                    'category_id' => $payment['category_id'] ?? null,
                    'payee_id' => $payment['payee_id'] ?? null,
                    'counter_account_id' => $payment['counter_account_id'] ?? null,
                ],
                'window' => $matcher->windowFor($payment['due_date'], $payment['type'], $today),
                'overpay' => $payment['type'] === 'budget_category',
            ])
            ->values();

        if ($items->isEmpty()) {
            return $payments;
        }

        $candidates = $matcher->candidates(
            $teamId,
            $items->min(fn (array $item) => $item['window'][0]),
            $items->max(fn (array $item) => $item['window'][1]),
        );
        $paid = $matcher->allocate($items, $candidates);
        $this->followBillAmounts($teamId, $payments, $paid, $candidates);

        return $payments->reject(fn (array $payment) => isset($paid[$payment['id']]))->values();
    }

    /**
     * A budget reminder settled by a single payment above its tolerance takes that
     * amount as its new target once the previous month was paid the same (the
     * provider raised the price; one bigger payment alone could be two months at once).
     *
     * @param  Collection<int, array<string, mixed>>  $payments
     * @param  array<string, list<int>>  $paid
     * @param  Collection<int, object>  $candidates
     */
    private function followBillAmounts(int $teamId, Collection $payments, array $paid, Collection $candidates): void
    {
        $payments->where('type', 'budget_category')
            ->filter(fn (array $payment) => count($paid[$payment['id']] ?? []) === 1)
            ->each(function (array $payment) use ($teamId, $paid, $candidates) {
                $amountPaid = (float) $candidates->firstWhere('id', $paid[$payment['id']][0])?->total;
                $target = (float) $payment['total'];
                if ($amountPaid <= $target * (1 + PaymentMatcher::TOLERANCE)) {
                    return;
                }

                $previousMonth = Carbon::parse($payment['due_date'])->startOfMonth()->subMonthNoOverflow();
                $paidBefore = Transaction::query()
                    ->where('team_id', $teamId)
                    ->where('status', Transaction::STATUS_VERIFIED)
                    ->where('direction', Transaction::DIRECTION_CREDIT)
                    ->where('category_id', $payment['category_id'])
                    ->whereBetween('date', [$previousMonth->format('Y-m-d'), $previousMonth->copy()->endOfMonth()->format('Y-m-d')])
                    ->whereBetween('total', [$amountPaid * (1 - PaymentMatcher::TOLERANCE), $amountPaid * (1 + PaymentMatcher::TOLERANCE)])
                    ->exists();
                if (! $paidBefore) {
                    return;
                }

                BudgetTarget::query()->where('team_id', $teamId)->whereKey($payment['metadata']['target_id'])
                    ->first()?->update(['previous_amount' => $target, 'amount' => round($amountPaid, 2), 'amount_changed_at' => now()]);
            });
    }

    private function getUnpaidBudgetCategories(int $teamId, Carbon $startDate, Carbon $endDate): array
    {

        // Get budget categories with targets that haven't been paid this month
        $unpaidBudgets = BudgetTarget::where('team_id', $teamId)
            ->whereIn('target_type', [BudgetTarget::TYPE_SPENDING, BudgetTarget::TYPE_LOAN])
            ->where('notify', true)
            ->whereNull('completed_at')
            ->whereNotNull('frequency_month_date')
            ->with(['category' => fn ($query) => $query->without(['budget', 'matchAccount'])])
            ->get()
            ->filter(function ($target) use ($startDate) {
                if (! $target->category) {
                    return false;
                }

                if ($target->target_type === BudgetTarget::TYPE_LOAN) {
                    $paid = (new LoanReminderService)->paidAmount($target, $startDate->copy()->endOfMonth());

                    return (float) $target->amount <= 0 || $paid < (float) $target->amount;
                }

                // Spending reminders are settled by PaymentMatcher in getNextPayments().
                return true;
            })
            ->map(function ($target) use ($startDate) {
                $dueDay = min($target->frequency_month_date, $startDate->daysInMonth);
                $dueDate = $startDate->copy()->day($dueDay);

                return [
                    'id' => "budget_{$target->id}",
                    'type' => 'budget_category',
                    'description' => $target->category->name ?? 'Budget Category',
                    'title' => $target->category->name ?? 'Budget Category',
                    'total' => $target->amount ?? 0,
                    'due_date' => $dueDate ? $dueDate->format('Y-m-d') : null,
                    'date' => $dueDate ? $dueDate->format('Y-m-d') : null,
                    'category_id' => $target->category_id,
                    'category_name' => $target->category?->name ?? 'Budget Category',
                    'status' => 'pending',
                    'source' => 'budget_target',
                    'direction' => Transaction::DIRECTION_CREDIT,
                    'metadata' => [
                        'target_id' => $target->id,
                        'frequency' => $target->frequency,
                        'target_type' => $target->target_type,
                    ],
                ];
            })
            ->toArray();

        return $unpaidBudgets;
    }

    private function getUpcomingCreditCardPayments(int $teamId, Carbon $startDate, Carbon $endDate): array
    {
        // Get all credit card accounts (accounts with credit_closing_day set)
        $creditCardAccounts = Account::where([
            'team_id' => $teamId,
        ])
            ->whereNull('closed_at')
            ->whereNotNull('credit_closing_day')
            ->get();

        $upcomingPayments = [];
        foreach ($creditCardAccounts as $account) {
            $closingDay = (int) $account->credit_closing_day;
            $currentDebt = abs(min(0, (float) $account->balance));
            if ($currentDebt <= 0.01) {
                continue;
            }

            $currentMonth = $startDate->copy()->startOfMonth();
            $thisMonthCut = $currentMonth->copy()->day(min($closingDay, $currentMonth->daysInMonth));
            $lastCut = $startDate->gte($thisMonthCut)
                ? $thisMonthCut
                : $currentMonth->copy()->subMonth()->day(min($closingDay, $currentMonth->copy()->subMonth()->daysInMonth));
            $lastPurchaseDay = $account->lastPurchaseDayOfCut($lastCut);

            $balanceAtCut = (float) DB::table('transaction_lines as tl')
                ->join('transactions as t', 'tl.transaction_id', '=', 't.id')
                ->where('tl.account_id', $account->id)
                ->where('tl.date', '<=', $lastPurchaseDay->format('Y-m-d'))
                ->where('t.status', 'verified')
                ->selectRaw('COALESCE(SUM(tl.amount * tl.type), 0) as balance')
                ->value('balance');
            $statementDebt = abs(min(0, $balanceAtCut));
            // A payment registered ahead of time (dated after today but before the
            // due date) still settles this statement, and so do the cashback and
            // refunds credited to the card after the cut.
            $paidUntil = $startDate->copy()->max($account->paymentDueDateForCut($lastCut));

            $paidAfterCut = (float) DB::table('transaction_lines as tl')
                ->join('transactions as t', 'tl.transaction_id', '=', 't.id')
                ->join('accounts as src', 'src.id', '=', 't.account_id')
                ->join('account_detail_types as srcType', 'srcType.id', '=', 'src.account_detail_type_id')
                ->where('tl.account_id', $account->id)
                ->where('tl.date', '>', $lastPurchaseDay->format('Y-m-d'))
                ->where('tl.date', '<=', $paidUntil->format('Y-m-d'))
                ->where('tl.type', 1)
                ->where('t.status', 'verified')
                ->where(fn ($query) => $query->whereColumn('t.account_id', 'tl.account_id')
                    ->orWhereIn('srcType.name', AccountDetailType::ALL_CASH))
                ->sum('tl.amount');

            $remainingStatement = max(0, $statementDebt - $paidAfterCut);
            if ($remainingStatement > 0.01) {
                $closingDate = $lastCut;
                $amountDue = min($currentDebt, $remainingStatement);
            } else {
                $closingDate = $lastCut->copy()->addMonthNoOverflow()->day(min($closingDay, $lastCut->copy()->addMonthNoOverflow()->daysInMonth));
                $amountDue = $currentDebt;
            }

            if ($amountDue <= 0.01) {
                continue;
            }

            $dueDate = $account->paymentDueDateForCut($closingDate);
            $upcomingPayments[] = [
                'id' => "cc_payment_{$account->id}_{$closingDate->format('Y-m')}",
                'type' => 'credit_card_payment',
                'title' => "Credit Card Payment - {$account->name}",
                'description' => "Credit Card Payment - {$account->name}",
                'total' => $amountDue,
                'due_date' => $dueDate->format('Y-m-d'),
                'date' => $dueDate->format('Y-m-d'),
                'account_id' => $account->id,
                'account_name' => $account->name,
                'status' => $startDate->copy()->startOfDay()->gt($dueDate) ? 'overdue' : 'pending',
                'source' => 'dynamic_calculation',
                // Cut date of the statement this payment settles. When
                // statement_unpaid is true, cut_date is the last cut that
                // closed WITHOUT being paid off (days-since-cut is meaningful);
                // when false the statement is settled and cut_date is the next
                // upcoming cut.
                'cut_date' => $closingDate->format('Y-m-d'),
                'statement_unpaid' => $remainingStatement > 0.01,
                'metadata' => [
                    'total_debt' => $currentDebt,
                    'closing_day' => $closingDay,
                    'current_balance' => (float) $account->balance,
                ],
            ];
        }

        return $upcomingPayments;
    }

    private function getPlannedTransactions(int $teamId, Carbon $startDate, Carbon $endDate): array
    {
        // Unpaid plans from the last months stay listed as overdue until paid.
        $overdueSince = $startDate->copy()->startOfMonth()->subMonthsNoOverflow(PaymentMatcher::OVERDUE_MONTHS);

        return Transaction::where('team_id', $teamId)
            ->planned()
            ->whereBetween('date', [$overdueSince->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->whereNull('resource_id')
            ->whereHas('schedule', function ($query) {
                $query->whereNull('completed_at');
            })
            ->with(['category', 'payee', 'schedule'])
            ->get()
            ->map(function ($transaction) use ($startDate) {
                return [
                    'id' => "planned_{$transaction->id}",
                    'type' => 'planned_transaction',
                    'title' => $transaction->description ?? $transaction->payee?->name ?? $transaction->category?->name,
                    'description' => $transaction->description ?? $transaction->payee?->name ?? $transaction->category?->name,
                    'total' => abs($transaction->total),
                    'due_date' => $transaction->date ? $transaction->date : null,
                    'date' => $transaction->date ? $transaction->date : null,
                    'category_id' => $transaction->category_id,
                    'category_name' => $transaction->category?->name,
                    'payee_id' => $transaction->payee_id,
                    'payee_name' => $transaction->payee?->name,
                    'counter_account_id' => $transaction->counter_account_id,
                    'direction' => $transaction->direction,
                    'status' => substr((string) $transaction->date, 0, 10) < $startDate->format('Y-m-d') ? 'overdue' : $transaction->status,
                    'source' => 'planned_transaction',
                    'frequency' => $transaction->schedule?->frequency,
                    'frequency_interval' => (int) ($transaction->schedule?->frequency_interval ?? 1),
                    'metadata' => [
                        'transaction_id' => $transaction->id,
                        'description' => $transaction->description,
                    ],
                ];
            })
            ->toArray();
    }

    public function markAsPaid(string $paymentId, array $transactionData): bool
    {
        $parts = explode('_', $paymentId);
        $type = $parts[0];

        // Handle different ID formats
        if ($type === 'cc' && isset($parts[1]) && $parts[1] === 'payment') {
            // Format: cc_payment_{account_id}_{month}
            $accountId = $parts[2] ?? null;

            return $this->markCreditCardPaymentAsPaid($accountId, $transactionData);
        }

        $id = $parts[1] ?? null;

        switch ($type) {
            case 'budget':
                return $this->markBudgetCategoryAsPaid($id, $transactionData);
            case 'billing':
                return $this->markBillingCycleAsPaid($id, $transactionData);
            case 'planned':
                return $this->markPlannedTransactionAsPaid($id, $transactionData);
            default:
                return false;
        }
    }

    private function markBudgetCategoryAsPaid(int $targetId, array $transactionData): bool
    {
        $target = BudgetTarget::where('team_id', $transactionData['team_id'])->find($targetId);
        if (! $target) {
            return false;
        }

        // Create actual transaction
        $transaction = Transaction::create([
            'direction' => Transaction::DIRECTION_CREDIT,
            ...$transactionData,
            'category_id' => $target->category_id,
            'team_id' => $target->team_id,
            'status' => Transaction::STATUS_VERIFIED,
        ]);

        return $transaction->exists;
    }

    private function markBillingCycleAsPaid(int $cycleId, array $transactionData): bool
    {
        $cycle = BillingCycle::where('team_id', $transactionData['team_id'])->find($cycleId);
        if (! $cycle) {
            return false;
        }

        // Create payment transaction and link to billing cycle
        $transaction = Transaction::create([
            ...$transactionData,
            'account_id' => $cycle->account_id,
            'team_id' => $cycle->team_id,
            'status' => Transaction::STATUS_VERIFIED,
        ]);

        $cycle->update(['status' => 'paid']);

        return $transaction->exists;
    }

    private function markPlannedTransactionAsPaid(int $transactionId, array $transactionData): bool
    {
        $plannedTransaction = Transaction::where('team_id', $transactionData['team_id'])->find($transactionId);
        if (! $plannedTransaction) {
            return false;
        }

        // Update planned transaction or create new verified transaction
        $plannedTransaction->update([
            ...Arr::except($transactionData, ['team_id', 'user_id']),
            'status' => Transaction::STATUS_VERIFIED,
        ]);

        // Mark schedule as completed
        $plannedTransaction->schedule()->update(['completed_at' => now()]);

        return true;
    }

    private function markCreditCardPaymentAsPaid(?string $accountId, array $transactionData): bool
    {
        if (! $accountId) {
            return false;
        }

        $account = Account::where('team_id', $transactionData['team_id'])->find($accountId);
        if (! $account) {
            return false;
        }

        // Create payment transaction for the credit card
        $transaction = Transaction::create([
            ...$transactionData,
            'account_id' => $account->id,
            'team_id' => $account->team_id,
            'status' => Transaction::STATUS_VERIFIED,
        ]);

        return $transaction->exists;
    }
}
