<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BankFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

final class BankUploadAccess
{
    public function repair(int $actor): array
    {
        $worker = config('filesystems.bank_worker');
        abort_unless(is_string($worker) && preg_match('/^[a-z_][a-z0-9_-]*$/D', $worker) && $worker !== 'root', 503);

        $files = BankFile::where('status', 'RECEIVED')
            ->whereNotNull('bulk_upload_session_id')
            ->whereIn('bank_type', ['ICICI', 'SBI'])
            ->whereDoesntHave('transactions', fn ($query) => $query->withTrashed())
            ->orderBy('id')->get();

        $granted = $skipped = 0;
        foreach ($files as $file) {
            $ok = $this->grantRead($file, $worker);
            $ok ? $granted++ : $skipped++;
            AuditLog::create([
                'user_id' => $actor, 'action' => 'bank_worker_access', 'entity_type' => 'file',
                'entity_id' => $file->id, 'metadata' => ['worker' => $worker, 'granted' => $ok],
            ]);
        }

        return [$granted, $skipped];
    }

    private function grantRead(BankFile $file, string $worker): bool
    {
        $relative = (string) $file->stored_path;
        if (!preg_match('~^bank_uploads/\d{4}/(?:0[1-9]|1[0-2])/[a-f0-9-]{36}\.(?:txt|xls|xlsx|csv)$~iD', $relative)) {
            return false;
        }

        $path = Storage::disk('local')->path($relative);
        clearstatcache(true, $path);
        if (realpath($path) !== $path || !is_file($path) || stat($path)['nlink'] !== 1
            || (fileperms($path) & 0777) !== 0660 || !is_readable($path)
            || !$file->file_hash || !hash_equals($file->file_hash, (string) hash_file('sha256', $path))) {
            return false;
        }

        // Preserve the existing group mask and other permissions.
        $acl = new Process(['/usr/bin/setfacl', '-P', '-n', '-m', "u:$worker:r--", '--', $path]);

        return $acl->run() === 0;
    }
}
