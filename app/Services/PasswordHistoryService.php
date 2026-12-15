<?php

namespace App\Services;

use App\Models\PasswordHistory;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class PasswordHistoryService
{
    public static function limit(): int
    {
        return max(1, (int) config('auth.password_history_count', 5));
    }

    /**
     * Check whether a candidate plaintext password matches the user's current
     * password or any of their most recent stored password hashes.
     */
    public static function isReused(User $user, string $plainPassword, ?int $limit = null): bool
    {
        $limit ??= self::limit();

        if (! empty($user->password) && Hash::check($plainPassword, (string) $user->password)) {
            return true;
        }

        $recent = PasswordHistory::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('password');

        foreach ($recent as $hash) {
            if (Hash::check($plainPassword, (string) $hash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record a hashed password in history (optionally preserving the previous hash if history is empty)
     * and prune entries beyond the retention limit.
     */
    public static function recordChange(User $user, ?string $previousHash, string $newHash, ?int $limit = null): void
    {
        $limit ??= self::limit();

        if ($previousHash && ! PasswordHistory::where('user_id', $user->id)->exists()) {
            PasswordHistory::create([
                'user_id' => $user->id,
                'password' => $previousHash,
                'created_at' => now(),
            ]);
        }

        PasswordHistory::create([
            'user_id' => $user->id,
            'password' => $newHash,
            'created_at' => now(),
        ]);

        $keepIds = PasswordHistory::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id');

        if ($keepIds->isNotEmpty()) {
            PasswordHistory::query()
                ->where('user_id', $user->id)
                ->whereNotIn('id', $keepIds->all())
                ->delete();
        }
    }
}
