<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $fresh = $user?->fresh();

        if ($user && ! $fresh?->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(403, 'This account has been disabled. Contact an administrator.');
        }

        if ($fresh) {
            $currentVersion = max(1, (int) ($fresh->session_version ?? 1));
            if ($request->hasSession()) {
                if (! $request->session()->has('auth.session_version')) {
                    $request->session()->put('auth.session_version', $currentVersion);
                } elseif ((int) $request->session()->get('auth.session_version') !== $currentVersion) {
                    Auth::logout();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();

                    if ($request->expectsJson()) {
                        return response()->json(['message' => 'Your session has been revoked. Please sign in again.'], 401);
                    }

                    return redirect()->route('login')->withErrors([
                        'email' => 'Your session has been revoked due to a security update or password change. Please sign in again.',
                    ]);
                }
            }

            Auth::setUser($fresh);
            $request->setUserResolver(fn () => $fresh);
        }

        return $next($request);
    }
}
