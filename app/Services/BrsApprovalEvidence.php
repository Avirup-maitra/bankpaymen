<?php

namespace App\Services;

use App\Models\BankAccountMapping;
use App\Models\BankStatement;
use App\Models\DirectBrsSession;
use App\Models\ErpCashBook;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Approval binds the checker to the exact sources, response history and displayed allocation. */
class BrsApprovalEvidence
{
    public function sources(ErpCashBook $book, BankStatement $statement, bool $lock = false): string
    {
        $book = ErpCashBook::whereKey($book->id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        $statement = BankStatement::whereKey($statement->id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        $hash = hash_init('sha256');
        $registry = app(BrsPolicyRegistry::class);
        if ($registry->supports($statement->bank_type)) {
            $rule = $registry->resolve($statement->bank_type);
            hash_update($hash, $rule::class.hash_file('sha256', (new \ReflectionClass($rule))->getFileName()));
            hash_update($hash, (string) (int) config('bankfiles.'.strtolower($statement->bank_type).'_automatic_brs', true));
        }
        foreach ([DirectBrsReconciliationService::class, DirectBrsPeriod::class, DirectBrsPaymentBridge::class, StatementReferences::class,
            StatementTaxonomy::class, BankStatementParser::class, BankStatementOrder::class, \App\Support\Money::class, BrsResponseReferenceIndex::class, AutoBrsRuleEngine::class, BrsAmountTolerance::class, PaymentReport::class, PaymentHistory::class, BrsPolicyRegistry::class] as $class) {
            hash_update($hash, hash_file('sha256', (new \ReflectionClass($class))->getFileName()));
        }
        hash_update($hash, json_encode(['rounding_limit_paise' => BrsAmountTolerance::limit()], JSON_THROW_ON_ERROR));
        $mapping = BankAccountMapping::findForBook($book, $lock);
        foreach ([$book->only(['id', 'user_id', 'erp_bank_name', 'bank_type', 'account_number', 'payment_side', 'file_hash', 'date_from', 'date_to', 'opening_balance', 'closing_balance', 'controls']),
            $statement->only(['id', 'user_id', 'bank_type', 'account_number', 'file_hash', 'status', 'date_from', 'date_to', 'controls']),
            $mapping?->only(['id', 'user_id', 'bank_type', 'account_number'])] as $data) {
            hash_update($hash, json_encode($data, JSON_THROW_ON_ERROR));
        }
        $stmtOwner = \App\Models\User::find($statement->user_id);
        $shareH2hFiles = (bool) $stmtOwner?->canViewAllData();
        $h2hQuery = DB::table('bank_transactions as p')->join('bank_files as f', 'f.id', '=', 'p.bank_file_id')
            ->whereIn('p.debit_account_no', DirectBrsPaymentBridge::accountNumbersForBank($statement->bank_type, $statement->account_number))
            ->when(! $shareH2hFiles, fn ($q) => $q->where('f.created_by', $statement->user_id))
            ->where('f.bank_type', $statement->bank_type)
            ->select(['p.id', 'p.bank_file_id', 'p.debit_account_no', 'p.invoice_id', 'p.transaction_id', 'p.payment_ref_no', 'p.customer_ref_no',
                'p.instrument_no', 'p.utr_bank_remarks', 'p.beneficiary_account_no', 'p.beneficiary_name', 'p.amount', 'p.transaction_date', 'p.liquidation_date',
                'p.bank_status', 'p.import_status', 'p.payment_identity', 'p.deleted_at', 'f.source_type', 'f.file_hash', 'f.status']);
        $queries = [
            DB::table('erp_cash_book_entries')->where('erp_cash_book_id', $book->id)
                ->select(['id', 'source_row', 'entry_date', 'invoice_num', 'vendor_name', 'reference', 'references', 'description', 'bank_direction', 'amount']),
            DB::table('bank_statement_lines')->where('bank_statement_id', $statement->id)
                ->select(['id', 'source_row', 'statement_transaction_id', 'value_date', 'posted_at_text', 'narration', 'direction', 'amount', 'balance', 'references', 'identity_hash']),
            $h2hQuery,
        ];
        foreach ($queries as $i => $query) {
            if ($lock) {
                $query->lockForUpdate();
            }
            $query->chunkById(500, function ($rows) use ($hash) {
                foreach ($rows as $row) {
                    hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR)."\n");
                }
            }, $i === 2 ? 'p.id' : 'id', 'id');
        }
        return hash_final($hash);
    }

    public function states(DirectBrsSession $session): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([
            $session->only(['date_tolerance', 'matched_count', 'matched_amount', 'proof_difference', 'variance_amount', 'bank_closing_balance', 'erp_closing_balance']),
            array_intersect_key($session->summary ?? [], array_flip(['period_from', 'period_to', 'maker_id', 'unresolved_totals', 'opening_difference',
                'statement_breaks_total', 'adjusted_proof_difference', 'source_checks', 'siso_sweeps'])),
        ], JSON_THROW_ON_ERROR));
        foreach (['direct_brs_erp_states', 'direct_brs_line_states'] as $table) {
            DB::table($table)->where('direct_brs_session_id', $session->id)->orderBy('id')->chunkById(500, function ($rows) use ($hash) {
                foreach ($rows as $row) {
                    // Reviewer comments can change without changing the proposed accounting allocation.
                    unset($row->review_note, $row->resolution_status, $row->updated_at, $row->created_at);
                    hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR)."\n");
                }
            });
        }
        return hash_final($hash);
    }

    public function token(DirectBrsSession $session): string
    {
        return hash_hmac('sha256', $session->id.'|'.($session->summary['approval_state_hash'] ?? ''), config('app.key'));
    }

    public function assertCurrent(DirectBrsSession $session, User $actor, ?string $token): void
    {
        $actor->refresh();
        abort_unless($actor->is_active && $actor->hasAccess('reconciliation.approve')
            && ($actor->canViewAllData() || $actor->id === $session->user_id), 403);
        $summary = $session->summary ?? [];
        $autoModes = array_map(fn (string $bank): string => strtolower($bank).'_automatic', app(BrsPolicyRegistry::class)->supportedBanks());
        if (in_array($summary['matching_mode'] ?? '', $autoModes, true)) {
            throw ValidationException::withMessages(['approval' => 'This run finalizes qualifying transactions automatically. Resolve the remaining source exceptions and re-run.']);
        }
        if (($summary['engine_version'] ?? 0) < 4 || empty($summary['maker_id']) || empty($summary['approval_source_hash'])) {
            throw ValidationException::withMessages(['approval' => 'Re-run this historical session with the current safety checks before confirming it.']);
        }
        if ((int) $summary['maker_id'] === (int) $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Maker–Checker: a different authorized Finance user must confirm this run.']);
        }
        if (! $token || ! hash_equals($this->token($session), $token)
            || ! hash_equals($summary['approval_state_hash'] ?? '', $this->states($session))
            || ! hash_equals($summary['approval_source_hash'], $this->sources($session->cashBook, $session->statement, true))) {
            throw ValidationException::withMessages(['approval' => 'The source, H2H history, matching rules or reviewed selection changed. Re-run and review again; no approvals were saved.']);
        }
    }
}
