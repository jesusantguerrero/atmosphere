<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\InteractsWithTeam;
use App\Mcp\TransactionTags;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('List tags')]
#[Name('list_tags')]
#[Description('The tags the household has put on transactions (e.g. "combustible"), with how many transactions carry each. Use these names in list_transactions tag, and in the tags of create_transaction and update_transaction, so you reuse a tag instead of inventing a near duplicate.')]
#[IsReadOnly]
class ListTagsTool extends Tool
{
    use InteractsWithTeam;

    public function handle(Request $request): Response
    {
        return Response::json(['tags' => TransactionTags::usedBy($this->teamId($request))->values()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->teamSchema($schema),
        ];
    }
}
