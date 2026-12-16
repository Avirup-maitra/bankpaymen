<?php

namespace Tests\Unit;

use App\Services\BrsAuditTrailService;
use PHPUnit\Framework\TestCase;

class BrsAuditTrailServiceTest extends TestCase
{
    public function test_summarizes_reconciliation_lifecycle_actions(): void
    {
        $this->assertSame(
            'Matched: 1,121 · Status: CRITICAL VARIANCE · Proof Diff: ₹51,58,26,534.50',
            BrsAuditTrailService::summarizeMetadata('direct_brs_reconciled', [
                'matched_count' => 1121,
                'status' => 'CRITICAL_VARIANCE',
                'proof_difference' => '515826534.50',
            ])
        );

        $this->assertSame(
            '2 ERP ↔ 1 Bank · ₹1,250.50 — Verified UTR / bank advice',
            BrsAuditTrailService::summarizeMetadata('direct_brs_manual_matched', [
                'erp_entry_ids' => [10, 11],
                'bank_line_ids' => [99],
                'net_amount' => '1250.50',
                'note' => 'Verified UTR / bank advice',
            ])
        );

        $this->assertSame(
            '3 group(s) (4 ERP ↔ 3 Bank) · ₹45,000.00 — Clearing-GL advice',
            BrsAuditTrailService::summarizeMetadata('direct_brs_manual_batch_matched', [
                'pair_count' => 3,
                'erp_count' => 4,
                'bank_count' => 3,
                'amount' => '45000.00',
                'note' => 'Clearing-GL advice',
            ])
        );

        $this->assertSame(
            '2 ERP ↔ 1 Bank undone — Re-pairing against split tranche',
            BrsAuditTrailService::summarizeMetadata('direct_brs_manual_unmatched', [
                'erp_count' => 2,
                'bank_ids' => [77],
                'note' => 'Re-pairing against split tranche',
            ])
        );

        $this->assertSame(
            'OPEN → APPROVED · Oracle Ref: CE-REQ-100 — Monthly sign-off',
            BrsAuditTrailService::summarizeMetadata('direct_brs_close_status_changed', [
                'from' => 'OPEN',
                'to' => 'APPROVED',
                'oracle_batch_ref' => 'CE-REQ-100',
                'note' => 'Monthly sign-off',
            ])
        );

        $this->assertSame(
            'Status: pending_bank — Escalated to branch',
            BrsAuditTrailService::summarizeMetadata('direct_brs_erp_resolved', [
                'resolution' => 'pending_bank',
                'note' => 'Escalated to branch',
            ])
        );

        $this->assertSame(
            'Status: booked_in_erp — Charge JV posted',
            BrsAuditTrailService::summarizeMetadata('direct_brs_stmt_resolved', [
                'resolution' => 'booked_in_erp',
                'note' => 'Charge JV posted',
            ])
        );

        $this->assertSame(
            'APR-26-ERP.xls (1,266 rows, debit column)',
            BrsAuditTrailService::summarizeMetadata('direct_brs_erp_imported', [
                'filename' => 'APR-26-ERP.xls',
                'rows' => 1266,
                'payment_side' => 'debit',
            ])
        );

        $this->assertSame(
            '1,499 rows · Replaced Statement #1',
            BrsAuditTrailService::summarizeMetadata('statement_imported', [
                'rows' => 1499,
                'supersedes_id' => 1,
            ])
        );

        $this->assertSame(
            'Replaced by corrected upload (replaced by upload)',
            BrsAuditTrailService::summarizeMetadata('statement_superseded', [
                'reason' => 'replaced_by_upload',
            ])
        );

        $this->assertSame(
            'Section: Non-Reconciled — Manual Action Required',
            BrsAuditTrailService::summarizeMetadata('direct_brs_exported', [
                'tab' => 'exceptions',
                'section' => 'Non-Reconciled — Manual Action Required',
            ])
        );

        $this->assertSame(
            'View: sheet (full itemized)',
            BrsAuditTrailService::summarizeMetadata('direct_brs_printed', [
                'tab' => 'sheet',
                'full' => true,
            ])
        );

        $this->assertSame(
            'Count: 4',
            BrsAuditTrailService::summarizeMetadata('direct_brs_bounces_raised', [
                'count' => 4,
            ])
        );
    }

    public function test_action_labels_cover_all_brs_actions(): void
    {
        $expected = [
            'direct_brs_erp_imported',
            'statement_imported',
            'statement_superseded',
            'direct_brs_reconciled',
            'direct_brs_manual_matched',
            'direct_brs_manual_batch_matched',
            'direct_brs_manual_unmatched',
            'direct_brs_review_approved',
            'direct_brs_review_bulk_approved',
            'direct_brs_erp_resolved',
            'direct_brs_stmt_resolved',
            'direct_brs_close_status_changed',
            'direct_brs_bounces_raised',
            'direct_brs_exported',
            'direct_brs_printed',
        ];

        foreach ($expected as $action) {
            $this->assertArrayHasKey($action, BrsAuditTrailService::ACTION_LABELS);
            $this->assertNotEmpty(BrsAuditTrailService::ACTION_LABELS[$action]['label']);
            $this->assertContains(BrsAuditTrailService::ACTION_LABELS[$action]['tone'], ['ok', 'warn', 'info']);
        }
    }
}
