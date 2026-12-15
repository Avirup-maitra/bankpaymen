<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\AuditLog;
use App\Services\UserSessionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        $user = $request->user();
        $supportsSessionListing = UserSessionService::supportsDatabaseListing();
        $activeSessions = $supportsSessionListing
            ? UserSessionService::listActiveSessions($user, $request->session()->getId())
            : [];

        return view('profile.edit', [
            'user' => $user,
            'activeSessions' => $activeSessions,
            'supportsSessionListing' => $supportsSessionListing,
        ]);
    }

    /**
     * Revoke all other active sessions for the authenticated user.
     */
    public function revokeOtherSessions(Request $request): RedirectResponse
    {
        $request->validateWithBag('revokeSessions', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        $deleted = UserSessionService::revokeOtherSessions($user, $request);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'sessions_revoked_others',
            'entity_type' => 'User',
            'entity_id' => $user->id,
            'metadata' => ['deleted_rows' => $deleted, 'driver' => config('session.driver')],
            'ip_address' => $request->ip(),
        ]);

        return Redirect::route('profile.edit')->with('success', 'All other active sessions have been signed out.');
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        abort_if($user->role === 'ADMIN', 403, 'An administrator cannot delete their own account. Ask another authorized administrator.');

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
