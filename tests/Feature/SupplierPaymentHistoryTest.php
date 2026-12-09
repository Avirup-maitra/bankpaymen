<?php

namespace Tests\Feature;

use App\Models\{BankFile,BankTransaction,User};
use App\Services\PaymentHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierPaymentHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function payment(User $user,array $data=[],string $source='MANUAL'): BankTransaction
    {
        $file=BankFile::create(['created_by'=>$user->id,'bank_type'=>'ICICI','source_type'=>$source,
            'original_filename'=>'supplier-response.xlsx','stored_path'=>'test','received_at'=>now(),'file_hash'=>bin2hex(random_bytes(32))]);
        $t=BankTransaction::create($data+['bank_file_id'=>$file->id,'row_number'=>2,'transaction_id'=>'PAY-1',
            'transaction_date'=>'2024-01-01','liquidation_date'=>'2024-01-01','amount'=>'100.01','debit_account_no'=>'00012345',
            'beneficiary_account_no'=>'0000098765','beneficiary_name'=>'Alpha Supplier','bank_status'=>'Paid','import_status'=>'OK','invoice_id'=>'INV-1']);
        PaymentHistory::indexFile($file);
        return $t->fresh();
    }

    public function test_supplier_totals_use_latest_paid_only_across_years_and_exact_paise(): void
    {
        $u=User::factory()->create(['role'=>'UPLOADER','is_active'=>true]);
        $this->payment($u); $this->payment($u); // repeated same payment is counted once
        $this->payment($u,['transaction_id'=>'PAY-2','transaction_date'=>'2025-12-31','liquidation_date'=>'2025-12-31','amount'=>'200.02']);
        $this->payment($u,['transaction_id'=>'RETURN','amount'=>'300.00']);
        $this->payment($u,['transaction_id'=>'RETURN','amount'=>'300.00','bank_status'=>'Returned','import_status'=>'REJECTED']);
        $this->payment($u,['transaction_id'=>'PENDING','bank_status'=>'Pending']);
        $this->payment($u,['beneficiary_name'=>'Different Supplier','transaction_id'=>'DIFFERENT','beneficiary_account_no'=>'0000011111']);
        $this->actingAs($u)->get(route('transactions.supplier-history',['supplier'=>'Alpha Supplier']))->assertOk()
            ->assertViewHas('summary',fn($s)=>$s['total']==='300.03'&&$s['count']===2&&count($s['years'])===2)
            ->assertViewHas('transactions',fn($p)=>$p->total()===2);
        $csv=$this->get(route('transactions.supplier-history.export',['supplier'=>'Alpha Supplier']))->assertOk()->streamedContent();
        $this->assertStringContainsString('300.03',$csv); $this->assertStringNotContainsString('PENDING',$csv); $this->assertStringNotContainsString('RETURN',$csv);
    }

    public function test_period_includes_both_boundary_days_and_payment_date_falls_back(): void
    {
        $u=User::factory()->create(['role'=>'UPLOADER','is_active'=>true]);
        $this->payment($u,['transaction_date'=>'2024-12-31','liquidation_date'=>'2025-01-01']);
        $this->payment($u,['transaction_id'=>'END','transaction_date'=>'2025-12-31 23:59:59','liquidation_date'=>null,'amount'=>'10.01']);
        $this->payment($u,['transaction_id'=>'OUTSIDE','transaction_date'=>'2026-01-01','liquidation_date'=>'2026-01-01']);
        $this->actingAs($u)->get(route('transactions.supplier-history',['supplier_account'=>'0000098765','date_from'=>'2025-01-01','date_to'=>'2025-12-31']))
            ->assertOk()->assertViewHas('summary',fn($s)=>$s['total']==='110.02'&&$s['fallback_dates']===1&&$s['years'][0]['year']==='2025');
        $this->getJson(route('transactions.supplier-history',['supplier'=>'Alpha Supplier','date_from'=>'2026-01-01','date_to'=>'2025-01-01']))->assertUnprocessable();
    }

    public function test_demo_and_other_owner_cannot_supersede_actual_payment_identity(): void
    {
        $u=User::factory()->create(['role'=>'UPLOADER','is_active'=>true]); $other=User::factory()->create(['role'=>'UPLOADER','is_active'=>true]);
        $this->payment($u); $this->payment($u,['bank_status'=>'Returned'],'DEMO');
        $this->payment($other,['bank_status'=>'Returned']);
        $this->actingAs($u)->get(route('transactions.supplier-history',['supplier'=>'Alpha Supplier']))->assertOk()
            ->assertViewHas('summary',fn($s)=>$s['total']==='100.01'&&$s['count']===1);
        $u->update(['role'=>'ADMIN']);
        $this->get(route('transactions.supplier-history',['supplier'=>'Alpha Supplier']))->assertViewHas('summary',fn($s)=>$s['total']==='100.01');
    }

    public function test_supplier_names_do_not_merge_and_wildcards_are_literal_and_permissions_apply(): void
    {
        $u=User::factory()->create(['role'=>'UPLOADER','is_active'=>true]);
        $this->payment($u,['beneficiary_name'=>'Alpha_100%']);
        $this->payment($u,['beneficiary_name'=>'AlphaX100Q','transaction_id'=>'OTHER']);
        $this->actingAs($u)->get(route('transactions.supplier-history',['supplier'=>'_100%','name_mode'=>'contains']))->assertOk()
            ->assertViewHas('summary',fn($s)=>$s['count']===1);
        $this->get(route('transactions.supplier-history'))->assertOk()->assertViewHas('summary',fn($s)=>$s['count']===0);
        $u->forceFill(['permission_overrides'=>['transactions.export'=>false]])->save();
        $this->get(route('transactions.supplier-history.export',['supplier'=>'Alpha_100%']))->assertForbidden();
        $u->forceFill(['permission_overrides'=>['transactions.view'=>false]])->save();
        $this->get(route('transactions.supplier-history',['supplier'=>'Alpha_100%']))->assertForbidden();
    }

    public function test_incomplete_payment_identities_are_disclosed_instead_of_falsely_deduplicated(): void
    {
        $u=User::factory()->create(['role'=>'UPLOADER','is_active'=>true]);
        $this->payment($u,['transaction_id'=>null]); $this->payment($u,['transaction_id'=>null]);
        $this->actingAs($u)->get(route('transactions.supplier-history',['supplier'=>'Alpha Supplier']))->assertOk()
            ->assertViewHas('summary',fn($s)=>$s['unindexed']===2&&$s['total']==='200.02')->assertSee('duplication cannot be ruled out');
    }
}
