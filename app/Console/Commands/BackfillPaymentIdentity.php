<?php

namespace App\Console\Commands;

use App\Models\BankTransaction;
use App\Services\PaymentHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillPaymentIdentity extends Command
{
    protected $signature = 'payments:backfill-identity {--chunk=1000 : Rows processed per batch} {--dry-run : Count eligible rows without updating}';

    protected $description = 'Backfill missing payment_identity SHA-256 hashes on bank_transactions in fast batched updates so duplicate status histories collapse automatically.';

    public function handle(): int
    {
        $chunkSize = max(100, min(5000, (int) $this->option('chunk')));
        $dryRun = (bool) $this->option('dry-run');

        $updated = 0;
        $skipped = 0;

        $query = BankTransaction::query()
            ->join('bank_files', 'bank_files.id', '=', 'bank_transactions.bank_file_id')
            ->where(function ($q) {
                $q->whereNull('bank_transactions.payment_identity')
                    ->orWhere('bank_transactions.payment_identity', '');
            })
            ->select([
                'bank_transactions.id',
                'bank_transactions.transaction_id',
                'bank_transactions.debit_account_no',
                'bank_transactions.beneficiary_account_no',
                'bank_transactions.transaction_date',
                'bank_transactions.amount',
                'bank_files.bank_type as file_bank_type',
            ]);

        $query->chunkById($chunkSize, function ($rows) use (&$updated, &$skipped, $dryRun) {
            $cases = [];
            $ids = [];
            $bindings = [];

            foreach ($rows as $row) {
                $identity = PaymentHistory::identity($row, (string) $row->file_bank_type);
                if ($identity === null) {
                    $skipped++;
                    continue;
                }
                if ($dryRun) {
                    $updated++;
                    continue;
                }
                $ids[] = (int) $row->id;
                $cases[] = 'WHEN ? THEN ?';
                $bindings[] = (int) $row->id;
                $bindings[] = $identity;
            }

            if (! $dryRun && $ids !== []) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $sql = 'UPDATE bank_transactions SET payment_identity = CASE id '.implode(' ', $cases)." END WHERE id IN ({$placeholders})";
                DB::update($sql, array_merge($bindings, $ids));
                $updated += count($ids);
            }
        }, 'bank_transactions.id', 'id');

        $this->info(($dryRun ? 'Dry run: ' : 'Backfilled ')."{$updated} payment_identity row(s); {$skipped} skipped (missing required identity field).");

        return self::SUCCESS;
    }
}
