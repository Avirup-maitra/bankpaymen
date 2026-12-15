<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureMfaVerified
{
    private const CHALLENGE_ALLOWED = [
        'mfa.challenge',
        'mfa.verify',
        'logout',
    ];

    private const ENROLL_ALLOWED = [
        'profile.edit',
        'password.update',
        'mfa.setup',
        'mfa.confirm',
        'logout',
    ];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();

        if ($user->mfa_enabled && ! $request->session()->get('auth.mfa_verified', false)) {
            if ($routeName && in_array($routeName, self::CHALLENGE_ALLOWED, true)) {
                return $next($request);
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Two-factor authentication verification required.'], 403);
            }

            return redirect()->route('mfa.challenge');
        }

        if ($user->requiresMfaEnrollment()) {
            if ($routeName && in_array($routeName, self::ENROLL_ALLOWED, true)) {
                return $next($request);
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Two-factor authentication enrollment is required for your role.'], 403);
            }

            return redirect()->route('profile.edit')->with('error', 'Two-factor authentication is mandatory for ADMIN and SUPERUSER accounts. Please enable 2FA below.');
        }

        return $next($request);
    }
}
