<?php

namespace Tests\Feature;

use App\Jobs\CollectBulkUploadStats;
use App\Jobs\ProcessBulkFiles;
use App\Models\BankFile;
use App\Models\BankTransaction;
use App\Models\User;
use App\Services\BankFileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BankUploadRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public static function banks(): array
    {
        return [
            ['ICICI', 'bank.xls', "Transaction type\tAmount\tPayment Ref No\tTransaction_Date\tStatus\nNEFT\t100.25\tREF\t2026-11-01\tPaid\n"],
            ['SBI', 'bank.txt', "1~CORP~Vendor~NEFT~100.25~00011~IFSC~00022~Vendor~Remark~Remark~REF~01/11/2026~INV~ADV~~~02/11/2026~SUCCESS~UTR~\n"],
        ];
    }

    private function upload(string $bank, string $name, string $content): BankFile
    {
        Storage::fake('local');
        Queue::fake([ProcessBulkFiles::class, CollectBulkUploadStats::class]);
        $owner = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $this->actingAs($owner)->postJson(route('bulk-upload.store'), [
            'bank_type' => $bank,
            'files' => [UploadedFile::fake()->createWithContent($name, $content)],
        ])->assertOk()->assertJson(['uploaded_count' => 1, 'failed_count' => 0]);
        Queue::assertPushed(ProcessBulkFiles::class);
        return BankFile::sole();
    }

    #[DataProvider('banks')]
    public function test_worker_reads_new_bulk_upload(string $bank, string $name, string $content): void
    {
        $file = $this->upload($bank, $name, $content);
        Queue::pushed(ProcessBulkFiles::class)->first()->handle(app(BankFileService::class));
        $this->assertSame('PROCESSED', $file->refresh()->status);
        $this->assertSame('100.25', $file->total_amount);
        $this->assertSame('COMPLETED', $file->bulkUploadSession->status);
    }

    #[DataProvider('banks')]
    public function test_recovery_verifies_original_and_repairs_summary_once(string $bank, string $name, string $content): void
    {
        $file = $this->upload($bank, $name, $content);
        $file->update(['status' => 'FAILED', 'error_summary' => 'Stored source file is not readable: /var/www/source']);
        $file->bulkUploadSession->refreshStats();
        $this->assertSame(1, $file->bulkUploadSession->files_failed);
        $command = 'bank-files:retry-unreadable '.date('Y/m');
        $this->artisan($command)->expectsOutputToContain('Preview only')->assertSuccessful();
        $this->assertSame('FAILED', $file->refresh()->status);
        $this->artisan($command.' --apply')->expectsOutputToContain('processed 1')->assertSuccessful();
        $this->artisan($command.' --apply')->expectsOutputToContain('Checked 0')->assertSuccessful();
        $this->assertSame('PROCESSED', $file->refresh()->status);
        $this->assertSame(1, $file->transactions()->count());
        $this->assertSame(0, $file->bulkUploadSession->files_failed);
        $this->assertSame('COMPLETED', $file->bulkUploadSession->status);
    }

    public function test_recovery_skips_unrelated_failures_and_blocks_changed_bytes(): void
    {
        $file = $this->upload(...self::banks()[0]);
        $file->update(['status' => 'FAILED', 'error_summary' => 'Invalid format']);
        $command = 'bank-files:retry-unreadable '.date('Y/m').' --apply';
        $this->artisan($command)->expectsOutputToContain('Checked 0')->assertSuccessful();
        $file->update(['error_summary' => 'Stored source file is not readable. Repair worker access.']);
        Storage::put($file->stored_path, 'changed');
        $this->artisan($command)->expectsOutputToContain('Held #')->assertFailed();
        $this->assertSame('FAILED', $file->refresh()->status);
        $this->assertSame(0, $file->transactions()->count());
    }

    public function test_automatic_recovery_covers_multiple_months_and_scheduled_files_without_replaying_history(): void
    {
        $file = $this->upload(...self::banks()[0]);
        $path = 'bank_uploads/2024/03/original.xls';
        Storage::move($file->stored_path, $path);
        $file->update(['stored_path' => $path, 'status' => 'FAILED', 'error_summary' => 'Stored source directory is not readable']);
        $sbi = app(BankFileService::class)->handleUpload(
            UploadedFile::fake()->createWithContent('scheduled.txt', self::banks()[1][2]), null, 'AUTO', 'SBI'
        );
        $autoPath = 'bank_uploads/2025/08/automatic.txt';
        Storage::move($sbi->stored_path, $autoPath);
        $sbi->update(['stored_path' => $autoPath, 'status' => 'FAILED', 'error_summary' => 'Temporary processing failure']);
        $command = 'bank-files:retry-unreadable all --all-failed';
        $this->artisan($command.' --count-failed')->expectsOutput('2')->assertSuccessful();
        $this->artisan($command.' --list-months')
            ->expectsOutput(json_encode([date('Y/m'), '2024/03', '2025/08'], JSON_UNESCAPED_SLASHES))
            ->assertSuccessful();
        $this->assertSame(0, BankTransaction::count());
        $this->artisan($command.' --apply')->expectsOutputToContain('processed 2')->assertSuccessful();
        $this->assertSame('COMPLETED', $file->fresh()->bulkUploadSession->status);
        $this->assertSame('PROCESSED', $sbi->refresh()->status);
        $this->artisan($command.' --count-failed')->expectsOutput('0')->assertSuccessful();
        $this->artisan($command.' --apply')->expectsOutputToContain('Checked 0')->assertSuccessful();
        $this->assertSame(2, BankTransaction::count());

        $sbi->update(['status' => 'FAILED', 'total_rows' => 0, 'success_rows' => 0]);
        $this->artisan($command.' --apply')->expectsOutputToContain('Existing rows')->assertFailed();
        $this->assertSame(2, BankTransaction::count());
    }

    public function test_bad_paths_are_held_and_do_not_block_other_eligible_uploads(): void
    {
        $file = $this->upload(...self::banks()[0]);
        $bad = $file->replicate();
        $bad->fill(['status' => 'FAILED', 'stored_path' => 'bank_uploads/2025/01/../private.xls',
            'file_hash' => hash('sha256', 'bad')])->save();
        $file->update(['status' => 'FAILED']);
        $command = 'bank-files:retry-unreadable all --all-failed';
        $this->artisan($command.' --list-months --apply')->assertExitCode(2);
        $this->artisan($command.' --apply')->expectsOutputToContain('Invalid private upload path')
            ->expectsOutputToContain('processed 1, held for review 1')->assertFailed();
        $this->assertSame('PROCESSED', $file->refresh()->status);
        $this->assertSame('FAILED', $bad->refresh()->status);
    }
}
