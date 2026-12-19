<?php

namespace App\Jobs;

use App\Models\BankFile;
use App\Services\BankFileService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessBankFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;
    public int $tries = 3;
    public array $backoff = [30, 60, 120];
    public BankFile $bankFile;

    /**
     * Create a new job instance.
     */
    public function __construct(BankFile $bankFile)
    {
        $this->bankFile = $bankFile;
    }

    /**
     * Execute the job.
     */
    public function handle(BankFileService $service): void
    {
        try {
            $service->processFile($this->bankFile);
        } finally {
            // Individual retries must update the same bulk summary as the original job.
            $this->bankFile->bulkUploadSession?->refreshStats();
        }
    }
}
