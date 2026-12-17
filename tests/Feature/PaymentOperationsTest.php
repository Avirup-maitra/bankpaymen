<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Storage,DB,Queue};
use App\Models\{User,BankFile,BankTransaction,ExpectedPayment,AuditLog,ExportsLog};
use App\Services\{BankFileService,PaymentHistory,ReconciliationService,ExportService,StreamingXlsx};
class PaymentOperationsTest extends TestCase {
    use RefreshDatabase;
    private function user(string $role='ADMIN'):User{return User::factory()->create(['role'=>$role,'is_active'=>true]);}
    private function file(User $u,string $bank='SBI'):BankFile{return BankFile::create(['original_filename'=>'test.txt','stored_path'=>'test.txt','bank_type'=>$bank,'source_type'=>'MANUAL','received_at'=>now(),'created_by'=>$u->id,'file_hash'=>bin2hex(random_bytes(32))]);}
    private function tx(BankFile $f,array $data=[]):BankTransaction{return BankTransaction::create($data+['bank_file_id'=>$f->id,'row_number'=>1,'amount'=>'100.25','transaction_id'=>'REF-1','transaction_date'=>'2026-11-01','liquidation_date'=>'2026-11-02','debit_account_no'=>'00011','beneficiary_account_no'=>'00022','beneficiary_name'=>'Vendor','bank_status'=>'SUCCESS','import_status'=>'OK']);}
    public function test_email_does_not_grant_admin_and_disabled_sessions_are_denied():void{
        $viewer=$this->user('VIEWER');$viewer->update(['email'=>User::BULK_UPLOAD_SUPERADMIN_EMAIL]);$this->assertFalse($viewer->isAdmin());
        $this->actingAs($viewer)->get('/bulk-upload/files')->assertForbidden();$this->post('/export/all')->assertForbidden();
        $viewer->update(['is_active'=>false]);$this->get('/dashboard')->assertForbidden();
    }
    public function test_registration_can_be_disabled_and_inactive_login_fails():void{
        config(['auth.allow_registration'=>false]);$this->get('/register')->assertForbidden();$this->post('/register',[])->assertForbidden();
        $u=$this->user();$u->update(['is_active'=>false,'password'=>'password']);$this->post('/login',['email'=>$u->email,'password'=>'password','captcha'=>\App\Services\LoginCaptcha::generate()])->assertSessionHasErrors('email');$this->assertGuest();
    }
    public function test_operations_screens_render_and_cross_user_records_stay_private():void{
        $u=$this->user('UPLOADER');$other=$this->user();$t=$this->tx($this->file($other),['bank_status'=>'FAILED']);
        $this->actingAs($u);foreach(['/exceptions','processing','reconciliation'] as $url)$this->get('/'.ltrim($url,'/'))->assertOk();
        $this->get('/export/transaction/'.$t->id)->assertNotFound();$this->get('/transactions/'.$t->id.'/history')->assertNotFound();
        $this->post('/exceptions/transaction/'.$t->id,['status'=>'resolved','note'=>'Not mine'])->assertNotFound();$this->get('/exports')->assertForbidden();
    }
    public function test_case_resolution_preserves_payment_and_audits_note():void{
        $u=$this->user();$t=$this->tx($this->file($u),['bank_status'=>'FAILED']);$this->actingAs($u)->post('/exceptions/transaction/'.$t->id,['status'=>'resolved','note'=>'Bank contacted','assigned_to'=>$u->id])->assertRedirect();
        $this->assertDatabaseHas('exception_cases',['entity_id'=>$t->id,'status'=>'resolved']);$this->assertDatabaseHas('audit_logs',['action'=>'exception_updated']);$this->assertSame('FAILED',$t->fresh()->bank_status);
        $this->get('/exceptions?case_status=resolved')->assertOk()->assertSee('Bank contacted');
    }
    public function test_history_scope_keeps_latest_response_without_deleting_evidence():void{
        $u=$this->user();$f=$this->file($u);$old=$this->tx($f,['bank_status'=>'PENDING']);$new=$this->tx($f,['row_number'=>2]);PaymentHistory::indexFile($f);
        $this->actingAs($u)->get('/transactions?record_scope=latest')->assertOk()->assertViewHas('transactions',fn($p)=>$p->total()===1 && $p->first()->id===$new->id);
        $this->get('/transactions/'.$new->id.'/history')->assertOk()->assertSee('PENDING')->assertSee('SUCCESS');$this->assertSame(2,BankTransaction::count());
        $other=$this->user();$foreign=$this->file($other);$this->tx($foreign,['payment_identity'=>$new->fresh()->payment_identity]);
        $u->update(['role'=>'VIEWER']);$this->get('/transactions?record_scope=latest')->assertViewHas('transactions',fn($p)=>$p->total()===1);
    }
    public function test_register_reconciliation_requires_amount_identity_and_owner_and_rolls_back_bad_upload():void{
        $u=$this->user();$f=$this->file($u);$t=$this->tx($f);PaymentHistory::indexFile($f);
        $csv="reference,bank_type,amount,debit_account_no,beneficiary_account_no,expected_date,beneficiary_name\nREF-1,SBI,100.25,00011,00022,2026-11-01,Vendor\n";
        $this->actingAs($u)->post('/reconciliation/register',['register'=>UploadedFile::fake()->createWithContent('register.csv',$csv)])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/reconciliation/run')->assertRedirect();$this->assertDatabaseHas('expected_payments',['reference'=>'REF-1','status'=>'matched','bank_transaction_id'=>$t->id]);
        $t->update(['amount'=>'99.25']);$this->post('/reconciliation/run');$this->assertDatabaseHas('expected_payments',['reference'=>'REF-1','status'=>'amount_mismatch']);
        $bad=str_replace('REF-1','REF-2',$csv)."REF-3,SBI,wrong,00011,00022,2026-11-01,Vendor\n";
        $this->post('/reconciliation/register',['register'=>UploadedFile::fake()->createWithContent('bad.csv',$bad)])->assertSessionHasErrors('register');$this->assertSame(1,ExpectedPayment::count());
        $other=$this->user('UPLOADER');$this->actingAs($other)->get('/reconciliation')->assertDontSee('REF-1');
    }
    public function test_preview_never_creates_payment_records():void{
        $u=$this->user();$txt="1~CORP~Vendor~NEFT~100.25~00011~IFSC~00022~Vendor~Remark~Remark~REF~01/11/2026~INV~ADV~~~02/11/2026~SUCCESS~UTR~\n";
        $this->actingAs($u)->post('/upload-preview',['bank_type'=>'SBI','file'=>UploadedFile::fake()->createWithContent('response.txt',$txt)])->assertOk()->assertSee('SBI tilde-delimited response');
        $this->assertSame(0,BankTransaction::count());$this->assertSame(0,BankFile::count());
    }
    public function test_import_retry_is_idempotent_and_failure_leaves_no_partial_rows():void{
        Storage::fake('local');$u=$this->user();$service=app(BankFileService::class);
        $content="Transaction type\tAmount\tPayment Ref No\tTransaction_Date\tStatus\nNEFT\t100.25\tREF\t2026-11-01\tPaid\n";
        $f=$service->handleUpload(UploadedFile::fake()->createWithContent('response.xls',$content),$u);$service->processFile($f);$service->processFile($f);
        $this->assertSame(1,BankTransaction::count());$this->assertSame('PROCESSED',$f->fresh()->status);
        $bad=$service->handleUpload(UploadedFile::fake()->createWithContent('bad.xls','garbage'),$u);
        try{$service->processFile($bad);$this->fail('Malformed input must fail');}catch(\Exception $e){$this->assertSame('FAILED',$bad->fresh()->status);}
        $this->assertSame(0,$bad->transactions()->count());
    }
    public function test_new_version_preserves_previous_file_and_transactions():void{
        Storage::fake('local');$u=$this->user();$service=app(BankFileService::class);$old=$service->handleUpload(UploadedFile::fake()->createWithContent('same.xls','first'),$u);$t=$this->tx($old);
        $new=$service->handleUpload(UploadedFile::fake()->createWithContent('same.xls','second'),$u,replaceExisting:true);
        $this->assertSame($old->id,$new->supersedes_id);$this->assertDatabaseHas('bank_transactions',['id'=>$t->id]);Storage::assertExists($old->stored_path);
    }
    public function test_streaming_xlsx_contains_every_row_and_keeps_identifiers_and_formula_text():void{
        $path=tempnam(sys_get_temp_dir(),'xlsx-');
        try{$rows=(function(){for($i=0;$i<1205;$i++)yield ['00000123','=1+1','row-'.$i];})();$this->assertSame(1205,(new StreamingXlsx)->write($path,['Account','Text','Row'],$rows));
            $book=\PhpOffice\PhpSpreadsheet\IOFactory::load($path);$sheet=$book->getActiveSheet();$this->assertSame(1206,$sheet->getHighestRow());$this->assertSame('00000123',(string)$sheet->getCell('A2')->getValue());$this->assertNotSame('f',$sheet->getCell('B2')->getDataType());$this->assertSame('row-1204',(string)$sheet->getCell('C1206')->getValue());$book->disconnectWorksheets();
        }finally{unlink($path);}
    }
    public function test_exports_include_sbi_and_use_half_open_payment_date_range():void{
        $u=$this->user();$f=$this->file($u);$this->tx($f,['transaction_date'=>now()->subDay()->startOfDay(),'liquidation_date'=>null]);$this->tx($f,['row_number'=>2,'liquidation_date'=>today()]);
        config(['bankfiles.export_outbox'=>'app/test-exports']);$result=app(ExportService::class)->exportToday();$this->assertTrue($result['success']);$this->assertSame(1,$result['total_rows']);$this->assertSame(1,$result['paid_rows']);
        $this->actingAs($u)->get('/exports/'.$result['log_id'].'/download')->assertOk();unlink(storage_path('app/test-exports/'.$result['filename']));
    }
    public function test_saved_views_are_owned_and_sorting_is_allowlisted():void{
        $u=$this->user();$this->actingAs($u)->post('/saved-views',['name'=>'SBI view','bank_type'=>'SBI'])->assertRedirect();$id=DB::table('saved_views')->value('id');
        $this->actingAs($this->user())->delete('/saved-views/'.$id)->assertRedirect();$this->assertDatabaseHas('saved_views',['id'=>$id]);
        $this->get('/transactions?sort=drop_table')->assertSessionHasErrors('sort');
    }
    public function test_retry_requires_admin_and_audited_reason():void{
        Queue::fake();$u=$this->user();$f=$this->file($u);$f->update(['status'=>'FAILED']);
        $this->actingAs($u)->post('/bank-files/'.$f->id.'/retry',['note'=>'Source restored'])->assertRedirect();Queue::assertPushed(\App\Jobs\ProcessBankFile::class);$this->assertDatabaseHas('audit_logs',['action'=>'file_retry_requested']);
        $this->actingAs($this->user('VIEWER'))->post('/bank-files/'.$f->id.'/retry',['note'=>'Try'])->assertForbidden();
    }

    public function test_database_failure_after_a_batch_insert_rolls_back_every_row():void {
        Storage::fake('local');$u=$this->user();$service=app(BankFileService::class);
        $text="Transaction type\tAmount\tPayment Ref No\tTransaction_Date\tStatus\n";
        for($i=0;$i<1001;$i++)$text.="NEFT\t100\tREF-$i\t2026-11-01\tPaid\n";
        $file=$service->handleUpload(UploadedFile::fake()->createWithContent('many.xls',$text),$u);
        $trigger=true;$inserts=0;
        DB::listen(function($event)use(&$trigger,&$inserts){if($trigger && str_starts_with(strtolower($event->sql),'insert into') && str_contains($event->sql,'bank_transactions') && ++$inserts===2)throw new \RuntimeException('Injected disk/database failure');});
        try{$service->processFile($file);$this->fail('Import should fail');}catch(\RuntimeException $e){$this->assertSame('Injected disk/database failure',$e->getMessage());}finally{$trigger=false;}
        $this->assertSame(0,$file->transactions()->count());$this->assertSame('FAILED',$file->fresh()->status);
        $service->processFile($file);$this->assertSame(1001,$file->transactions()->count());$this->assertSame(1001,$file->fresh()->success_rows);
    }
    public function test_real_xlsx_fallback_finishes_explicitly_and_sbi_negative_amount_is_rejected():void {
        Storage::fake('local');$u=$this->user();$book=new \PhpOffice\PhpSpreadsheet\Spreadsheet();$sheet=$book->getActiveSheet();
        $sheet->fromArray(['Transaction type','Amount','Payment Ref No','Transaction_Date','Status'],null,'A2');$sheet->fromArray(['NEFT','100.25','REF-X','2026-11-01','Paid'],null,'A4');
        $path=tempnam(sys_get_temp_dir(),'bank-xlsx-');(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);$book->disconnectWorksheets();
        try{$service=app(BankFileService::class);$file=$service->handleUpload(new UploadedFile($path,'report.xlsx',null,null,true),$u);$service->processFile($file);$this->assertSame(1,$file->transactions()->count());$this->assertSame(1,$file->fresh()->success_rows);$this->assertSame(4,$file->transactions()->first()->row_number);}finally{if(is_file($path))unlink($path);}
        $text="1~CORP~Vendor~NEFT~-100.25~00011~IFSC~00022~Vendor~Remark~Remark~REF~01/11/2026~INV~ADV~~~02/11/2026~SUCCESS~UTR~\n";
        $sbi=$service->handleUpload(UploadedFile::fake()->createWithContent('negative.txt',$text),$u,bankType:'SBI');$service->processFile($sbi);$this->assertSame('REJECTED',$sbi->fresh()->status);$this->assertSame('REJECTED',$sbi->transactions()->first()->import_status);
    }
    public function test_failed_export_is_not_published_as_success():void {
        $u=$this->user();$this->tx($this->file($u));config(['bankfiles.export_outbox'=>'app/test-exports']);
        $this->mock(StreamingXlsx::class)->shouldReceive('write')->once()->andThrow(new \RuntimeException('Injected writer failure'));
        $result=app(ExportService::class)->exportAll();$this->assertFalse($result['success']);$this->assertDatabaseHas('exports_log',['status'=>'FAILED']);$this->assertSame(0,ExportsLog::where('status','SUCCESS')->count());
    }
    public function test_ambiguous_responses_are_never_marked_reconciled():void {
        $u=$this->user();$f=$this->file($u);$this->tx($f);$this->tx($f,['row_number'=>2]);
        $p=ExpectedPayment::create(['user_id'=>$u->id,'batch_id'=>'test','reference'=>'REF-1','bank_type'=>'SBI','amount'=>'100.25','debit_account_no'=>'00011','beneficiary_account_no'=>'00022','expected_date'=>'2026-11-01']);
        app(ReconciliationService::class)->run($u);$this->assertSame('ambiguous',$p->fresh()->status);$this->assertNull($p->fresh()->bank_transaction_id);
    }
}
