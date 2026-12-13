<?php

namespace App\Domains\LogerProfile\Http\Controllers;

use App\Domains\LogerProfile\Data\LogerProfileData;
use App\Domains\LogerProfile\Exceptions\ProfileNotFound;
use App\Domains\LogerProfile\Models\LogerProfile;
use App\Domains\LogerProfile\Services\LogerProfileService;
use App\Domains\LogerProfile\Services\ProfileWorkspaceService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Traits\HasEnrichedRequest;
use Exception;
use Inertia\Response;

class LogerProfileController extends Controller
{
    use HasEnrichedRequest;

    public function workspaceOverview(ProfileWorkspaceService $workspace): Response
    {
        $user = request()->user();
        $team = $user->currentTeam;
        if ($user->isGuestOf($team)) {
            return inertia('LogerProfile/Overview', ['profiles' => $workspace->overview((int) $team->id, $user->grantedProfileIds($team))]);
        }
        app(LogerProfileService::class)->ensurePersonalProfile($user);

        return inertia('LogerProfile/Overview', ['profiles' => $workspace->overview((int) $user->current_team_id)]);
    }

    public function index(LogerProfileService $profileService)
    {
        $profileService->ensurePersonalProfile(request()->user());

        $teamId = (int) request()->user()->current_team_id;
        $search = (string) request()->string('search')->trim()->limit(120, '');
        $sort = request()->query('sort') === 'name_desc' ? 'name_desc' : 'name';

        return inertia('LogerProfile/Index', [
            'profiles' => $profileService->collectionPage($teamId, $search, $sort),
            'profileCount' => LogerProfile::query()->where('team_id', $teamId)->count(),
            'filters' => ['search' => $search, 'sort' => $sort],
        ]);
    }

    public function store(LogerProfileService $profileService)
    {

        $profileService->create(
            LogerProfileData::from($this->getPostData())
        );
    }

    public function show(LogerProfileService $profileService, int $profileId)
    {
        $profileService->ensureTeamProfile(auth()->user()->current_team_id, $profileId);

        return inertia('LogerProfile/ProfileView', [
            'profiles' => $profileService->list(auth()->user()->current_team_id),
            'profile' => $profileService->getById($profileId),
            'entities' => function () use ($profileId, $profileService) {
                return $profileService->getEntitiesByProfileId($profileId);
            },
        ]);
    }

    public function transactions(int $profileId, LogerProfileService $profileService)
    {
        $profileService->ensureTeamProfile(auth()->user()->current_team_id, $profileId);

        $queryParams = request()->query();

        $filters = isset($queryParams['filter']) ? $queryParams['filter'] : [];
        [$startDate, $endDate] = $this->getFilterDates($filters);

        return $profileService->getTransactionsByProfileId($profileId, $startDate, $endDate);
    }

    public function relationships(LogerProfileService $profileService, string $profileName = 'relationship')
    {
        try {
            $profile = $profileService->getByName(request()->user()->current_team_id, $profileName);

            return inertia('Relationships/RelationshipView', [
                'profile' => $profile,
                'entities' => fn () => $profileService->getEntitiesByProfileId($profile->id),
            ]);
        } catch (Exception $e) {
            if ($e instanceof ProfileNotFound) {
                return to_route('relationships-overview');
            }
        }
    }

    public function overview(LogerProfileService $profileService)
    {
        $profileName = 'partner';
        $profile = $profileService->checkByName(request()->user()->current_team_id, $profileName);

        if ($profile) {
            to_route('relationships.profile', ['profileName' => $profileName]);
        }

        return inertia('Relationships/NotFound', [
            'profiles' => [],
        ]);
    }
}

/***
 * Name: Partner
 * Type: Relationship
 * kind: me and her
 * created_at: by default
 *
 * Entities:
 * - Movies
 * - Remark
 *
 * layout/display 'cards' | natural | remark | grid | events | notes
 *
 * Entity Types:
 * Category
 * Category Group
 * Meal Menu
 * Chores assigned to users
 * Plans assigned to users
 * new Board
 *  create a new board to link
 *  - visibility | show to all, show to selected, private
 *  - selected_users
 *  show in menus
 */
/***
 * Name: Diana
 * Type: Relationship
 * kind: Hija
 *
 *
 */
