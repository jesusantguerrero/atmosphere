<?php

namespace App\Mcp;

use App\Domains\AppCore\Models\Label;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Insane\Journal\Models\Core\Transaction;

/**
 * Transaction tags are Loger labels attached to the anchor line of a transaction, scoped to the household.
 * The web form creates a tag the first time its name is used; so does this.
 */
class TransactionTags
{
    /**
     * @return Collection<int, string>
     */
    public static function namesOf(Transaction $transaction): Collection
    {
        return $transaction->lines->flatMap->labels->unique('id')->pluck('name')->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /**
     * @return array<int, int>
     */
    public static function idsOf(Transaction $transaction): array
    {
        return $transaction->lines()->with('labels:labels.id')->get()->flatMap->labels->pluck('id')->unique()->values()->all();
    }

    /**
     * @param  array<int, string>  $names
     * @return array<int, int>
     */
    public static function resolveIds(int $teamId, int $userId, array $names): array
    {
        $existing = Label::query()->where('team_id', $teamId)->get()->keyBy(fn (Label $label) => mb_strtolower(trim((string) $label->name)));

        return collect($names)
            ->map(fn (string $name) => trim($name))
            ->filter()
            ->unique(fn (string $name) => mb_strtolower($name))
            ->map(fn (string $name) => $existing->get(mb_strtolower($name))?->id
                ?? Label::query()->create(['team_id' => $teamId, 'user_id' => $userId, 'name' => $name])->id)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $labelIds
     */
    public static function sync(Transaction $transaction, array $labelIds): void
    {
        $transaction->lines()->orderByDesc('anchor')->orderBy('index')->orderBy('id')->first()?->labels()->sync($labelIds);
    }

    /**
     * Tags the household has put on transactions, with how many transactions carry each.
     *
     * @return Collection<int, array{id: int, name: string, color: ?string, transactions: int}>
     */
    public static function usedBy(int $teamId): Collection
    {
        $usage = DB::table('label_resource')
            ->join('transaction_lines', 'transaction_lines.id', '=', 'label_resource.resource_id')
            ->groupBy('label_resource.label_id')
            ->selectRaw('label_resource.label_id, count(distinct transaction_lines.transaction_id) as transactions')
            ->pluck('transactions', 'label_id');

        return Label::query()
            ->where('team_id', $teamId)
            ->whereIn('id', $usage->keys())
            ->orderBy('name')
            ->get(['id', 'name', 'color'])
            ->map(fn (Label $label) => ['id' => $label->id, 'name' => $label->name, 'color' => $label->color, 'transactions' => (int) $usage[$label->id]]);
    }
}
