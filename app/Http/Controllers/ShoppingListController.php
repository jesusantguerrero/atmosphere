<?php

namespace App\Http\Controllers;

use App\Events\ShoppingListItemUpdated;
use App\Http\Requests\SharedShoppingCategoryRequest;
use App\Http\Requests\ShoppingListReviewRequest;
use App\Http\Requests\ShoppingSessionRequest;
use App\Http\Requests\SplitShoppingVisitRequest;
use App\Http\Requests\UpdateShoppingItemRequest;
use App\Services\ShoppingListItems;
use App\Services\ShoppingListReviewService;
use App\Services\ShoppingVisitLinker;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Response;
use Modules\Plan\Entities\Plan;
use Modules\Plan\Entities\PlanItem;
use Modules\Plan\Entities\PlanStage;
use Modules\Plan\Entities\PlanTypes;
use Modules\Plan\Services\PlanService;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureException;

/**
 * Authed shopping-list endpoints. Mirrors the public share-token flow so the
 * same chat-style Vue component can drive both views: just point it at a
 * different base URL. Every mutation broadcasts via Mercure for real-time
 * sync between the owner's tabs and the partner's phone.
 *
 * The list itself is a `Plan` of type `SHOPPING_LIST` — reusing the existing
 * Plan module instead of building a parallel domain.
 */
class ShoppingListController extends Controller
{
    public function index(Request $request, PlanService $planService): RedirectResponse|Response
    {
        $plan = $this->resolveActivePlan($request, $planService);
        if (! $plan) {
            return redirect()->route('guest.home');
        }

        return inertia('ShoppingList/Index', [
            'plan' => $this->planPayload($plan),
            'lists' => $this->listsPayload($request),
            'activeListId' => $plan->id,
            'shareUrl' => $plan->share_token ? route('shared.list', $plan->share_token) : null,
            'shareToken' => $plan->share_token,
            'mercureUrl' => $this->mercureSubscribeUrl($plan),
        ]);
    }

    public function review(Request $request, Plan $plan): JsonResponse
    {
        $this->guard($request, $plan);

        return response()->json(['plan' => $this->planPayload($plan)]);
    }

    public function startSession(ShoppingSessionRequest $request, Plan $plan, ShoppingListReviewService $reviews): JsonResponse
    {
        $this->guard($request, $plan);
        $reviews->startSession($plan, $request->user()->id);

        return response()->json(['plan' => $this->planPayload($plan->fresh())]);
    }

    public function finishSession(ShoppingSessionRequest $request, Plan $plan, ShoppingListReviewService $reviews): JsonResponse
    {
        $this->guard($request, $plan);
        $validated = $request->validated();
        $visit = $reviews->finishSession($plan, $validated);
        if (! empty($validated['account_id'])) {
            $reviews->recordCashExpense($plan, $request->user(), $visit, (int) $validated['account_id'], isset($validated['category_id']) ? (int) $validated['category_id'] : null);
        } else {
            app(ShoppingVisitLinker::class)->linkVisit($plan, $visit);
        }
        $this->notifyChange($request, $plan, null, empty($validated['continue']) ? 'visit_completed' : 'visit_continued');

        return response()->json([
            'visit' => $reviews->decorate($plan->team_id, [$reviews->visit($plan, $visit['id']) ?? $visit])[0],
            'plan' => $this->planPayload($plan->fresh()),
        ]);
    }

    /**
     * Splits a finished trip that was paid with two charges: the chosen items, total and store become a visit of
     * their own, and each visit is then linked to its own charge.
     */
    public function splitVisit(SplitShoppingVisitRequest $request, Plan $plan, string $session, ShoppingListReviewService $reviews, ShoppingVisitLinker $linker): JsonResponse
    {
        $this->guard($request, $plan);
        $payeeId = $request->validated('payee_id');
        $result = $reviews->splitVisit($plan, $session, $request->validated('item_ids'), $request->validated('total'), $payeeId === null ? null : (int) $payeeId, $request->validated('note'));
        foreach ($result as $visit) {
            $linker->linkVisit($plan, $visit);
        }

        return response()->json([
            'visit' => $reviews->decorate($plan->team_id, [$reviews->visit($plan, $result['visit']['id'])])[0],
            'split_visit' => $reviews->decorate($plan->team_id, [$reviews->visit($plan, $result['split_visit']['id'])])[0],
            'plan' => $this->planPayload($plan->fresh()),
        ]);
    }

    public function completeReview(ShoppingListReviewRequest $request, Plan $plan, ShoppingListReviewService $reviews): JsonResponse
    {
        $this->guard($request, $plan);
        $review = $reviews->complete($plan, $request->validated('review_id'));
        $this->notifyChange($request, $plan, null, 'review_completed');

        return response()->json(['review' => $review]);
    }

    /**
     * JSON payload for the right-side shopping widget — same data the inertia
     * page uses, minus the mercure URL the widget doesn't subscribe to.
     * Lazy-loaded on widget open so we don't pay this on every navigation.
     */
    public function current(Request $request, PlanService $planService): JsonResponse
    {
        $plan = $this->resolveActivePlan($request, $planService);
        if (! $plan) {
            return response()->json(['plan' => null, 'shareUrl' => null, 'shareToken' => null]);
        }

        return response()->json([
            'plan' => $this->planPayload($plan),
            'shareUrl' => $plan->share_token ? route('shared.list', $plan->share_token) : null,
            'shareToken' => $plan->share_token,
        ]);
    }

    /** All shopping lists for the current team (drives the header switcher). */
    public function lists(Request $request): JsonResponse
    {
        return response()->json([
            'lists' => $this->listsPayload($request),
        ]);
    }

    /** Create a new empty named list and return it as the active one. */
    public function createList(Request $request, PlanService $planService): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);

        $user = $request->user();
        $plan = $planService->createPlanBoard(
            $user->currentTeam,
            PlanTypes::SHOPPING_LIST,
            trim($data['name']),
        );

        return response()->json([
            'plan' => $this->planPayload($plan->fresh()),
            'lists' => $this->listsPayload($request),
            'activeListId' => $plan->id,
            'shareUrl' => $plan->share_token ? route('shared.list', $plan->share_token) : null,
            'shareToken' => $plan->share_token,
        ], 201);
    }

    /** Rename a list. */
    public function renameList(Request $request, Plan $plan): JsonResponse
    {
        $this->guard($request, $plan);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);

        $plan->name = trim($data['name']);
        $plan->save();

        return response()->json([
            'id' => $plan->id,
            'name' => $plan->name,
            'lists' => $this->listsPayload($request),
        ]);
    }

    /** Delete a list and its stages/items. Always keeps at least one list. */
    public function deleteList(Request $request, Plan $plan, PlanService $planService): JsonResponse
    {
        $this->guard($request, $plan);
        $teamId = $plan->team_id;

        DB::transaction(function () use ($plan) {
            foreach ($plan->stages as $stage) {
                $stage->items()->delete();
            }
            $plan->stages()->delete();
            $plan->delete();
        });

        if (Plan::where(['team_id' => $teamId, 'plan_type_name' => PlanTypes::SHOPPING_LIST])->count() === 0) {
            $planService->createPlanBoard($request->user()->currentTeam, PlanTypes::SHOPPING_LIST, 'Shopping List');
        }

        return response()->json([
            'deleted' => true,
            'lists' => $this->listsPayload($request),
        ]);
    }

    /** Add a category (stage) to a list. */
    public function addStage(Request $request, Plan $plan): JsonResponse
    {
        $this->guard($request, $plan);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);

        $stage = $plan->stages()->create([
            'user_id' => $request->user()->id,
            'team_id' => $plan->team_id,
            'name' => trim($data['name']),
            'order' => ((int) $plan->stages()->max('order')) + 1,
        ]);

        return response()->json([
            'id' => $stage->id,
            'name' => $stage->name,
            'items' => [],
        ], 201);
    }

    /**
     * Create a list from a pasted text block. Lines starting with a bullet
     * (-, *, and similar) become items; other non-empty lines become category
     * headers; a leading cart-emoji line (or the `name` field) sets the name.
     */
    /** Rename a category (stage) of a list. */
    public function renameStage(Request $request, Plan $plan, PlanStage $stage): JsonResponse
    {
        $this->guard($request, $plan);
        abort_if((int) $stage->plan_id !== (int) $plan->id, 404);

        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $stage->update(['name' => trim($data['name'])]);

        return response()->json(['id' => $stage->id, 'name' => $stage->name]);
    }

    /** Delete a category; its items move to the first remaining one. */
    public function deleteStage(Request $request, Plan $plan, PlanStage $stage): JsonResponse
    {
        $this->guard($request, $plan);
        abort_if((int) $stage->plan_id !== (int) $plan->id, 404);

        $fallback = $plan->stages()->where('id', '!=', $stage->id)->orderBy('order')->first();
        abort_unless($fallback, 422, __('A list needs at least one category.'));

        DB::transaction(function () use ($stage, $fallback) {
            PlanItem::where('stage_id', $stage->id)->update(['stage_id' => $fallback->id]);
            $stage->delete();
        });

        return response()->json(['deleted' => true, 'moved_to' => $fallback->id]);
    }

    /** Move an item to another category of the same list, optionally saving its quantity and note. */
    public function moveItemCategory(SharedShoppingCategoryRequest $request, Plan $plan, PlanItem $item, ShoppingListReviewService $reviews): JsonResponse
    {
        $this->guard($request, $plan);
        $this->ensureItemBelongsTo($plan, $item);

        $stage = $plan->stages()->whereKey($request->validated('stage_id'))->first();
        abort_unless($stage, 422, __('Choose a category from this list.'));
        if ((int) $item->stage_id !== (int) $stage->id) {
            $item->update(['stage_id' => $stage->id, 'order' => ((int) $stage->items()->max('order')) + 1]);
        }
        if ($request->hasAny(['quantity', 'note'])) {
            $reviews->saveItemDetails($plan, $item, (string) $request->validated('quantity', ''), (string) $request->validated('note', ''));
        }
        $this->notifyChange($request, $plan, $item->fresh(), 'updated');

        return response()->json(['plan' => $this->planPayload($plan->fresh())]);
    }

    public function import(Request $request, PlanService $planService): JsonResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'text' => ['required', 'string'],
        ]);

        $user = $request->user();
        $parsed = $this->parseList($data['text']);
        $name = trim((string) ($data['name'] ?? '')) ?: ($parsed['name'] ?? 'Imported list');

        $plan = DB::transaction(function () use ($planService, $user, $name, $parsed) {
            $plan = $planService->createPlanBoard($user->currentTeam, PlanTypes::SHOPPING_LIST, $name);

            $sections = $parsed['sections'];
            $hasNamedSections = collect($sections)->contains(fn ($s) => $s['name'] !== null);

            if ($hasNamedSections) {
                $plan->stages()->delete();
                $order = 0;
                foreach ($sections as $section) {
                    $stage = $plan->stages()->create([
                        'user_id' => $user->id,
                        'team_id' => $plan->team_id,
                        'name' => $section['name'] ?? $name,
                        'order' => $order++,
                    ]);
                    $this->seedItems($plan, $stage->id, $user->id, $section['items']);
                }
            } else {
                $stage = $plan->stages()->first();
                if ($stage) {
                    $items = collect($sections)->flatMap(fn ($s) => $s['items'])->all();
                    $this->seedItems($plan, $stage->id, $user->id, $items);
                }
            }

            return $plan;
        });

        return response()->json([
            'plan' => $this->planPayload($plan->fresh()),
            'lists' => $this->listsPayload($request),
            'activeListId' => $plan->id,
            'shareUrl' => $plan->share_token ? route('shared.list', $plan->share_token) : null,
            'shareToken' => $plan->share_token,
        ], 201);
    }

    private function seedItems(Plan $plan, int $stageId, int $userId, array $titles): void
    {
        $order = 0;
        foreach ($titles as $title) {
            $title = trim($title);
            if ($title === '') {
                continue;
            }
            PlanItem::create([
                'plan_id' => $plan->id,
                'team_id' => $plan->team_id,
                'user_id' => $userId,
                'stage_id' => $stageId,
                'title' => $title,
                'state' => PlanItem::STATE_PENDING,
                'order' => $order++,
            ]);
        }
    }

    /**
     * @return array{name: ?string, sections: array<int, array{name: ?string, items: array<int, string>}>}
     */
    private function parseList(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $bullets = ['-', '*'];
        $name = null;
        $sections = [];
        $current = null;

        foreach ($lines as $raw) {
            $line = trim($raw);
            if ($line === '') {
                continue;
            }

            $isItem = false;
            $itemText = $line;
            foreach ($bullets as $bullet) {
                if (mb_substr($line, 0, 1) === $bullet) {
                    $isItem = true;
                    $itemText = trim(mb_substr($line, 1));
                    $itemText = preg_replace('/^\[[ xX]?\]\s*/u', '', $itemText);
                    break;
                }
            }

            if ($isItem) {
                if ($current === null) {
                    $current = ['name' => null, 'items' => []];
                }
                if ($itemText !== null && trim($itemText) !== '') {
                    $current['items'][] = trim($itemText);
                }

                continue;
            }

            if ($name === null && $current === null && mb_strpos($line, "\u{1F6D2}") !== false) {
                $name = trim(str_replace("\u{1F6D2}", '', $line));

                continue;
            }

            if ($current !== null) {
                $sections[] = $current;
            }
            $current = ['name' => $line, 'items' => []];
        }

        if ($current !== null) {
            $sections[] = $current;
        }

        return ['name' => $name, 'sections' => $sections];
    }

    /**
     * The team's lists, or only those of a guest's shared profiles.
     *
     * @return array<int, array<string, mixed>>
     */
    private function listsPayload(Request $request): array
    {
        $guestListIds = app(ShoppingListItems::class)->guestListIds($request->user());

        return Plan::where([
            'team_id' => $request->user()->current_team_id,
            'plan_type_name' => PlanTypes::SHOPPING_LIST,
        ])->when($guestListIds !== null, fn ($query) => $query->whereIn('id', $guestListIds))->orderBy('id')->get()->map(function (Plan $plan) {
            $items = $plan->stages->flatMap(fn ($s) => $s->items);

            return [
                'id' => $plan->id,
                'name' => $plan->name,
                'total' => $items->count(),
                'pending' => $items->where('state', PlanItem::STATE_PENDING)->count(),
                'shared' => (bool) $plan->share_token,
            ];
        })->values()->all();
    }

    /**
     * The list asked for, else the team's first one, created when there is none. A guest only gets the lists of
     * their shared profiles and never a new one: null when none was shared.
     */
    private function resolveActivePlan(Request $request, PlanService $planService): ?Plan
    {
        $user = $request->user();
        $guestListIds = app(ShoppingListItems::class)->guestListIds($user);

        $requestedId = $request->query('plan') ?? $request->input('plan');
        if ($requestedId) {
            abort_if($guestListIds !== null && ! in_array((int) $requestedId, $guestListIds, true), 403, __('This has not been shared with you.'));
            $requested = Plan::where([
                'id' => $requestedId,
                'team_id' => $user->current_team_id,
                'plan_type_name' => PlanTypes::SHOPPING_LIST,
            ])->first();
            if ($requested) {
                return $requested;
            }
        }

        if ($guestListIds !== null) {
            return Plan::where('team_id', $user->current_team_id)->whereIn('id', $guestListIds)->orderBy('id')->first();
        }

        $plan = $planService->getPlanTypeModel($user->current_team_id, PlanTypes::SHOPPING_LIST);

        if (! $plan) {
            $plan = $planService->createPlanBoard(
                $user->currentTeam,
                PlanTypes::SHOPPING_LIST,
                PlanTypes::SHOPPING_LIST->name,
            );
        }

        return $plan;
    }

    public function cycleItem(Request $request, Plan $plan, PlanItem $item): JsonResponse
    {
        $this->guard($request, $plan);
        $this->ensureItemBelongsTo($plan, $item);

        $next = $request->input('state');
        if ($next === null) {
            $item->cycleState();
        } else {
            $item->setState($next);
        }

        app(ShoppingListReviewService::class)->updateSessionCart($plan, $item->fresh());
        $this->notifyChange($request, $plan, $item->fresh(), 'updated');

        return response()->json([
            'id' => $item->id,
            'state' => $item->state,
            'is_done' => (bool) $item->is_done,
            'review' => app(ShoppingListReviewService::class)->status($plan),
            'session' => app(ShoppingListReviewService::class)->activeSession($plan),
        ]);
    }

    public function addItem(Request $request, Plan $plan): JsonResponse
    {
        $this->guard($request, $plan);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'stage_id' => ['nullable', 'integer'],
        ]);

        $stage = null;
        if (! empty($data['stage_id'])) {
            $stage = $plan->stages()->where('id', $data['stage_id'])->first();
        }
        $stage = $stage ?? $plan->stages->first();
        if (! $stage) {
            return response()->json(['error' => 'List has no stages.'], 422);
        }

        $item = PlanItem::create([
            'plan_id' => $plan->id,
            'team_id' => $plan->team_id,
            'user_id' => $request->user()->id,
            'stage_id' => $stage->id,
            'title' => trim($data['title']),
            'state' => PlanItem::STATE_PENDING,
            'order' => ((int) $stage->items()->max('order')) + 1,
        ]);

        $this->notifyChange($request, $plan, $item, 'created');

        return response()->json([
            'id' => $item->id,
            'title' => $item->title,
            'state' => $item->state,
            'order' => (int) $item->order,
            'stage_id' => $item->stage_id,
            'review' => app(ShoppingListReviewService::class)->status($plan),
        ], 201);
    }

    public function destroyItem(Request $request, Plan $plan, PlanItem $item): JsonResponse
    {
        $this->guard($request, $plan);
        $this->ensureItemBelongsTo($plan, $item);

        $snapshot = $item->replicate();
        $snapshot->id = $item->id;

        $item->delete();

        $this->notifyChange($request, $plan, $snapshot, 'deleted');

        return response()->json(['deleted' => true, 'review' => app(ShoppingListReviewService::class)->status($plan)]);
    }

    /**
     * Rename an item, or move it to another list (`plan_id`) with its quantity and note, as the app does.
     */
    public function updateItem(UpdateShoppingItemRequest $request, Plan $plan, PlanItem $item, ShoppingListItems $items): JsonResponse
    {
        $this->guard($request, $plan);
        $this->ensureItemBelongsTo($plan, $item);

        $item = $items->update($plan, $item, $request->validated(), $items->guestListIds($request->user()))->fresh();
        $this->notifyChange($request, $plan, $item, (int) $item->stage?->plan_id === (int) $plan->id ? 'updated' : 'deleted');

        return response()->json(['plan' => $this->planPayload($plan->fresh())]);
    }

    /** Marks every pending item as bought, as the app's "check all" does. */
    public function checkAll(Request $request, Plan $plan, ShoppingListItems $items): JsonResponse
    {
        $this->guard($request, $plan);

        $items->checkAll($plan);
        $this->notifyChange($request, $plan, null, 'checked_all');

        return response()->json(['plan' => $this->planPayload($plan->fresh())]);
    }

    public function reset(Request $request, Plan $plan): JsonResponse
    {
        $this->guard($request, $plan);

        PlanItem::query()
            ->whereHas('stage', fn ($q) => $q->where('plan_id', $plan->id))
            ->update([
                'state' => PlanItem::STATE_PENDING,
                'is_done' => false,
                'commit_date' => null,
            ]);

        app(ShoppingListReviewService::class)->clearReviewed($plan);
        $this->notifyChange($request, $plan, null, 'reset');

        return response()->json(['reset' => true, 'review' => app(ShoppingListReviewService::class)->status($plan)]);
    }

    /**
     * Toggle public sharing on/off. Returns the share URL when enabling.
     */
    public function toggleShare(Request $request, Plan $plan): JsonResponse
    {
        $this->guard($request, $plan);

        if ($plan->share_token) {
            $plan->share_token = null;
            $plan->save();

            return response()->json(['shared' => false]);
        }

        $plan->share_token = (string) Str::uuid();
        $plan->save();

        return response()->json([
            'shared' => true,
            'token' => $plan->share_token,
            'url' => route('shared.list', $plan->share_token),
        ]);
    }

    /**
     * Extracts the OneSignal subscription ID the frontend sends with each
     * mutation so the listener can suppress an echo push back to the actor.
     */
    private function notifyChange(Request $request, Plan $plan, ?PlanItem $item, string $action): void
    {
        try {
            ShoppingListItemUpdated::dispatch($plan, $item, $action, $this->actorSubscriptionId($request));
        } catch (BroadcastException|MercureException $exception) {
            report($exception);
        }
    }

    private function actorSubscriptionId(Request $request): ?string
    {
        $value = $request->header('X-OneSignal-Subscription-Id');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function guard(Request $request, Plan $plan): void
    {
        $user = $request->user();
        if (! $user || $plan->team_id !== $user->current_team_id) {
            abort(403);
        }
    }

    private function ensureItemBelongsTo(Plan $plan, PlanItem $item): void
    {
        if ($item->stage?->plan_id !== $plan->id) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function planPayload(Plan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'session' => app(ShoppingListReviewService::class)->activeSession($plan),
            'visits' => app(ShoppingListReviewService::class)->visits($plan),
            'review' => app(ShoppingListReviewService::class)->status($plan),
            'stages' => $plan->stages->map(fn ($stage) => [
                'id' => $stage->id,
                'name' => $stage->name,
                'items' => $stage->items()->orderBy('order')->get()->map(fn ($item) => [
                    'id' => $item->id,
                    'title' => $item->title,
                    'state' => $item->state ?? PlanItem::STATE_PENDING,
                    'is_done' => (bool) $item->is_done,
                    'order' => (int) $item->order,
                ]),
            ])->values(),
        ];
    }

    private function mercureSubscribeUrl(Plan $plan): ?string
    {
        if (! $plan->share_token) {
            return null;
        }

        $hub = config('broadcasting.default') === 'mercure' ? config('broadcasting.connections.mercure.hub_url') : null;
        if (! $hub) {
            return null;
        }

        $topic = url("/shared/list/{$plan->share_token}");

        return rtrim($hub, '/').'?topic='.urlencode($topic);
    }
}
