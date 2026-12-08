<?php

namespace App\Mcp\Tools;

use App\Domains\Journal\Actions\TransactionDelete;
use App\Domains\Transaction\Models\Transaction;
use App\Mcp\Concerns\InteractsWithTeam;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;

#[Title('Delete transaction')]
#[Name('delete_transaction')]
#[Description('Delete one transaction of the household for good, like a duplicate entered twice (find transaction_id with list_transactions). Call it first without token to get the preview (the transaction and the token); show it to the user and wait for their confirmation, then call again with the same id and that token. It cannot be undone; to fix a wrong amount, date or category use update_transaction instead.')]
class DeleteTransactionTool extends Tool
{
    use InteractsWithTeam;

    public function handle(Request $request, TransactionDelete $deletes): Response
    {
        if ($denied = $this->denyWithoutWriteAbility($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'transaction_id' => ['required', 'integer'],
            'token' => ['nullable', 'string', 'size:64'],
        ]);

        $transaction = Transaction::query()
            ->with(['account:id,name', 'category:id,name', 'payee:id,name'])
            ->where('team_id', $this->teamId($request))
            ->find($validated['transaction_id']);
        if (! $transaction) {
            return Response::error('That transaction is not in this household. Call list_transactions for the ids.');
        }

        $token = self::token($transaction);
        if (empty($validated['token'])) {
            return Response::json(['preview' => true, 'transaction' => ListTransactionsTool::present($transaction), 'token' => $token]);
        }
        if (! hash_equals($token, $validated['token'])) {
            return Response::error('The token does not match this transaction as it is now. Call again without token for a fresh preview.');
        }

        try {
            $deletes->delete($request->user(), $transaction);
        } catch (AuthorizationException) {
            return Response::error('You cannot delete transactions of this household.');
        }

        return Response::json(['deleted' => true, 'transaction' => ListTransactionsTool::present($transaction)]);
    }

    /** Ties a confirmation to the transaction as it was previewed: any change since asks for a new preview. */
    public static function token(Transaction $transaction): string
    {
        return hash_hmac('sha256', implode('|', ['delete_transaction', $transaction->id, $transaction->team_id, (string) $transaction->updated_at, (string) $transaction->total]), (string) config('app.key'));
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
            'transaction_id' => $schema->integer()->description('Transaction id from list_transactions.')->required(),
            'token' => $schema->string()->description('The token from the preview. Omit it to get the preview.'),
        ];
    }
}
