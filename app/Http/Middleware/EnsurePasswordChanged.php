<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsurePasswordChanged
{
    private const ALLOWED_ROUTES = [
        'profile.edit',
        'password.update',
        'mfa.challenge',
        'mfa.verify',
        'logout',
        'captcha.image',
    ];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || ! $user->must_change_password) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        if ($routeName && in_array($routeName, self::ALLOWED_ROUTES, true)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Password change required before continuing.'], 403);
        }

        return redirect()->route('profile.edit')
            ->with('error', 'Please change your default/temporary password before accessing the workspace.');
    }
}
