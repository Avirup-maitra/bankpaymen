<?php

namespace App\Modules\DevInvoiceWorkflow;

use App\Modules\DevInvoiceWorkflow\Integration\MockEbsAdapter;
use App\Modules\DevInvoiceWorkflow\Integration\OracleEbsAdapter;
use Illuminate\Support\Facades\DB;

final class Staging
{
    /** Block unmapped transactions, split lines and statutory/PO/PA/FA fields outside MOCK. */
    public static function checkSupported(array $snapshot): void
    {
        $h = $snapshot['header'] ?? [];
        $mapped = config('devInvoice.mappedFeatures', []);
        if (! in_array('multi_distribution', $mapped, true)) {
            foreach ($snapshot['lines'] ?? [] as $line) {
                $count = count($line['distributions'] ?? []);
                abort_if($count > 1, 409, 'Multi-distribution Oracle mapping requires instance approval.');
                abort_if($count !== 1, 409, 'Unmapped distribution count requires instance approval.');
            }
        }
        abort_if(! in_array('po', $mapped, true) && (($h['po_match_type'] ?? 'NON_PO') !== 'NON_PO' || filled($h['po_number'] ?? null)), 409, 'PO matching is blocked outside MOCK.');
        abort_if(! in_array('prepayment', $mapped, true) && ($h['invoice_type'] ?? null) === 'PREPAYMENT', 409, 'Prepayment invoices are blocked outside MOCK.');
        abort_if(! in_array('foreign_currency', $mapped, true) && ($h['currency'] ?? '') !== 'INR', 409, 'Foreign currency invoices are blocked outside MOCK.');
        if (! in_array('header_extras', $mapped, true)) {
            foreach ([...Tax::AP, 'remarks', 'token'] as $field) {
                abort_if(filled($h[$field] ?? null), 409, "Unmapped header field $field is blocked outside MOCK.");
            }
        }
        $statutory = in_array('statutory', $mapped, true);
        if (! $statutory) {
            foreach (['cgst', 'sgst', 'igst', 'utgst', 'cess'] as $tax) {
                abort_if(bccomp((string) ($h[$tax] ?? '0'), '0', 2) !== 0, 409, 'GST header tax is blocked until India localization mapping is approved.');
            }
            foreach (['attribute_category', 'gstin', 'recipient_gstin', 'place_of_supply', 'supply_type', 'itc_eligible', 'reverse_charge', 'hsn_sac', 'irn', 'ack_no', 'tds_section', ...array_diff(Tax::GST, ['attribute_category', 'utgst', 'cess']), ...Tax::TDS] as $field) {
                abort_if(filled($h[$field] ?? null), 409, "Unmapped statutory field $field is blocked outside MOCK.");
            }
            abort_if(($h['tds_applicable'] ?? null) === 'Y', 409, 'TDS withholding is blocked until India localization mapping is approved.');
        }
        foreach ($snapshot['lines'] ?? [] as $line) {
            abort_if(! $statutory && ($line['type'] ?? null) === 'TAX', 409, 'TAX lines are blocked until India localization mapping is approved.');
            if (! in_array('po', $mapped, true)) {
                foreach (['po_number', 'po_line', 'po_shipment', 'receipt'] as $field) {
                    abort_if(filled($line[$field] ?? null), 409, "Unmapped line PO/receipt field $field is blocked outside MOCK.");
                }
            }
            if (! $statutory) {
                foreach (['wht', 'tax_classification', 'hsn_sac', 'tds_code', ...Tax::LINE] as $field) {
                    abort_if($field === 'wht' ? (($line['wht'] ?? null) === 'Y') : filled($line[$field] ?? null), 409, "Unmapped line statutory field $field is blocked outside MOCK.");
                }
            }
            foreach ($line['distributions'] ?? [] as $dist) {
                if (! in_array('po', $mapped, true)) {
                    abort_if(filled($dist['po_distribution_id'] ?? null), 409, 'Unmapped PO distribution ID is blocked outside MOCK.');
                }
                if (! in_array('assets', $mapped, true)) {
                    abort_if(($dist['assets_tracking_flag'] ?? null) === 'Y' || filled($dist['asset_book'] ?? null) || filled($dist['asset_category'] ?? null), 409, 'Asset tracking fields are blocked outside MOCK.');
                }
                if (! in_array('projects', $mapped, true)) {
                    foreach (['project_number', 'task_number', 'expenditure_type', 'expenditure_org', 'expenditure_date'] as $field) {
                        abort_if(filled($dist[$field] ?? null), 409, "Unmapped project field $field is blocked outside MOCK.");
                    }
                }
                if (! $statutory) {
                    foreach (['gst_rate_code', 'hsn_code', 'sac_code'] as $field) {
                        $val = $dist[$field] ?? null;
                        abort_if(filled($val) && $val !== '0', 409, "Unmapped distribution $field value is blocked outside MOCK.");
                    }
                    foreach (['distribution_supplier', 'tax_code', 'tds_code'] as $field) {
                        abort_if(filled($dist[$field] ?? null), 409, "Unmapped distribution field $field is blocked outside MOCK.");
                    }
                }
            }
        }
    }

    public function run($i, $op, $reject): string
    {
        $mock = $i->mode === 'MOCK';
        abort_unless($i->mode === config('devInvoice.mode'), 409, 'Integration mode changed.');
        abort_unless($mock || (! $i->sandbox && in_array($i->mode, ['STAGING_ONLY', 'LIVE_EBS'], true) && ! Ledger::blocks($i->ref)->contains('is_sandbox_simulation', 1)), 409);
        abort_if($i->mode === 'STAGING_ONLY' && $op !== 'STAGE', 409);
        if (! $mock) {
            abort_unless(preg_match('/^INVREQ-[0-9]{8}-[A-F0-9]{16}$/D', $i->ref) === 1, 409, 'Malformed web reference.');
            abort_unless(in_array((int) $i->org_id, [103, 104, 105], true) && in_array((int) $i->org_id, array_map('intval', config('devInvoice.allowedOrgs', [])), true), 409, 'Operating unit is not authorized for EBS handoff.');
            $resp = config('devInvoice.responsibilities.'.(int) $i->org_id);
            abort_unless(is_array($resp) && ! empty($resp['user_id']) && ! empty($resp['resp_id']) && ((int) ($resp['resp_appl_id'] ?? 0) === 200) && filled($resp['resp_name'] ?? null), 409, 'EBS responsibility allowlist missing for operating unit.');
            if ($i->mode === 'LIVE_EBS') {
                abort_unless(config('devInvoice.referenceVerified') === true, 409, 'TEST reference mapping unverified.');
                abort_unless(config('devInvoice.formRulesVerified') === true, 409, 'Standard invoice Forms validation mapping pending.');
            }
        }
        $expected = ['STAGE' => 'APPROVED', 'PUSH' => 'STAGED', 'SYNC' => 'PUSHED_TO_EBS', 'RETRY' => 'EBS_ERROR'];
        abort_unless($i->status === $expected[$op], 409);
        $query = DB::table('dev_inv_staging_headers')->where('web_invoice_ref_id', $i->ref);
        $time = now('UTC')->toDateTimeString();
        $snapshot = Ledger::snapshot($i);
        $steps = Ledger::rows('approval_steps', $i->ref);
        $blocks = Ledger::blocks($i->ref);
        $approved = $blocks->where('action', 'APPROVED')->last();
        abort_unless($approved && $approved->role_code === 'FINAL_APPROVER' && $approved->snapshot === Ledger::json($snapshot), 409);
        if (! $mock) {
            self::checkSupported($snapshot);
            abort_unless(config('devInvoice.otp') === true, 409, 'Real approval verification is required outside MOCK.');
            $approvalBlocks = $blocks->where('action', 'APPROVED')->where('block_index', '<=', $approved->block_index)->values();
            $stepCount = count($steps);
            abort_unless($stepCount > 0 && $approvalBlocks->count() >= $stepCount, 409, 'Incomplete approval evidence.');
            $recentApprovals = $approvalBlocks->slice(-$stepCount)->values();
            $approverEmails = [];
            foreach ($steps as $idx => $stepMeta) {
                $b = $recentApprovals->get($idx);
                abort_unless($b && (int) $b->step_no === ($idx + 1) && $b->role_code === $stepMeta['role'] && ! $b->is_sandbox_simulation && strtolower(trim($b->actor_email)) !== strtolower(trim($i->maker)) && $b->otp_verification_status === 'VERIFIED' && filled($b->otp_challenge_id) && filled($b->otp_verified_at) && in_array($b->otp_mode, ['EMAIL_OTP', 'SMS_OTP', 'TOTP'], true), 409, 'Verified multi-step approval evidence is required outside MOCK.');
                $approverEmails[] = strtolower(trim($b->actor_email));
            }
            abort_unless(count(array_unique($approverEmails)) === $stepCount, 409, 'Segregation of duties requires distinct approvers.');
        }
        if ($op === 'STAGE') {
            abort_if($query->exists(), 409, 'Reference already staged.');
            $query->insert(['web_invoice_ref_id' => $i->ref, 'interface_status' => 'PENDING', 'chain_tip_hash' => $i->tip, 'chain_verified_flag' => 'Y', 'payload' => $approved->snapshot, 'created_by' => Access::EMAIL, 'creation_date' => $time, 'last_updated_date' => $time]);
            Workflow::replace('staging_lines', $i->ref, $snapshot['lines']);
        }
        $stage = $query->lockForUpdate()->firstOrFail();
        if ($op === 'RETRY') {
            abort_if($stage->interface_status === 'UNKNOWN', 409, 'Uncertain gateway outcome cannot be retried without EBS reconciliation.');
            if (! $mock) {
                abort_if($stage->interface_status === 'REJECTED_EBS', 409, 'Rejected EBS interface rows require manual reconciliation before re-entry.');
                abort_if(! empty($stage->ebs_request_id), 409, 'Existing EBS request recorded. Reconcile request before retry.');
            }
        }
        abort_unless($stage->chain_tip_hash === $approved->current_hash && $stage->chain_verified_flag === 'Y' && $stage->payload === $approved->snapshot && Ledger::json(Ledger::rows('staging_lines', $i->ref)) === Ledger::json($snapshot['lines']), 409);
        $adapter = $mock ? new MockEbsAdapter : app(OracleEbsAdapter::class);
        $result = $adapter->send($op, $stage, $reject);
        $status = $result['interface_status'] ?? '';
        $valid = match ($op) {
            'STAGE' => ['PENDING'],'PUSH','RETRY' => ['PUSHED_TO_EBS_INTF', 'ERROR'],'SYNC' => ['IMPORTED', 'REJECTED_EBS', 'ERROR', 'PUSHED_TO_EBS_INTF']
        };
        abort_unless(in_array($status, $valid, true), 502);
        if ($op === 'SYNC' && $status === 'PUSHED_TO_EBS_INTF') {
            abort(409, 'Import still running.');
        }
        if ($status === 'IMPORTED') {
            abort_if(empty($result['ebs_invoice_id']), 502);
            if (! $mock) {
                abort_unless(ctype_digit((string) $result['ebs_invoice_id']) && bccomp((string) $result['ebs_invoice_id'], '0', 0) > 0, 502);
                abort_if(! empty($result['group_id']) && ! empty($stage->group_id) && (string) $result['group_id'] !== (string) $stage->group_id, 502);
                abort_if(! empty($result['ebs_request_id']) && ! empty($stage->ebs_request_id) && (string) $result['ebs_request_id'] !== (string) $stage->ebs_request_id, 502);
                $index = $snapshot['index'];
                $header = $snapshot['header'];
                foreach (['org_id' => $index['org_id'], 'vendor_id' => $index['vendor_id'], 'vendor_site_id' => $header['vendor_site_id'], 'invoice_num' => $index['invoice_num'], 'currency' => $header['currency'], 'liability_gl' => $header['liability_gl'] ?? null] as $k => $expectedVal) {
                    if (array_key_exists($k, $result) && $expectedVal !== null) {
                        abort_unless((string) $result[$k] === (string) $expectedVal, 502, "Oracle reconciliation mismatch in $k.");
                    }
                }
                if (array_key_exists('amount', $result)) {
                    abort_unless(preg_match('/^-?\d+(\.\d{1,2})?$/D', (string) $result['amount']) === 1 && bccomp((string) $result['amount'], (string) $index['amount'], 2) === 0, 502, 'Oracle reconciliation mismatch in amount.');
                }
            }
        }
        if ($status === 'PUSHED_TO_EBS_INTF') {
            abort_if(empty($result['group_id']) || empty($result['ebs_request_id']), 502);
            if (! $mock) {
                foreach (['group_id', 'ebs_request_id'] as $idKey) {
                    abort_unless(ctype_digit((string) $result[$idKey]) && bccomp((string) $result[$idKey], '0', 0) > 0, 502);
                }
            }
        }
        if (in_array($status, ['ERROR', 'REJECTED_EBS'], true)) {
            abort_if(empty($result['error_message']), 502);
        }
        $changes = array_intersect_key($result, array_flip(['interface_status', 'group_id', 'ebs_request_id', 'ebs_invoice_id', 'error_message']));
        $query->update($changes + ['last_updated_date' => $time, 'retry_count' => $stage->retry_count + (int) ($op === 'RETRY')]);
        DB::table('dev_inv_sync_attempts')->insert(['ref' => $i->ref, 'operation' => $op, 'result' => Ledger::json($changes), 'created_at' => $time]);
        [$i->status,$action] = match ($status) {
            'PENDING' => ['STAGED', 'STAGED_FOR_EBS'],'PUSHED_TO_EBS_INTF' => ['PUSHED_TO_EBS', 'PUSHED_TO_EBS'],'IMPORTED' => ['IMPORTED_IN_EBS', 'EBS_IMPORTED'],default => ['EBS_ERROR', 'EBS_FAILED']
        };

        return $action;
    }

    /** Durably persist an uncertain transport/5xx outcome so retries stay blocked until reconciled. */
    public function recordUncertain($i, string $op, string $message): string
    {
        $time = now('UTC')->toDateTimeString();
        $clean = mb_substr(trim($message) ?: 'Unknown gateway outcome. Reconcile by reference.', 0, 1000);
        DB::table('dev_inv_staging_headers')->where('web_invoice_ref_id', $i->ref)->update([
            'interface_status' => 'UNKNOWN',
            'error_message' => $clean,
            'last_updated_date' => $time,
        ]);
        DB::table('dev_inv_sync_attempts')->insert([
            'ref' => $i->ref,
            'operation' => $op.'_UNKNOWN',
            'result' => Ledger::json(['interface_status' => 'UNKNOWN', 'error_message' => $clean]),
            'created_at' => $time,
        ]);
        $i->status = 'EBS_ERROR';

        return 'EBS_OUTCOME_UNKNOWN';
    }
}
