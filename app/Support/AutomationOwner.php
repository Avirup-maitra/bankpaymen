<?php

namespace App\Support;

use App\Models\User;

class AutomationOwner
{
    /**
     * Resolve the single active automation service user configured via --user or CASH_FLOW_OWNER_EMAIL,
     * falling back to the earliest active ADMIN when no explicit email is configured.
     *
     * @param  array<int, string>  $requiredRights
     */
    public static function resolve(?string $preferredEmail = null, array $requiredRights = []): ?User
    {
        $email = trim((string) ($preferredEmail ?: config('bankfiles.cash_flow.owner_email', '')));
        if ($email !== '') {
            $user = User::where('email', $email)->where('is_active', true)->first();
            if (! $user) {
                return null;
            }
            foreach ($requiredRights as $right) {
                if (! $user->hasAccess($right)) {
                    return null;
                }
            }

            return $user;
        }

        return User::where('role', 'ADMIN')
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->first(function (User $u) use ($requiredRights) {
                foreach ($requiredRights as $right) {
                    if (! $u->hasAccess($right)) {
                        return false;
                    }
                }

                return true;
            });
    }
}
