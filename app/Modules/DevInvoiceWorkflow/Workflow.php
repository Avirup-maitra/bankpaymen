<?php

namespace App\Modules\DevInvoiceWorkflow;

use App\Modules\DevInvoiceWorkflow\Integration\GatewayUncertainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class Workflow
{
    public static function replace($table, $ref, $rows): void
    {
        $query = DB::table('dev_inv_'.$table)->where('ref', $ref);
        $query->delete();
        foreach ($rows as $index => $row) {
            $data = ['ref' => $ref, 'position' => $index + 1];
            if ($table === 'invoice_lines') {
                $data['amount'] = $row['amount'];
                unset($row['amount']);
            }
            unset($row['position']);
            $data['data'] = Ledger::json($row);
            $query->insert($data);
        }
    }

    private function lock($ref, $r)
    {
        $i = Scope::invoices()->where('ref', $ref)->lockForUpdate()->firstOrFail();
        abort_unless((string) $r->input('version') === (string) $i->version, 409, 'Stale invoice. Refresh.');
        abort_unless($i->mode === config('devInvoice.mode'), 409, 'Integration mode changed.');
        $check = Ledger::verifyInvoiceChain($ref);
        abort_unless($check['status'] === 'VERIFIED', 409, Ledger::json($check));

        return $i;
    }

    public function bulk($request, $batch, $unit, array $input): ?array
    {
        abort_unless(Scope::admin() && config('devInvoice.mode') === 'MOCK', 404);
        // Revalidate the whole file before the first write. Never hold batch locks during snapshot reads.
        $report = BulkInvoices::validateFile($request, $batch, $unit);
        $scope = Ledger::json([(array) $batch, Scope::email(), hash_file('sha256', $request->file('csv')->getRealPath()), array_column($report['ready'], 1)]);
        $proof = hash_hmac('sha256', $scope, config('app.key'));
        if ($input['operation'] === 'preview' || $report['errors']) {
            return ['errors' => $report['errors'], 'rows' => $report['results'], 'total' => $report['total'], 'proof' => $report['errors'] ? null : $proof];
        }
        Entry::check(hash_equals($proof, $input['proof'] ?? ''), 'Preview the same file and batch again. Data may have changed.');
        DB::transaction(function () use ($batch, $report) {
            $locked = Scope::batches()->where('id', $batch->id)->lockForUpdate()->firstOrFail();
            Entry::check((array) $locked === (array) $batch && ! DB::table('dev_inv_batch_items')->where('batch_id', $batch->id)->exists(), 'Batch changed. Nothing imported.');
            foreach ($report['ready'] as [$r,$digest,$header,$lines]) {
                $this->persist($r, null, $header, $lines);
            }
        });

        return null;
    }

    public function save($r, ?string $ref): string
    {
        [$h,$lines] = Entry::validate($r);

        return $this->persist($r, $ref, $h, $lines);
    }

    private function persist($r, ?string $ref, array $h, array $lines): string
    {
        try {
            return DB::transaction(function () use ($r, $ref, $h, $lines) {
                $actor = $r->user('web');
                $new = $ref === null;
                $batch = null;
                if (! empty($h['batch_id'])) {
                    $batch = Scope::batches()->where('id', $h['batch_id'])->lockForUpdate()->firstOrFail();
                    abort_unless($batch->maker === Scope::email(), 403);
                    Entry::check($batch->unit_id == $h['unit_id'] && $batch->currency === $h['currency'], 'Batch SBU or currency mismatch.');
                    if ($new) {
                        Entry::check(! $batch->submitted_at && DB::table('dev_inv_batch_items')->where('batch_id', $batch->id)->count() < $batch->control_count, 'Batch closed or full.');
                    }
                    $h['batch_name'] = $batch->name;
                } else {
                    Entry::check(Scope::admin(), 'Select an open batch.');
                }
                $i = $new ? (object) ['ref' => 'INVREQ-'.now()->format('Ymd').'-'.strtoupper(bin2hex(random_bytes(8))), 'maker' => Scope::email(), 'status' => 'DRAFT', 'step' => 0, 'sandbox' => 0, 'version' => -1, 'tip' => Ledger::GENESIS, 'mode' => config('devInvoice.mode')] : $this->lock($ref, $r);
                abort_unless(in_array($i->status, ['DRAFT', 'RETURNED']) && $i->maker === strtolower(trim($actor->email)), 409);
                if (! $new) {
                    $prior = json_decode($i->header);
                    Entry::check(($prior->erp ?? null) == ($h['erp'] ?? null), 'Cannot switch the master source of an existing voucher.');
                    Entry::check(($prior->batch_id ?? null) == ($h['batch_id'] ?? null) && $prior->unit_id == $h['unit_id'], 'Cannot change batch or SBU.');
                    if ($batch?->submitted_at) {
                        Entry::check(bccomp($i->amount, $h['amount'], 2) === 0, 'A submitted batch correction must retain its control amount.');
                    }
                }
                $i->header = Ledger::json($h);
                foreach (['vendor_id', 'org_id', 'sbu', 'invoice_num', 'invoice_date', 'amount'] as $key) {
                    $i->$key = $h[$key];
                }
                $i->fy = (int) substr($i->invoice_date, 0, 4) - ((int) substr($i->invoice_date, 5, 2) < 4 ? 1 : 0);
                if ($new) {
                    DB::table('dev_inv_invoices')->insert((array) $i);
                    if ($batch) {
                        DB::table('dev_inv_batch_items')->insert(['ref' => $i->ref, 'batch_id' => $batch->id]);
                    }
                } else {
                    DB::table('dev_inv_invoices')->where('ref', $ref)->update((array) $i);
                }
                if (isset($lines[0]['distributions'])) {
                    Distributions::store($i->ref, $lines);
                }
                self::replace('invoice_lines', $i->ref, $lines);
                $files = DB::table('dev_inv_attachments')->where('ref', $i->ref);
                $position = $files->count();
                foreach ($r->file('uploads', []) as $file) {
                    $files->insert(['ref' => $i->ref, 'position' => ++$position, 'data' => Entry::store($file, $i->ref)]);
                }
                Ledger::append($i, $actor, $new ? 'CREATED' : 'EDITED', 'MAKER', 0, '', (new NoOtpDevProvider)->verify('', null, null));

                return $i->ref;
            });
        } catch (UniqueConstraintViolationException $e) {
            Entry::check(false, 'Duplicate invoice for this vendor, operating unit and fiscal year.');
        }
    }

    private function validateLookups($i): void
    {
        $h = json_decode($i->header);
        $lines = Ledger::rows('invoice_lines', $i->ref);
        if (isset($h->erp)) {
            $header = (array) $h;
            [$accounts,$periods] = TestMaster::resolve($header, $lines, true);
        } else {
            Entry::check(Entry::lookup('operating_units')->where(['id' => $h->unit_id, 'org_id' => $h->org_id, 'label' => $h->sbu])->exists()
            && SupplierMaster::available('vendors')->where(['id' => $h->vendor_id, 'org_id' => $h->org_id, 'label' => $h->vendors])->exists()
            && SupplierMaster::available('vendor_sites')->where(['id' => $h->vendor_site_id, 'org_id' => $h->org_id, 'vendor_id' => $h->vendor_id, 'label' => $h->vendor_sites])->exists(), 'Supplier or operating unit changed. Edit the draft.');
            $site = SupplierMaster::available('vendor_sites')->where('id', $h->vendor_site_id)->where('org_id', $h->org_id)->firstOrFail();
            foreach (['gstin', 'pan', 'address', 'city', 'pin', 'state'] as $field) {
                Entry::check(! $site->$field || ($h->$field ?? null) === $site->$field, 'Supplier details changed. Refresh the draft.');
            }
            $accounts = Distributions::accounts($h->org_id, $h->unit_id);
        }
        foreach ($lines as $line) {
            foreach ($line['distributions'] ?? [$line] as $distribution) {
                if (isset($h->erp)) {
                    Entry::check($distribution['period_snapshot'] === $periods[$distribution['gl_date']], 'TEST period changed.');
                }
                $account = Distributions::account($distribution, $accounts, 'Line '.$line['position']);
                Entry::check($account['ccid'] == $distribution['ccid'], 'Accounting combination changed.');
            }
        }
    }

    private function route($i): void
    {
        $h = json_decode($i->header);
        $amount = ltrim((string) $i->amount, '-');
        $matches = DB::table('dev_inv_approval_matrix')->where(['sbu_code' => $i->sbu, 'invoice_type' => $h->invoice_type, 'po_match_type' => $h->po_match_type])->where('min_amount', '<=', $amount)->where('max_amount', '>=', $amount)->get();
        Entry::check($matches->count() === 1, 'Exactly one approval matrix is required.');
        $roles = json_decode($matches->first()->roles, true);
        Entry::check(is_array($roles) && array_is_list($roles) && end($roles) === 'FINAL_APPROVER' && count(array_unique($roles)) === count($roles) && ! array_diff($roles, ['REVIEWER', 'FINANCE_CHECKER', 'FINAL_APPROVER']), 'Invalid approval route.');
        self::replace('approval_steps', $i->ref, array_map(fn ($role) => ['role' => $role], $roles));
    }

    public function action($r, $ref, bool $batchSubmit = false): void
    {
        $v = $r->validate(['event' => 'required|in:SUBMIT,APPROVE,RETURN,REJECT,STAGE,PUSH,SYNC,RETRY', 'comments' => 'required_if:event,RETURN,REJECT|nullable|string|max:1000', 'role' => 'nullable|string', 'simulate' => 'nullable|boolean', 'reject_mock' => 'nullable|boolean']);
        $uncertain = null;
        DB::transaction(function () use ($r, $ref, $v, $batchSubmit, &$uncertain) {
            $i = $this->lock($ref, $r);
            $actor = $r->user('web');
            $step = $i->step;
            $role = 'MAKER';
            $otp = (new NoOtpDevProvider)->verify('', null, null);
            $event = $v['event'];
            if ($event === 'SUBMIT') {
                abort_unless($i->maker === Scope::email(), 403);
                abort_unless(in_array($i->status, ['DRAFT', 'RETURNED']), 409);
                Entry::check($batchSubmit || $i->status === 'RETURNED' || empty(json_decode($i->header)->batch_id), 'Submit the entire batch from Batches.');
                $this->validateLookups($i);
                $this->route($i);
                $event = $i->status === 'DRAFT' ? 'SUBMITTED' : 'RESUBMITTED';
                $i->status = 'PENDING_APPROVAL';
                $i->step = 1;
            } elseif (in_array($event, ['APPROVE', 'RETURN', 'REJECT'])) {
                abort_unless($i->status === 'PENDING_APPROVAL', 409);
                $steps = Ledger::rows('approval_steps', $ref);
                $role = $steps[$step - 1]['role'];
                $simulate = $r->boolean('simulate');
                $email = strtolower(trim($actor->email));
                $nonMock = $i->mode !== 'MOCK';
                if ($simulate) {
                    abort_unless(Scope::admin() && config('devInvoice.sandbox') === true && $i->mode === 'MOCK' && ($v['role'] ?? null) === $role, 403, 'Simulation disabled or role mismatch.');
                    $i->sandbox = 1;
                } else {
                    // Real assignments are closed by default. The development identity cannot approve its own work.
                    abort_unless(! $i->sandbox && $email !== $i->maker && in_array($email, config("devInvoice.approvers.$role", []), true), 403, 'Segregation of duties or role violation.');
                    if ($nonMock) {
                        abort_if($event === 'APPROVE' && Ledger::blocks($ref)->where('action', 'APPROVED')->contains('actor_email', $email), 403, 'Segregation of duties requires distinct approvers per step.');
                        abort_unless(config('devInvoice.otp') === true, 403, 'Real approval verification is required outside MOCK.');
                    }
                }
                $binding = hash('sha256', Ledger::json([$ref, (int) $step, $email, hash('sha256', Ledger::json(Ledger::snapshot($i))), $i->tip, $event]));
                $provider = app(ApprovalVerificationProvider::class);
                abort_if($nonMock && $provider instanceof NoOtpDevProvider, 403, 'NoOtpDevProvider cannot be used outside MOCK.');
                $otp = $provider->verify($binding, $r->attributes->get('dev_inv_challenge'), $r->attributes->get('dev_inv_code'));
                if (! config('devInvoice.otp')) {
                    abort_unless($i->mode === 'MOCK' && $otp['otp_verification_status'] === 'SKIPPED_PHASE1' && $otp['otp_mode'] === 'NONE_PHASE1', 403);
                } else {
                    abort_unless($otp['otp_verification_status'] === 'VERIFIED' && $otp['otp_challenge_id'] && $otp['otp_verified_at'] && in_array($otp['otp_mode'], ['EMAIL_OTP', 'SMS_OTP', 'TOTP']), 403);
                }
                $event = ['APPROVE' => 'APPROVED', 'RETURN' => 'RETURNED', 'REJECT' => 'REJECTED'][$event];
                if ($event === 'APPROVED') {
                    $this->validateLookups($i);
                }
                if ($event === 'APPROVED' && $step < count($steps)) {
                    $i->step++;
                } else {
                    $i->status = $event;
                    $i->step = 0;
                }
            } else {
                abort_unless(Scope::admin(), 403);
                $role = 'INTEGRATION';
                if ($event === 'STAGE') {
                    $this->validateLookups($i);
                }
                $staging = app(Staging::class);
                try {
                    $event = $staging->run($i, $event, $r->boolean('reject_mock'));
                } catch (GatewayUncertainException $e) {
                    if (! in_array($event, ['STAGE', 'PUSH', 'RETRY'], true)) {
                        throw $e;
                    }
                    $uncertain = $e;
                    $event = $staging->recordUncertain($i, $event, $e->getMessage());
                }
            }
            Ledger::append($i, $actor, $event, $role, $step, $v['comments'] ?? '', $otp);
        });
        if ($uncertain) {
            throw $uncertain;
        }
    }
}
