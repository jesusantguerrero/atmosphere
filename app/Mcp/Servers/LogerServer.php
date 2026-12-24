<?php

namespace App\Mcp\Servers;

use App\Mcp\Methods\ScopedCallTool;
use App\Mcp\Tools\AddPlannerItemsTool;
use App\Mcp\Tools\AddShoppingItemsTool;
use App\Mcp\Tools\AssignBudgetTool;
use App\Mcp\Tools\CreateAccountTool;
use App\Mcp\Tools\CreateBudgetCategoryTool;
use App\Mcp\Tools\CreatePlannedTransactionTool;
use App\Mcp\Tools\CreateTransactionTool;
use App\Mcp\Tools\DeleteTransactionTool;
use App\Mcp\Tools\GetBudgetTool;
use App\Mcp\Tools\GetMonthBriefTool;
use App\Mcp\Tools\GetSpendingByCategoryTool;
use App\Mcp\Tools\GetUpcomingPaymentsTool;
use App\Mcp\Tools\ImportBankStatementTool;
use App\Mcp\Tools\ListAccountsAndCategoriesTool;
use App\Mcp\Tools\ListBudgetTargetsTool;
use App\Mcp\Tools\ListReconciliationsTool;
use App\Mcp\Tools\ListShoppingListsTool;
use App\Mcp\Tools\ListShoppingTripsTool;
use App\Mcp\Tools\ListTagsTool;
use App\Mcp\Tools\ListTeamsTool;
use App\Mcp\Tools\ListTransactionsTool;
use App\Mcp\Tools\MarkPaymentPaidTool;
use App\Mcp\Tools\MergeBudgetCategoriesTool;
use App\Mcp\Tools\MoveBudgetTool;
use App\Mcp\Tools\ReconcileAccountTool;
use App\Mcp\Tools\RemoveShoppingItemsTool;
use App\Mcp\Tools\StartShoppingCartTool;
use App\Mcp\Tools\UpdateBudgetTargetTool;
use App\Mcp\Tools\UpdateShoppingTripTool;
use App\Mcp\Tools\UpdateTransactionTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\Contracts\Transport;

#[Name('Loger')]
#[Version('1.0.0')]
#[Instructions('Personal finance of the token owner\'s households in Loger; every tool works on the current household unless you pass team_id (ids from list_teams). Amounts are in the household primary currency (usually DOP, written RD$) unless an account says otherwise; months are YYYY-MM and dates YYYY-MM-DD in the household time zone. Prefer get_month_brief for "¿cómo voy?" questions and get_spending_by_category for a single category. Before create_transaction or mark_payment_paid, resolve names to ids with list_accounts_and_categories or get_upcoming_payments, and confirm the amount, account and category with the user. Before update_transaction, find the transaction with list_transactions, show the user how it is and how it will be (its tags included: tags in update_transaction replaces all of them), and wait for their confirmation. Transactions carry tags: list_transactions shows them and filters by tag; call list_tags before tagging so you reuse the tag names the household already has. Before update_budget_target, find the target with list_budget_targets, confirm the current and the new amount (or day) with the user, and never use mark_payment_paid to fix a reminder whose payment is already recorded. Before create_planned_transaction, confirm the description, amount, account, first date and recurrence (e.g. every 4 weeks) with the user, then show the next dates it returns. To tell which supermarket charges were a shopping list trip, compare list_shopping_trips with list_transactions. Before update_shopping_trip, show the user the trip as it is and as it will be and wait for their confirmation. Before create_budget_category, confirm the name and the group with the user. Before create_account, confirm the name, type, currency and opening balance with the user. A loan or property account is off-budget: record a loan payment as an expense in the loan category with counter_account_id = the loan, so the budget sees it but spending does not. Call merge_budget_categories without token first, show the preview and wait for the user to confirm before sending the token. Call delete_transaction without token first, show the preview and wait for the user to confirm before sending the token; it cannot be undone. For add_planner_items and import_bank_statement, read the shared document yourself, show the extracted list and confirm it (and which account) before calling. To see which accounts are behind on reconciliation use list_reconciliations; before reconcile_account, confirm the account, the bank balance and its date with the user. For the zero-based budget use get_budget (Ready to Assign and each category\'s assigned, activity and available); before assign_budget (sets a category\'s total for a month) or move_budget (moves money between categories or to and from Ready to Assign), confirm the category, month and amount with the user. For the household shopping lists use list_shopping_lists (items and the open carrito); before add_shopping_items, remove_shopping_items or start_shopping_cart, confirm the list and the items with the user. Adding an item already on the list reuses it instead of duplicating it.')]
class LogerServer extends Server
{
    /** Every tool fits in one tools/list page, so a client that does not follow the cursor still sees them all. */
    public int $defaultPaginationLength = 50;

    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        $this->addMethod('tools/call', ScopedCallTool::class);
    }

    protected array $tools = [
        ListTeamsTool::class,
        GetMonthBriefTool::class,
        GetSpendingByCategoryTool::class,
        ListTransactionsTool::class,
        ListTagsTool::class,
        GetUpcomingPaymentsTool::class,
        ListAccountsAndCategoriesTool::class,
        ListShoppingTripsTool::class,
        UpdateShoppingTripTool::class,
        CreateTransactionTool::class,
        UpdateTransactionTool::class,
        DeleteTransactionTool::class,
        CreatePlannedTransactionTool::class,
        MarkPaymentPaidTool::class,
        ListBudgetTargetsTool::class,
        UpdateBudgetTargetTool::class,
        CreateBudgetCategoryTool::class,
        CreateAccountTool::class,
        MergeBudgetCategoriesTool::class,
        AddPlannerItemsTool::class,
        ImportBankStatementTool::class,
        ListReconciliationsTool::class,
        ReconcileAccountTool::class,
        GetBudgetTool::class,
        AssignBudgetTool::class,
        MoveBudgetTool::class,
        ListShoppingListsTool::class,
        AddShoppingItemsTool::class,
        RemoveShoppingItemsTool::class,
        StartShoppingCartTool::class,
    ];
}
