<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\ReconciliationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ReconcilePayments implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public int $userId, public int $tolerance)
    {
        if ($queue = config('queue.reconciliation_queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(ReconciliationService $service): void
    {
        $user = User::findOrFail($this->userId);
        if (! $user->hasAccess('reconciliation.run')) {
            throw new \RuntimeException('Reconciliation permission is no longer active.');
        }
        $count = $service->run($user, $this->tolerance);
        AuditLog::create(['user_id' => $user->id, 'action' => 'reconciliation_run', 'metadata' => ['checked' => $count, 'date_tolerance' => $this->tolerance]]);
    }

    public function failed(\Throwable $e): void
    {
        AuditLog::create(['user_id' => $this->userId, 'action' => 'reconciliation_failed', 'metadata' => ['message' => 'Reconciliation stopped. Review the worker log and rerun; checked rows are safe to re-evaluate.']]);
    }
}
