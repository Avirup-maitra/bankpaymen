<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

class SupplierPaymentHistory
{
    public static function filters(Request $request): array
    {
        $filters = $request->validate([
            'supplier'=>'nullable|string|max:255', 'supplier_account'=>'nullable|string|max:50',
            'name_mode'=>'nullable|in:exact,contains', 'bank_type'=>'nullable|in:ICICI,SBI',
            'date_from'=>'nullable|date_format:Y-m-d',
            'date_to'=>'nullable|date_format:Y-m-d'.($request->filled('date_from') ? '|after_or_equal:date_from' : ''),
            'sort'=>'nullable|in:date,amount,name', 'order'=>'nullable|in:asc,desc',
        ]);
        foreach (['supplier','supplier_account'] as $key) $filters[$key] = trim($filters[$key] ?? '');
        return $filters;
    }

    public function query(User $user, array $filters)
    {
        $query = app(PaymentReport::class)->visible($user);
        PaymentReport::apply($query, ['record_scope'=>'latest', 'date_basis'=>'payment', 'data_source'=>'actual',
            'bank_type'=>$filters['bank_type'] ?? null]);
        if ($filters['supplier'] !== '') {
            if (($filters['name_mode'] ?? 'exact') === 'contains') {
                $term = '%'.str_replace(['!','%','_'],['!!','!%','!_'],$filters['supplier']).'%';
                $query->whereRaw("beneficiary_name LIKE ? ESCAPE '!'",[$term]);
            } else $query->where('beneficiary_name',$filters['supplier']);
        }
        if ($filters['supplier_account'] !== '') $query->where('beneficiary_account_no',$filters['supplier_account']);
        if ($filters['supplier'] === '' && $filters['supplier_account'] === '') $query->whereRaw('1 = 0');
        $dateFilter = function($q, $field) use($filters) {
            if (!empty($filters['date_from'])) $q->where($field,'>=',$filters['date_from']);
            if (!empty($filters['date_to'])) $q->where($field,'<',\Carbon\Carbon::parse($filters['date_to'])->addDay()->toDateString());
        };
        if (!empty($filters['date_from']) || !empty($filters['date_to'])) {
            $query->where(function($q) use($dateFilter) {
                $q->where(function($q) use($dateFilter) { $q->whereNotNull('liquidation_date'); $dateFilter($q,'liquidation_date'); })
                    ->orWhere(function($q) use($dateFilter) { $q->whereNull('liquidation_date'); $dateFilter($q,'transaction_date'); });
            });
        }
        return $query;
    }

    public function summarize($query): array
    {
        $total = $count = $unindexed = $fallback = 0;
        $years = $suppliers = $excluded = [];
        (clone $query)->select(['bank_transactions.id','amount','beneficiary_name','beneficiary_account_no','payment_identity','liquidation_date','transaction_date'])
            ->selectRaw(PaymentReport::outcomeSql().' as payment_outcome')->toBase()->chunkById(500,
            function($rows) use(&$total,&$count,&$unindexed,&$fallback,&$years,&$suppliers,&$excluded) {
                foreach ($rows as $r) {
                    if ($r->payment_outcome !== 'paid') { $excluded[$r->payment_outcome]=($excluded[$r->payment_outcome]??0)+1; continue; }
                    $p = BankStatementParser::paise((string)$r->amount);
                    $total += $p; $count++; $unindexed += empty($r->payment_identity) ? 1 : 0;
                    $fallback += !$r->liquidation_date ? 1 : 0;
                    $year = substr((string)($r->liquidation_date ?: $r->transaction_date),0,4) ?: 'Unknown date';
                    $years[$year] ??= ['year'=>$year,'count'=>0,'paise'=>0];
                    $years[$year]['count']++; $years[$year]['paise'] += $p;
                    $key = json_encode([$r->beneficiary_name,$r->beneficiary_account_no]);
                    $suppliers[$key] ??= ['name'=>$r->beneficiary_name,'account'=>$r->beneficiary_account_no,'count'=>0,'paise'=>0];
                    $suppliers[$key]['count']++; $suppliers[$key]['paise'] += $p;
                }
            },'bank_transactions.id','id');
        ksort($years);
        uasort($suppliers,fn($a,$b)=>$b['paise']<=>$a['paise']);
        $money = fn($r)=>$r+['amount'=>BankStatementParser::decimal($r['paise'])];
        return ['total'=>BankStatementParser::decimal($total),'count'=>$count,'years'=>array_map($money,array_values($years)),
            'suppliers'=>array_map($money,array_values($suppliers)),'excluded'=>$excluded,'unindexed'=>$unindexed,'fallback_dates'=>$fallback];
    }

    public function paid($query, array $filters)
    {
        $column = match($filters['sort'] ?? 'date') { 'amount'=>'amount', 'name'=>'beneficiary_name', default=>PaymentReport::dateSql('payment') };
        return (clone $query)->whereRaw('('.PaymentReport::outcomeSql().") = 'paid'")
            ->orderByRaw($column.' '.(($filters['order'] ?? 'desc') === 'asc' ? 'asc' : 'desc'))->orderBy('bank_transactions.id');
    }
}
