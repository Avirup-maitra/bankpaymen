<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\UserSessionService;
use Illuminate\Console\Command;

class LockInactiveUsers extends Command
{
    protected $signature = 'users:lock-inactive {--days=90 : Lock active accounts unused for at least this many days} {--dry-run : Report candidates without modifying any account}';

    protected $description = 'Identify or lock active user accounts that have not logged in within the configured threshold.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subDays($days);

        $candidates = User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($cutoff) {
                $query->where('last_login_at', '<', $cutoff)
                    ->orWhere(function ($sub) use ($cutoff) {
                        $sub->whereNull('last_login_at')
                            ->where('created_at', '<', $cutoff);
                    });
            })
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->info("No active accounts inactive for {$days}+ days.");

            return self::SUCCESS;
        }

        foreach ($candidates as $user) {
            $lastSeen = $user->last_login_at?->toDateTimeString() ?? 'never (created '.$user->created_at?->toDateTimeString().')';
            $label = $user->employee_no ?: ($user->email ?: 'user#'.$user->id);

            if ($dryRun) {
                $this->line("[DRY RUN] Would lock #{$user->id} ({$label}, {$user->role}) — last seen: {$lastSeen}");
                continue;
            }

            $user->forceFill([
                'is_active' => false,
                'inactive_locked_at' => now(),
            ])->save();

            UserSessionService::revokeAllSessions($user);

            AuditLog::create([
                'user_id' => null,
                'action' => 'user_auto_locked_inactive',
                'entity_type' => 'User',
                'entity_id' => $user->id,
                'metadata' => ['days' => $days, 'last_login_at' => $user->last_login_at?->toIso8601String()],
                'ip_address' => null,
            ]);

            $this->warn("Locked #{$user->id} ({$label}, {$user->role}) — last seen: {$lastSeen}");
        }

        $this->info(($dryRun ? 'Dry run complete: ' : 'Complete: ').$candidates->count().' account(s) processed.');

        return self::SUCCESS;
    }
}
