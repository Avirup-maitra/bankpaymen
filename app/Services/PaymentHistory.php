<?php
namespace App\Services;
use App\Models\BankFile;
use App\Models\BankTransaction;
class PaymentHistory {
    public static function identity(BankTransaction $t, string $bank): ?string {
        if (!$t->transaction_id || !$t->debit_account_no || !$t->beneficiary_account_no || !$t->transaction_date) return null;
        // Conservative identity: recurring references on another transaction date stay distinct.
        return hash('sha256', json_encode([$bank, trim($t->transaction_id), trim($t->debit_account_no), trim($t->beneficiary_account_no), $t->transaction_date->format('Y-m-d'), $t->amount]));
    }
    public static function indexFile(BankFile $file): void {
        $file->transactions()->chunkById(200, function ($rows) use ($file) {
            $params = [];
            foreach ($rows as $row) {
                $params[] = $row->id;
                $params[] = self::identity($row, $file->bank_type);
            }
            // Identity changes do not change reference keys. The bulk importer
            // builds those keys separately, once per file.
            $when = str_repeat(' WHEN ? THEN ?', count($rows));
            $ids = implode(',', array_map('intval', $rows->modelKeys()));
            \Illuminate\Support\Facades\DB::update(
                "UPDATE bank_transactions SET payment_identity = CASE id {$when} END WHERE bank_file_id = ? AND id IN ({$ids})",
                [...$params, $file->id]
            );
        });
        app(PaymentSettlementIndex::class)->scan($file->id, true);
    }

    public static function allocationKey(BankTransaction $payment): string
    {
        return $payment->payment_identity && !$payment->distinct_settlement
            ? 'pid:'.$payment->payment_identity : 'row:'.$payment->id;
    }

    // Other files still supersede the entire history, including changed references.
    public static function siblings(BankTransaction $a, BankTransaction $b): bool
    {
        return $a->distinct_settlement && $b->distinct_settlement
            && $a->bank_file_id === $b->bank_file_id && $a->id !== $b->id
            && $a->payment_identity === $b->payment_identity;
    }

    public static function latest(\Illuminate\Database\Eloquent\Builder $query): void {
        $query->where(function($q){ $q->whereNull('payment_identity')->orWhere('payment_identity','')->orWhereNotExists(function($newer){
            $newer->selectRaw('1')->from('bank_transactions as newer')->join('bank_files as nf','nf.id','=','newer.bank_file_id')
                ->join('bank_files as original_file','original_file.id','=','bank_transactions.bank_file_id')
                ->whereColumn('newer.payment_identity','bank_transactions.payment_identity')->whereNull('newer.deleted_at')
                ->whereColumn('newer.id','>','bank_transactions.id')
                ->where(fn ($q) => $q->whereColumn('newer.bank_file_id', '<>', 'bank_transactions.bank_file_id')
                    ->orWhere('newer.distinct_settlement', false)->orWhere('bank_transactions.distinct_settlement', false))
                ->whereColumn('nf.created_by','original_file.created_by')->whereColumn('nf.bank_type','original_file.bank_type')
                ->whereRaw("CASE WHEN nf.source_type = 'DEMO' THEN 1 ELSE 0 END = CASE WHEN original_file.source_type = 'DEMO' THEN 1 ELSE 0 END");
            if (auth()->check() && !auth()->user()->canViewAllData()) $newer->where('nf.created_by',auth()->id());
        }); });
    }
}
