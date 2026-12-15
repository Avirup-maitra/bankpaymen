<?php

namespace App\Http\Middleware;

use App\Support\AccessRights;
use Closure;
use Illuminate\Http\Request;

class EnsureMenuAccess
{
    public function handle(Request $request, Closure $next)
    {
        if ($user = $request->user()) {
            $name = $request->route()?->getName();
            $right = AccessRights::ROUTES[$name] ?? null;
            if ($name === 'reconciliation.import') {
                $right = $request->route('kind') === 'mapping' ? 'reconciliation.mapping' : 'reconciliation.import';
            }
            if ($right) {
                abort_unless($user->hasAccess($right), 403, 'Your account does not have permission for this menu or action.');
            } elseif ($name === 'admin.config.update') {
                abort(405, 'Configuration changes are managed through server deployment.');
            }
            // Auth/profile/session/MFA self-service routes remain available even when every business menu is denied.
            elseif (! in_array($name, [
                'home',
                'profile.edit',
                'profile.update',
                'profile.destroy',
                'profile.sessions.revoke',
                'mfa.challenge',
                'mfa.verify',
                'mfa.setup',
                'mfa.confirm',
                'mfa.recovery.regenerate',
                'mfa.disable',
                'logout',
                'login',
                'captcha.image',
                'password.request',
                'password.email',
                'password.reset',
                'password.store',
                'password.confirm',
                'password.confirm.store',
                'password.update',
                'verification.notice',
                'verification.verify',
                'verification.send',
                'register',
            ], true)) {
                abort(403, 'No access policy is configured for this route.');
            }
        }

        return $next($request);
    }
}
