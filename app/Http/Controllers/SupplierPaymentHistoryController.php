<?php

namespace App\Http\Controllers;

use App\Services\SupplierPaymentHistory;
use App\Support\SafeCsv;
use Illuminate\Http\Request;

class SupplierPaymentHistoryController extends Controller
{
    public function index(Request $request, SupplierPaymentHistory $report)
    {
        $filters = $report::filters($request);
        $query = $report->query($request->user(),$filters);
        $summary = $report->summarize($query);
        $transactions = $report->paid($query,$filters)->with('file:id,bank_type,original_filename')->paginate(50)->withQueryString();
        $financialYears = $report::financialYearOptions();
        return view('transactions.supplier-history',compact('filters','summary','transactions','financialYears'));
    }

    public function export(Request $request, SupplierPaymentHistory $report)
    {
        $filters = $report::filters($request);
        $query = $report->query($request->user(),$filters);
        $summary = $report->summarize($query);
        return response()->streamDownload(function() use($report,$query,$filters,$summary) {
            $out = fopen('php://output','wb'); fwrite($out,"\xEF\xBB\xBF");
            SafeCsv::write($out,['SUPPLIER PAYMENT HISTORY','Latest response per indexed payment; actual uploads only']);
            SafeCsv::write($out,['Supplier',$filters['supplier'],'Account',$filters['supplier_account']]);
            SafeCsv::write($out,['Payment date from',$filters['date_from']??'All history','To',$filters['date_to']??'All history']);
            SafeCsv::write($out,['Successful amount INR',$summary['total'],'Payment count',$summary['count']]);
            SafeCsv::write($out,['Unindexed responses (not deduplicated)',$summary['unindexed'],'Transaction-date fallback',$summary['fallback_dates']]);
            SafeCsv::write($out,['Financial year','Successful count','Successful amount INR']);
            foreach($summary['financial_years'] as $r) SafeCsv::write($out,[$r['label'],$r['count'],$r['amount']]);
            SafeCsv::write($out,[]);
            SafeCsv::write($out,['Calendar year','Successful count','Successful amount INR']);
            foreach($summary['years'] as $r) SafeCsv::write($out,[$r['year'],$r['count'],$r['amount']]);
            SafeCsv::write($out,[]);
            SafeCsv::write($out,['ID','Supplier','Beneficiary account','Payment date (transaction fallback)','Bank','Amount INR','Invoice ID','Transaction ID','Payment reference','UTR / remarks','File']);
            foreach($report->paid($query,$filters)->with('file:id,bank_type,original_filename')->lazy(500) as $r) {
                SafeCsv::write($out,[$r->id,$r->beneficiary_name,$r->beneficiary_account_no,($r->liquidation_date??$r->transaction_date)?->format('Y-m-d'),
                    $r->file->bank_type,$r->amount,$r->invoice_id,$r->transaction_id,$r->payment_ref_no,$r->utr_bank_remarks,$r->file->original_filename]);
            }
            fclose($out);
        },'supplier-payment-history.csv',['Content-Type'=>'text/csv; charset=UTF-8']);
    }
}
