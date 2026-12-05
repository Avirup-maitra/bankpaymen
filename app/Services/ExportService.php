<?php
namespace App\Services;
use App\Models\BankTransaction;
use App\Models\ExportsLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
class ExportService {
    public function exportAll(): array { return $this->export('ALL'); }
    public function exportToday(): array { return $this->export('TODAY'); }
    private function export(string $type): array {
        $filename='transactions_'.strtolower($type).'_'.now()->format('Ymd_His').'_'.Str::random(8).'.xlsx';
        $directory=storage_path(config('bankfiles.export_outbox'));
        $path=$directory.'/'.$filename; $temp=$path.'.partial';
        try {
            if(!is_dir($directory) && !mkdir($directory,0750,true)) throw new \RuntimeException('Export directory unavailable.');
            return DB::transaction(function() use($type,$filename,$path,$temp) {
                $query=BankTransaction::query();
                PaymentReport::apply($query, ['data_source'=>'actual']);
                // TODAY consistently means yesterday's payment date, with transaction-date fallback.
                if($type==='TODAY') PaymentReport::apply($query,['date_basis'=>'payment','date_from'=>now()->subDay()->toDateString(),'date_to'=>now()->subDay()->toDateString()]);
                $total=(clone $query)->count();
                $paid=(clone $query)->whereRaw('('.PaymentReport::outcomeSql().") = 'paid'")->count();
                $rejected=(clone $query)->whereRaw('('.PaymentReport::outcomeSql().") = 'rejected'")->count();
                $rows=(function() use($query) {
                    foreach($query->with('file:id,bank_type')->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome')->lazyById(1000) as $t) {
                        yield [$t->id,$t->file?->bank_type,$t->transaction_id,$t->payment_ref_no,['number'=>$t->amount],$t->debit_account_no,$t->beneficiary_account_no,$t->beneficiary_name,$t->transaction_date?->format('Y-m-d'),$t->liquidation_date?->format('Y-m-d'),$t->bank_status,$t->import_status,$t->outcome,$t->reject_reason,$t->bank_file_id,$t->row_number];
                    }
                })();
                $written=app(StreamingXlsx::class)->write($temp,['ID','Bank','Transaction ID','Payment reference','Amount INR','Debit account','Beneficiary account','Beneficiary','Transaction date','Payment date','Bank status','Import status','Reported outcome','Reason','Source file ID','Source row'],$rows);
                if($written!==$total) throw new \RuntimeException('Export row count mismatch. No file published.');
                if(!rename($temp,$path)) throw new \RuntimeException('Export publication failed.');
                $log=ExportsLog::create(['export_date'=>now()->toDateString(),'export_type'=>$type,'export_filename'=>$filename,'exported_rows'=>$written,'total_rows'=>$total,'paid_rows'=>$paid,'rejected_rows'=>$rejected,'status'=>'SUCCESS','message'=>'Complete response export; all outcomes included.']);
                return ['success'=>true,'type'=>$type,'filename'=>$filename,'total_rows'=>$total,'exported_rows'=>$written,'paid_rows'=>$paid,'rejected_rows'=>$rejected,'log_id'=>$log->id,'message'=>'Export completed and row count verified.'];
            });
        } catch(\Throwable $e) {
            if(is_file($temp)) unlink($temp); if(is_file($path)) unlink($path);
            ExportsLog::create(['export_date'=>now()->toDateString(),'export_type'=>$type,'export_filename'=>'ERROR','status'=>'FAILED','message'=>$e->getMessage()]);
            return ['success'=>false,'type'=>$type,'message'=>'Export failed: '.$e->getMessage()];
        }
    }
    public function getExportHistory($type=null,$limit=50) { return ExportsLog::when($type,fn($q)=>$q->where('export_type',$type))->latest()->limit(min(200,max(1,(int)$limit)))->get(); }
    public function getTodayExportStatus() { return ['all_export'=>ExportsLog::where('export_type','ALL')->whereDate('created_at',today())->latest()->first(),'today_export'=>ExportsLog::where('export_type','TODAY')->whereDate('created_at',today())->latest()->first()]; }
}
