<?php

namespace App\Services;

use App\Models\BankTransaction;
use Illuminate\Support\Facades\DB;

/** Materialized exact lookup keys; never search UTR remarks using TEXT LIKE. */
class BrsResponseReferenceIndex
{
    public function sync(BankTransaction $payment): void
    {
        DB::transaction(function () use ($payment) {
            $payment = BankTransaction::whereKey($payment->id)->lockForUpdate()->first();
            if (! $payment) {
                return;
            }
            DB::table('bank_transaction_references')->where('bank_transaction_id', $payment->id)->delete();
            $rows = [];
            if (preg_match('/^[0-9]{5,30}$/D', (string) $payment->debit_account_no)) {
                foreach (array_keys(StatementReferences::paymentLookups($payment)) as $key) {
                    $rows[] = ['bank_transaction_id' => $payment->id, 'account_number' => $payment->debit_account_no, 'reference_key' => $key];
                }
            }
            if ($rows) {
                DB::table('bank_transaction_references')->insert($rows);
            }
            DB::table('bank_transactions')->where('id', $payment->id)->update(['brs_references_indexed_at' => now()]);
        });
    }

    public function pending(?string $account = null, ?int $fileId = null, bool $rebuild = false): int
    {
        $count = 0;
        BankTransaction::query()
            ->select([
                'id',
                'debit_account_no',
                'payment_ref_no',
                'customer_ref_no',
                'instrument_no',
                'utr_bank_remarks',
                'transaction_id',
            ])
            ->unless($rebuild, fn ($q) => $q->whereNull('brs_references_indexed_at'))
            ->when($account !== null, fn ($q) => $q->where('debit_account_no', $account))
            ->when($fileId !== null, fn ($q) => $q->where('bank_file_id', $fileId))
            ->chunkById(500, function ($rows) use (&$count) {
                $ids = [];
                $refRows = [];
                foreach ($rows as $row) {
                    $ids[] = $row->id;
                    $acct = (string) $row->debit_account_no;
                    if (! preg_match('/^[0-9]{5,30}$/D', $acct)) {
                        continue;
                    }
                    foreach (array_keys(StatementReferences::paymentLookups($row)) as $key) {
                        $keyStr = (string) $key;
                        if ($keyStr !== '' && strlen($keyStr) <= 100) {
                            $refRows[] = [
                                'bank_transaction_id' => $row->id,
                                'account_number' => $acct,
                                'reference_key' => $keyStr,
                            ];
                        }
                    }
                }

                if ($ids === []) {
                    return;
                }

                DB::transaction(function () use ($ids, $refRows) {
                    DB::table('bank_transaction_references')->whereIn('bank_transaction_id', $ids)->delete();
                    foreach (array_chunk($refRows, 300) as $chunk) {
                        DB::table('bank_transaction_references')->insertOrIgnore($chunk);
                    }
                    DB::table('bank_transactions')->whereIn('id', $ids)->update(['brs_references_indexed_at' => now()]);
                });

                $count += count($ids);
            });

        return $count;
    }
}
