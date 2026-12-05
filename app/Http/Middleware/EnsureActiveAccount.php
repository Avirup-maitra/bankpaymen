<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
class EnsureActiveAccount {
    public function handle(Request $request, Closure $next) {
        $fresh = $request->user()?->fresh();
        if ($request->user() && !$fresh?->is_active) {
            Auth::logout(); $request->session()->invalidate(); $request->session()->regenerateToken();
            abort(403, 'This account has been disabled. Contact an administrator.');
        }
        if ($fresh) { Auth::setUser($fresh); $request->setUserResolver(fn () => $fresh); }
        return $next($request);
    }
}
