<?php

namespace App\Jobs;

use App\Models\BankStatement;
use App\Models\User;
use App\Services\StatementReconciliationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

class ReconcileBankStatement implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    public function middleware(): array
    {
        $owner = BankStatement::findOrFail($this->statementId)->user_id;

        return [(new WithoutOverlapping('statement-owner-'.$owner))->shared()->releaseAfter(15)->expireAfter(3660)];
    }

    public function __construct(public int $statementId, public int $actorId, public int $tolerance)
    {
        if ($queue = config('queue.reconciliation_queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(StatementReconciliationService $service): void
    {
        $service->run(BankStatement::findOrFail($this->statementId), User::findOrFail($this->actorId), $this->tolerance);
    }

    public function failed(\Throwable $e): void
    {
        BankStatement::whereKey($this->statementId)->update(['status' => 'failed', 'failure_message' => 'Matching could not finish. Check permissions and the queue worker, then rerun.']);
    }
}
