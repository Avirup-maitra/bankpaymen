<?php

namespace Tests\Feature;

use App\Models\BankFile;
use App\Models\BankTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function record(User $owner, string $bank, array $attributes = []): BankTransaction
    {
        $file = BankFile::create(['original_filename' => 'test', 'stored_path' => 'test', 'source_type' => 'MANUAL', 'bank_type' => $bank, 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32)), 'created_by' => $owner->id]);

        return BankTransaction::create(array_merge(['bank_file_id' => $file->id, 'row_number' => 1, 'amount' => '100.25', 'import_status' => 'OK', 'bank_status' => 'Paid', 'transaction_date' => '2026-10-01 00:00:00', 'liquidation_date' => '2026-10-02 12:00:00', 'beneficiary_name' => 'Vendor A', 'debit_account_no' => '000123'], $attributes));
    }

    private function filters(array $extra = []): array
    {
        return array_merge(['date_from' => '2026-10-02', 'date_to' => '2026-10-02', 'date_basis' => 'payment'], $extra);
    }

    public function test_chart_json_is_valid_and_demo_records_are_separate(): void
    {
        $user = User::factory()->create();
        $this->record($user, 'ICICI');
        $demo = $this->record($user, 'SBI', ['amount' => 999999]);
        $demo->file->update(['source_type' => 'DEMO']);
        $response = $this->actingAs($user)->get('/dashboard?'.http_build_query($this->filters()))->assertOk();
        $this->assertSame(1, $response->viewData('totals')['paid']['count']);
        preg_match('/id="payment-report-data">(.*?)<\/script>/s', $response->getContent(), $matches);
        $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertEquals(100.25, $data['daily'][0]['amount']);
        $charts = collect($data['advancedCharts'])->keyBy('id');
        $this->assertEquals([100.25], $charts['cumulativePayments']['datasets'][0]['data']);
        $this->assertEquals([100.25], $charts['averagePayment']['datasets'][0]['data']);
        $this->get('/dashboard?'.http_build_query($this->filters(['data_source'=>'demo'])))->assertViewHas('demoCount', 1);
    }

    public function test_all_charts_use_the_same_outcomes_dates_and_visible_records(): void
    {
        $user = User::factory()->create();
        $this->record($user, 'ICICI');
        $this->record($user, 'SBI', ['bank_status' => ' success ', 'amount' => '200.50']);
        $this->record($user, 'SBI', ['bank_status' => 'FAILED', 'reject_reason' => 'Account invalid']);
        $this->record($user, 'ICICI', ['bank_status' => 'Pending', 'import_status' => 'REJECTED']);
        $this->record($user, 'ICICI', ['import_status' => 'REJECTED']);
        $this->record($user, 'SBI', ['bank_status' => 'UNMAPPED']);
        $this->record(User::factory()->create(), 'ICICI', ['amount' => 99999]);
        $this->record($user, 'ICICI', ['liquidation_date' => '2026-10-03 00:00:00']);
        $this->record($user, 'ICICI')->delete();
        $response = $this->actingAs($user)->get('/dashboard?'.http_build_query($this->filters()))->assertOk();
        $response->assertViewHas('count', 6)->assertViewHas('rate', 33.3);
        $totals = $response->viewData('totals');
        $this->assertSame(2, $totals['paid']['count']);
        $this->assertEquals(300.75, $totals['paid']['amount']);
        foreach (['pending', 'rejected', 'invalid', 'unknown'] as $key) {
            $this->assertSame(1, $totals[$key]['count']);
        }
        $this->assertEquals(300.75, $response->viewData('daily')[0]['amount']);
        $this->assertEquals(300.75, array_sum(array_column($response->viewData('banks'), 'amount')));
        $this->assertEquals(300.75, $response->viewData('vendors')->sum('amount'));
        $this->assertSame('Account invalid', $response->viewData('reasons')->first()->reason);
    }

    public function test_drilldown_and_csv_match_bank_account_beneficiary_and_outcome(): void
    {
        $user = User::factory()->create();
        $wanted = $this->record($user, 'SBI', ['bank_status' => 'SUCCESS', 'payment_ref_no' => 'MATCH-ME']);
        $this->record($user, 'ICICI', ['payment_ref_no' => 'OTHER-BANK']);
        $this->record($user, 'SBI', ['beneficiary_name' => 'Other Vendor', 'payment_ref_no' => 'OTHER-VENDOR']);
        $this->record($user, 'SBI', ['debit_account_no' => '999', 'payment_ref_no' => 'OTHER-ACCOUNT']);
        $filters = $this->filters(['bank_type' => 'SBI', 'debit_account' => '000123', 'beneficiary' => 'Vendor A', 'outcome' => 'paid']);
        $response = $this->actingAs($user)->get('/transactions?'.http_build_query($filters))->assertOk();
        $this->assertSame([$wanted->id], $response->viewData('transactions')->pluck('id')->all());
        $csv = $this->get('/transactions/export?'.http_build_query($filters))->assertOk()->streamedContent();
        $this->assertStringContainsString('MATCH-ME', $csv);
        foreach (['OTHER-BANK', 'OTHER-VENDOR', 'OTHER-ACCOUNT'] as $ref) {
            $this->assertStringNotContainsString($ref, $csv);
        }
        $this->assertCount(2, array_filter(explode("\n", trim($csv))));
    }

    public function test_payment_date_fallback_previous_period_and_undated_records(): void
    {
        $user = User::factory()->create();
        $this->record($user, 'SBI', ['liquidation_date' => null, 'transaction_date' => '2026-10-02 23:59:59']);
        $this->record($user, 'SBI', ['liquidation_date' => null, 'transaction_date' => '2026-10-01 12:00:00', 'amount' => '50.00']);
        $this->record($user, 'SBI', ['liquidation_date' => null, 'transaction_date' => null]);
        $response = $this->actingAs($user)->get('/dashboard?'.http_build_query($this->filters()))->assertOk();
        $response->assertViewHas('count', 1)->assertViewHas('undatedCount', 1);
        $this->assertEquals(50, $response->viewData('previous')['paid']['amount']);
        $response = $this->get('/dashboard?'.http_build_query($this->filters(['date_basis' => 'transaction'])))->assertOk();
        $response->assertViewHas('count', 1);
    }

    public function test_invalid_filters_and_long_ranges_are_rejected_and_empty_view_renders(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get('/dashboard?date_from=2025-01-01&date_to=2026-10-02')->assertSessionHasErrors('date_from');
        $this->get('/dashboard?date_from=2026-10-03&date_to=2026-10-02')->assertSessionHasErrors('date_to');
        $this->get('/dashboard?date_basis=arbitrary')->assertSessionHasErrors('date_basis');
        $this->get('/transactions?date_to=2026-10-02')->assertOk();
        $this->get('/dashboard?'.http_build_query($this->filters()))->assertOk()->assertSee('No payment responses in this view')->assertViewHas('rate', null);
    }

    public function test_rejection_reason_drilldown_is_exact_and_owner_scoped(): void
    {
        $user = User::factory()->create();
        $wanted = $this->record($user, 'SBI', ['bank_status' => 'FAILED', 'reject_reason' => 'Account invalid']);
        $this->record($user, 'SBI', ['bank_status' => 'FAILED', 'reject_reason' => 'Different reason']);
        $this->record(User::factory()->create(), 'SBI', ['bank_status' => 'FAILED', 'reject_reason' => 'Account invalid']);
        $response = $this->actingAs($user)->get('/transactions?'.http_build_query($this->filters(['outcome' => 'rejected', 'rejection_reason' => 'Account invalid'])))->assertOk();
        $this->assertSame([$wanted->id], $response->viewData('transactions')->pluck('id')->all());
    }
}
