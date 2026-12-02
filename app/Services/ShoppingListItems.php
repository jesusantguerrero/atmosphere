<?php

namespace App\Services;

use App\Domains\LogerProfile\Models\LogerProfileEntity;
use App\Models\TeamMemberGrant;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Modules\Plan\Entities\Plan;
use Modules\Plan\Entities\PlanItem;
use Modules\Plan\Entities\PlanTypes;

/**
 * What the app and the web both do to a shopping list's items, and which lists a guest reaches, so either one
 * works a list the same way.
 */
class ShoppingListItems
{
    public function __construct(private ShoppingListReviewService $reviews) {}

    /**
     * Shopping lists linked to the guest's granted profiles; null for members.
     *
     * @return array<int, int>|null
     */
    public function guestListIds(User $user, string $access = TeamMemberGrant::ACCESS_READ): ?array
    {
        $team = $user->currentTeam;
        if (! $user->isGuestOf($team)) {
            return null;
        }

        $planIds = LogerProfileEntity::query()->without('entity')->where('team_id', $team->id)
            ->where('entity_type', Plan::class)->whereIn('profile_id', $user->grantedProfileIds($team, $access))->pluck('entity_id');

        return Plan::query()->setEagerLoads([])->where('team_id', $team->id)
            ->where('plan_type_name', PlanTypes::SHOPPING_LIST)->whereIn('id', $planIds)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Rename an item, change its category, or move it to another list of the team (`plan_id`): it lands in the
     * first stage of the destination, or in `stage_id` when that is given, and takes its quantity and note along.
     *
     * @param  array{title?: string, stage_id?: int, plan_id?: int}  $data
     * @param  array<int, int>|null  $reachableListIds  the lists a guest may move it to; null for members
     */
    public function update(Plan $plan, PlanItem $item, array $data, ?array $reachableListIds = null): PlanItem
    {
        $destination = isset($data['plan_id']) && (int) $data['plan_id'] !== $plan->id ? Plan::findOrFail($data['plan_id']) : $plan;
        abort_if($reachableListIds !== null && ! in_array($destination->id, $reachableListIds, true), 403, __('This has not been shared with you.'));

        if (isset($data['stage_id']) || $destination->isNot($plan)) {
            $stage = isset($data['stage_id'])
                ? $destination->stages()->where('id', $data['stage_id'])->first()
                : $destination->stages()->first();

            if (! $stage) {
                throw ValidationException::withMessages(['stage_id' => 'La categoría no pertenece a la lista de destino.']);
            }

            $data['stage_id'] = $stage->id;
        }

        if ($destination->isNot($plan)) {
            $details = $this->reviews->itemDetails($plan)[$item->id] ?? null;
            $data['order'] = ((int) $stage->items()->max('order')) + 1;

            $item->update($data);
            $this->reviews->unmarkReviewed($plan, $item);
            if ($details) {
                $this->reviews->saveItemDetails($plan, $item, '', '');
                $this->reviews->saveItemDetails($destination, $item, $details['quantity'] ?? '', $details['note'] ?? '');
            }
        } else {
            $item->update(Arr::except($data, ['plan_id']));
        }

        return $item;
    }

    /** Marks every pending item of the list as bought. */
    public function checkAll(Plan $plan): void
    {
        PlanItem::query()
            ->whereHas('stage', fn ($q) => $q->where('plan_id', $plan->id))
            ->where('state', PlanItem::STATE_PENDING)
            ->update([
                'state' => PlanItem::STATE_BUY,
                'is_done' => true,
            ]);
    }
}
