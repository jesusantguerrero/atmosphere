<?php

namespace App\Domains\Transaction\Services;

use App\Domains\AppCore\Models\Category;
use App\Domains\Budget\Data\BudgetReservedNames;
use App\Domains\Transaction\Models\BillingCycle;
use App\Models\Team;
use App\Notifications\BillingCycleCutAlert;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Insane\Journal\Models\Core\Account;
use Insane\Journal\Models\Core\AccountDetailType;
use Insane\Journal\Models\Core\Transaction;

class CreditCardReportService
{
    const REPORT_CACHE_TTL_SECONDS = 600;

    private const BALANCE_CORRECTIONS = ['Loger adjustment', 'Starting Balance'];

    private function reportCacheKey(string $method, array $parts): string
    {
        return 'cc_report:'.$method.':'.md5(json_encode($parts));
    }

    /**
     * Charges and credits of each card between two cuts. Credits (cashback, refunds sent to
     * Ready to Assign) run from the day after the previous cut through the cut day, so one
     * dated on the cut belongs only to the statement closing that day. Payments and balance
     * corrections are not credits.
     */
    public function creditCardCycleByAccount($teamId, $date, $monthsBack = 1, $creditCardId = null, $asToday = null)
    {
        $endCycleDate = Carbon::createFromFormat('Y-m-d', $date)->startOfMonth()->subMonth($monthsBack)->format('Y-m-d');
        $startCycleDate = Carbon::createFromFormat('Y-m-d', $date)->startOfMonth()->subMonth($monthsBack + 1)->format('Y-m-d');

        $readyToAssign = Category::where([
            'team_id' => $teamId,
        ])
            ->where('name', BudgetReservedNames::READY_TO_ASSIGN->value)
            ->first();

        return DB::table(DB::raw('accounts a'))
            ->where('a.team_id', $teamId)
            ->whereNotNull('a.credit_closing_day')
            ->when($asToday, fn ($q) => $q->whereRaw("now() >= DATE_FORMAT(?, CONCAT('%Y-%m-', LPAD(a.credit_closing_day, 2, '0')))", [
                $endCycleDate,
            ]))
            ->selectRaw("
                ABS(COALESCE(SUM(CASE WHEN tl.type = -1 THEN tl.amount * tl.type ELSE 0 END), 0)) AS subtotal,
                GREATEST(0, -COALESCE(SUM(tl.amount * tl.type), 0)) AS total,
                ABS(COALESCE(SUM(CASE WHEN tl.type = 1 THEN tl.amount * tl.type ELSE 0 END), 0)) AS discount,
                a.name,
                a.id,
                a.credit_limit,
                a.credit_payment_days,
                DATE_FORMAT(?, CONCAT('%Y-%m-', LPAD(a.credit_closing_day, 2, '0'))) AS `from`,
                DATE_FORMAT(?, CONCAT('%Y-%m-', LPAD(a.credit_closing_day, 2, '0'))) AS `until`", [
                $startCycleDate,
                $endCycleDate,
            ])

            ->leftJoin(DB::raw('transaction_lines tl'), fn ($q) => $q->on('a.id', 'tl.account_id')
                ->whereRaw('(tl.type = ? or tl.category_id  = ?)', [-1, $readyToAssign->id])
            )
            ->when($creditCardId, fn ($q) => $q->where('a.id', $creditCardId))
            ->where(fn ($query) => $query
                ->whereRaw("(tl.type = -1
                    AND tl.date >= DATE_ADD(DATE_FORMAT(?, CONCAT('%Y-%m-', LPAD(a.credit_closing_day, 2, '0'))), INTERVAL a.credit_cut_day_inclusive DAY)
                    AND tl.date < DATE_ADD(DATE_FORMAT(?, CONCAT('%Y-%m-', LPAD(a.credit_closing_day, 2, '0'))), INTERVAL a.credit_cut_day_inclusive DAY)
                )", [$startCycleDate, $endCycleDate])
                ->orWhere(fn ($credits) => $credits
                    ->whereRaw("(tl.type = 1
                        AND tl.date > DATE_FORMAT(?, CONCAT('%Y-%m-', LPAD(a.credit_closing_day, 2, '0')))
                        AND tl.date <= DATE_FORMAT(?, CONCAT('%Y-%m-', LPAD(a.credit_closing_day, 2, '0')))
                    )", [$startCycleDate, $endCycleDate])
                    ->whereNotExists(fn ($excluded) => $excluded
                        ->from('transactions as t')
                        ->leftJoin('payees as p', 'p.id', 't.payee_id')
                        ->whereColumn('t.id', 'tl.transaction_id')
                        ->where(fn ($reason) => $reason
                            ->where('t.is_transfer', true)
                            ->orWhereIn('t.description', self::BALANCE_CORRECTIONS)
                            ->orWhereIn('p.name', self::BALANCE_CORRECTIONS)
                        )
                    )
                )
            )
            ->groupBy('a.id')
            ->get();
    }

    public function getTopCategoriesByAccount($teamId, $startDate, $endDate, $creditCardId = null)
    {
        return DB::table(DB::raw('accounts a'))
            ->where('a.team_id', $teamId)
            ->whereNotNull('a.credit_closing_day')
            ->selectRaw('
                ABS(COALESCE(SUM(CASE WHEN tl.type = -1 THEN tl.amount * tl.type ELSE 0 END), 0)) AS subtotal,
                ABS(COALESCE(SUM(tl.amount * tl.type), 0)) AS total,
                ABS(COALESCE(SUM(CASE WHEN tl.type = 1 THEN tl.amount * tl.type ELSE 0 END), 0)) AS discount,
                a.name,
                a.id,
                c.name as cat_name
            ')
            ->leftJoin(DB::raw('transaction_lines tl'), fn ($q) => $q->on('a.id', 'tl.account_id')
                ->whereNotNull('tl.category_id')
            )
            ->join(DB::raw('categories c'), 'tl.category_id', 'c.id')
            ->whereBetween('tl.date', [$startDate, $endDate])
            ->groupBy(DB::raw('a.id, c.name'))
            ->orderBy('total', 'desc')
            ->get();
    }

    public function getTopCategoriesByCreditCard($teamId, $startDate, $endDate, $creditCardId = null, ?array $accountIds = null)
    {
        $cacheKey = $this->reportCacheKey('topCategoriesByCreditCard', [
            $teamId,
            (string) $startDate,
            (string) $endDate,
            $creditCardId,
            $accountIds,
        ]);

        return Cache::remember($cacheKey, self::REPORT_CACHE_TTL_SECONDS, function () use ($teamId, $startDate, $endDate, $accountIds) {
            $accountFilter = ! empty($accountIds)
                ? ' AND tl.account_id IN ('.implode(',', array_map('intval', $accountIds)).')'
                : '';
            $readyToAssign = Category::where([
                'team_id' => $teamId,
            ])
                ->where('name', BudgetReservedNames::READY_TO_ASSIGN->value)
                ->first();

            return DB::select("
         WITH TopCategories as (
            SELECT
                ABS(COALESCE(SUM(CASE WHEN tl.type = -1 THEN tl.amount * tl.type ELSE 0 END), 0)) AS subtotal,
                ABS(COALESCE(SUM(tl.amount * tl.type), 0)) AS total,
                ABS(COALESCE(SUM(CASE WHEN tl.type = 1 THEN tl.amount * tl.type ELSE 0 END), 0)) AS discount,
                a.name,
                a.id,
                c.name as cat_name,
                ROW_NUMBER() OVER (PARTITION BY tl.account_id ORDER BY SUM(tl.amount * tl.type)) AS rank
            FROM transaction_lines tl
            INNER JOIN transactions t on tl.transaction_id = t.id AND t.status = 'verified' AND tl.category_id <> :readyToAssign
            INNER JOIN accounts a on tl.account_id = a.id AND a.credit_closing_day IS NOT NULL
            INNER JOIN categories c on c.id = tl.category_id
            WHERE tl.date >= :startDate AND tl.date <= :endDate
            AND tl.team_id = :teamId{$accountFilter}
            GROUP BY tl.account_id, tl.category_id
            ORDER BY a.id, ABS(COALESCE(SUM(tl.amount * tl.type), 0))
        )
            SELECT
                tc.name,
                tc.cat_name,
                tc.total
            FROM TopCategories tc
            WHERE tc.rank <= 4
            GROUP BY tc.id, tc.cat_name
            ORDER BY tc.id, tc.rank", [
                'teamId' => $teamId,
                'startDate' => $startDate,
                'endDate' => $endDate,
                'readyToAssign' => $readyToAssign->id,
            ]);
        });
    }

    public function getTopPayeesByAccount($teamId, $startDate, $endDate, $asToday = null, ?array $accountIds = null)
    {
        $cacheKey = $this->reportCacheKey('topPayeesByAccount', [
            $teamId,
            (string) $startDate,
            (string) $endDate,
            $accountIds,
        ]);

        return Cache::remember($cacheKey, self::REPORT_CACHE_TTL_SECONDS, function () use ($teamId, $startDate, $endDate, $accountIds) {
            $accountFilter = ! empty($accountIds)
                ? ' AND tl.account_id IN ('.implode(',', array_map('intval', $accountIds)).')'
                : '';
            $readyToAssign = Category::where([
                'team_id' => $teamId,
            ])
                ->where('name', BudgetReservedNames::READY_TO_ASSIGN->value)
                ->first();

            return DB::select("
        SELECT
            ABS(COALESCE(SUM(CASE WHEN tl.type = -1 THEN tl.amount * tl.type ELSE 0 END), 0)) AS subtotal,
            ABS(COALESCE(SUM(tl.amount * tl.type), 0)) AS total,
            ABS(COALESCE(SUM(CASE WHEN tl.type = 1 THEN tl.amount * tl.type ELSE 0 END), 0)) AS discount,
            a.name,
            a.id,
            p.name as cat_name,
            ROW_NUMBER() OVER (PARTITION BY tl.account_id ORDER BY SUM(tl.amount * tl.type)) AS rank
        FROM transaction_lines tl
        INNER JOIN transactions t on tl.transaction_id = t.id AND t.status = 'verified' AND tl.category_id <> :readyToAssign
        INNER JOIN accounts a on tl.account_id = a.id AND a.credit_closing_day IS NOT NULL
        INNER JOIN payees p on p.id = tl.payee_id
        WHERE tl.date >= :startDate AND tl.date <= :endDate
        AND tl.team_id = :teamId{$accountFilter}
        GROUP BY tl.payee_id
        ORDER BY ABS(COALESCE(SUM(tl.amount * tl.type), 0)) desc
        ", [
                'teamId' => $teamId,
                'startDate' => $startDate,
                'endDate' => $endDate,
                'readyToAssign' => $readyToAssign->id,
            ]);
        });
    }

    public function getBillingCyclesByCardInPeriod($teamId, $startDate, $endDate, $creditCardId = null, ?array $accountIds = null)
    {
        $cacheKey = $this->reportCacheKey('billingCyclesByCardInPeriod', [
            $teamId,
            (string) $startDate,
            (string) $endDate,
            $creditCardId,
            $accountIds,
        ]);

        return Cache::remember($cacheKey, self::REPORT_CACHE_TTL_SECONDS, function () use ($teamId, $startDate, $endDate, $creditCardId, $accountIds) {
            $billingData = DB::table(DB::raw('accounts a'))
                ->where('a.team_id', $teamId)
                ->whereNotNull('a.credit_closing_day')
                ->selectRaw('
                ABS(COALESCE(SUM(bc.subtotal), 0)) AS subtotal,
                ABS(COALESCE(SUM(bc.total), 0)) AS total,
                ABS(COALESCE(SUM(bc.discounts), 0)) AS discounts,
                a.name,
                a.id
            ')
                ->when($creditCardId, fn ($q) => $q->where('a.id', $creditCardId))
                ->when(! empty($accountIds), fn ($q) => $q->whereIn('a.id', $accountIds))
                ->leftJoin(DB::raw('billing_cycles bc'), 'a.id', 'bc.account_id')
                ->whereBetween('bc.end_at', [$startDate, $endDate])
                ->groupBy('a.id')
                ->get();

            return [
                'data' => $billingData,
                'discountTotal' => $billingData->sum('discounts'),
                'total' => $billingData->sum('total'),
                'subtotal' => $billingData->sum('subtotal'),
            ];
        });
    }

    public function getBillingCyclesInPeriod($teamId, $startDate, $endDate, $creditCardId = null, $statuses = null)
    {
        return DB::table(DB::raw('accounts a'))
            ->where('a.team_id', $teamId)
            ->whereNotNull('a.credit_closing_day')
            ->selectRaw('
                bc.*,
                a.name
            ')
            ->when($creditCardId, fn ($q) => $q->where('a.id', $creditCardId))
            ->leftJoin(DB::raw('billing_cycles bc'), 'a.id', 'bc.account_id')
            ->when($statuses, fn ($q) => $q->whereIn('bc.status', $statuses))
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('bc.end_at', [$startDate, $endDate]))
            ->when(! $startDate && $endDate, fn ($q) => $q->where('bc.end_at', '<=', $endDate))
            ->when($startDate && ! $endDate, fn ($q) => $q->where('bc.end_at', '>=', $startDate))
            ->orderByDesc('bc.end_at')
            ->get();
    }

    public function creditCards($teamId, $date, ?string $startDate = null, ?array $accountIds = null)
    {
        $hasCreditCards = Account::query()
            ->where('team_id', $teamId)
            ->whereNotNull('credit_closing_day')
            ->when(! empty($accountIds), fn ($q) => $q->whereIn('id', $accountIds))
            ->exists();

        $lastCycleBalances = $this->creditCardCycleByAccount($teamId, $date);
        $previousCycleBalances = $this->creditCardCycleByAccount($teamId, $date, 2);

        if (! empty($accountIds)) {
            $lastCycleBalances = $lastCycleBalances->whereIn('id', $accountIds)->values();
            $previousCycleBalances = $previousCycleBalances->whereIn('id', $accountIds)->values();
        }

        $creditTotal = (float) $lastCycleBalances->sum('total');
        $creditCapacity = (float) $lastCycleBalances->sum('credit_limit');
        $creditTotalPrevious = (float) $previousCycleBalances->sum('total');
        $creditTotalDelta = $creditTotal - $creditTotalPrevious;

        $startPeriodDate = $startDate
            ? Carbon::createFromFormat('Y-m-d', $startDate)
            : Carbon::createFromFormat('Y-m-d', $date)->startOfMonth()->subMonths(12);

        return [
            'hasCreditCards' => $hasCreditCards,
            'journey' => app(CreditCardJourneyService::class)->report((int) $teamId, $startPeriodDate->format('Y-m-d'), $date, $accountIds),
            'lastCycleBalances' => $lastCycleBalances,
            'creditTotal' => $creditTotal,
            'creditTotalPrevious' => $creditTotalPrevious,
            'creditTotalDelta' => $creditTotalDelta,
            'creditCapacity' => $creditCapacity,
            'creditLineUsage' => $creditCapacity > 0 ? round($creditTotal / $creditCapacity * 100, 2) : 0.0,
            'topCategoriesByCard' => $this->getTopCategoriesByCreditCard($teamId, $startPeriodDate, $date, null, $accountIds),
            'billingCyclesByCard' => $this->getBillingCyclesByCardInPeriod($teamId, $startPeriodDate, $date, null, $accountIds),
            'topPayeesByCard' => $this->getTopPayeesByAccount($teamId, is_string($startPeriodDate) ? $startPeriodDate : $startPeriodDate->format('Y-m-d'), $date, null, $accountIds),
        ];
    }

    public function generateBillingCycles($teamId, $yearMonth)
    {
        $monthsWithTransactions = DB::table('transaction_lines')
            ->selectRaw("date_format(transaction_lines.date, '%Y-%m') AS date")
            ->groupBy(DB::raw("date_format(transaction_lines.date, '%Y-%m')"))
            ->whereRaw("date_format(transaction_lines.date, '%Y-%m') >= ?", [$yearMonth])
            ->get()
            ->pluck('date');

        $monthsWithTransactions = [
            ...$monthsWithTransactions,
        ];

        $total = count($monthsWithTransactions);
        $count = 0;

        foreach ($monthsWithTransactions as $month) {
            $lastCycleBalances = $this->creditCardCycleByAccount($teamId, $month.'-01', 0, null, true)->sortBy('from');
            $count++;
            foreach ($lastCycleBalances as $creditCardAccount) {
                echo "{$creditCardAccount->name} month {$creditCardAccount->from} {$creditCardAccount->until} generated".PHP_EOL;
                $billingCycle = BillingCycle::updateOrCreate([
                    'account_id' => $creditCardAccount->id,
                    'team_id' => $teamId,
                    'user_id' => 0,
                    'start_at' => $creditCardAccount->from,
                    'end_at' => $creditCardAccount->until,
                ], [
                    'debt' => $creditCardAccount->total,
                    'subtotal' => $creditCardAccount->subtotal,
                    'discounts' => $creditCardAccount->discount,
                    'total' => $creditCardAccount->total,
                    'due_at' => Carbon::parse($creditCardAccount->until)
                        ->addDays(max(0, (int) ($creditCardAccount->credit_payment_days ?? 0)))
                        ->format('Y-m-d'),
                ]);

                // Notify via Telegram when a new billing cycle is created and the cut date has passed
                if ($billingCycle->wasRecentlyCreated
                    && ! in_array($billingCycle->status, [BillingCycle::STATUS_PAID, BillingCycle::STATUS_CANCELLED], true)
                    && Carbon::parse($creditCardAccount->until)->lte(now())) {
                    $teamUser = Team::find($teamId)?->owner;
                    if ($teamUser) {
                        $teamUser->notify(new BillingCycleCutAlert(
                            $billingCycle,
                            $creditCardAccount->name,
                            $teamUser->id
                        ));
                    }
                }
            }
            echo "updated month {$month}".PHP_EOL;
            echo "{$count} of {$total}".PHP_EOL.PHP_EOL;
        }
    }

    /**
     * Last payment made against a credit card account, regardless of whether it
     * was linked to a billing cycle yet. A "payment" specifically means a transfer
     * from another cash/bank-type account — cashback, refunds, and manual adjustments
     * also reduce debt but are not payments in the verb sense.
     *
     * Filter: type = 1 line on the card AND the transaction's source `account_id` is
     * a Loger account whose detail type is one of `AccountDetailType::ALL_CASH`
     * (bank, cash, cash_on_hand, savings). Cashback typically has the card itself
     * as `account_id` (income posted directly to the card), so the join+filter
     * excludes it automatically.
     *
     * Returns null when the account has no payments yet — caller renders an empty state.
     *
     * @return array{date: string, amount: float, source_account: ?string, is_linked: bool}|null
     */
    public function getLastPayment(int $teamId, int $accountId): ?array
    {
        $line = DB::table('transaction_lines as tl')
            ->join('transactions as t', 'tl.transaction_id', '=', 't.id')
            ->join('accounts as src', 'src.id', '=', 't.account_id')
            ->join('account_detail_types as srcType', 'srcType.id', '=', 'src.account_detail_type_id')
            ->where('tl.team_id', $teamId)
            ->where('tl.account_id', $accountId)
            ->where('tl.type', 1)
            ->where('t.status', 'verified')
            ->where('t.account_id', '!=', $accountId)
            ->whereIn('srcType.name', AccountDetailType::ALL_CASH)
            ->orderByDesc('tl.date')
            ->orderByDesc('tl.id')
            ->select([
                'tl.date',
                'tl.amount',
                'src.name as source_account_name',
                't.transactionable_type',
            ])
            ->first();

        if (! $line) {
            return null;
        }

        return [
            'date' => $line->date,
            'amount' => (float) $line->amount,
            'source_account' => $line->source_account_name,
            'is_linked' => ! empty($line->transactionable_type),
        ];
    }

    /**
     * Batch version of getLastPayment — returns a map [accountId => payment|null] for
     * a set of credit card account IDs. Same "true payment" definition as the single
     * version: source must be a cash/bank-type Loger account.
     *
     * Pulls all matching lines in one query and reduces in PHP. For a typical dashboard
     * (handful of cards × years of payments) that's well below thousands of rows; if it
     * ever becomes slow, swap for a windowed subquery limited to the latest row per
     * account_id.
     *
     * @param  array<int>  $accountIds
     * @return array<int, array{date: string, amount: float, source_account: ?string, is_linked: bool}>
     */
    public function getLastPaymentsForAccounts(int $teamId, array $accountIds): array
    {
        if (empty($accountIds)) {
            return [];
        }

        $rows = DB::table('transaction_lines as tl')
            ->join('transactions as t', 'tl.transaction_id', '=', 't.id')
            ->join('accounts as src', 'src.id', '=', 't.account_id')
            ->join('account_detail_types as srcType', 'srcType.id', '=', 'src.account_detail_type_id')
            ->where('tl.team_id', $teamId)
            ->whereIn('tl.account_id', $accountIds)
            ->where('tl.type', 1)
            ->where('t.status', 'verified')
            ->whereColumn('t.account_id', '!=', 'tl.account_id')
            ->whereIn('srcType.name', AccountDetailType::ALL_CASH)
            ->orderByDesc('tl.date')
            ->orderByDesc('tl.id')
            ->select([
                'tl.account_id',
                'tl.date',
                'tl.amount',
                'src.name as source_account_name',
                't.transactionable_type',
            ])
            ->get();

        $byAccount = [];
        foreach ($rows as $row) {
            // Collection is already sorted desc; first row wins per account_id.
            if (! isset($byAccount[$row->account_id])) {
                $byAccount[$row->account_id] = [
                    'date' => $row->date,
                    'amount' => (float) $row->amount,
                    'source_account' => $row->source_account_name,
                    'is_linked' => ! empty($row->transactionable_type),
                ];
            }
        }

        return $byAccount;
    }

    public function getUnlinkedPayments($teamId, Account $account)
    {
        $readyToAssign = Category::where([
            'team_id' => $teamId,
        ])
            ->where('name', BudgetReservedNames::READY_TO_ASSIGN->value)
            ->first();

        return DB::table(DB::raw('transaction_lines tl'))
            ->where([
                'a.team_id' => $teamId,
                'a.id' => $account->id,
                'tl.payee_id' => 0,
            ])
            ->selectRaw('
                tl.*,
                t.transactionable_type,
                t.transactionable_id,
                a.name
            ')
            ->whereRaw('(tl.type = ? or tl.category_id  = ?)', [1, $readyToAssign->id])
            ->whereNull('t.transactionable_id')
            ->join(DB::raw('accounts a'), fn ($q) => $q->on('a.id', 'tl.account_id'))
            ->join(DB::raw('transactions t'), 'tl.transaction_id', 't.id')
            ->orderByDesc('tl.date')
            ->get();
    }

    public function linkCreditCardPayment(BillingCycle $billingCycle, Transaction $transaction, $postData)
    {
        $billingCycle->linkPayment($transaction, $postData);
        $billingCycle->save();
    }

    public function addPayment(BillingCycle $billingCycle, $postData)
    {
        $payment = $billingCycle->createPayment($postData);
        $billingCycle->save();

        return $payment;
    }
}
