<?php

namespace App\Console\Commands;

use App\Models\BankFile;
use Illuminate\Console\Command;

class ApproveBankFile extends Command
{
    protected $signature = 'bank-file:approve {id} {--reject}';

    protected $description = 'Approve or reject a processed bank file';

    public function handle(): int
    {
        $file = BankFile::find($this->argument('id'));
        if (! $file) {
            $this->error('Bank file not found.');

            return self::FAILURE;
        }

        $file->update([
            'approval_status' => $this->option('reject') ? 'rejected' : 'approved',
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);

        $this->info('Bank file #' . $file->id . ' ' . ($this->option('reject') ? 'rejected' : 'approved') . '.');

        return self::SUCCESS;
    }
}
