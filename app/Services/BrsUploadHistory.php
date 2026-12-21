<?php

namespace App\Services;

use App\Models\BankAccountMapping;
use App\Models\BankStatement;
use App\Models\DirectBrsSession;
use App\Models\ErpCashBook;
use App\Models\User;

final class BrsUploadHistory
{
    private const PROTECTED = ['REVIEW', 'APPROVED', 'EXPORTED_TO_ORACLE', 'POSTED'];

    public function __construct(private BrsApprovalEvidence $evidence, private DirectBrsPeriod $period) {}

    /** A repeat upload can resume work only if it would reconcile precisely the same inputs. */
    public function resume(User $user, array $data, string $erpHash, string $stmtHash, ?string $account): ?DirectBrsSession
    {
        if (! $user->hasAccess('reconciliation.view') || ! isset($data['payment_side'], $data['date_tolerance'])) {
            return null;
        }
        $runs = DirectBrsSession::visible($user)
            ->where('date_tolerance', $data['date_tolerance'])
            ->whereHas('cashBook', fn ($q) => $q->visible($user)->where('file_hash', $erpHash)->where('payment_side', $data['payment_side']))
            ->whereHas('statement', fn ($q) => $q->visible($user)->where('file_hash', $stmtHash)
                ->where('bank_type', $data['bank_type'])->where('status', '<>', 'superseded'))
            ->orderByRaw("CASE WHEN close_status IN ('APPROVED','EXPORTED_TO_ORACLE','POSTED') THEN 0 WHEN close_status = 'REVIEW' THEN 1 ELSE 2 END")
            ->latest('id')->with(['cashBook', 'statement'])->lazy(20);

        foreach ($runs as $run) {
            $book = $run->cashBook;
            $statement = $run->statement;
            if ($account && ! DirectBrsPaymentBridge::accountNumbersMatch($data['bank_type'], $account, $statement->account_number)) {
                continue;
            }
            $mapping = BankAccountMapping::findForBook($book);
            if (! $mapping || $mapping->bank_type !== $statement->bank_type ||
                ! DirectBrsPaymentBridge::accountNumbersMatch($mapping->bank_type, $mapping->account_number, $statement->account_number)) {
                continue;
            }
            $from = $data['period_from'] ?? null;
            $to = $data['period_to'] ?? null;
            if (! $from || ! $to) {
                $range = $this->period->prepare($book, $statement, $book->entries()->orderBy('source_row')->get(),
                    $statement->lines()->orderBy('source_row')->get(), $from, $to);
                [$from, $to] = [$range['from'], $range['to']];
            }
            if (($run->summary['period_from'] ?? null) !== $from || ($run->summary['period_to'] ?? null) !== $to) {
                continue;
            }
            if (hash_equals($run->summary['approval_state_hash'] ?? '', $this->evidence->states($run))
                && hash_equals($run->summary['approval_source_hash'] ?? '', $this->evidence->sources($book, $statement))) {
                return $run;
            }

            return null;
        }

        return null;
    }

    public function preview(User $user, array $data, array $parsed, string $erpHash, string $stmtHash): array
    {
        $run = $this->resume($user, $data, $erpHash, $stmtHash, $parsed['account_number']);
        if ($run) {
            $status = BrsReviewPack::closed($run) ? 'Approved' : ($run->close_status === 'REVIEW' ? 'Pending approval' : 'In progress');

            return ['message' => "Both files and settings match run #{$run->id} · {$status}. Your saved work is available.",
                'url' => route('brs.show', $run, false)];
        }
        $accounts = DirectBrsPaymentBridge::accountNumbersForBank($data['bank_type'], $parsed['account_number']);
        $statements = BankStatement::visible($user)->where('bank_type', $data['bank_type'])
            ->whereIn('account_number', $accounts)->where('status', '<>', 'superseded');
        $books = ErpCashBook::visible($user)->where('bank_type', $data['bank_type'])->whereIn('account_number', $accounts);
        $messages = [];
        if (! (clone $statements)->where('file_hash', $stmtHash)->exists() && $user->hasAccess('reconciliation.view')) {
            $previous = (clone $statements)->whereDate('date_from', $parsed['date_from'])
                ->whereDate('date_to', $parsed['date_to'])->latest('id')->first();
            if ($previous) {
                $protected = DirectBrsSession::visible($user)->where('bank_statement_id', $previous->id)
                    ->whereIn('close_status', self::PROTECTED)->latest('id')->first();
                if ($protected) {
                    $status = BrsReviewPack::closed($protected) ? 'already approved' : 'under review';

                    return ['message' => "The statement for these dates differs from run #{$protected->id}, which is {$status}. The original is protected. Review it with Finance before replacing it.",
                        'protected' => true, 'url' => route('brs.show', $protected, false)];
                }
            }
        }
        foreach (['ERP book' => [$books, $erpHash], 'Bank statement' => [$statements, $stmtHash]] as $label => [$query, $hash]) {
            if ((clone $query)->where('file_hash', $hash)->exists()) {
                $messages[] = "$label already uploaded.";
            } elseif ($query->whereDate('date_from', '<=', $parsed['date_to'])->whereDate('date_to', '>=', $parsed['date_from'])->exists()) {
                $messages[] = "$label differs from a saved file covering some or all of these dates.";
            }
        }

        return ['message' => implode(' ', $messages), 'url' => null];
    }

    public function checkReplacement(int $statementId): void
    {
        $protected = DirectBrsSession::where('bank_statement_id', $statementId)
            ->whereIn('close_status', self::PROTECTED)
            ->lockForUpdate()->first();
        if ($protected) {
            throw new \RuntimeException('This statement is under review or already approved. The original is unchanged. Open the bank dashboard to review the period with Finance.');
        }
    }
}
