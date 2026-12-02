<?php

namespace App\Http\Controllers;

use App\Models\TeamMemberGrant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A guest's page on the web: what was shared with them lives in the Loger app, so this says so instead of a 403.
 */
class GuestHomeController extends Controller
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $team = $user->currentTeam;
        if (! $user->isGuestOf($team)) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('Guest/Home', [
            'household' => $team->name,
            'owner' => $team->owner?->name,
            'profiles' => $user->grantsIn($team)->map(fn (TeamMemberGrant $grant) => $grant->profile?->name)->filter()->unique()->values(),
        ]);
    }
}
