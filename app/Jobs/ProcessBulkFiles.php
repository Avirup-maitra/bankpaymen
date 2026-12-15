<?php

namespace App\Jobs;

use App\Models\BankFile;
use App\Models\BulkUploadSession;
use App\Services\BankFileService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessBulkFiles implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 3600;
    public array $backoff = [30, 60, 120];
    public array $fileIds;
    public ?int $bulkUploadSessionId;

    public function __construct(array $fileIds, ?int $bulkUploadSessionId = null)
    {
        $this->fileIds = $fileIds;
        $this->bulkUploadSessionId = $bulkUploadSessionId;
    }

    public function handle(BankFileService $service): void
    {
        $session = $this->bulkUploadSessionId
            ? BulkUploadSession::find($this->bulkUploadSessionId)
            : null;

        $failure = null;
        $ownersToSync = [];
        foreach ($this->fileIds as $fileId) {
            $bankFile = BankFile::find($fileId);
            if (!$bankFile || !in_array($bankFile->status, ['RECEIVED','FAILED','PROCESSING'], true)) {
                continue;
            }

            try {
                $service->processFile($bankFile, false);
                if ($bankFile->created_by) {
                    $ownersToSync[(int) $bankFile->created_by] = true;
                }
            } catch (\Throwable $e) {
                $failure = $e;
                Log::error("Error processing file {$fileId}: {$e->getMessage()}");
                $bankFile->update([
                    'status' => 'FAILED',
                    'error_summary' => mb_strcut($e->getMessage(), 0, 60000, 'UTF-8'),
                ]);
            }

            $session?->refreshStats();
        }

        foreach (array_keys($ownersToSync) as $ownerId) {
            try {
                app(\App\Services\JobModuleLinkService::class)->syncOwner($ownerId);
                if ($owner = \App\Models\User::find($ownerId)) {
                    app(\App\Modules\JobCashFlow\Services\IncrementalSyncService::class)->recomputePriorities($owner, false);
                }
            } catch (\Throwable $e) {
                Log::warning('Batch cross-module sync failed', ['owner_id' => $ownerId, 'error' => $e->getMessage()]);
            }
        }

        $session?->refreshStats();
        if ($failure) throw $failure;
    }

    public function failed(\Throwable $exception): void
    {
        \Illuminate\Support\Facades\Log::error('ProcessBulkFiles failed', [
            'fileIds' => $this->fileIds,
            'session' => $this->bulkUploadSessionId,
            'error' => $exception->getMessage(),
        ]);
    }
}
