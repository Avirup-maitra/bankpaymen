<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\PasswordHistoryService;
use App\Services\UserSessionService;
use App\Support\AccessRights;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $wasForced = (bool) $user->must_change_password;

        $passwordRules = ['required', Password::defaults(), 'confirmed'];
        if ($wasForced) {
            $passwordRules[] = 'different:current_password';
        }

        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => $passwordRules,
        ]);

        if (PasswordHistoryService::isReused($user, $validated['password'])) {
            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'password_reuse_blocked',
                'entity_type' => 'User',
                'entity_id' => $user->id,
                'metadata' => ['context' => 'profile_update'],
                'ip_address' => $request->ip(),
            ]);

            throw ValidationException::withMessages([
                'password' => 'You cannot reuse your current password or any of your last '.PasswordHistoryService::limit().' passwords.',
            ])->errorBag('updatePassword');
        }

        $previousHash = (string) $user->password;
        $newHash = Hash::make($validated['password']);

        $user->forceFill([
            'password' => $newHash,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        PasswordHistoryService::recordChange($user, $previousHash, $newHash);
        $revoked = UserSessionService::revokeOtherSessions($user, $request);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'user_password_changed',
            'entity_type' => 'User',
            'entity_id' => $user->id,
            'metadata' => ['forced' => $wasForced, 'other_sessions_revoked' => $revoked],
            'ip_address' => $request->ip(),
        ]);

        if ($wasForced) {
            return redirect()->route(AccessRights::landing($user))->with('success', 'Password updated successfully. Other active sessions were signed out.');
        }

        return back()->with('status', 'password-updated');
    }
}
