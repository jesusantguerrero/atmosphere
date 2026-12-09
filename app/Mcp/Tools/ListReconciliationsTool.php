<?php

namespace App\Mcp\Tools;

use App\Domains\Transaction\Services\ReconciliationService;
use App\Mcp\Concerns\InteractsWithTeam;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('List reconciliations')]
#[Name('list_reconciliations')]
#[IsReadOnly]
#[Description('Which accounts are reconciled against the bank and which are behind ("¿qué cuenta me falta por conciliar?"). One row per account with its balance in Loger, its last reconciliation (date, status completed or pending, and the difference left), days since then and how many verified movements are not reconciled yet; never reconciled and most stale accounts first. Same figures as the web reconciliation hub.')]
class ListReconciliationsTool extends Tool
{
    use InteractsWithTeam;

    public function handle(Request $request, ReconciliationService $reconciliations): Response
    {
        return Response::json([
            'accounts' => $reconciliations->hubRows($this->teamId($request))->map(fn (array $row): array => [
                'account_id' => $row['id'],
                'account' => $row['name'],
                'type' => $row['type'],
                'balance' => round($row['balance'], 2),
                'currency_code' => $row['currency_code'],
                'last_reconciled_on' => $row['last_date'],
                'last_status' => $row['last_status'],
                'last_difference' => $row['last_difference'] === null ? null : round((float) $row['last_difference'], 2),
                'days_since' => $row['days_since'],
                'unreconciled_movements' => $row['unreconciled_count'],
            ])->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->teamSchema($schema);
    }
}
