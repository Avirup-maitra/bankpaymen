<?php

namespace Tests\Unit;

use App\Models\BankFile;
use App\Services\BankFileService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

class BankFileStoragePermissionsTest extends TestCase
{
    public function test_local_disk_config_creates_non_exclusive_directories_and_files(): void
    {
        $tempRoot = sys_get_temp_dir() . '/pay_tx_fs_' . uniqid('', true);
        mkdir($tempRoot, 0755, true);

        try {
            $diskConfig = config('filesystems.disks.local');
            $disk = Storage::build(array_merge($diskConfig, ['root' => $tempRoot]));

            $relativePath = 'bank_uploads/2027/01/sample.txt';
            $disk->put($relativePath, 'hello');

            $fullPath = $disk->path($relativePath);
            $monthDir = dirname($fullPath);

            $this->assertTrue(is_file($fullPath));
            $this->assertSame(0005, fileperms($monthDir) & 0005);
            $this->assertSame(0004, fileperms($fullPath) & 0004);
        } finally {
            File::deleteDirectory($tempRoot);
        }
    }

    public function test_ensure_readable_permissions_fixes_restrictive_modes(): void
    {
        Storage::fake('local');

        $relativePath = 'bank_uploads/2027/02/restricted.txt';
        Storage::disk('local')->put($relativePath, 'payload');

        $fullPath = Storage::disk('local')->path($relativePath);
        $monthDir = dirname($fullPath);
        $yearDir = dirname($monthDir);

        chmod($fullPath, 0600);
        chmod($monthDir, 0700);
        chmod($yearDir, 0700);

        BankFileService::ensureReadablePermissions($relativePath);
        clearstatcache();

        $this->assertSame(0775, fileperms($yearDir) & 0777);
        $this->assertSame(0775, fileperms($monthDir) & 0777);
        $this->assertSame(0664, fileperms($fullPath) & 0777);
    }

    public function test_readable_bank_upload_files_skips_unreadable_subdirectories(): void
    {
        Storage::fake('local');

        Storage::disk('local')->put('bank_uploads/2026/11/good.txt', 'ok');
        Storage::disk('local')->put('bank_uploads/2026/12/blocked.txt', 'nope');

        $blockedDir = Storage::disk('local')->path('bank_uploads/2026/12');
        chmod($blockedDir, 0000);

        try {
            $found = iterator_to_array(BankFileService::readableBankUploadFiles());
        } finally {
            chmod($blockedDir, 0755);
        }

        $this->assertArrayHasKey('bank_uploads/2026/11/good.txt', $found);
        $this->assertArrayNotHasKey('bank_uploads/2026/12/blocked.txt', $found);
    }

    public function test_repair_stored_path_throws_clear_error_for_unreadable_directory(): void
    {
        Storage::fake('local');

        $relativePath = 'bank_uploads/2026/12/blocked.txt';
        Storage::disk('local')->put($relativePath, 'secret');

        $blockedDir = dirname(Storage::disk('local')->path($relativePath));

        $bankFile = new BankFile();
        $bankFile->stored_path = $relativePath;
        $bankFile->file_hash = hash('sha256', 'secret');

        $method = new ReflectionMethod(BankFileService::class, 'repairStoredPath');
        $method->setAccessible(true);

        try {
            chmod($blockedDir, 0000);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Stored source directory is not readable');
            $method->invoke(new BankFileService(), $bankFile);
        } finally {
            chmod($blockedDir, 0755);
        }
    }
}
