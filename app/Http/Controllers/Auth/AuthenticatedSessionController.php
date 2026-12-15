<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $user = $request->user();
        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
            'inactive_locked_at' => null,
        ])->save();

        $request->session()->put('auth.session_version', max(1, (int) ($user->session_version ?? 1)));
        $request->session()->put('auth.mfa_verified', ! $user->mfa_enabled);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'user_login_succeeded',
            'entity_type' => 'User',
            'entity_id' => $user->id,
            'metadata' => [
                'identifier_type' => filter_var(trim($request->string('email')->toString()), FILTER_VALIDATE_EMAIL) ? 'email' : 'employee_no',
                'must_change_password' => (bool) $user->must_change_password,
                'mfa_required' => (bool) $user->mfa_enabled,
            ],
            'ip_address' => $request->ip(),
        ]);

        if ($user->must_change_password) {
            return redirect()->route('profile.edit')->with('error', 'Please change your default/temporary password before accessing the workspace.');
        }

        if ($user->mfa_enabled) {
            return redirect()->route('mfa.challenge');
        }

        if ($user->requiresMfaEnrollment()) {
            return redirect()->route('profile.edit')->with('error', 'Two-factor authentication is mandatory for your role. Please set it up below.');
        }

        return redirect()->intended(route(\App\Support\AccessRights::landing($user), absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        if ($user = $request->user()) {
            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'user_logout',
                'entity_type' => 'User',
                'entity_id' => $user->id,
                'metadata' => [],
                'ip_address' => $request->ip(),
            ]);
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
