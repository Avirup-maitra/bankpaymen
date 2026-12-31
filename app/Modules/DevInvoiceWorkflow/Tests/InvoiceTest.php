<?php

namespace App\Modules\DevInvoiceWorkflow\Tests;

use App\Models\User;
use App\Modules\DevInvoiceWorkflow\Access;
use App\Modules\DevInvoiceWorkflow\ApprovalVerificationProvider;
use App\Modules\DevInvoiceWorkflow\BulkInvoices;
use App\Modules\DevInvoiceWorkflow\Chart;
use App\Modules\DevInvoiceWorkflow\Database\MockSeeder;
use App\Modules\DevInvoiceWorkflow\Ledger;
use App\Modules\DevInvoiceWorkflow\NoOtpDevProvider;
use App\Modules\DevInvoiceWorkflow\SupplierMaster;
use App\Modules\DevInvoiceWorkflow\SupplierProfile;
use App\Modules\DevInvoiceWorkflow\SupplierUpload;
use App\Modules\DevInvoiceWorkflow\TestAccounting;
use App\Modules\DevInvoiceWorkflow\TestMaster;
use App\Modules\DevInvoiceWorkflow\TestStatus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class InvoiceTest extends TestCase
{
    const ROOT = '/dev-module/invoices';

    private User $admin;

    public function createApplication()
    {
        $_ENV['DEV_INVOICE_MODULE_ENABLED'] = 'true';
        $_ENV['DEV_MODULE_ALLOWED_EMAILS'] = Access::EMAIL;

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['devInvoice.sandbox' => true, 'devInvoice.mode' => 'MOCK', 'devInvoice.storage' => __DIR__.'/.runtime/storage']);
        foreach (glob(__DIR__.'/../Database/Migrations/*.php') as $path) {
            (require $path)->up();
        }
        (new MockSeeder)->run();
        DB::statement('create table job_sbu_mappings(job_code text primary key,sbu_name text,location text,client_name text)');
        foreach (['100', '101', '102'] as $code) {
            DB::table('job_sbu_mappings')->insert(['job_code' => $code, 'sbu_name' => 'Eastern division']);
        }
        DB::table('dev_inv_job_sources')->insert(['unit_id' => 1, 'org_id' => 1, 'sbu_name' => 'Eastern division', 'linked_by' => 'test', 'linked_at' => now()]);
        DB::statement('create table users(id integer primary key,name text,email text,is_active integer,role text)');
        DB::table('users')->insert(['id' => 1, 'name' => 'Maker', 'email' => '  '.strtoupper(Access::EMAIL).' ', 'is_active' => 1, 'role' => 'ADMIN']);
        $this->admin = User::findOrFail(1);
    }

    private function data()
    {
        return ['invoice_num' => 'AB-1', 'invoice_date' => '2025-06-01', 'gl_date' => '2025-06-01', 'currency' => 'INR', 'invoice_type' => 'STANDARD', 'po_match_type' => 'NON_PO', 'vendor_id' => 1, 'vendor_site_id' => 1, 'unit_id' => 1, 'amount' => '10.01', 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'lines' => [['description' => '<script>alert(1)</script>', 'type' => 'ITEM', 'quantity' => '1', 'price' => '10.005', 'company' => '1', 'project' => '100', 'account' => '5010', 'job_sub_code' => '0', 'zone' => '1', 'division' => '2', 'account_control' => '20', 'future' => '00000']]];
    }

    private function draft($extra = [])
    {
        $this->actingAs($this->admin)->postJson(self::ROOT.'/save', $extra + $this->data())->assertRedirect();

        return DB::table('dev_inv_invoices')->value('ref');
    }

    private function act($ref, $event, $role = null, $extra = [])
    {
        $version = DB::table('dev_inv_invoices')->where('ref', $ref)->value('version');

        return $this->postJson(self::ROOT."/$ref/action", $extra + compact('version', 'event', 'role') + ['simulate' => (bool) $role]);
    }

    private function approved()
    {
        $ref = $this->draft();
        $this->act($ref, 'SUBMIT')->assertRedirect();
        foreach (['REVIEWER', 'FINANCE_CHECKER', 'FINAL_APPROVER'] as $role) {
            $this->act($ref, 'APPROVE', $role)->assertRedirect();
        }

        return $ref;
    }

    public function test_named_identity_loses_access_on_role_change(): void
    {
        foreach (['VIEWER', 'SUPERUSER', 'UPLOADER'] as $role) {
            $user = clone $this->admin;
            $user->role = $role;
            $this->actingAs($user)->get(self::ROOT)->assertNotFound();
            $this->postJson(self::ROOT.'/save', $this->data())->assertNotFound();
            $this->view('layouts.sidebar')->assertDontSee('Invoice Workflow');
        }
    }

    public function test_guard()
    {
        $this->get(self::ROOT)->assertNotFound();
        $this->post(self::ROOT.'/save')->assertNotFound();
        $other = clone $this->admin;
        $other->email = 'other@example.org';
        $this->actingAs($other)->withHeader('X-Email', Access::EMAIL)->get(self::ROOT.'?email='.Access::EMAIL)->assertNotFound()->assertDontSee('Invoice Workflow');
        $this->get(self::ROOT.'/a/files/1')->assertNotFound();
        $this->actingAs($this->admin)->get(self::ROOT)->assertOk()->assertSee('Invoice Workflow');
        config(['devInvoice.enabled' => false]);
        $this->get(self::ROOT)->assertNotFound();
        $this->assertFalse(Access::allows(request()));
    }

    public function test_register_navigation_and_empty_states(): void
    {
        $this->actingAs($this->admin);
        $this->get(self::ROOT)->assertOk()->assertSee('No invoices yet')->assertSee('Create first invoice');
        $this->get(self::ROOT.'?status=PENDING_APPROVAL')->assertOk()->assertSee('No approvals pending');
        $this->get(self::ROOT.'?monitor=1')->assertOk()->assertSee('No invoices ready for staging');
        $this->get(self::ROOT.'?invoice_num=missing')->assertOk()->assertSee('No matching invoices')->assertSee('Clear filters');
    }

    public function test_views()
    {
        $html = $this->actingAs($this->admin)->get(self::ROOT.'/new')->assertOk()->assertSee('Distribution lines')->getContent();
        preg_match_all('~<script>(.*?)</script>~s', $html, $scripts);
        foreach ($scripts[1] as $script) {
            if (str_contains($script, 'const scaled')) {
                file_put_contents(__DIR__.'/.runtime/entry.js', $script);
            }
        }
        $ref = $this->draft();
        foreach (['', '/edit', '/certificate', '/verify'] as $suffix) {
            $this->get(self::ROOT."/$ref".$suffix)->assertOk()->assertDontSee('<script>alert(1)', false);
        }
        $this->act($ref, 'SUBMIT')->assertRedirect();
        $this->get(self::ROOT."/$ref")->assertOk()->assertSee('simulate approval');
        $this->get(self::ROOT)->assertOk()->assertSee('VERIFIED');
    }

    public function test_large_form_is_received_without_php_field_truncation(): void
    {
        $data = $this->data();
        $rows = array_fill(0, 100, $data['lines'][0] + ['po_line' => '', 'wht' => '']);
        $data['amount'] = '1001.00';
        unset($data['lines']);
        $this->actingAs($this->admin)->postJson(self::ROOT.'/save', $data + ['line_data' => 'invalid'])->assertUnprocessable();
        $this->post(self::ROOT.'/save', $data + ['line_data' => json_encode($rows)])->assertRedirect();
        $this->assertDatabaseCount('dev_inv_invoice_lines', 100);
        $this->assertSame('VERIFIED', Ledger::verifyInvoiceChain(DB::table('dev_inv_invoices')->value('ref'))['status']);
    }

    public function test_validation()
    {
        $this->actingAs($this->admin);
        $data = $this->data();
        foreach ([['amount' => '10.02'], ['lines' => [['division' => '99'] + $data['lines'][0]]], ['uploads' => [UploadedFile::fake()->create('bad.exe', 1)]], ['uploads' => [UploadedFile::fake()->create('large.pdf', 6000, 'application/pdf')]]] as $bad) {
            $this->postJson(self::ROOT.'/save', $bad + $data)->assertUnprocessable();
        }
        $this->draft();
        $this->postJson(self::ROOT.'/save', $data)->assertUnprocessable();
    }

    public function test_return_and_sod()
    {
        $ref = $this->draft();
        $this->act($ref, 'SUBMIT')->assertRedirect();
        $this->act($ref, 'APPROVE')->assertForbidden();
        $this->act($ref, 'APPROVE', 'FINAL_APPROVER')->assertForbidden();
        $this->act($ref, 'APPROVE', 'REVIEWER')->assertRedirect();
        $this->act($ref, 'APPROVE', 'REVIEWER', ['version' => 1])->assertStatus(409);
        $this->act($ref, 'RETURN', 'FINANCE_CHECKER')->assertUnprocessable();
        $this->act($ref, 'RETURN', 'FINANCE_CHECKER', ['comments' => 'Fix'])->assertRedirect();
        $this->postJson(self::ROOT."/save/$ref", ['version' => 3, 'remarks' => 'fixed'] + $this->data())->assertRedirect();
        $this->act($ref, 'SUBMIT')->assertRedirect();
        $this->act($ref, 'REJECT', 'REVIEWER', ['comments' => 'Failed'])->assertRedirect();
        $this->assertSame('REJECTED', Ledger::blocks($ref)->last()->action);
        $this->assertSame('VERIFIED', Ledger::verifyInvoiceChain($ref)['status']);
    }

    public function test_tamper()
    {
        $ref = $this->approved();
        foreach ([['invoice_lines', 'amount', 10.02, 'lines.0.amount', 4], ['invoices', 'vendor_id', 2, 'index.vendor_id', 4], ['approval_chain', 'comments', 'altered', 'comments', 2]] as [$table,$field,$bad,$path,$index]) {
            $q = DB::table('dev_inv_'.$table);
            if ($table === 'approval_chain') {
                $q->where('block_index', 2);
            }
            $old = $q->value($field);
            $q->update([$field => $bad]);
            $this->assertSame(['status' => 'TAMPER_DETECTED', 'block_index' => $index, 'field' => $path], Ledger::verifyInvoiceChain($ref));
            $this->act($ref, 'STAGE')->assertStatus(409);
            $q->update([$field => $old]);
        }
    }

    public function test_staging()
    {
        $ref = $this->approved();
        config(['devInvoice.mode' => 'LIVE_EBS']);
        $this->act($ref, 'STAGE')->assertStatus(409);
        config(['devInvoice.mode' => 'MOCK']);
        foreach (['STAGE', 'PUSH'] as $op) {
            $this->act($ref, $op)->assertRedirect();
            $this->act($ref, $op)->assertStatus(409);
        }
        $this->act($ref, 'SYNC', null, ['reject_mock' => true])->assertRedirect();
        $this->assertStringContainsString('INVALID_ACCOUNT', DB::table('dev_inv_staging_headers')->value('error_message'));
        $this->act($ref, 'RETRY')->assertRedirect();
        $this->act($ref, 'SYNC')->assertRedirect();
        $this->assertDatabaseCount('dev_inv_staging_headers', 1);
        $this->assertDatabaseHas('dev_inv_staging_headers', ['interface_status' => 'IMPORTED', 'ebs_invoice_id' => 'MOCK-AP-1']);
        $this->assertSame('VERIFIED', Ledger::verifyInvoiceChain($ref)['status']);
        $this->get(self::ROOT."/$ref")->assertOk()->assertSee('MOCK-AP-1');
        Http::assertNothingSent();
    }

    public function test_otp_swap_and_binding()
    {
        $ref = $this->draft();
        $this->act($ref, 'SUBMIT')->assertRedirect();
        $i = DB::table('dev_inv_invoices')->first();
        $this->assertSame('SKIPPED_PHASE1', Ledger::blocks($ref)->last()->otp_verification_status);
        config(['devInvoice.otp' => true]);
        $this->act($ref, 'APPROVE', 'REVIEWER')->assertForbidden();
        $input = ['challenge' => 'test-id', 'code' => '038271'];
        $binding = hash('sha256', Ledger::json([$ref, 1, Access::EMAIL, hash('sha256', Ledger::json(Ledger::snapshot($i))), $i->tip, 'APPROVE']));
        $mock = new MockOtp('other', time() + 300);
        app()->instance(ApprovalVerificationProvider::class, $mock);
        $this->act($ref, 'APPROVE', 'REVIEWER', $input)->assertForbidden();
        $mock->binding = $binding;
        $mock->expires = time() - 1;
        $this->act($ref, 'APPROVE', 'REVIEWER', $input)->assertForbidden();
        $mock->expires = time() + 300;
        for ($n = 0; $n < 3; $n++) {
            $this->act($ref, 'APPROVE', 'REVIEWER', ['code' => 'wrong'] + $input)->assertForbidden();
        }
        $this->act($ref, 'APPROVE', 'REVIEWER', $input)->assertForbidden();
        app()->instance(ApprovalVerificationProvider::class, new MockOtp($binding, time() + 300));
        $this->act($ref, 'APPROVE', 'REVIEWER', $input)->assertRedirect();
        $this->assertSame('VERIFIED', Ledger::blocks($ref)->last()->otp_verification_status);
        $this->assertSame('VERIFIED', Ledger::verifyInvoiceChain($ref)['status']);
    }

    public function test_private_file_and_digest()
    {
        $ref = $this->draft(['uploads' => [UploadedFile::fake()->image('demo.png')]]);
        $url = self::ROOT."/$ref/files/1";
        $this->get($url)->assertOk()->assertDownload('invoice-1.png');
        $path = Ledger::path(Ledger::rows('attachments', $ref)[0]['name']);
        file_put_contents($path, 'tampered');
        $this->assertSame('attachments.0.actual_digest', Ledger::verifyInvoiceChain($ref)['field']);
        $this->get($url)->assertStatus(409);
    }

    public function test_disabled_sandbox_and_matrix_overlap()
    {
        $ref = $this->draft();
        $matrix = DB::table('dev_inv_approval_matrix');
        $row = (array) $matrix->first();
        unset($row['id']);
        $id = $matrix->insertGetId($row);
        $this->act($ref, 'SUBMIT')->assertUnprocessable();
        DB::table('dev_inv_approval_matrix')->where('id', $id)->delete();
        $this->act($ref, 'SUBMIT')->assertRedirect();
        config(['devInvoice.sandbox' => false]);
        $this->act($ref, 'APPROVE', 'REVIEWER')->assertForbidden();
    }

    public function test_stealth_before_csrf()
    {
        $this->app->instance('env', 'local');
        $this->post(self::ROOT.'/save')->assertNotFound();
        $this->actingAs($this->admin)->post(self::ROOT.'/save')->assertStatus(419);
    }

    public function test_forbidden_views_and_api()
    {
        $this->admin->email = 'other@example.org';
        $this->actingAs($this->admin);
        foreach (['', '/new', '/a/edit', '/a/verify', '/a/certificate', '/a/files/1'] as $suffix) {
            $this->getJson(self::ROOT.$suffix)->assertNotFound();
        }
        $this->postJson(self::ROOT.'/a/action', ['email' => Access::EMAIL])->assertNotFound();
        $this->view('layouts.sidebar')->assertDontSee('Invoice Workflow');
    }

    public function test_mock_submission_is_labelled_at_each_step(): void
    {
        $ref = $this->draft();
        $this->act($ref, 'SUBMIT')->assertRedirect();
        $this->get(self::ROOT."/$ref")->assertOk()->assertSee('Waiting for portal approval')
            ->assertSee('Submission disabled · Oracle EBS');
        foreach (['REVIEWER', 'FINANCE_CHECKER', 'FINAL_APPROVER'] as $role) {
            $this->act($ref, 'APPROVE', $role)->assertRedirect();
        }
        foreach (['STAGE'=>'Staged locally', 'PUSH'=>'Simulated submission', 'SYNC'=>'Simulated import'] as $event=>$label) {
            $this->act($ref, $event)->assertRedirect();
            $this->get(self::ROOT."/$ref")->assertOk()->assertSee($label)->assertSee('No request is sent to Oracle');
            $this->get(self::ROOT.'?monitor=1')->assertOk()->assertSee($label)->assertSee('Oracle submission off');
        }
    }

    public function test_clean_import_and_frozen_staging()
    {
        $ref = $this->approved();
        $this->act($ref, 'STAGE')->assertRedirect();
        $q = DB::table('dev_inv_staging_lines');
        $data = $q->value('data');
        $q->update(['data' => '{}']);
        $this->act($ref, 'PUSH')->assertStatus(409);
        $q->update(['data' => $data]);
        $this->act($ref, 'PUSH')->assertRedirect();
        $this->act($ref, 'SYNC')->assertRedirect();
        $this->assertDatabaseHas('dev_inv_staging_headers', ['retry_count' => 0, 'interface_status' => 'IMPORTED']);
    }

    private function teams(): array
    {
        $this->actingAs($this->admin);
        foreach (['setup', 'batches', 'suppliers', 'suppliers/template'] as $path) {
            $this->get(self::ROOT.'/'.$path)->assertOk();
        }
        $this->postJson(self::ROOT.'/setup', ['operation' => 'unit', 'unit_id' => 2, 'org_id' => 1, 'sbu' => 'WEST'])->assertRedirect();
        $users = [];
        for ($n = 2; $n <= 6; $n++) {
            $email = "maker$n@example.org";
            DB::table('users')->insert(['id' => $n, 'name' => "Maker $n", 'email' => $email, 'is_active' => 1, 'role' => 'VIEWER']);
            $this->postJson(self::ROOT.'/setup', ['operation' => 'assign', 'unit_id' => $n === 6 ? 2 : 1, 'email' => $email])->assertRedirect();
            $users[$n] = User::find($n);
        }
        $this->actingAs($users[2])->get(self::ROOT)->assertNotFound();
        config(['devInvoice.team' => true]);

        return $users;
    }

    private function batch($count = 1, $total = '10.01')
    {
        $this->postJson(self::ROOT.'/batches', ['name' => 'DAY-01', 'unit_id' => 1, 'currency' => 'INR', 'batch_date' => '2025-05-05', 'control_count' => $count, 'control_total' => $total])->assertRedirect();

        return DB::table('dev_inv_batches')->value('id');
    }

    public function test_sbu_scope_and_maker_authority()
    {
        $users = $this->teams();
        $id = $this->batch();
        $this->get(self::ROOT.'/new?batch_id='.$id)->assertOk();
        $this->postJson(self::ROOT.'/save', ['batch_id' => $id] + $this->data())->assertRedirect();
        $ref = DB::table('dev_inv_invoices')->value('ref');
        $this->assertDatabaseHas('dev_inv_invoices', ['maker' => $users[2]->email]);
        foreach ([2, 3, 4, 5] as $n) {
            $this->actingAs($users[$n])->get(self::ROOT)->assertSee('AB-1')->assertDontSee('SBU setup');
            $this->get(self::ROOT."/$ref")->assertOk();
            $this->get(self::ROOT.'/batches')->assertSee('DAY-01');
            $this->get(self::ROOT.'/suppliers')->assertNotFound();
        }
        $this->get(self::ROOT."/$ref/edit")->assertForbidden();
        $this->postJson(self::ROOT."/batches/$id/submit")->assertForbidden();
        $this->act($ref, 'SUBMIT')->assertForbidden();
        $this->actingAs($users[6])->get(self::ROOT)->assertDontSee('AB-1');
        $this->get(self::ROOT.'/batches')->assertDontSee('DAY-01');
        foreach (['', '/certificate', '/edit', '/verify', '/files/1'] as $suffix) {
            $this->get(self::ROOT."/$ref".$suffix)->assertNotFound();
        }
        $this->act($ref, 'SUBMIT')->assertNotFound();
        $this->postJson(self::ROOT.'/save', ['batch_id' => $id] + $this->data())->assertUnprocessable();
        $this->actingAs($users[2])->postJson(self::ROOT."/batches/$id/submit")->assertRedirect();
        $this->act($ref, 'APPROVE', 'REVIEWER')->assertForbidden();
        $this->actingAs($this->admin)->postJson(self::ROOT.'/setup', ['operation' => 'revoke', 'user_id' => 2])->assertRedirect();
        $this->actingAs($users[2])->get(self::ROOT)->assertNotFound();
    }

    public function test_batch_name_byte_limit_after_uppercase(): void
    {
        $this->actingAs($this->admin);
        $data = ['unit_id' => 1, 'currency' => 'INR', 'batch_date' => '2025-05-05', 'control_count' => 1, 'control_total' => '10.01'];
        foreach ([str_repeat('a', 51), str_repeat('é', 26), str_repeat('a', 48).'ﬃ'] as $name) {
            $this->postJson(self::ROOT.'/batches', compact('name') + $data)->assertUnprocessable()->assertJsonValidationErrors('name');
        }
        $this->assertDatabaseCount('dev_inv_batches', 0);
        $this->postJson(self::ROOT.'/batches', ['name' => str_repeat('é', 25)] + $data)->assertRedirect();
        $this->assertDatabaseHas('dev_inv_batches', ['name' => str_repeat('É', 25)]);
    }

    public function test_batch_controls_and_atomic_rollback()
    {
        $this->actingAs($this->admin);
        $id = $this->batch(2, '20.02');
        $this->draft(['batch_id' => $id]);
        $path = self::ROOT."/batches/$id/submit";
        $this->postJson($path)->assertUnprocessable();
        $this->draft(['batch_id' => $id, 'invoice_num' => 'AB-2']);
        $second = DB::table('dev_inv_invoices')->orderByDesc('ref')->value('ref');
        DB::table('dev_inv_invoices')->where('ref', $second)->update(['amount' => '10.02']);
        $this->postJson($path)->assertUnprocessable();
        DB::table('dev_inv_invoices')->where('ref', $second)->update(['amount' => '10.01']);
        DB::table('dev_inv_invoice_lines')->where('ref', $second)->update(['amount' => '10.02']);
        $this->postJson($path)->assertStatus(409);
        $this->assertDatabaseCount('dev_inv_approval_chain', 2);
        DB::table('dev_inv_invoice_lines')->where('ref', $second)->update(['amount' => '10.01']);
        $this->postJson($path)->assertRedirect();
        $this->assertEquals(2, DB::table('dev_inv_invoices')->where('status', 'PENDING_APPROVAL')->count());
        $this->postJson($path)->assertForbidden();
    }

    public function test_supplier_import_site_and_tax()
    {
        $this->actingAs($this->admin);
        $import = function ($rows) {
            $header = implode(',', SupplierMaster::COLUMNS);

            return $this->postJson(self::ROOT.'/suppliers', ['master' => UploadedFile::fake()->createWithContent('suppliers.csv', $header."\n".$rows)]);
        };
        $line = '45,00042,Example Supplier,ABCDE1234F,Y,1,200,KOL,1 Main Rd,Kolkata,WB,700001,19ABCDE1234F1Z5,Y,Y';
        $import($line)->assertRedirect();
        $import($line)->assertRedirect();
        $this->assertDatabaseCount('dev_inv_suppliers', 1);
        $this->assertDatabaseCount('dev_inv_sites', 1);
        $this->get(self::ROOT.'/suppliers')->assertOk()->assertSee('00042');
        $this->get(self::ROOT.'/new')->assertSee('Example Supplier');
        $import(str_replace('Example Supplier', 'Renamed', $line)."\n".str_replace('45,00042', '46,00042', $line))->assertUnprocessable();
        $this->assertDatabaseHas('dev_inv_suppliers', ['vendor_name' => 'Example Supplier']);
        $site = ['operation' => 'site', 'vendor_id' => 45, 'org_id' => 1, 'vendor_site_code' => 'DEL', 'address' => 'New Road', 'state' => 'Delhi', 'city' => 'Delhi', 'pin' => '110001', 'pay_site' => 'Y', 'site_active' => 'Y'];
        $this->postJson(self::ROOT.'/suppliers', $site)->assertRedirect();
        $this->postJson(self::ROOT.'/suppliers', $site)->assertUnprocessable();
        $this->assertDatabaseCount('dev_inv_sites', 2);
        $this->assertSame(1, SupplierMaster::available('vendor_sites')->where('vendor_id', 45)->count());
        $data = ['vendor_id' => 45, 'vendor_site_id' => 200, 'amount' => '118.00', 'igst' => '18', 'tds_applicable' => 'Y', 'tds_section' => '194C', 'tds_base' => '100', 'tds_rate' => '2', 'tds_amount' => '2'] + $this->data();
        $item = $data['lines'][0];
        $data['lines'] = [['price' => '100'] + $item, ['type' => 'TAX', 'price' => '18', 'gst_base' => '100', 'gst_component' => 'IGST', 'gst_rate' => '18'] + $item];
        foreach ([['tds_amount' => '1.99'], ['igst' => '17.99'], ['gstin' => '10ABCDE1234F1Z5']] as $bad) {
            $this->postJson(self::ROOT.'/save', $bad + $data)->assertUnprocessable();
        }
        $ref = $this->draft($data);
        $header = json_decode(DB::table('dev_inv_invoices')->value('header'));
        $this->assertSame('116.00', $header->net_payable);
        $this->assertSame('19ABCDE1234F1Z5', $header->gstin);
        $this->act($ref, 'SUBMIT')->assertRedirect();
    }

    private function splitInvoice()
    {
        $data = $this->data();
        $data['lines'][0] = ['type' => 'ITEM', 'description' => 'Service', 'price' => '10.01', 'quantity' => '1', 'allocation' => 'PERCENT', 'distributions' => [
            ['percentage' => '40', 'company' => '1', 'project' => '100', 'account' => '5010', 'job_sub_code' => '0', 'zone' => '1', 'division' => '2', 'account_control' => '20', 'future' => '00000', 'gl_date' => '2025-05-15', 'task_number' => 'T11'],
            ['percentage' => '35', 'company' => '1', 'project' => '101', 'account' => '5010', 'job_sub_code' => '0', 'zone' => '1', 'division' => '2', 'account_control' => '20', 'future' => '00000'],
            ['percentage' => '25', 'company' => '1', 'project' => '102', 'account' => '5010', 'job_sub_code' => '0', 'zone' => '1', 'division' => '2', 'account_control' => '20', 'future' => '00000'],
        ]];
        foreach ([101, 102] as $project) {
            DB::table('dev_inv_gl_combinations')->insert(['id' => $project, 'org_id' => 1, 'label' => "1-$project-0-1-2-20-5010-00000", 'active' => 1, 'mock' => 1]);
        }

        return $data;
    }

    public function test_distributions_signed_and_staged()
    {
        $data = $this->splitInvoice();
        $this->actingAs($this->admin)->postJson(self::ROOT.'/workbench/validate', $data)->assertOk()->assertJson(['distributions' => 3]);
        $this->assertDatabaseCount('dev_inv_invoices', 0);
        $data['line_data'] = json_encode($data['lines']);
        unset($data['lines']);
        $this->post(self::ROOT.'/save', $data)->assertRedirect();
        $ref = DB::table('dev_inv_invoices')->value('ref');
        $this->get(self::ROOT."/$ref/edit")->assertOk();
        $this->get(self::ROOT."/$ref/certificate")->assertOk()->assertSee('T11');
        $rows = Ledger::rows('invoice_lines', $ref)[0]['distributions'];
        $this->assertSame(['4.01', '3.50', '2.50'], array_column($rows, 'amount'));
        $this->assertSame('2025-05-15', $rows[0]['gl_date']);
        $this->assertSame('2025-06-01', $rows[1]['gl_date']);
        $this->act($ref, 'SUBMIT')->assertRedirect();
        foreach (['REVIEWER', 'FINANCE_CHECKER', 'FINAL_APPROVER'] as $role) {
            $this->act($ref, 'APPROVE', $role)->assertRedirect();
        }
        $q = DB::table('dev_inv_distributions')->where('distribution_no', 2);
        $q->update(['amount' => '3.51']);
        $this->assertSame('lines.0.distributions.1.amount', Ledger::verifyInvoiceChain($ref)['field']);
        $this->act($ref, 'STAGE')->assertStatus(409);
        $q->update(['amount' => '3.50']);
        foreach (['STAGE', 'PUSH', 'SYNC'] as $op) {
            $this->act($ref, $op)->assertRedirect();
        }
        $this->assertCount(3, Ledger::rows('staging_lines', $ref)[0]['distributions']);
        $this->assertSame('VERIFIED', Ledger::verifyInvoiceChain($ref)['status']);
    }

    public function test_distribution_holds_and_credit()
    {
        $data = $this->splitInvoice();
        $this->actingAs($this->admin);
        foreach ([['percentage' => '39.9999'], ['project' => '999'], ['gl_date' => '2025-02-30'], ['percentage' => '-1']] as $change) {
            $bad = $data;
            $bad['lines'][0]['distributions'][0] = $change + $bad['lines'][0]['distributions'][0];
            $this->postJson(self::ROOT.'/save', $bad)->assertUnprocessable();
        }
        $bad = $data;
        $bad['lines'][0]['distributions'] = [];
        $this->postJson(self::ROOT.'/save', $bad)->assertUnprocessable();
        $data['invoice_type'] = 'CREDIT';
        $data['amount'] = $data['lines'][0]['price'] = '-10.01';
        $data['lines'][0]['allocation'] = 'AMOUNT';
        foreach (['-5', '-2', '-3'] as $n => $amount) {
            $data['lines'][0]['distributions'][$n]['amount'] = $amount;
        }
        $this->postJson(self::ROOT.'/save', $data)->assertUnprocessable();
        $data['lines'][0]['distributions'][2]['amount'] = '-3.01';
        $ref = $this->draft($data);
        $this->assertSame(['-5.00', '-2.00', '-3.01'], array_column(Ledger::rows('invoice_lines', $ref)[0]['distributions'], 'amount'));
        DB::table('dev_inv_gl_combinations')->where('id', 102)->update(['active' => 0]);
        $this->act($ref, 'SUBMIT')->assertUnprocessable();
    }

    public function test_distribution_sets_and_tax()
    {
        $data = $this->splitInvoice();
        $this->actingAs($this->admin);
        $sets = self::ROOT.'/workbench/sets';
        $body = ['name' => 'Projects', 'unit_id' => 1, 'accounts' => $data['lines'][0]['distributions'], 'kind' => 'FULL'];
        $this->postJson($sets, $body)->assertOk();
        $this->postJson($sets, $body)->assertUnprocessable();
        $body['accounts'][0]['percentage'] = '30';
        $body['name'] = 'Skeleton';
        $this->postJson($sets, $body)->assertUnprocessable();
        $this->postJson($sets, ['kind' => 'SKELETON'] + $body)->assertOk();
        $this->get(self::ROOT.'/new')->assertOk()->assertSee('Skeleton')->assertSee('Validate invoice');
        $data += ['tds_applicable' => 'Y', 'tds_section' => '194C', 'tds_rate' => '10', 'tds_amount' => '1.00', 'tds_base' => '10.01'];
        $data['lines'][0] += ['tds_rate' => '10', 'tds_amount' => '1.00', 'tds_base' => '10.01', 'wht' => 'Y'];
        $ref = $this->draft($data);
        $this->assertSame(['0.40', '0.35', '0.25'], array_column(Ledger::rows('invoice_lines', $ref)[0]['distributions'], 'tds_amount'));
    }

    public function test_master_job_scope_same_ou_and_live_reassignment()
    {
        $users = $this->teams();
        DB::table('job_sbu_mappings')->insert(['job_code' => '00100', 'sbu_name' => 'Western division', 'location' => 'West Site', 'client_name' => 'West test']);
        $this->actingAs($this->admin);
        $path = self::ROOT.'/setup';
        $this->postJson($path, ['operation' => 'link', 'unit_id' => 2, 'source' => 'Eastern division'])->assertUnprocessable();
        $this->postJson($path, ['operation' => 'link', 'unit_id' => 2, 'source' => 'Western division'])->assertRedirect();
        $gl = ['operation' => 'gl', 'ccid' => 900, 'job_code' => '00100', 'segments' => '1-00100-0-1-2-20-5010-00000'];
        $this->postJson($path, ['unit_id' => 1] + $gl)->assertUnprocessable();
        $this->postJson($path, ['unit_id' => 2] + $gl)->assertRedirect();
        $this->get($path.'?q=00100')->assertOk()->assertSee('West Site')->assertSee('00100');
        $this->actingAs($users[2])->get(self::ROOT.'/new')->assertOk()->assertDontSee('Western division')->assertDontSee('1-00100-0-1-2-20-5010-00000')->assertSee('1-100-0-1-2-20-5010-00000');
        $data = $this->data();
        $data['lines'][0]['project'] = '00100';
        $this->postJson(self::ROOT.'/workbench/validate', $data)->assertUnprocessable();
        $this->actingAs($users[6])->get(self::ROOT.'/new')->assertDontSee('1-100-0-1-2-20-5010-00000')->assertSee('1-00100-0-1-2-20-5010-00000');
        $this->postJson(self::ROOT.'/workbench/validate', ['unit_id' => 2] + $data)->assertOk();
        $this->actingAs($this->admin);
        $this->postJson(self::ROOT.'/workbench/sets', ['unit_id' => 1, 'name' => 'Invalid', 'kind' => 'SKELETON', 'accounts' => [['company' => '1', 'project' => '00100', 'account' => '5010', 'job_sub_code' => '0', 'zone' => '1', 'division' => '2', 'account_control' => '20', 'future' => '00000']]])->assertUnprocessable();
        $ref = $this->draft();
        DB::table('job_sbu_mappings')->where('job_code', '100')->update(['sbu_name' => 'Western division']);
        $this->act($ref, 'SUBMIT')->assertUnprocessable();
        $this->assertDatabaseHas('dev_inv_invoices', ['ref' => $ref, 'status' => 'DRAFT']);
    }

    public function test_sites_manual_item_with_four_signed_distributions(): void
    {
        $this->actingAs($this->admin);
        $source = 'GGM(EAST COAST)/ HEAD SBU-V';
        DB::table('job_sbu_mappings')->insert(['job_code' => '71160', 'sbu_name' => $source]);
        $this->postJson(self::ROOT.'/setup', ['operation' => 'unit', 'unit_id' => 5, 'org_id' => 105, 'sbu' => 'EAST_COAST', 'source' => $source])->assertRedirect();
        foreach (['vendors', 'vendor_sites'] as $table) {
            DB::table('dev_inv_'.$table)->where('id', 1)->update(['org_id' => 105]);
        }
        $data = ['unit_id' => 5, 'amount' => '65715', 'invoice_date' => '2025-12-11', 'gl_date' => '2025-12-11', 'liability_gl' => '159914', 'attribute_category' => 'India VAT', 'itc_eligible' => 'Yes', 'place_of_supply' => 'ANDHRA PRADESH', 'reverse_charge' => 'No', 'supply_type' => 'B2B', 'gstin' => '19ABCDE1234F1Z5', 'recipient_gstin' => '19ABCDE1234F1Z6', 'terms_id' => '10000', 'terms_name' => 'IMMEDIATE', 'payment_method' => 'CHECK', 'payment_priority' => '99'] + $this->data();
        $line = ['description' => 'Manual test', 'type' => 'ITEM', 'manual_amount' => '65715', 'allocation' => 'AMOUNT'];
        foreach ([
            8253705 => ['1-71160-0-3-2-1-10001-00000', '56700'],
            8255979 => ['1-71160-0-3-2-36-35058-00000', '10206'],
            8255980 => ['1-71160-0-3-2-35-60712-00000', '-1134'],
            8251497 => ['1-71160-0-3-2-35-60569-00000', '-57'],
        ] as $ccid => [$segments,$amount]) {
            $this->postJson(self::ROOT.'/setup', ['operation' => 'gl', 'unit_id' => 5, 'ccid' => $ccid, 'segments' => $segments])->assertRedirect();
            $line['distributions'][] = array_combine(config('devInvoice.segments'), explode('-', $segments)) + ['amount' => $amount, 'assets_tracking_flag' => $ccid === 8255979 ? 'Y' : 'N', 'gst_rate_code' => $ccid === 8255979 ? '18' : '0', 'hsn_code' => $ccid === 8255979 ? '73072100' : '0', 'sac_code' => '0'];
        }
        $data['lines'] = [$line];
        $path = self::ROOT.'/workbench/validate';
        foreach (['lines.0.distributions.3.amount' => '-57.01', 'lines.0.distributions.1.sac_code' => null, 'lines.0.distributions.1.future' => '0', 'lines.0.quantity' => '1', 'recipient_gstin' => null, 'liability_gl' => '8253705'] as $field => $bad) {
            $candidate = $data;
            data_set($candidate, $field, $bad);
            $this->postJson($path, $candidate)->assertUnprocessable();
        }
        $this->postJson($path, $data + ['tds_applicable' => 'Y', 'tds_section' => 'TEST', 'tds_rate' => '2', 'tds_base' => '56700', 'tds_amount' => '1134'])->assertUnprocessable();
        $bad = $data;
        $bad['lines'][0]['distributions'][3]['amount'] = '57';
        $bad['lines'][0]['distributions'][0]['amount'] = '56586';
        $this->postJson($path, $bad)->assertUnprocessable()->assertJsonValidationErrors('invoice');
        $this->postJson($path, $data + ['gst_tds_section' => 'TEST', 'gst_tds_rate' => '2', 'gst_tds_base' => '56700', 'gst_tds_amount' => '1134'])->assertUnprocessable();
        config(['devInvoice.periods.1001.0.GL' => 'C']);
        $this->postJson($path, $data)->assertUnprocessable();
        config(['devInvoice.periods.1001.0.GL' => 'O']);
        $this->postJson($path, $data)->assertOk()->assertJson(['item_postings' => ['item_material' => '56700.00', 'item_igst_credit' => '10206.00', 'item_igst_tds' => '-1134.00', 'item_purchase_tds' => '-57.00'], 'periods' => 'DEC-25', 'net' => '65715.00', 'count' => 1, 'distributions' => 4]);
        $data['line_data'] = json_encode($data['lines']);
        unset($data['lines']);
        $this->postJson(self::ROOT.'/save', $data)->assertRedirect();
        $ref = DB::table('dev_inv_invoices')->value('ref');
        $edit = $this->get(self::ROOT."/$ref/edit")->assertOk();
        if (getenv('INVOICE_RENDER_TEST')) {
            file_put_contents(__DIR__.'/.runtime/edited.html', $edit->getContent());
        }
        $this->get(self::ROOT."/$ref")->assertOk()->assertSee('SITES-OU')->assertSee('DEC-25')->assertSee('IGST INPUT TAX CREDIT')->assertSee('IGST-TDS SUPPLIER')->assertSee('TDS On Purchase on Goods')->assertSee('INVOICE LIABILITY');
        $header = json_decode(DB::table('dev_inv_invoices')->value('header'), true);
        $this->assertSame(['Y', 'ANDHRA PRADESH', 'N', 'B2B', '65715.00'], array_map(fn ($k) => $header[$k], ['itc_eligible', 'place_of_supply', 'reverse_charge', 'supply_type', 'net_payable']));
        $rows = Ledger::rows('invoice_lines', $ref)[0]['distributions'];
        $this->assertSame(['56700.00', '10206.00', '-1134.00', '-57.00'], array_column($rows, 'amount'));
        $this->assertSame([8253705, 8255979, 8255980, 8251497], array_column($rows, 'ccid'));
        $this->assertSame(['ITEM', 'ITEM', 'ITEM', 'ITEM'], array_column($rows, 'line_type_lookup_code'));
        $this->assertSame(['0', '18', '0', '0'], array_column($rows, 'gst_rate_code'));
        $this->assertSame(['0', '73072100', '0', '0'], array_column($rows, 'hsn_code'));
        $this->assertSame(['0', '0', '0', '0'], array_column($rows, 'sac_code'));
        $this->assertSame(['N', 'Y', 'N', 'N'], array_column($rows, 'assets_tracking_flag'));
        $this->act($ref, 'SUBMIT')->assertRedirect();
        $this->assertSame('VERIFIED', Ledger::verifyInvoiceChain($ref)['status']);
    }

    public function test_supplier_preview_reads_only_and_detects_conflicting_rows(): void
    {
        $this->actingAs($this->admin);
        $source = 'Sites division';
        DB::table('job_sbu_mappings')->insert(['job_code' => '71160', 'sbu_name' => $source]);
        $this->postJson(self::ROOT.'/setup', ['operation' => 'unit', 'unit_id' => 5, 'org_id' => 105, 'sbu' => 'EAST_COAST', 'source' => $source])->assertRedirect();
        $this->get(self::ROOT.'/suppliers')->assertOk()->assertSee('Preview CSV');
        $send = function ($rows, $action = 'preview') {
            $header = "\xEF\xBB\xBF".'"'.strtoupper(implode('","', SupplierMaster::COLUMNS)).'"';

            return $this->postJson(self::ROOT.'/suppliers', ['operation' => $action, 'master' => UploadedFile::fake()->createWithContent('erp.csv', $header."\r\n".implode("\r\n", $rows))]);
        };
        $site = '45,00042,"Example, Ltd",,Y,105,200,KOL,1 Main Rd,Kolkata,WB,700001,,Y,Y';
        $other = str_replace(['200,KOL', '1 Main Rd', ',,Y,Y'], ['201,DEL', '2 Main Rd', ',,N,Y'], $site);
        $log = DB::table('dev_inv_setup_log')->count();
        DB::enableQueryLog();
        $send([$site, $other, $site])->assertOk()->assertJson(['rows' => 3, 'suppliers_added' => 1, 'sites_added' => 2, 'duplicates' => 1, 'pay_sites' => 1, 'missing_pan' => 1, 'missing_gstin' => 2, 'units' => [105 => 2], 'errors' => 0]);
        $send([$site, str_replace('45,00042', '46,00042', $site), str_replace('200,KOL', '200,NEW', $site), str_replace('200,KOL', '202,NEW', $site), str_replace('105,200', '104,200', $site)])->assertOk()->assertJson(['errors' => 4])->assertJsonCount(4, 'issues');
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/^(insert|update|delete|replace) .*dev_inv_/i', $query['query']);
        }
        DB::disableQueryLog();
        $this->assertDatabaseCount('dev_inv_setup_log', $log);
        $this->assertDatabaseCount('dev_inv_suppliers', 0);
        $this->assertDatabaseCount('dev_inv_sites', 0);
        $send([$site, $other, $site], 'import')->assertRedirect();
        $send([$site, $other])->assertOk()->assertJson(['unchanged' => 3, 'updated' => 0, 'errors' => 0]);
        $this->assertDatabaseHas('dev_inv_suppliers', ['vendor_num' => '00042', 'vendor_name' => 'Example, Ltd']);
        $this->assertSame([200], SupplierMaster::available('vendor_sites')->where('org_id', 105)->pluck('id')->all());
        $send([$site], 'unknown')->assertUnprocessable();
    }

    public function test_multipart_supplier_csv_above_post_limit_and_atomic_failure(): void
    {
        $this->actingAs($this->admin);
        $page = $this->get(self::ROOT.'/suppliers')->assertOk()->assertSee('Preview CSV');
        if (getenv('INVOICE_RENDER_TEST')) {
            file_put_contents(__DIR__.'/.runtime/upload-form.html', $page->getContent());
        }
        preg_match_all('~<script>(.*?)</script>~s', $page->getContent(), $scripts);
        foreach ($scripts[1] as $script) {
            if (str_contains($script, 'preview-master')) {
                file_put_contents(__DIR__.'/.runtime/supplier-preview.js', $script);
            }
        }
        $post = fn ($fields) => $this->post(self::ROOT.'/suppliers', $fields, ['Accept' => 'application/json']);
        $upload = function ($content) use ($post) {
            $meta = ['upload' => bin2hex(random_bytes(16)), 'size' => strlen($content)];
            $bytes = SupplierUpload::CHUNK;
            for ($i = 0; $i < strlen($content); $i += $bytes) {
                $part = ['operation' => 'part', 'offset' => $i, 'part' => UploadedFile::fake()->createWithContent('part.bin', substr($content, $i, $bytes))] + $meta;
                $post($part)->assertOk()->assertJson(['received' => min($i + $bytes, strlen($content))]);
                if ($i === 0) {
                    $post($part)->assertUnprocessable();
                }
            }

            return $meta + ['digest' => hash('sha256', $content)];
        };
        $header = implode(',', SupplierMaster::COLUMNS)."\r\n";
        $row = '45,00042,"Example, Ltd",,Y,1,200,KOL,"'.str_repeat('A', 210)."\nRoad\",Kolkata,WB,700001,,Y,Y\r\n";
        $content = $header.str_repeat($row, 31000);
        $this->assertGreaterThan(8388608, strlen($content));
        $meta = $upload($content);
        $post(['operation' => 'finish_import', 'digest' => str_repeat('0', 64)] + $meta)->assertUnprocessable();
        $out = $post(['operation' => 'finish_preview'] + $meta)->assertOk()->streamedContent();
        $this->assertStringContainsString('"processed":30000', $out);
        $this->assertStringContainsString('"duplicates":30999', $out);
        $this->assertDatabaseCount('dev_inv_sites', 0);
        $post(['operation' => 'finish_import'] + $meta)->assertUnprocessable();
        $bad = $upload($header.str_repeat($row, 5100).str_replace('200,KOL', '202,KOL', $row));
        $out = $post(['operation' => 'finish_import'] + $bad)->assertOk()->streamedContent();
        $this->assertStringContainsString('CSV row 5102', $out);
        $this->assertDatabaseCount('dev_inv_suppliers', 0);
        $this->assertDatabaseCount('dev_inv_sites', 0);
        $ok = $upload($header.str_repeat($row, 5100));
        $out = $post(['operation' => 'finish_import'] + $ok)->assertOk()->streamedContent();
        $this->assertStringContainsString('"rows":5100', $out);
        $this->assertDatabaseCount('dev_inv_suppliers', 1);
        $this->assertDatabaseCount('dev_inv_sites', 1);
    }

    public function test_large_master_lookup_is_bounded_and_scoped(): void
    {
        $this->actingAs($this->admin);
        $rows = [];
        foreach (range(500, 605) as $id) {
            $rows[] = ['vendor_id' => $id, 'vendor_num' => '000'.$id, 'vendor_name' => 'Example '.$id, 'supplier_active' => 'Y', 'org_id' => 1, 'vendor_site_id' => $id, 'vendor_site_code' => 'SITE'.$id, 'address' => 'Road', 'city' => 'City', 'state' => 'WB', 'pin' => '700001', 'pay_site' => 'Y', 'site_active' => 'Y'];
        }
        SupplierMaster::apply($rows, false);
        $this->get(self::ROOT.'/new')->assertOk()->assertDontSee('Example 605')->assertSee('remoteMaster=true');
        $this->get(self::ROOT)->assertOk()->assertSee('register-vendors');
        $url = self::ROOT.'?supplier_lookup=1&unit_id=1';
        $this->getJson($url.'&term=Example')->assertOk()->assertJsonCount(40);
        $this->getJson($url.'&term=000605')->assertOk()->assertJsonPath('0.id', 605);
        $this->getJson($url.'&supplier=605')->assertOk()->assertJsonPath('0.label', 'SITE605');
        $this->getJson($url.'&supplier=605&term=SITE500')->assertOk()->assertJsonCount(0);
        $this->getJson(self::ROOT.'?supplier_lookup=1&unit_id=999')->assertNotFound();
    }

    public function test_site_only_csv_maps_multiple_addresses_by_vendor_id(): void
    {
        $this->actingAs($this->admin);
        $path = self::ROOT.'/suppliers';
        $header = $this->get($path.'/template?sites=1')->assertOk()->getContent();
        $this->assertSame(strtoupper(implode(',', SupplierMaster::SITE_COLUMNS)), trim($header));
        $send = fn ($csv, $op = 'import') => $this->postJson($path, ['master' => UploadedFile::fake()->createWithContent('sites.csv', $csv), 'operation' => $op]);
        $send('VENDOR_ID,VENDOR_NUM,VENDOR_NAME,SUPPLIER_ACTIVE
45,00042,Original Name,Y')->assertRedirect();
        $one = '45,1,200,KOL,1 Main Rd,Kolkata,WB,700001,,Y,Y';
        $two = '45,1,201,DEL,2 New Rd,Delhi,Delhi,110001,,Y,Y';
        $missing = $header.$one.'
'.str_replace('45,1', '46,1', $two);
        $send($missing, 'preview')->assertOk()->assertJson(['errors' => 1, 'suppliers_added' => 0])->assertSee('VENDOR_ID 46');
        $send($missing)->assertUnprocessable();
        $this->assertDatabaseCount('dev_inv_sites', 0);
        $csv = $header.$one.'
'.$two;
        $send($csv)->assertRedirect();
        $send($csv)->assertRedirect();
        $send($header.str_replace('200,KOL', '203,KOL', $one))->assertUnprocessable();
        $this->assertDatabaseCount('dev_inv_sites', 2);
        $this->assertDatabaseCount('dev_inv_suppliers', 1);
        $this->assertDatabaseHas('dev_inv_suppliers', ['vendor_id' => 45, 'vendor_name' => 'Original Name', 'vendor_num' => '00042']);
        $this->assertSame([200, 201], SupplierMaster::available('vendor_sites')->where('vendor_id', 45)->orderBy('id')->pluck('id')->all());
    }

    public function test_ou105_site_ids_preserve_blank_fields_and_shared_address(): void
    {
        $this->actingAs($this->admin);
        DB::table('dev_inv_operating_units')->where('id', 1)->update(['org_id' => 105]);
        $path = self::ROOT.'/suppliers';
        $send = fn ($content) => $this->postJson($path, ['master' => UploadedFile::fake()->createWithContent('sites.csv', $content), 'operation' => 'import']);
        $send('VENDOR_ID,VENDOR_NUM,VENDOR_NAME,SUPPLIER_ACTIVE
45,00042,Header,Y')->assertRedirect();
        $head = $this->get($path.'/template?sites=1')->getContent();
        $a = '45,105,200,MAIN,Shared Road,,,,,Y,Y';
        $b = '45,105,201,OTHER,Shared Road,,,,,N,Y';
        $send($head.$a.'
'.$b)->assertRedirect();
        $send($head.$a.'
'.$b)->assertRedirect();
        $this->assertDatabaseCount('dev_inv_sites', 2);
        $this->assertDatabaseHas('dev_inv_sites', ['vendor_site_id' => 200, 'address' => 'Shared Road', 'city' => '', 'state' => '', 'pin' => '', 'gstin' => null]);
        $this->get($path)->assertOk()->assertSee('Shared Road');
        $this->getJson(self::ROOT.'?supplier_lookup=1&unit_id=1&supplier=45')->assertOk()->assertJsonCount(1)->assertJsonPath('0.address', 'Shared Road');
        $send($head.str_replace('200,MAIN', '200,MISMATCH', $a))->assertUnprocessable();
        $send($head.str_replace('Shared Road', '', $a))->assertUnprocessable();
        $send($head.str_replace('Road,,,,', 'Road,City,State,000100,', $a))->assertRedirect();
        $send($head.$a)->assertRedirect();
        $this->assertDatabaseHas('dev_inv_sites', ['vendor_site_id' => 200, 'pin' => '000100']);
        $this->postJson($path, ['operation' => 'site', 'vendor_id' => 45, 'org_id' => 105, 'vendor_site_code' => 'LOCAL', 'address' => 'Shared Road', 'city' => 'City', 'state' => 'State', 'pin' => '000100', 'pay_site' => 'Y', 'site_active' => 'Y'])->assertUnprocessable();
    }

    public function test_supplier_grid_scopes_site_details_to_selected_match(): void
    {
        $this->actingAs($this->admin);
        $rows = [];
        foreach (range(10, 21) as $id) {
            $rows[] = ['vendor_id' => $id, 'vendor_num' => '000'.$id, 'vendor_name' => 'Steel Authority '.$id, 'supplier_active' => $id === 10 ? 'N' : 'Y', 'org_id' => 1, 'vendor_site_id' => 200 + $id, 'vendor_site_code' => 'DEPOT'.$id, 'address' => 'Warehouse '.$id, 'city' => 'City', 'state' => 'WB', 'pin' => '700001', 'pay_site' => 'Y', 'site_active' => 'Y'];
        }
        SupplierMaster::apply($rows, false);
        $url = self::ROOT.'/suppliers?search=Steel+Autho';
        $this->get($url)->assertOk()->assertSee('1–10 of 12 suppliers')->assertSee('Warehouse 11')->assertDontSee('Warehouse 12')->assertSee('Import CSV');
        $this->get($url.'&supplier=12')->assertOk()->assertSee('Warehouse 12')->assertDontSee('Warehouse 11')->assertSee('Eligible for payment');
        $this->get($url.'&status=inactive&supplier=12')->assertOk()->assertSee('Warehouse 10')->assertDontSee('Warehouse 12')->assertSee('This supplier is inactive.')->assertDontSee('Create local site');
        $this->get($url.'&page=2')->assertOk()->assertSee('11–12 of 12 suppliers');
        $this->get(self::ROOT.'/suppliers?search=NoMatch')->assertOk()->assertSee('No suppliers found.')->assertDontSee('Warehouse');
    }

    public function test_supplier_profile_exchange_is_scoped_versioned_and_mock_only(): void
    {
        $path = self::ROOT.'/suppliers/45/profile';
        $this->get($path)->assertNotFound();
        $this->actingAs($this->admin);
        SupplierMaster::apply([['vendor_id' => 45, 'vendor_num' => '00042', 'vendor_name' => 'Test company', 'supplier_active' => 'Y', 'org_id' => 1, 'vendor_site_id' => 250, 'vendor_site_code' => 'NORTH', 'address' => 'Main Road', 'city' => 'City', 'state' => 'WB', 'pin' => '700001', 'pay_site' => 'Y', 'site_active' => 'Y']], false);
        DB::table('dev_inv_ap_suppliers')->where('vendor_id', 45)->update(['party_id' => 999]);
        $this->get($path)->assertOk()->assertSee('Quick update')->assertSee('MSME details')->assertSee('Banking details')->assertSee('GST registrations by state');
        $this->get($path.'?site=251')->assertNotFound();
        $profile = SupplierProfile::class;
        $stage = function ($entity, $fields, $site = null) use ($path, $profile) {
            return $this->postJson($path, ['operation' => 'stage', 'entity' => $entity, 'site' => $site, 'fields' => $fields, 'base_hash' => $profile::version(45, $entity, $site)]);
        };
        $approve = function () use ($path) {
            $id = DB::table('dev_inv_supplier_exchange')->where('status', 'PENDING')->value('message_id');
            $this->postJson($path, ['operation' => 'simulate', 'message_id' => $id])->assertUnprocessable();
            $this->postJson($path, ['operation' => 'review', 'message_id' => $id])->assertRedirect();
            $this->postJson($path, ['operation' => 'simulate', 'message_id' => $id])->assertRedirect();

            return $id;
        };
        $stage('AP_SUPPLIERS', ['vendor_name_alt' => 'Test Alias'])->assertRedirect();
        $this->assertNull(DB::table('dev_inv_ap_suppliers')->value('vendor_name_alt'));
        $id = $approve();
        $this->assertDatabaseHas('dev_inv_ap_suppliers', ['vendor_id' => 45, 'vendor_name_alt' => 'Test Alias']);
        $this->getJson(self::ROOT.'/suppliers/45/packet?message_id='.$id)->assertOk()->assertJson(['direction' => 'OUT', 'mode' => 'MOCK', 'fields' => ['vendor_name_alt' => 'Test Alias']]);
        $stage('AP_SUPPLIER_SITES_ALL', ['terms_id' => '10000'], 250)->assertRedirect();
        $approve();
        $stage('FORM', ['authorized_person' => 'Test Contact', 'epf_no' => '001'], 250)->assertRedirect();
        $approve();
        $stage('MSME', ['classification' => 'SMALL', 'women_flag' => 'N', 'context' => 'Example'])->assertRedirect();
        $approve();
        $this->assertDatabaseHas('dev_inv_supplier_classifications', ['vendor_id' => 45, 'context' => 'Example', 'women_flag' => 'N']);
        $packet = $this->getJson(self::ROOT.'/suppliers/45/packet?entity=GST')->assertOk()->json();
        $packet['fields'] = ['gstin' => '19ABCDE1234F1Z5'];
        $send = fn ($p) => $this->postJson($path, ['operation' => 'import', 'packet' => UploadedFile::fake()->createWithContent('erp.json', json_encode($p))]);
        $msme = $this->getJson(self::ROOT.'/suppliers/45/packet?entity=MSME')->assertOk()->json();
        $msme['oracle_object'] = 'PO_VENDORS_DFV';
        $msme['fields'] = ['MSME_VENDOR_SUB_CATEGORY' => 'Engineering', 'WOMEN_Y_N_' => 'Y'];
        $send($msme)->assertUnprocessable();
        $msme['classification'] = 'SMALL';
        $send($msme)->assertRedirect();
        $this->assertDatabaseHas('dev_inv_supplier_classifications', ['vendor_id' => 45, 'context' => 'Example', 'women_flag' => 'Y', 'msme_sub_category' => 'Engineering']);
        $form = $this->getJson(self::ROOT.'/suppliers/45/packet?entity=FORM&site=250')->assertOk()->json();
        $form['oracle_object'] = 'XXCUST_SUPPLIER_MASTER';
        $form['fields'] = ['ACCOUNT_NO' => 'not allowed'];
        $send($form)->assertUnprocessable();
        $form['fields'] = ['CONTACT_PERSON' => 'Updated'];
        $send($form)->assertRedirect();
        $this->assertDatabaseHas('dev_inv_supplier_form', ['vendor_id' => 45, 'vendor_site_id' => 250, 'authorized_person' => 'Updated', 'epf_no' => '001']);
        $send(['vendor_id' => 46] + $packet)->assertUnprocessable();
        $send($packet)->assertRedirect();
        $send($packet)->assertUnprocessable();
        $send(['message_id' => (string) Str::uuid()] + $packet)->assertUnprocessable();
        $this->get(self::ROOT.'/suppliers?gst_state=19')->assertSee('Test company');
        $this->get(self::ROOT.'/suppliers?gst_state=37')->assertDontSee('Test company');
        $bank = ['ext_bank_account_id' => 20, 'ext_payee_id' => 30, 'instrument_payment_use_id' => 40, 'supplier_site_id' => 250, 'masked_bank_account_num' => '****1234', 'bank_name' => 'Test bank', 'currency_code' => 'INR'];
        $stage($profile::BANK, ['masked_bank_account_num' => '1234567890'] + $bank)->assertUnprocessable();
        $stage($profile::BANK, ['supplier_site_id' => 251] + $bank)->assertUnprocessable();
        $stage($profile::BANK, $bank)->assertRedirect();
        $approve();
        $stage($profile::BANK, ['ext_bank_account_id' => 22, 'instrument_payment_use_id' => 41, 'masked_bank_account_num' => '****9999'] + $bank)->assertRedirect();
        $approve();
        $this->assertDatabaseCount('dev_inv_iby_external_payees_all', 1);
        $this->assertDatabaseCount('dev_inv_iby_pmt_instr_uses_all', 2);
        $this->get($path)->assertOk()->assertSee('****1234')->assertSee('****9999')->assertSee('Updated')->assertSee('West Bengal');
        DB::table('dev_inv_hz_parties')->insert(['party_id' => 999, 'party_number' => 'REG-TEST']);
        DB::table('dev_inv_iby_assignment_evidence')->insert(['instrument_payment_use_id' => 40, 'ext_bank_account_id' => 20, 'party_id' => 999, 'payment_function' => 'PAYABLES_DISB', 'matching_owner_rows' => 1, 'account_start' => '2026-03-31 15:13:52']);
        DB::table('dev_inv_jai_party_regs')->insert(['party_reg_id' => 700, 'party_id' => 45, 'party_type_code' => 'THIRD_PARTY_SITE', 'supplier_flag' => 'Y', 'party_site_id' => 250, 'org_id' => 1]);
        DB::table('dev_inv_jai_party_reg_lines')->insert(['party_reg_line_id' => 701, 'party_reg_id' => 700, 'line_context' => 'REGISTRATIONS', 'registration_type_code' => 'GST']);
        DB::table('dev_inv_jai_gst_states')->insert(['party_reg_line_id' => 701, 'state_code' => '19']);
        $this->get($path)->assertOk()->assertSee('REG-TEST')->assertSee('2026-03-31 15:13:52')->assertSee('NORTH · Active')->assertSee('700 / 701');
        DB::table('dev_inv_iby_account_owners')->insert([
            ['account_owner_id' => 601, 'ext_bank_account_id' => 20, 'account_owner_party_id' => 999, 'primary_flag' => 'N', 'end_date' => '2023-04-28'],
            ['account_owner_id' => 602, 'ext_bank_account_id' => 20, 'account_owner_party_id' => 1000, 'primary_flag' => 'Y', 'end_date' => '2023-05-29'],
        ]);
        DB::table('dev_inv_jai_party_regs')->insert(['party_reg_id' => 702, 'party_id' => 45, 'party_type_code' => 'THIRD_PARTY_SITE', 'supplier_flag' => 'Y']);
        DB::table('dev_inv_jai_party_reg_lines')->insert(['party_reg_line_id' => 703, 'party_reg_id' => 702, 'line_context' => 'REGISTRATIONS', 'registration_type_code' => 'GST']);
        DB::table('dev_inv_jai_gst_states')->insert(['party_reg_line_id' => 703, 'state_code' => '19']);
        $this->get($path)->assertDontSee('Same GSTIN confirmed')->assertSee('Owner end · 2023-04-28')->assertDontSee('2023-05-29');
        DB::table('dev_inv_jai_gst_comparisons')->insert(['vendor_id' => 45, 'site_line' => 701, 'unscoped_line' => 703, 'gst_comparison' => 'SAME']);
        $this->get($path)->assertOk()->assertSee('Same GSTIN confirmed by Oracle')->assertSee('Site line 701 and supplier line 703');
        DB::table('dev_inv_iby_assignment_evidence')->update(['party_id' => 1000]);
        DB::table('dev_inv_jai_party_regs')->update(['org_id' => 2]);
        $this->get($path)->assertDontSee('2026-03-31 15:13:52')->assertSee('Unresolved');
        $stage('AP_SUPPLIERS', ['hold_flag' => 'Y'])->assertRedirect();
        $id = DB::table('dev_inv_supplier_exchange')->where('status', 'PENDING')->value('message_id');
        $this->postJson($path, ['operation' => 'reject', 'message_id' => $id])->assertUnprocessable();
        $this->postJson($path, ['operation' => 'reject', 'message_id' => $id, 'remarks' => 'Test rejection'])->assertRedirect();
        $this->assertDatabaseHas('dev_inv_supplier_decisions', ['action' => 'reject', 'remarks' => 'Test rejection']);
        $this->assertDatabaseMissing('dev_inv_ap_suppliers', ['hold_flag' => 'Y']);
        $this->assertDatabaseCount('dev_inv_invoices', 0);
        config(['devInvoice.mode' => 'LIVE_EBS']);
        $this->get($path)->assertNotFound();
    }

    public function test_supplier_request_needs_review_and_matching_oracle_ids(): void
    {
        $path = self::ROOT.'/suppliers/requests';
        $this->actingAs($this->admin)->get($path)->assertOk()->assertSee('Vendor master');
        $fields = ['org_id' => 1, 'vendor_name' => 'New Company', 'vendor_type' => 'Permanent', 'pan' => 'ABCDE1234F', 'vendor_site_code' => 'NORTH', 'state' => 'WB', 'city' => 'City', 'pin' => '700001', 'address' => 'Main Road', 'authorized_person' => 'Contact', 'mobile' => '0000000000', 'classification' => 'UNKNOWN'];
        $create = ['operation' => 'create', 'fields' => $fields];
        $this->postJson($path, $create)->assertRedirect();
        $this->postJson($path, $create)->assertUnprocessable();
        $uuid = DB::table('dev_inv_supplier_exchange')->where('entity', 'CREATE_SUPPLIER')->value('message_id');
        $send = fn ($op, $ids = []) => $this->postJson($path, ['operation' => $op, 'message_id' => $uuid] + $ids);
        $send('final')->assertUnprocessable();
        $send('review')->assertRedirect();
        $send('final')->assertRedirect();
        $this->get($path)->assertOk()->assertSee('New Company');
        $this->get($path.'?download='.$uuid)->assertOk()->assertJsonPath('fields.vendor_name', 'New Company');
        $this->assertDatabaseMissing('dev_inv_suppliers', ['pan' => $fields['pan']]);
        $ids = ['vendor_id' => 45, 'vendor_site_id' => 250];
        $send('match', $ids)->assertUnprocessable();
        SupplierMaster::apply([$ids + ['vendor_num' => '00042', 'vendor_name' => 'New Company', 'pan' => 'ABCDE1234F', 'supplier_active' => 'Y', 'org_id' => 1, 'vendor_site_code' => 'NORTH', 'address' => 'Main Road', 'city' => 'City', 'state' => 'WB', 'pin' => '700001', 'pay_site' => 'Y', 'site_active' => 'Y']], false);
        $send('match', $ids)->assertRedirect();
        $this->assertDatabaseHas('dev_inv_supplier_exchange', ['message_id' => $uuid, 'vendor_id' => 45, 'status' => 'LINKED']);
    }

    public function test_dev_dashboard_and_bulk_entry(): void
    {
        config(['devInvoice.storage' => __DIR__.'/.runtime/erp-entry']);
        (new Process(['/usr/bin/python3', '-IB', __DIR__.'/erp_fixture.py']))->mustRun();
        $url = self::ROOT.'/workbench/bulk';
        $dashboard = self::ROOT.'/integration/dashboard?org=104';
        $this->get($url)->assertNotFound();
        $this->get($dashboard)->assertNotFound();
        $this->actingAs($this->admin);
        $this->postJson(self::ROOT.'/setup', ['operation' => 'unit', 'unit_id' => 104, 'org_id' => 104, 'sbu' => 'CORPORATE'])->assertRedirect();
        $this->get($dashboard)->assertOk()->assertSee('10000.55')->assertSee('REJECTED')->assertSee('CORPORATE-OU')->assertSee('--setup');
        $setupFile = config('devInvoice.storage').'/erp-test/setup-summary.json';
        file_put_contents($setupFile, json_encode(['edition' => 'DEV_FIXTURE', 'captured' => '2026-12-30', 'mapped' => 0]));
        try {
            $this->get($dashboard)->assertOk()->assertSee('DEV_FIXTURE')->assertSee('Correct APPS synonyms')->assertSee('Oracle submission disabled');
        } finally {
            unlink($setupFile);
        }
        $this->get(self::ROOT.'/integration/dashboard?org=103')->assertOk()->assertDontSee('10000.55');
        $this->get($url.'/template')->assertOk()->assertDownload('DEV-AP-invoices.csv');
        $this->postJson(self::ROOT.'/batches', ['name' => 'UPLOAD', 'unit_id' => 104, 'currency' => 'INR', 'batch_date' => '2025-12-11', 'control_count' => 2, 'control_total' => '110.00'])->assertRedirect();
        $batch = DB::table('dev_inv_batches')->value('id');
        $this->get($url)->assertOk()->assertSee('UPLOAD');
        $send = function ($rows, $proof = null) use ($batch, $url) {
            $file = implode(',', BulkInvoices::CORE)."\n".implode("\n", $rows);

            return $this->post($url, ['operation' => $proof ? 'import' : 'preview', 'batch_id' => $batch, 'proof' => $proof, 'csv' => UploadedFile::fake()->createWithContent('invoices.csv', $file)], ['Accept' => 'application/json']);
        };
        $rows = [
            '45,250,AA,2025-12-11,2025-12-11,STANDARD,100,1,ITEM,Test,80,1,8253705,60,0,0,0',
            '45,250,AA,2025-12-11,2025-12-11,STANDARD,100,1,ITEM,Test,80,2,8253705,20,0,0,0',
            '45,250,AA,2025-12-11,2025-12-11,STANDARD,100,2,ITEM,Other,20,1,8253705,20,0,0,0',
            '45,250,BB,2025-12-11,2025-12-11,STANDARD,10,1,ITEM,Test,10,1,8253705,10,0,0,0'];
        $send([...$rows, $rows[0]])->assertUnprocessable();
        $bad = $rows;
        $bad[0] = str_replace(',8253705,', ',10,', $rows[0]);
        $send($bad)->assertOk()->assertJsonPath('proof', null)->assertJsonCount(1, 'errors');
        $bad = $rows;
        $bad[3] = str_replace(',10,', ',11,', $rows[3]);
        $send($bad)->assertOk()->assertJsonPath('proof', null);
        $preview = $send($rows)->assertOk()->assertJsonPath('total', '110.00')->assertJsonCount(0, 'errors')->assertJsonPath('rows.0.splits', 3);
        $proof = $preview->json('proof');
        $this->assertNotEmpty($proof);
        $send(str_replace('BB', 'CC', $rows), $proof)->assertUnprocessable();
        $this->assertDatabaseCount('dev_inv_invoices', 0);
        $send($rows, $proof)->assertOk()->assertJsonStructure(['redirect']);
        $this->assertDatabaseCount('dev_inv_invoices', 2);
        $this->assertDatabaseCount('dev_inv_batch_items', 2);
        $this->assertDatabaseCount('dev_inv_staging_headers', 0);
        $send($rows, $proof)->assertUnprocessable();
        $this->postJson(self::ROOT.'/batches/'.$batch.'/submit')->assertRedirect();
        $this->assertSame(2, DB::table('dev_inv_invoices')->where('status', 'PENDING_APPROVAL')->count());
        Http::assertNothingSent();
    }

    public function test_ou_test_entry_defaults_and_reapproval(): void
    {
        config(['devInvoice.storage' => __DIR__.'/.runtime/erp-entry']);
        (new Process(['/usr/bin/python3', '-IB', __DIR__.'/erp_fixture.py']))->mustRun();
        $this->actingAs($this->admin);
        $source = 'Addl. GM(WORKS) / HEAD (SBU-III)';
        foreach (['88888', '456'] as $code) {
            DB::table('job_sbu_mappings')->insert(['job_code' => $code, 'sbu_name' => $source]);
        }
        $this->postJson(self::ROOT.'/setup', ['operation' => 'unit', 'unit_id' => 3, 'org_id' => 103, 'sbu' => 'SBU-III', 'source' => $source])->assertRedirect();
        $this->postJson(self::ROOT.'/setup', ['operation' => 'unit', 'unit_id' => 104, 'org_id' => 104, 'sbu' => 'CORPORATE'])->assertRedirect();
        $this->assertSame(['88888'], TestMaster::jobs(103, 3)->pluck('code')->all());
        $this->get(self::ROOT.'/new?erp=104&unit_id=104&gl_date=2025-12-11')->assertOk()->assertSee('99999')
            ->assertSee('Required to save')->assertSee('What do I need to enter?')
            ->assertSee('required data-combination', false)->assertSee('data-org="104"', false)
            ->assertSee('Supporting documents · Optional');
        $this->get(self::ROOT.'/new?erp=103&unit_id=104')->assertNotFound();
        $this->getJson(self::ROOT.'?supplier_lookup=1&erp=104&unit_id=104&supplier=45')->assertOk()->assertJsonPath('0.liability', 10);
        $data = ['erp' => 104, 'unit_id' => 104, 'vendor_id' => 45, 'vendor_site_id' => 250, 'gl_date' => '2025-12-11'] + $this->data();
        $dist = array_combine(config('devInvoice.segments'), explode('-', '1-99999-0-3-2-1-10001-00000')) + ['amount' => '10.01', 'gst_rate_code' => '0', 'hsn_code' => '0', 'sac_code' => '0'];
        $data['lines'] = [['description' => 'TEST item', 'type' => 'ITEM', 'manual_amount' => '10.01', 'allocation' => 'AMOUNT', 'distributions' => [$dist]]];
        foreach (['erp' => 103, 'vendor_site_id' => 2, 'liability_gl' => '33', 'terms_id' => '55', 'gl_date' => '2026-01-01', 'lines.0.distributions.0.project' => '71160'] as $key => $value) {
            $bad = $data;
            data_set($bad, $key, $value);
            $this->postJson(self::ROOT.'/workbench/validate', $bad)->assertUnprocessable();
        }
        $this->postJson(self::ROOT.'/save', $data)->assertRedirect();
        $row = DB::table('dev_inv_invoices')->first();
        $this->assertSame('10', json_decode($row->header)->liability_gl);
        $this->assertSame('IMMEDIATE', json_decode($row->header)->terms_name);
        $this->assertSame('10000', json_decode($row->header)->terms_id);
        $this->get(self::ROOT.'/'.$row->ref)->assertOk()->assertSee('Submission disabled')
            ->assertSee('Approval ledger · VERIFIED')->assertSee('Tax, payment and system details')
            ->assertSee('Liability CCID')->assertSee('IMMEDIATE')->assertSee('TEST item');
        $oracle = ['origin' => 'AP', 'ref' => $row->ref, 'id' => 71, 'number' => 'AB-1', 'org' => 104, 'vendor' => 45, 'site' => 250, 'currency' => 'INR', 'amount' => '10.01', 'date' => '2025-06-01', 'liability' => 10, 'state' => 'FOUND'];
        $path = config('devInvoice.storage').'/erp-test/104/'.$row->ref.'.json';
        $report = ['org' => 104, 'ref' => $row->ref, 'rows' => [$oracle]];
        try {
            file_put_contents($path, json_encode($report));
            $this->get(self::ROOT.'/'.$row->ref)->assertSee('Previous reference mapping retired')->assertDontSee('TEST AP header matched');
            file_put_contents($path, json_encode(['mapping' => 'REFERENCE_KEY5'] + $report));
            $this->get(self::ROOT.'/'.$row->ref)->assertSee('TEST AP header matched');
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $compare = fn ($rows) => TestStatus::compare(json_decode($row->header), $row->ref, $rows);
        $this->assertStringContainsString('matched', $compare([$oracle]));
        $this->assertStringContainsString('Mismatch in liability_gl', $compare([['liability' => 11] + $oracle]));
        $this->assertStringContainsString('Ambiguous', $compare([$oracle, $oracle]));
        $this->assertStringContainsString('mismatch', $compare([['amount' => '10.01000000001'] + $oracle]));
        $this->assertStringContainsString('Mismatch', $compare([['org' => 103] + $oracle]));
        $this->assertStringContainsString('Rejected', $compare([['origin' => 'INTERFACE', 'state' => 'REJECTED'] + $oracle]));
        $this->act($row->ref, 'SUBMIT')->assertRedirect();
        foreach (['REVIEWER', 'FINANCE_CHECKER', 'FINAL_APPROVER'] as $role) {
            $this->act($row->ref, 'APPROVE', $role)->assertRedirect();
        }
        $this->act($row->ref, 'STAGE')->assertRedirect();
        Http::assertNothingSent();
    }

    public function test_erp_integration_page_is_private_and_test_only(): void
    {
        $path = self::ROOT.'/integration';
        $this->get($path)->assertNotFound();
        $this->actingAs($this->admin)->get($path)->assertOk()->assertSee('Waiting for the first supplier refresh')->assertSee('CDBDEV')->assertSee('refresh_test.sh');
        config(['devInvoice.mode' => 'LIVE_EBS']);
        $this->get($path)->assertNotFound();
    }

    public function test_test_accounting_is_scoped_and_balances_signed_splits(): void
    {
        $path = self::ROOT.'/integration/accounting';
        $this->get($path)->assertNotFound();
        $this->actingAs($this->admin)->get($path)->assertOk()->assertSee('First accounting refresh required');
        foreach (Chart::UNITS as $org => $label) {
            $this->get($path.'?org='.$org)->assertOk()->assertSee($label.' '.$org);
            $this->get(self::ROOT.'/integration?org='.$org)->assertOk()->assertSee($label.' '.$org);
        }
        $this->get($path.'?org=999')->assertNotFound();
        $input = ['org' => 105, 'supplier' => '87701', 'site' => 352204, 'unit' => 1, 'date' => '2025-12-11', 'amount' => '65715.00', 'lines' => [['amount' => '65715', 'splits' => []]]];
        $data = ['supplier' => ['active' => 'Y', 'vendor_id' => 45, 'hold' => 'N'], 'sites' => [['site_id' => 352204, 'active' => 'Y', 'pay' => 'Y', 'vendor_id' => 45]], 'calendar' => ['open' => true]];
        $jobs = ['71160' => [['unit_id' => 1]]];
        foreach (array_combine(array_keys(Chart::ITEM_ACCOUNTS), ['56700', '10206', '-1134', '-57']) as $id => $amount) {
            $data['accounts'][] = ['ccid' => $id, 'valid' => true, 'segments' => Chart::ITEM_ACCOUNTS[$id][0], 'job' => '71160'];
            $input['lines'][0]['splits'][] = ['ccid' => $id, 'amount' => $amount];
        }
        $service = TestAccounting::class;
        $this->assertSame([], $service::validate($data, $input, $jobs));
        $this->assertCount(4, $service::validate($data, $input, ['71160' => [['unit_id' => 2]]]));
        $this->assertCount(4, $service::validate($data, $input, ['71160' => [['unit_id' => 1], ['unit_id' => 2]]]));
        $input['lines'][0]['splits'][0]['amount'] = '56700.01';
        $this->assertCount(1, $service::validate($data, $input, $jobs));
        $this->post($path, $input)->assertOk()->assertSee('Select a date with a matching open');
        $this->assertDatabaseCount('dev_inv_invoices', 0);
    }

    public function test_erp_test_instance_supplier_pilot(): void
    {
        $this->actingAs($this->admin);
        DB::table('dev_inv_operating_units')->where('id', 1)->update(['org_id' => 105]);
        $path = getenv('ERP_PILOT_CSV');
        if ($path) {
            $stream = fopen($path, 'rb');
            $result = ErpTestPilot::run($stream);
            fclose($stream);
            fwrite(STDOUT, json_encode($result).PHP_EOL);
        } else {
            $columns = 'DB_UNIQUE_NAME,CONTAINER_NAME,SERVICE_NAME,VENDOR_ID,VENDOR_NUM,VENDOR_NAME,SUPPLIER_ACTIVE,ORG_ID,VENDOR_SITE_ID,VENDOR_SITE_CODE,ADDRESS,CITY,STATE,PIN,PAY_SITE,SITE_ACTIVE,EXPECTED_ROWS';
            $row = 'CDBDEV,DEV,dev,45,87701,Fixture,Y,105,250,MAIN,Road,,,,Y,Y,2';
            $second = str_replace(['250,MAIN', 'Y,Y,2'], ['251,EAST', 'Y,N,2'], $row);
            $run = function ($body) use ($columns) {
                $stream = fopen('php://memory', 'w+');
                fwrite($stream, $columns.PHP_EOL.$body);
                rewind($stream);

                return ErpTestPilot::run($stream);
            };
            $this->assertSame(['sites' => 2, 'payable' => 1, 'eligible_sites' => [250 => 'MAIN']], $run($row.PHP_EOL.$second));
            foreach ([$row, $row.PHP_EOL.$row, $row.PHP_EOL.str_replace('CDBDEV', 'OTHER', $second), $row.PHP_EOL.str_replace(',DEV,', ',OTHER,', $second), $row.PHP_EOL.str_replace(',dev,', ',DEV,', $second)] as $bad) {
                try {
                    $run($bad);
                    $this->fail('Unexpected pilot acceptance.');
                } catch (\RuntimeException $error) {
                    $this->assertContains($error->getMessage(), ['Empty or incomplete TEST export.', 'Mixed headers or duplicate site.', 'Unexpected TEST source or CSV shape.']);
                }
            }
        }
        $this->assertDatabaseCount('dev_inv_sites', 0);
        $this->assertDatabaseCount('dev_inv_suppliers', 0);
        $this->assertDatabaseCount('dev_inv_ap_suppliers', 0);
        $this->assertDatabaseCount('dev_inv_ap_supplier_sites_all', 0);
    }

    private function setupNonMockApproversAndEnv(): array
    {
        config([
            'devInvoice.mode' => 'LIVE_EBS',
            'devInvoice.sandbox' => false,
            'devInvoice.otp' => true,
            'devInvoice.allowedOrgs' => [105],
            'devInvoice.responsibilities' => [
                105 => ['user_id' => 9001, 'resp_id' => 50123, 'resp_appl_id' => 200, 'resp_name' => 'AP_DEV_SITES'],
            ],
            'devInvoice.mappedFeatures' => [],
            'devInvoice.referenceVerified' => false,
            'devInvoice.formRulesVerified' => false,
            'devInvoice.periods.1001.0' => ['name' => 'DEC-25', 'start' => '2025-12-01', 'end' => '2025-12-31', 'AP' => 'O', 'GL' => 'O', 'adjustment' => 'N'],
            'devInvoice.approvers' => [
                'REVIEWER' => ['rev@example.org', 'checker@example.org'],
                'FINANCE_CHECKER' => ['rev@example.org', 'checker@example.org'],
                'FINAL_APPROVER' => ['final@example.org'],
            ],
        ]);
        $this->actingAs($this->admin);
        DB::table('dev_inv_operating_units')->where('id', 1)->update(['org_id' => 105, 'mock' => 0]);
        DB::table('dev_inv_job_sources')->where('unit_id', 1)->update(['org_id' => 105]);
        DB::table('dev_inv_vendors')->where('id', 1)->update(['org_id' => 105, 'mock' => 0]);
        DB::table('dev_inv_vendor_sites')->where('id', 1)->update(['org_id' => 105, 'mock' => 0]);
        DB::table('dev_inv_gl_combinations')->where('id', 1)->update(['org_id' => 105, 'mock' => 0]);
        $approvers = [];
        foreach (['rev' => 'rev@example.org', 'checker' => 'checker@example.org', 'final' => 'final@example.org'] as $k => $email) {
            $id = DB::table('users')->insertGetId(['name' => strtoupper($k), 'email' => $email, 'is_active' => 1, 'role' => 'VIEWER']);
            DB::table('dev_inv_members')->insert(['unit_id' => 1, 'user_id' => $id, 'email' => $email, 'assigned_at' => now('UTC')]);
            $approvers[$k] = User::findOrFail($id);
        }
        config(['devInvoice.team' => true]);

        return $approvers;
    }

    private function nonMockData(array $overrides = []): array
    {
        return $overrides + [
            'invoice_num' => 'DEV-REAL-1',
            'invoice_date' => '2025-12-11',
            'gl_date' => '2025-12-11',
            'currency' => 'INR',
            'invoice_type' => 'STANDARD',
            'po_match_type' => 'NON_PO',
            'vendor_id' => 1,
            'vendor_site_id' => 1,
            'unit_id' => 1,
            'amount' => '100.00',
            'cgst' => 0,
            'sgst' => 0,
            'igst' => 0,
            'lines' => [[
                'description' => 'Synthetic DEV item',
                'type' => 'ITEM',
                'manual_amount' => '100.00',
                'allocation' => 'PERCENT',
                'distributions' => [[
                    'percentage' => '100',
                    'company' => '1',
                    'project' => '100',
                    'account' => '5010',
                    'job_sub_code' => '0',
                    'zone' => '1',
                    'division' => '2',
                    'account_control' => '20',
                    'future' => '00000',
                    'gst_rate_code' => '0',
                    'hsn_code' => '0',
                    'sac_code' => '0',
                ]],
            ]],
        ];
    }

    private function approveRealSteps(string $ref, array $approvers): void
    {
        foreach ([['REVIEWER', $approvers['rev']], ['FINANCE_CHECKER', $approvers['checker']], ['FINAL_APPROVER', $approvers['final']]] as [$role, $user]) {
            $i = DB::table('dev_inv_invoices')->where('ref', $ref)->first();
            $binding = hash('sha256', Ledger::json([$ref, (int) $i->step, $user->email, hash('sha256', Ledger::json(Ledger::snapshot($i))), $i->tip, 'APPROVE']));
            app()->instance(ApprovalVerificationProvider::class, new MockOtp($binding, time() + 300));
            $this->actingAs($user)->postJson(self::ROOT."/$ref/action", [
                'version' => $i->version,
                'event' => 'APPROVE',
                'challenge' => 'test-id',
                'code' => '038271',
            ])->assertRedirect();
        }
    }

    public function test_live_ebs_controls_block_unverified_and_unsupported_transactions(): void
    {
        $approvers = $this->setupNonMockApproversAndEnv();
        $this->actingAs($this->admin);
        // Setup rejects demo org_id=1 outside MOCK.
        $this->postJson(self::ROOT.'/setup', ['operation' => 'unit', 'unit_id' => 9, 'org_id' => 1, 'sbu' => 'DEMO_OU'])->assertUnprocessable();
        $this->postJson(self::ROOT.'/save', $this->nonMockData(['invoice_num' => 'DEV-REAL-1']))->assertRedirect();
        $ref = DB::table('dev_inv_invoices')->value('ref');
        $this->act($ref, 'SUBMIT')->assertRedirect();

        // NoOtpDevProvider and same-approver double approval are forbidden outside MOCK.
        app()->instance(ApprovalVerificationProvider::class, new NoOtpDevProvider);
        $i = DB::table('dev_inv_invoices')->where('ref', $ref)->first();
        $this->actingAs($approvers['rev'])->postJson(self::ROOT."/$ref/action", ['version' => $i->version, 'event' => 'APPROVE'])->assertForbidden();

        // Approve step 1 cleanly, then assert same reviewer cannot approve step 2.
        $binding1 = hash('sha256', Ledger::json([$ref, 1, $approvers['rev']->email, hash('sha256', Ledger::json(Ledger::snapshot($i))), $i->tip, 'APPROVE']));
        app()->instance(ApprovalVerificationProvider::class, new MockOtp($binding1, time() + 300));
        $this->actingAs($approvers['rev'])->postJson(self::ROOT."/$ref/action", ['version' => $i->version, 'event' => 'APPROVE', 'challenge' => 'test-id', 'code' => '038271'])->assertRedirect();
        $i = DB::table('dev_inv_invoices')->where('ref', $ref)->first();
        $binding2Same = hash('sha256', Ledger::json([$ref, 2, $approvers['rev']->email, hash('sha256', Ledger::json(Ledger::snapshot($i))), $i->tip, 'APPROVE']));
        app()->instance(ApprovalVerificationProvider::class, new MockOtp($binding2Same, time() + 300));
        $this->actingAs($approvers['rev'])->postJson(self::ROOT."/$ref/action", ['version' => $i->version, 'event' => 'APPROVE', 'challenge' => 'test-id', 'code' => '038271'])->assertForbidden();

        // Complete steps 2 and 3 with distinct approvers.
        foreach ([['FINANCE_CHECKER', $approvers['checker']], ['FINAL_APPROVER', $approvers['final']]] as [$_, $user]) {
            $i = DB::table('dev_inv_invoices')->where('ref', $ref)->first();
            $binding = hash('sha256', Ledger::json([$ref, (int) $i->step, $user->email, hash('sha256', Ledger::json(Ledger::snapshot($i))), $i->tip, 'APPROVE']));
            app()->instance(ApprovalVerificationProvider::class, new MockOtp($binding, time() + 300));
            $this->actingAs($user)->postJson(self::ROOT."/$ref/action", ['version' => $i->version, 'event' => 'APPROVE', 'challenge' => 'test-id', 'code' => '038271'])->assertRedirect();
        }

        // Default flags keep LIVE_EBS blocked when referenceVerified/formRulesVerified/allowedOrgs/responsibilities are closed.
        $this->actingAs($this->admin);
        $this->act($ref, 'STAGE')->assertStatus(409);
        config(['devInvoice.referenceVerified' => true]);
        $this->act($ref, 'STAGE')->assertStatus(409);
        config(['devInvoice.formRulesVerified' => true, 'devInvoice.allowedOrgs' => []]);
        $this->act($ref, 'STAGE')->assertStatus(409);
        config(['devInvoice.allowedOrgs' => [105], 'devInvoice.responsibilities' => []]);
        $this->act($ref, 'STAGE')->assertStatus(409);
        $this->assertDatabaseCount('dev_inv_staging_headers', 0);

        // Configure gateway and complete clean STAGE -> PUSH -> SYNC, verifying reconciliation mismatch fails closed.
        config([
            'devInvoice.responsibilities' => [105 => ['user_id' => 9001, 'resp_id' => 50123, 'resp_appl_id' => 200, 'resp_name' => 'AP_DEV_SITES']],
            'devInvoice.endpoint' => 'https://gateway.invalid/invoice',
            'devInvoice.token' => 'fixture-only',
        ]);
        Http::fakeSequence('gateway.invalid/*')
            ->push(['ref' => $ref, 'interface_status' => 'PENDING'])
            ->push(['ref' => $ref, 'interface_status' => 'PUSHED_TO_EBS_INTF', 'group_id' => '7001', 'ebs_request_id' => '8001'])
            ->push(['ref' => $ref, 'interface_status' => 'IMPORTED', 'ebs_invoice_id' => '9001', 'amount' => '101.00'])
            ->push(['ref' => $ref, 'interface_status' => 'IMPORTED', 'ebs_invoice_id' => '9001', 'group_id' => '7001', 'ebs_request_id' => '8001', 'org_id' => 105, 'vendor_id' => 1, 'vendor_site_id' => 1, 'invoice_num' => 'DEV-REAL-1', 'currency' => 'INR', 'amount' => '100.00']);
        $this->act($ref, 'STAGE')->assertRedirect();
        $this->act($ref, 'PUSH')->assertRedirect();
        $this->act($ref, 'SYNC')->assertStatus(502);
        $this->act($ref, 'SYNC')->assertRedirect();
        $this->assertDatabaseHas('dev_inv_staging_headers', ['web_invoice_ref_id' => $ref, 'interface_status' => 'IMPORTED', 'ebs_invoice_id' => '9001']);

        // Unsupported transactions remain blocked outside MOCK.
        $base = $this->nonMockData();
        $unsupportedCases = [
            ['invoice_num' => 'UNSUP-PO', 'po_match_type' => 'PO_2WAY', 'po_number' => 'PO-1'],
            ['invoice_num' => 'UNSUP-PREPAY', 'invoice_type' => 'PREPAYMENT'],
            ['invoice_num' => 'UNSUP-USD', 'currency' => 'USD', 'exchange_rate' => '85.5', 'rate_type' => 'Corporate', 'rate_date' => '2025-12-11'],
            ['invoice_num' => 'UNSUP-STAT', 'attribute_category' => 'India VAT', 'gstin' => '19ABCDE1234F1Z5', 'recipient_gstin' => '19ABCDE1234F1Z6', 'itc_eligible' => 'Y', 'place_of_supply' => 'WB', 'reverse_charge' => 'N', 'supply_type' => 'B2B'],
            ['invoice_num' => 'UNSUP-TDS', 'tds_applicable' => 'Y', 'tds_section' => '194C', 'tds_base' => '100.00', 'tds_rate' => '2', 'tds_amount' => '2.00'],
            ['invoice_num' => 'UNSUP-ASSET', 'lines' => [array_replace_recursive($base['lines'][0], ['distributions' => [0 => ['assets_tracking_flag' => 'Y']]])]],
            ['invoice_num' => 'UNSUP-PA', 'lines' => [array_replace_recursive($base['lines'][0], ['distributions' => [0 => ['project_number' => 'P1']]])]],
            ['invoice_num' => 'UNSUP-SPLIT', 'lines' => [[
                'description' => 'Split',
                'type' => 'ITEM',
                'manual_amount' => '100.00',
                'allocation' => 'AMOUNT',
                'distributions' => [
                    ['amount' => '60.00', 'gst_rate_code' => '0', 'hsn_code' => '0', 'sac_code' => '0'] + array_combine(config('devInvoice.segments'), explode('-', '1-100-0-1-2-20-5010-00000')),
                    ['amount' => '40.00', 'gst_rate_code' => '0', 'hsn_code' => '0', 'sac_code' => '0'] + array_combine(config('devInvoice.segments'), explode('-', '1-100-0-1-2-20-5010-00000')),
                ],
            ]]],
        ];
        foreach ($unsupportedCases as $case) {
            $this->postJson(self::ROOT.'/save', $case + $base)->assertRedirect();
            $badRef = DB::table('dev_inv_invoices')->where('invoice_num', $case['invoice_num'])->value('ref');
            $this->act($badRef, 'SUBMIT')->assertRedirect();
            $this->approveRealSteps($badRef, $approvers);
            $this->actingAs($this->admin)->act($badRef, 'STAGE')->assertStatus(409);
            $this->assertDatabaseMissing('dev_inv_staging_headers', ['web_invoice_ref_id' => $badRef]);
        }
        Http::assertSentCount(4);
    }

    public function test_uncertain_gateway_outcome_and_rejected_ebs_block_retry(): void
    {
        $approvers = $this->setupNonMockApproversAndEnv();
        config([
            'devInvoice.referenceVerified' => true,
            'devInvoice.formRulesVerified' => true,
            'devInvoice.endpoint' => 'https://gateway.invalid/invoice',
            'devInvoice.token' => 'fixture-only',
        ]);
        $this->actingAs($this->admin)->postJson(self::ROOT.'/save', $this->nonMockData(['invoice_num' => 'DEV-UNK-1']))->assertRedirect();
        $ref1 = DB::table('dev_inv_invoices')->where('invoice_num', 'DEV-UNK-1')->value('ref');
        $this->act($ref1, 'SUBMIT')->assertRedirect();
        $this->approveRealSteps($ref1, $approvers);

        $this->actingAs($this->admin)->postJson(self::ROOT.'/save', $this->nonMockData(['invoice_num' => 'DEV-REJ-1']))->assertRedirect();
        $ref2 = DB::table('dev_inv_invoices')->where('invoice_num', 'DEV-REJ-1')->value('ref');
        $this->act($ref2, 'SUBMIT')->assertRedirect();
        $this->approveRealSteps($ref2, $approvers);

        Http::fake([
            'gateway.invalid/*' => function ($req) use ($ref1, $ref2) {
                $data = $req->data();
                $r = data_get($data, 'stage.web_invoice_ref_id');
                $op = $data['operation'] ?? null;
                if ($r === $ref1) {
                    return $op === 'STAGE'
                        ? Http::response(['ref' => $ref1, 'interface_status' => 'PENDING'])
                        : Http::response([], 503);
                }

                return match ($op) {
                    'STAGE' => Http::response(['ref' => $ref2, 'interface_status' => 'PENDING']),
                    'PUSH' => Http::response(['ref' => $ref2, 'interface_status' => 'PUSHED_TO_EBS_INTF', 'group_id' => '7002', 'ebs_request_id' => '8002']),
                    'SYNC' => Http::response(['ref' => $ref2, 'interface_status' => 'REJECTED_EBS', 'error_message' => 'INVALID_ACCOUNT']),
                };
            },
        ]);
        $this->actingAs($this->admin)->act($ref1, 'STAGE')->assertRedirect();
        $this->act($ref1, 'PUSH')->assertStatus(503);
        $this->assertDatabaseHas('dev_inv_invoices', ['ref' => $ref1, 'status' => 'EBS_ERROR']);
        $this->assertDatabaseHas('dev_inv_staging_headers', ['web_invoice_ref_id' => $ref1, 'interface_status' => 'UNKNOWN']);
        $this->assertDatabaseHas('dev_inv_sync_attempts', ['ref' => $ref1, 'operation' => 'PUSH_UNKNOWN']);
        $this->assertSame('VERIFIED', Ledger::verifyInvoiceChain($ref1)['status']);
        $this->assertSame('EBS_OUTCOME_UNKNOWN', Ledger::blocks($ref1)->last()->action);
        $this->act($ref1, 'RETRY')->assertStatus(409);
        $this->get(self::ROOT."/$ref1")->assertOk()->assertSee('Automatic retry is disabled')->assertDontSee('Retry handoff');

        // Rejected EBS rows in non-MOCK mode must also fail closed on RETRY.
        $this->actingAs($this->admin);
        foreach (['STAGE', 'PUSH', 'SYNC'] as $op) {
            $this->act($ref2, $op)->assertRedirect();
        }
        $this->assertDatabaseHas('dev_inv_staging_headers', ['web_invoice_ref_id' => $ref2, 'interface_status' => 'REJECTED_EBS']);
        $this->act($ref2, 'RETRY')->assertStatus(409);
        $this->get(self::ROOT."/$ref2")->assertOk()->assertSee('Automatic retry is disabled')->assertDontSee('Retry handoff');
    }

    public function test_manual_and_csv_parity_signed_totals_stale_data_and_duplicates(): void
    {
        config(['devInvoice.storage' => __DIR__.'/.runtime/erp-entry']);
        (new Process(['/usr/bin/python3', '-IB', __DIR__.'/erp_fixture.py']))->mustRun();
        $this->actingAs($this->admin);
        $this->postJson(self::ROOT.'/setup', ['operation' => 'unit', 'unit_id' => 104, 'org_id' => 104, 'sbu' => 'CORPORATE'])->assertRedirect();
        $url = self::ROOT.'/workbench/bulk';
        $this->postJson(self::ROOT.'/batches', ['name' => 'MIXED-SIGN', 'unit_id' => 104, 'currency' => 'INR', 'batch_date' => '2025-12-11', 'control_count' => 2, 'control_total' => '0.00'])->assertRedirect();
        $batch = DB::table('dev_inv_batches')->value('id');

        $sendCsv = function (array $cols, array $rows, ?string $proof = null) use ($batch, $url) {
            $body = implode(',', $cols)."\n".implode("\n", $rows);

            return $this->post($url, ['operation' => $proof ? 'import' : 'preview', 'batch_id' => $batch, 'proof' => $proof, 'csv' => UploadedFile::fake()->createWithContent('parity.csv', $body)], ['Accept' => 'application/json']);
        };

        // Parity columns including India VAT, TDS, liability_gl, terms_id and distribution_supplier.
        $cols = [...BulkInvoices::CORE, 'po_match_type', 'liability_gl', 'terms_id', 'attribute_category', 'gstin', 'recipient_gstin', 'place_of_supply', 'supply_type', 'itc_eligible', 'reverse_charge', 'tds_applicable', 'tds_section', 'tds_base', 'tds_rate', 'tds_amount', 'distribution_supplier'];
        // Reject unmapped PO_2WAY and stale liability_gl in CSV just like manual entry.
        $poRow = '45,250,CSV-1,2025-12-11,2025-12-11,STANDARD,100.00,1,ITEM,Goods,100.00,1,8253705,100.00,0,0,0,PO_2WAY,10,10000,,,,,,,,,,,,,';
        $crRow = '45,250,CSV-CR,2025-12-11,2025-12-11,CREDIT,-100.00,1,ITEM,Return,-100.00,1,8253705,-100.00,0,0,0,NON_PO,10,10000,,,,,,,,,,,,,';
        $sendCsv($cols, [$poRow, $crRow])->assertOk()->assertJsonPath('proof', null)->assertSee('Bulk CSV supports NON_PO invoices only.');
        $staleRow = str_replace(',PO_2WAY,10,', ',NON_PO,999,', $poRow);
        $sendCsv($cols, [$staleRow, $crRow])->assertOk()->assertJsonPath('proof', null)->assertSee('TEST supplier, defaults or period changed.');
        // Reject conflicting duplicate invoice numbers within the same CSV.
        $dupRow1 = str_replace(',PO_2WAY,', ',NON_PO,', $poRow);
        $dupRow2 = str_replace(',100.00,1,ITEM,', ',200.00,1,ITEM,', $dupRow1);
        $sendCsv($cols, [$dupRow1, $dupRow2])->assertUnprocessable();

        // Positive STANDARD + negative CREDIT canceling to signed control_total 0.00 with statutory parity.
        $stdRow = '45,250,CSV-STD,2025-12-11,2025-12-11,STANDARD,100.00,1,ITEM,Goods,100.00,1,8253705,100.00,0,0,0,NON_PO,10,10000,India VAT,19ABCDE1234F1Z5,19ABCDE1234F1Z6,WB,B2B,Yes,No,Y,194C,100.00,2,2.00,SUP-45';
        $preview = $sendCsv($cols, [$stdRow, $crRow])->assertOk()->assertJsonCount(0, 'errors')->assertJsonPath('total', '0.00');
        $proof = $preview->json('proof');
        $this->assertNotEmpty($proof);
        $sendCsv($cols, [$stdRow, $crRow], $proof)->assertOk()->assertJsonStructure(['redirect']);

        // Compare CSV voucher snapshot shape and manual voucher snapshot parity for identical fields.
        $csvHeader = json_decode(DB::table('dev_inv_invoices')->where('invoice_num', 'CSV-STD')->value('header'), true);
        $this->assertSame(['Y', 'N', '98.00', '10', '10000'], [$csvHeader['itc_eligible'], $csvHeader['reverse_charge'], $csvHeader['net_payable'], $csvHeader['liability_gl'], $csvHeader['terms_id']]);
        $csvDist = Ledger::rows('invoice_lines', DB::table('dev_inv_invoices')->where('invoice_num', 'CSV-STD')->value('ref'))[0]['distributions'][0];
        $this->assertSame('SUP-45', $csvDist['distribution_supplier']);

        // Manual entry rejects duplicate CSV-STD case-insensitively and accepts MAN-STD with matching fields.
        $manual = [
            'erp' => 104, 'unit_id' => 104, 'vendor_id' => 45, 'vendor_site_id' => 250, 'invoice_num' => ' csv-std ',
            'invoice_date' => '2025-12-11', 'gl_date' => '2025-12-11', 'currency' => 'INR', 'invoice_type' => 'STANDARD', 'po_match_type' => 'NON_PO',
            'amount' => '100.00', 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'liability_gl' => '10', 'terms_id' => '10000',
            'attribute_category' => 'India VAT', 'gstin' => '19ABCDE1234F1Z5', 'recipient_gstin' => '19ABCDE1234F1Z6',
            'place_of_supply' => 'WB', 'supply_type' => 'B2B', 'itc_eligible' => 'Yes', 'reverse_charge' => 'No',
            'tds_applicable' => 'Y', 'tds_section' => '194C', 'tds_base' => '100.00', 'tds_rate' => '2', 'tds_amount' => '2.00',
            'lines' => [[
                'description' => 'Goods', 'type' => 'ITEM', 'manual_amount' => '100.00', 'allocation' => 'AMOUNT',
                'distributions' => [[
                    'amount' => '100.00', 'gst_rate_code' => '0', 'hsn_code' => '0', 'sac_code' => '0', 'distribution_supplier' => 'SUP-45',
                ] + array_combine(config('devInvoice.segments'), explode('-', '1-99999-0-3-2-1-10001-00000'))],
            ]],
        ];
        $this->postJson(self::ROOT.'/save', $manual)->assertUnprocessable();
        $manual['invoice_num'] = 'MAN-STD';
        $this->postJson(self::ROOT.'/save', $manual)->assertRedirect();
        $manHeader = json_decode(DB::table('dev_inv_invoices')->where('invoice_num', 'MAN-STD')->value('header'), true);
        $this->assertSame(
            [$csvHeader['net_payable'], $csvHeader['itc_eligible'], $csvHeader['reverse_charge'], $csvHeader['liability_gl'], $csvHeader['terms_id']],
            [$manHeader['net_payable'], $manHeader['itc_eligible'], $manHeader['reverse_charge'], $manHeader['liability_gl'], $manHeader['terms_id']]
        );
    }
}
