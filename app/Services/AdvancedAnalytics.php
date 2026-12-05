<?php
namespace App\Services;
use App\Models\{BankFile,User};
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
class AdvancedAnalytics {
    public function build(User $user,array $filters): array {
        $report=app(PaymentReport::class);$q=$report->visible($user);PaymentReport::apply($q,$filters);$paid=(clone $q)->whereRaw('('.PaymentReport::outcomeSql().") = 'paid'");$charts=[];
        $account=(clone $paid)->selectRaw("COALESCE(debit_account_no,'Unknown') as account, COUNT(*) as count,SUM(amount) as amount")->groupBy('debit_account_no')->orderByDesc('amount')->limit(10)->get();
        $charts[]=['id'=>'accountUtilisation','title'=>'Debit-account utilisation','note'=>'Top ten accounts by successful value · INR','labels'=>$account->map(fn($r)=>'•••• '.substr($r->account,-4))->all(),'datasets'=>[['label'=>'Paid value','data'=>$account->pluck('amount')->map(fn($v)=>(float)$v)->all()]],'currency'=>true];
        $band="CASE WHEN amount < 100000 THEN 'Below 1L' WHEN amount < 500000 THEN '1L–5L' WHEN amount < 1000000 THEN '5L–10L' WHEN amount < 5000000 THEN '10L–50L' ELSE '50L and above' END";
        $bands=(clone $paid)->selectRaw("$band as band,COUNT(*) as count")->groupBy('band')->get()->keyBy('band');$labels=['Below 1L','1L–5L','5L–10L','10L–50L','50L and above'];
        $charts[]=['id'=>'paymentBands','title'=>'Payment-value distribution','note'=>'Successful response counts by amount band','labels'=>$labels,'datasets'=>[['label'=>'Payments','data'=>array_map(fn($b)=>(int)($bands[$b]->count??0),$labels)]],'currency'=>false];
        $diff=match(DB::getDriverName()){'sqlite'=>'CAST(julianday(DATE(liquidation_date))-julianday(DATE(transaction_date)) AS INTEGER)','pgsql'=>'(DATE(liquidation_date)-DATE(transaction_date))',default=>'DATEDIFF(liquidation_date,transaction_date)'};
        $bucket="CASE WHEN $diff < 0 THEN 'Invalid order' WHEN $diff = 0 THEN 'Same day' WHEN $diff = 1 THEN '1 day' WHEN $diff <= 3 THEN '2–3 days' WHEN $diff <= 7 THEN '4–7 days' ELSE '8+ days' END";
        $labels=['Same day','1 day','2–3 days','4–7 days','8+ days','Invalid order'];$sets=[];
        foreach(['ICICI','SBI'] as $bank){$rows=(clone $paid)->whereHas('file',fn($f)=>$f->where('bank_type',$bank))->whereNotNull('liquidation_date')->whereNotNull('transaction_date')->selectRaw("$bucket as bucket,COUNT(*) as count")->groupBy('bucket')->get()->keyBy('bucket');$sets[]=['label'=>$bank,'data'=>array_map(fn($b)=>(int)($rows[$b]->count??0),$labels)];}
        $missing=(clone $paid)->where(fn($x)=>$x->whereNull('liquidation_date')->orWhereNull('transaction_date'))->count();
        $charts[]=['id'=>'settlementTurnaround','title'=>'Settlement turnaround','note'=>"Calendar days between transaction and payment dates. $missing successful records excluded because a date is missing.",'labels'=>$labels,'datasets'=>$sets,'currency'=>false];
        $end=Carbon::parse($filters['date_to']);$monthStart=$end->copy()->startOfMonth();$previousStart=$monthStart->copy()->subMonthNoOverflow();$previousEnd=$previousStart->copy()->addDays(min($end->day,$previousStart->daysInMonth)-1);$monthly=[];
        foreach([[$monthStart,$end],[$previousStart,$previousEnd]] as [$from,$to]){$f=array_merge($filters,['date_from'=>$from->toDateString(),'date_to'=>$to->toDateString(),'outcome'=>'paid']);$query=$report->visible($user);PaymentReport::apply($query,$f);$monthly[]=(float)$query->sum('amount');}
        $charts[]=['id'=>'monthComparison','title'=>'Month-to-date comparison','note'=>'Equivalent elapsed calendar periods, capped at the previous month’s end. Other selected filters apply.','labels'=>[$monthStart->format('d M').' – '.$end->format('d M Y'),$previousStart->format('d M').' – '.$previousEnd->format('d M Y')],'datasets'=>[['label'=>'Paid value','data'=>$monthly]],'currency'=>true];
        $days=[]; $from=Carbon::parse($filters['date_from']);
        for($d=$from->copy();$d->lte($end);$d->addDay()) $days[]=$d->toDateString();
        $date=PaymentReport::dateSql($filters['date_basis']);
        $rows=(clone $paid)->selectRaw("DATE($date) as day,COUNT(*) as count,SUM(amount) as amount")->groupBy('day')->get()->keyBy('day');
        $running=0; $cumulative=[]; $averages=[];
        foreach($days as $day){$row=$rows[$day]??null;$running+=(float)($row->amount??0);$cumulative[]=$running;$averages[]=$row ? round((float)$row->amount/(int)$row->count,2) : null;}
        $charts[]=['id'=>'cumulativePayments','title'=>'Cumulative paid value','note'=>'Running successful value within the selected date range · INR','labels'=>$days,'datasets'=>[['label'=>'Cumulative paid value','data'=>$cumulative]],'currency'=>true,'type'=>'line'];
        $charts[]=['id'=>'averagePayment','title'=>'Average payment size over time','note'=>'Successful value divided by successful records each day. Days without payments are gaps.','labels'=>$days,'datasets'=>[['label'=>'Average payment value','data'=>$averages]],'currency'=>true,'type'=>'line'];
        return $charts;
    }
}
