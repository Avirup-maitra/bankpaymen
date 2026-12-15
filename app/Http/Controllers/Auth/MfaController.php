<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\TotpService;
use App\Services\UserSessionService;
use App\Support\AccessRights;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MfaController extends Controller
{
    public function challenge(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if (! $user->mfa_enabled || $request->session()->get('auth.mfa_verified', false)) {
            return redirect()->route(AccessRights::landing($user));
        }

        return view('auth.mfa-challenge');
    }

    public function verify(Request $request): RedirectResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'max:20'],
        ]);

        $user = $request->user();
        $code = trim($request->string('code')->toString());

        $usedRecovery = false;
        $ok = false;

        if ($user->mfa_secret && TotpService::verifyForUser($user, (string) $user->mfa_secret, $code)) {
            $ok = true;
        } elseif (TotpService::consumeRecoveryCode($user, $code)) {
            $ok = true;
            $usedRecovery = true;
        }

        if (! $ok) {
            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'mfa_challenge_failed',
                'entity_type' => 'User',
                'entity_id' => $user->id,
                'metadata' => [],
                'ip_address' => $request->ip(),
            ]);

            throw ValidationException::withMessages([
                'code' => 'Invalid authentication code or recovery code.',
            ]);
        }

        $request->session()->regenerate();
        $request->session()->put('auth.mfa_verified', true);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => $usedRecovery ? 'mfa_recovery_used' : 'mfa_challenge_succeeded',
            'entity_type' => 'User',
            'entity_id' => $user->id,
            'metadata' => ['remaining_recovery_codes' => count($user->mfa_recovery_codes ?? [])],
            'ip_address' => $request->ip(),
        ]);

        if ($usedRecovery) {
            return redirect()->route('profile.edit')->with('error', 'Signed in using a one-time recovery code. Consider regenerating recovery codes if running low.');
        }

        return redirect()->intended(route(AccessRights::landing($user), absolute: false));
    }

    public function setup(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->mfa_enabled) {
            return back()->with('error', 'Two-factor authentication is already enabled.');
        }

        $secret = TotpService::generateSecret();
        $request->session()->put('mfa.pending_secret', $secret);

        return redirect()->route('profile.edit')->with('mfa_setup_started', true);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $request->validateWithBag('mfaSetup', [
            'code' => ['required', 'string', 'max:10'],
        ]);

        $user = $request->user();
        $secret = (string) $request->session()->get('mfa.pending_secret', '');
        if ($secret === '') {
            return back()->with('error', 'No 2FA setup in progress. Click "Set up 2FA" to start.');
        }

        if (! TotpService::verifyForUser($user, $secret, $request->string('code')->toString())) {
            throw ValidationException::withMessages([
                'code' => 'The 6-digit code did not match. Check your authenticator clock and try again.',
            ])->errorBag('mfaSetup');
        }

        $codes = TotpService::generateRecoveryCodes();

        $user->forceFill([
            'mfa_enabled' => true,
            'mfa_secret' => $secret,
            'mfa_recovery_codes' => $codes['hashed'],
            'mfa_confirmed_at' => now(),
        ])->save();

        $request->session()->forget('mfa.pending_secret');
        $request->session()->put('auth.mfa_verified', true);
        UserSessionService::revokeOtherSessions($user, $request);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'mfa_enabled',
            'entity_type' => 'User',
            'entity_id' => $user->id,
            'metadata' => [],
            'ip_address' => $request->ip(),
        ]);

        return redirect()->route('profile.edit')
            ->with('success', 'Two-factor authentication enabled. Save your one-time recovery codes below — they will not be shown again.')
            ->with('mfa_recovery_codes_once', $codes['plain']);
    }

    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $request->validateWithBag('mfaRecovery', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        if (! $user->mfa_enabled) {
            return back()->with('error', 'Two-factor authentication is not enabled.');
        }

        $codes = TotpService::generateRecoveryCodes();
        $user->forceFill(['mfa_recovery_codes' => $codes['hashed']])->save();

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'mfa_recovery_regenerated',
            'entity_type' => 'User',
            'entity_id' => $user->id,
            'metadata' => [],
            'ip_address' => $request->ip(),
        ]);

        return redirect()->route('profile.edit')
            ->with('success', 'New recovery codes generated. Previous codes are no longer valid.')
            ->with('mfa_recovery_codes_once', $codes['plain']);
    }

    public function disable(Request $request): RedirectResponse
    {
        $request->validateWithBag('mfaDisable', [
            'password' => ['required', 'current_password'],
            'code' => ['required', 'string', 'max:20'],
        ]);

        $user = $request->user();
        if (! $user->mfa_enabled) {
            return back()->with('error', 'Two-factor authentication is not enabled.');
        }

        $code = trim($request->string('code')->toString());
        $ok = ($user->mfa_secret && TotpService::verifyForUser($user, (string) $user->mfa_secret, $code))
            || TotpService::consumeRecoveryCode($user, $code);

        if (! $ok) {
            throw ValidationException::withMessages([
                'code' => 'Invalid authenticator or recovery code.',
            ])->errorBag('mfaDisable');
        }

        $user->forceFill([
            'mfa_enabled' => false,
            'mfa_secret' => null,
            'mfa_recovery_codes' => null,
            'mfa_confirmed_at' => null,
        ])->save();

        $request->session()->forget('auth.mfa_verified');

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'mfa_disabled',
            'entity_type' => 'User',
            'entity_id' => $user->id,
            'metadata' => [],
            'ip_address' => $request->ip(),
        ]);

        return redirect()->route('profile.edit')->with('success', 'Two-factor authentication has been disabled.');
    }
}
