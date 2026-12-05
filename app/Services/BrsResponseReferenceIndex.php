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

    public function pending(?string $account = null, ?int $fileId = null): int
    {
        $count = 0;
        BankTransaction::whereNull('brs_references_indexed_at')
            ->when($account !== null, fn ($q) => $q->where('debit_account_no', $account))
            ->when($fileId !== null, fn ($q) => $q->where('bank_file_id', $fileId))
            ->chunkById(250, function ($rows) use (&$count) {
                foreach ($rows as $row) {
                    $this->sync($row);
                    $count++;
                }
            });

        return $count;
    }
}
