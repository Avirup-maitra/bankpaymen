<?php

namespace App\Services;

use App\Models\BankTransaction;
use Illuminate\Support\Facades\DB;

final class PaymentSettlementIndex
{
    /** Keep the correction identity intact. Only independently proven siblings
     * in a single response file may coexist under that identity. */
    private function verified($rows): bool
    {
        if ($rows->count() < 2) {
            return false;
        }
        $seen = [];
        foreach ($rows as $row) {
            if ($row->outcome !== 'paid' || BankStatementParser::paise($row->amount) <= 0
                || ! in_array($row->file_bank, ['ICICI', 'SBI'], true)
                || PaymentHistory::identity($row, $row->file_bank) !== $row->payment_identity) {
                return false;
            }
            $utrs = [];
            foreach (StatementReferences::paymentLookups($row) as $ref) {
                if ($ref['type'] === 'UTR' && $ref['field'] === 'utr_bank_remarks') {
                    $utrs[preg_replace('/^UTR(?=\d+$)/', '', $ref['value'])] = true;
                }
            }
            // SBI's PAYMENT UTR NUMBER column maps to payment_ref_no.
            // Numeric internal transfer references are not proof of a separate UTR.
            if ($row->file_bank === 'SBI') {
                $utr = strtoupper(trim((string) $row->payment_ref_no));
                if (! preg_match('/^SBIN(?:[1-9][0-9]{11}|R[0-9]{17})$/D', $utr)) {
                    return false;
                }
                $utrs[$utr] = true;
            }
            if (count($utrs) !== 1) {
                return false;
            }
            foreach (['utr' => array_key_first($utrs), 'invoice' => $row->invoice_id, 'ref' => $row->payment_ref_no] as $kind => $value) {
                $key = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $value));
                if (strlen($key) < ($kind === 'utr' ? 10 : 4) || ! preg_match('/[1-9]/', $key) || isset($seen[$kind][$key])) {
                    return false;
                }
                $seen[$kind][$key] = true;
            }
        }

        return true;
    }

    public function scan(?int $fileId, bool $apply): array
    {
        $stats = ['groups' => 0, 'verified' => 0, 'rows' => 0, 'changes' => 0];
        $groups = BankTransaction::query()->whereNotNull('payment_identity')
            ->when($fileId !== null, fn ($q) => $q->where('bank_file_id', $fileId))
            ->select(['bank_file_id', 'payment_identity'])
            ->groupBy('bank_file_id', 'payment_identity')
            ->havingRaw('count(*) > 1 OR MAX(distinct_settlement) = 1')->get();
        foreach ($groups->chunk(150) as $chunk) {
            DB::transaction(function () use ($chunk, $apply, &$stats) {
                $rows = BankTransaction::query()->whereIn('payment_identity', $chunk->pluck('payment_identity'))
                    ->whereIn('bank_file_id', $chunk->pluck('bank_file_id'))
                    ->select(['id', 'bank_file_id', 'payment_identity', 'transaction_id', 'debit_account_no',
                        'beneficiary_account_no', 'transaction_date', 'amount', 'payment_ref_no', 'invoice_id',
                        'customer_ref_no', 'instrument_no', 'utr_bank_remarks', 'distinct_settlement'])
                    ->selectSub(DB::table('bank_files')->select('bank_type')->whereColumn('bank_files.id', 'bank_transactions.bank_file_id'), 'file_bank')
                    ->selectRaw(PaymentReport::outcomeSql().' as outcome')
                    ->when($apply, fn ($q) => $q->lockForUpdate())
                    ->get()->groupBy(fn ($row) => $row->bank_file_id.':'.$row->payment_identity);
                $changes = [[], []];
                foreach ($chunk as $group) {
                    $members = $rows->get($group->bank_file_id.':'.$group->payment_identity);
                    if (! $members) {
                        continue;
                    }
                    $stats['groups']++;
                    $verified = $this->verified($members);
                    if ($verified) {
                        $stats['verified']++;
                        $stats['rows'] += $members->count();
                    }
                    foreach ($members as $member) {
                        if ((bool) $member->distinct_settlement !== $verified) {
                            $changes[(int) $verified][] = $member->id;
                            $stats['changes']++;
                        }
                    }
                }
                if ($apply) {
                    foreach ($changes as $flag => $ids) {
                        foreach (array_chunk($ids, 500) as $batch) {
                            DB::table('bank_transactions')->whereIn('id', $batch)->update(['distinct_settlement' => $flag]);
                        }
                    }
                }
            });
        }

        return $stats;
    }
}
