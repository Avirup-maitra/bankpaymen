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
        $file->transactions()->chunkById(500,function($rows) use ($file) { foreach($rows as $t) $t->update(['payment_identity'=>self::identity($t,$file->bank_type)]); });
    }
    public static function latest(\Illuminate\Database\Eloquent\Builder $query): void {
        $query->where(function($q){ $q->whereNull('payment_identity')->orWhere('payment_identity','')->orWhereNotExists(function($newer){
            $newer->selectRaw('1')->from('bank_transactions as newer')->join('bank_files as nf','nf.id','=','newer.bank_file_id')
                ->join('bank_files as original_file','original_file.id','=','bank_transactions.bank_file_id')
                ->whereColumn('newer.payment_identity','bank_transactions.payment_identity')->whereNull('newer.deleted_at')
                ->whereColumn('newer.id','>','bank_transactions.id')
                ->whereColumn('nf.created_by','original_file.created_by')->whereColumn('nf.bank_type','original_file.bank_type')
                ->whereRaw("CASE WHEN nf.source_type = 'DEMO' THEN 1 ELSE 0 END = CASE WHEN original_file.source_type = 'DEMO' THEN 1 ELSE 0 END");
            if (auth()->check() && !auth()->user()->canViewAllData()) $newer->where('nf.created_by',auth()->id());
        }); });
    }
}
