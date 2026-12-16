<?php

namespace App\Services;

use App\Models\BankStatementLine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The same filter and sort contract for the explorer, CSV and print report. */
class DirectBrsFilters
{
    public const METHODS = ['all'=>'All matching methods', 'exact'=>'Without rounding', 'rounding'=>'With rounding adjustment',
        'h2h'=>'H2H bridge', 'grouped'=>'Batch / split allocation'];

    public static function validate(Request $request): array
    {
        return $request->validate([
            'from'=>'nullable|date_format:Y-m-d',
            'to'=>'nullable|date_format:Y-m-d'.($request->filled('from') ? '|after_or_equal:from' : ''),
            'amount_min'=>['nullable','numeric','regex:/^\d{1,12}(?:\.\d{1,2})?$/'],
            'amount_max'=>['nullable','numeric','regex:/^\d{1,12}(?:\.\d{1,2})?$/', ...($request->filled('amount_min') ? ['gte:amount_min'] : [])],
            'method'=>'nullable|in:'.implode(',',array_keys(self::METHODS)),
            'sort'=>'nullable|in:source_row,date,amount,party,rule', 'order'=>'nullable|in:asc,desc',
        ]);
    }

    public static function apply($erp, $bank, array $filters, $session): void
    {
        foreach (['from'=>'>=', 'to'=>'<='] as $key=>$operator) if (!empty($filters[$key])) {
            $erp->where('entry_date',$operator,$filters[$key]);
            $bank->whereHas('statementLine',fn($q)=>$q->where('value_date',$operator,$filters[$key]));
        }
        foreach (['amount_min'=>'>=', 'amount_max'=>'<='] as $key=>$operator) if (isset($filters[$key]) && $filters[$key] !== '') {
            $value = \App\Support\Money::parse($filters[$key]);
            $erp->where('amount',$operator,$value);
            $bank->whereHas('statementLine',fn($q)=>$q->where('amount',$operator,$value));
        }
        if (in_array($filters['dir'] ?? '', ['DR','CR'], true)) {
            $erp->where('bank_direction',$filters['dir']);
            $bank->whereHas('statementLine',fn($q)=>$q->where('direction',$filters['dir']));
        }
        $method = $filters['method'] ?? 'all';
        if (in_array($method, ['rounding','exact'], true)) {
            $ids = [];
            $rounded = DB::table('direct_brs_erp_states')->where('direct_brs_session_id',$session->id)
                ->where('match_evidence->rounding_adjustment_paise','<>',0)->pluck('match_evidence');
            foreach ($rounded as $json) foreach (json_decode($json,true)['group_statement_line_ids'] ?? [] as $id) $ids[$id] = $id;
            $idList = array_values($ids);
            if ($method === 'rounding') {
                $erp->where('result.match_evidence->rounding_adjustment_paise','<>',0);
                if (! $idList) {
                    $bank->whereRaw('1 = 0');
                } else {
                    $bank->where(function ($sub) use ($idList) {
                        foreach (array_chunk($idList, 500) as $chunk) {
                            $sub->orWhereIn('bank_statement_line_id', $chunk);
                        }
                    });
                }
            } else {
                $erp->where(fn($q)=>$q->whereNull('result.match_evidence->rounding_adjustment_paise')->orWhere('result.match_evidence->rounding_adjustment_paise',0));
                foreach (array_chunk($idList, 500) as $chunk) {
                    $bank->whereNotIn('bank_statement_line_id', $chunk);
                }
            }
        } elseif ($method === 'h2h') {
            $rules = ['payment_response_bridge', 'payment_response_review', 'icici_h2h_check_utr', 'icici_h2h_internal_sequence', 'sbi_h2h_check_utr', 'sbi_h2h_internal_sequence'];
            $erp->whereIn('result.match_rule', $rules);
            $bank->whereIn('match_rule', $rules);
        } elseif ($method === 'grouped') {
            $erp->where('result.brs_status','batch_matched'); $bank->where('brs_status','batch_matched');
        }
        $sort = $filters['sort'] ?? 'date'; $order = $filters['order'] ?? 'asc';
        $erpCol = ['source_row'=>'source_row','date'=>'entry_date','amount'=>'amount','party'=>'vendor_name','rule'=>'result.match_rule'][$sort];
        $erp->reorder($erpCol,$order);
        if ($sort === 'date') $erp->orderBy('source_row',$order);
        $erp->orderBy('erp_cash_book_entries.id',$order);
        if ($sort === 'rule') $bank->reorder('match_rule',$order)->orderBy('direct_brs_line_states.id',$order);
        elseif ($sort === 'date') BankStatementOrder::applyStateChronologicalOrder($bank,$order);
        else {
            $field = ['source_row'=>'source_row','amount'=>'amount','party'=>'narration'][$sort];
            $bank->reorder()->orderBy(BankStatementLine::select($field)->whereColumn('bank_statement_lines.id','direct_brs_line_states.bank_statement_line_id'),$order)
                ->orderBy('direct_brs_line_states.id',$order);
        }
    }
}
