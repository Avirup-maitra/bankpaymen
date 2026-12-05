<?php

namespace Tests\Feature;

use App\Imports\FastIciciBankFileImport;
use App\Imports\SBIBankFileImport;
use App\Models\BankFile;
use App\Models\BankTransaction;
use App\Models\BulkUploadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_scientific_account_is_preserved_as_rejected_not_guessed(): void
    {
        $user = User::factory()->create();
        $file = BankFile::create(['created_by' => $user->id, 'bank_type' => 'ICICI', 'original_filename' => 'scientific.csv',
            'stored_path' => 'unused', 'source_type' => 'MANUAL', 'received_at' => now(), 'file_hash' => hash('sha256', 'scientific')]);
        $path = tempnam(sys_get_temp_dir(), 'bank-test-');
        try {
            file_put_contents($path, "Transaction type\tAmount\tPayment Ref No\tTransaction_Date\tStatus\tDebit Account No\nNEFT\t100.25\tREF001\t2026-05-02\tPaid\t6.80906E+11\n");
            $this->assertTrue((new FastIciciBankFileImport($file))->import($path));
            $row = $file->transactions()->firstOrFail();
            $this->assertSame('6.80906E+11', $row->debit_account_no);
            $this->assertSame('REJECTED', $row->import_status);
            $this->assertStringContainsString('scientific notation', $row->reject_reason);
            $this->assertSame(0, app(\App\Services\BrsResponseReferenceIndex::class)->pending('000651000129'));
        } finally {
            unlink($path);
        }
    }

    public function test_synthetic_icici_and_sbi_files_are_stored_and_dashboard_renders(): void
    {
        $user = User::factory()->create(['email' => User::BULK_UPLOAD_SUPERADMIN_EMAIL, 'role' => 'ADMIN']);
        foreach (['ICICI', 'SBI'] as $bank) {
            $file = BankFile::create([
                'original_filename' => 'synthetic-'.$bank, 'stored_path' => 'unused',
                'source_type' => 'MANUAL', 'bank_type' => $bank, 'received_at' => now(),
                'file_hash' => hash('sha256', $bank), 'created_by' => $user->id,
            ]);
            $path = tempnam(sys_get_temp_dir(), 'bank-test-');
            $date = now()->subDay()->format('Y-m-d');
            try {
                if ($bank === 'ICICI') {
                    file_put_contents($path, "Transaction type\tAmount\tPayment Ref No\tTransaction_Date\tStatus\nNEFT\t100.25\tDEMO-I\t{$date}\tPaid\nNEFT\t50\tDEMO-R\t{$date}\tRejected\n");
                    $this->assertTrue((new FastIciciBankFileImport($file))->import($path));
                    $this->assertSame(1, $file->fresh()->rejected_rows);
                } else {
                    file_put_contents($path, "1~DEMO~Synthetic Company~NEFT~200.50~000001~DEMO0000001~000002~Synthetic Vendor~Demo~Demo~DEMO-S~{$date}~INV~ADV~~~{$date}~SUCCESS~DEMO-UTR~\n");
                    (new SBIBankFileImport($file))->import($path);
                }
                $this->assertSame(1, $file->fresh()->success_rows);
            } finally {
                unlink($path);
            }
        }
        $this->assertSame(3, BankTransaction::count());
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $session = BulkUploadSession::create([
            'session_id' => 'synthetic-session', 'user_id' => $user->id,
            'bank_type' => 'SBI', 'status' => 'QUEUED',
        ]);
        $this->actingAs($user)->get('/api/bank-files/bulk-stats?session_id='.$session->session_id)->assertOk();
    }
}
