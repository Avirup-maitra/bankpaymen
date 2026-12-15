<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class UserSessionService
{
    public static function supportsDatabaseListing(): bool
    {
        return config('session.driver') === 'database'
            && Schema::hasTable((string) config('session.table', 'sessions'));
    }

    /**
     * @return list<array{id: string, is_current: bool, ip_address: string, user_agent: string, last_activity: Carbon}>
     */
    public static function listActiveSessions(User $user, string $currentSessionId): array
    {
        if (! self::supportsDatabaseListing()) {
            return [];
        }

        $table = (string) config('session.table', 'sessions');
        $rows = DB::table($table)
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->limit(50)
            ->get();

        $sessions = [];
        foreach ($rows as $row) {
            $sessions[] = [
                'id' => (string) $row->id,
                'is_current' => hash_equals($currentSessionId, (string) $row->id),
                'ip_address' => (string) ($row->ip_address ?: 'Unknown'),
                'user_agent' => Str::limit(trim((string) ($row->user_agent ?: 'Unknown browser')), 120),
                'last_activity' => Carbon::createFromTimestamp((int) $row->last_activity),
            ];
        }

        return $sessions;
    }

    /**
     * Bump session_version and rotate remember_token so all other sessions
     * (file or database driver) are rejected on their next request.
     * Optionally keeps the caller's current session valid by updating its version.
     */
    public static function revokeOtherSessions(User $user, ?Request $request = null): int
    {
        $nextVersion = max(1, (int) ($user->session_version ?? 1)) + 1;
        $user->forceFill([
            'session_version' => $nextVersion,
            'remember_token' => Str::random(60),
        ])->save();

        $deleted = 0;
        $currentId = $request?->hasSession() ? $request->session()->getId() : null;

        if ($request?->hasSession()) {
            $request->session()->put('auth.session_version', $nextVersion);
        }

        if (self::supportsDatabaseListing()) {
            $table = (string) config('session.table', 'sessions');
            $query = DB::table($table)->where('user_id', $user->id);
            if ($currentId) {
                $query->where('id', '!=', $currentId);
            }
            $deleted = $query->delete();
        }

        return $deleted;
    }

    /**
     * Invalidate every active session for the given user (used on admin reset,
     * deactivation, privilege change, or password reset).
     */
    public static function revokeAllSessions(User $user): int
    {
        $nextVersion = max(1, (int) ($user->session_version ?? 1)) + 1;
        $user->forceFill([
            'session_version' => $nextVersion,
            'remember_token' => Str::random(60),
        ])->save();

        if (self::supportsDatabaseListing()) {
            $table = (string) config('session.table', 'sessions');

            return DB::table($table)->where('user_id', $user->id)->delete();
        }

        return 0;
    }
}
