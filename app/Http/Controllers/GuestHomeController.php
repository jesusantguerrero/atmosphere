<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A guest's home on the web, like Inicio in the app: their shared profile (its overview tab), or the overview of
 * all of them when several were shared. Members go to their dashboard.
 */
class GuestHomeController extends Controller
{
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $user = $request->user();
        $team = $user->currentTeam;
        if (! $user->isGuestOf($team)) {
            return redirect()->route('dashboard');
        }

        $profileIds = $user->grantedProfileIds($team);
        if ($profileIds === []) {
            return Inertia::render('Guest/Home', ['household' => $team->name, 'owner' => $team->owner?->name]);
        }

        return count($profileIds) === 1
            ? redirect()->route('loger-profiles.show', $profileIds[0])
            : redirect()->route('loger-profiles.overview');
    }
}
