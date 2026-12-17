<?php
namespace App\Http\Controllers;
use App\Models\{BankFile,BankTransaction,ProcessingError,AuditLog,User,ExpectedPayment,ExportsLog};
use App\Services\{PaymentReport,PaymentHistory,ReconciliationService,ExportService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Gate,Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class OperationsController extends Controller {
    private function files(){return BankFile::query()->when(!auth()->user()->canViewAllData(),fn($q)=>$q->where('created_by',auth()->id()));}
    private function entity(string $type,int $id){
        return match($type){
            'transaction'=>app(PaymentReport::class)->visible(auth()->user())->findOrFail($id),
            'file'=>$this->files()->findOrFail($id),
            'error'=>ProcessingError::whereIn('bank_file_id',$this->files()->select('id'))->findOrFail($id),
            default=>abort(404),
        };
    }
    public function exceptions(Request $request) {
        $filters=PaymentReport::validate($request);
        $category=$request->validate(['category'=>'nullable|in:all,rejected,invalid,unknown,missing_ref,duplicates','case_status'=>'nullable|in:all,open,in_review,resolved'])['category'] ?? 'all';
        $query=app(PaymentReport::class)->visible($request->user()); PaymentReport::apply($query,$filters);
        $query->where(function($q) use($category){
            if(in_array($category,['rejected','invalid','unknown'])) $q->whereRaw('('.PaymentReport::outcomeSql().') = ?',[$category]);
            elseif($category==='missing_ref') $q->where(fn($x)=>$x->whereNull('payment_ref_no')->orWhere('payment_ref_no',''));
            elseif($category==='duplicates') $q->whereNotNull('payment_identity')->whereIn('payment_identity',app(PaymentReport::class)->visible(auth()->user())->select('payment_identity')->groupBy('payment_identity')->havingRaw('COUNT(*) > 1'));
            else $q->whereRaw('('.PaymentReport::outcomeSql().") IN ('rejected','invalid','unknown')")->orWhereNull('payment_ref_no')->orWhere('payment_ref_no','');
        });
        $state=$request->input('case_status','open');
        if($state!=='all') $query->where(function($q) use($state){
            $q->whereIn('id',DB::table('exception_cases')->where('entity_type','transaction')->where('status',$state)->select('entity_id'));
            if($state==='open') $q->orWhereNotIn('id',DB::table('exception_cases')->where('entity_type','transaction')->select('entity_id'));
        });
        $transactions=$query->with('file')->latest('id')->paginate(20,['*'],'transactions_page')->withQueryString();
        $files=$this->files()->whereIn('status',['FAILED','REJECTED'])->latest()->paginate(10,['*'],'files_page')->withQueryString();
        $parserErrors=ProcessingError::whereIn('bank_file_id',$this->files()->select('id'))->with('file')->latest()->paginate(10,['*'],'errors_page')->withQueryString();
        $cases=DB::table('exception_cases')->where(function($q)use($transactions,$files,$parserErrors){$q->where(fn($x)=>$x->where('entity_type','transaction')->whereIn('entity_id',$transactions->pluck('id')))->orWhere(fn($x)=>$x->where('entity_type','file')->whereIn('entity_id',$files->pluck('id')))->orWhere(fn($x)=>$x->where('entity_type','error')->whereIn('entity_id',$parserErrors->pluck('id')));})->get()->keyBy(fn($c)=>$c->entity_type.':'.$c->entity_id);
        $assignees=User::where('is_active',true)->when(!$request->user()->canViewAllData(),fn($q)=>$q->whereKey(auth()->id()))->get(['id','name']);
        return view('operations.exceptions',compact('transactions','files','parserErrors','cases','assignees','filters','category','state'));
    }
    public function resolve(Request $request,string $type,int $id){
        Gate::authorize('operate-payments');$this->entity($type,$id);
        $data=$request->validate(['status'=>'required|in:open,in_review,resolved','note'=>'required|string|max:4000','assigned_to'=>'nullable|integer|exists:users,id']);
        abort_if(!auth()->user()->canViewAllData() && !empty($data['assigned_to']) && (int)$data['assigned_to']!==auth()->id(),403);
        DB::transaction(function() use($data,$type,$id){
            DB::table('exception_cases')->updateOrInsert(['entity_type'=>$type,'entity_id'=>$id],array_merge($data,['updated_by'=>auth()->id(),'updated_at'=>now(),'created_at'=>now()]));
            AuditLog::create(['user_id'=>auth()->id(),'action'=>'exception_updated','entity_type'=>$type,'entity_id'=>$id,'metadata'=>$data]);
        });
        return back()->with('status','Case updated. Original bank records are unchanged.');
    }
    public function retry(Request $request,BankFile $bankFile){
        Gate::authorize('reprocess-file');$this->entity('file',$bankFile->id);
        $data=$request->validate(['note'=>'required|string|max:1000']);
        abort_unless($bankFile->status==='FAILED' && !$bankFile->transactions()->withTrashed()->exists(),422,'Only failed imports without stored rows can be retried.');
        AuditLog::create(['user_id'=>auth()->id(),'action'=>'file_retry_requested','entity_type'=>'BankFile','entity_id'=>$bankFile->id,'metadata'=>$data]);
        \App\Jobs\ProcessBankFile::dispatch($bankFile);
        return back()->with('status','Retry queued. Monitor processing for the result.');
    }
    public function processing(){
        $query=$this->files();$counts=[];foreach(['RECEIVED','PROCESSING','PROCESSED','PARTIAL','REJECTED','FAILED'] as $state)$counts[$state]=(clone $query)->where('status',$state)->count();
        $files=$query->latest()->paginate(30);
        $failedJobs=auth()->user()->canViewAllData()?DB::table('failed_jobs')->count():null;
        $stalled=$this->files()->whereIn('status',['RECEIVED','PROCESSING'])->where('updated_at','<',now()->subHour())->count();
        return view('operations.processing',compact('counts','files','failedJobs','stalled'));
    }
    public function history(BankTransaction $bankTransaction){
        $this->entity('transaction',$bankTransaction->id);
        $identity=$bankTransaction->payment_identity;
        $history=app(PaymentReport::class)->visible(auth()->user())->when($identity,fn($q)=>$q->where('payment_identity',$identity),fn($q)=>$q->whereKey($bankTransaction->id))->with('file')->orderByDesc('id')->get();
        $notes=AuditLog::where('entity_type','transaction')->whereIn('entity_id',$history->pluck('id'))->where('action','exception_updated')->latest()->get();
        return view('operations.history',compact('bankTransaction','history','notes','identity'));
    }
    public function saveView(Request $request){
        $data=$request->validate(['name'=>'required|string|max:100']);$filters=PaymentReport::validate($request);
        DB::table('saved_views')->updateOrInsert(['user_id'=>auth()->id(),'name'=>$data['name']],['filters'=>json_encode($filters),'created_at'=>now(),'updated_at'=>now()]);
        return back()->with('status','Saved filter view.');
    }
    public function deleteView(int $id){DB::table('saved_views')->where('id',$id)->where('user_id',auth()->id())->delete();return back()->with('status','Saved view removed.');}
    public function reconciliation(Request $request, \App\Services\BrSWorkbenchService $brs){
        $query=ExpectedPayment::when(!auth()->user()->canViewAllData(),fn($q)=>$q->where('user_id',auth()->id()));
        $grouped=[];
        foreach((clone $query)->select(['status','amount'])->cursor() as $item){
            $grouped[$item->status]??=['count'=>0,'paise'=>0];
            $grouped[$item->status]['count']++;
            $grouped[$item->status]['paise']+=\App\Services\BankStatementParser::paise($item->amount);
        }
        $summary=collect($grouped)->map(fn($v,$status)=>(object)['status'=>$status,'count'=>$v['count'],'amount'=>\App\Services\BankStatementParser::decimal($v['paise'])])->values();
        $request->validate(['status'=>'nullable|in:unmatched,matched,pending,rejected,ambiguous,amount_mismatch,review,missing_mapping,account_mismatch']);
        $payments=$query->when($request->filled('status'),fn($q)=>$q->where('status',$request->status))->with('transaction')->orderBy('expected_date')->paginate(30)->withQueryString();
        $mappings=\App\Models\BankAccountMapping::visible(auth()->user())->with('user:id,name')->orderBy('erp_bank_name')->paginate(10,['*'],'mapping_page');
        $lastRun=AuditLog::where('user_id',auth()->id())->whereIn('action',['reconciliation_run','reconciliation_queued','reconciliation_failed'])->latest('id')->first();
        $brsAnalytics=$brs->erpCashBookAnalytics(auth()->user(), 3);
        return view('operations.reconciliation',compact('payments','summary','mappings','lastRun','brsAnalytics'));
    }

    public function exportBrsPack(Request $request, \App\Services\BrSWorkbenchService $brs){
        abort_unless(auth()->user()->hasAccess('reconciliation.export'),403);
        $request->validate(['status'=>'nullable|in:unmatched,matched,pending,rejected,ambiguous,amount_mismatch,review,missing_mapping,account_mismatch']);
        $analytics=$brs->erpCashBookAnalytics(auth()->user(), 3);
        $hints=$analytics['statement_hints'];
        $today=\Carbon\Carbon::today();
        AuditLog::create(['user_id'=>auth()->id(),'action'=>'erp_brs_pack_exported','metadata'=>$request->only('status')]);
        $query=ExpectedPayment::when(!auth()->user()->canViewAllData(),fn($q)=>$q->where('user_id',auth()->id()))
            ->when($request->filled('status'),fn($q)=>$q->where('status',$request->status))
            ->with('transaction')->orderBy('expected_date');
        return response()->streamDownload(function() use($query,$hints,$today){
            $out=fopen('php://output','wb');
            fwrite($out,"\xEF\xBB\xBF");
            \App\Support\SafeCsv::write($out,['ERP Bank Name','Mapped Debit Account','Bank Type','Reference / Cheque No','Expected Date','Days Open','Ageing Bucket','Amount (INR)','Beneficiary Name','Job Code','Response Match Status','3-Way Bank Statement Verification','Bank Response Txn ID','Match Rule','Explanation','Review Note']);
            foreach($query->lazy(500) as $p){
                $days=$p->status==='matched' ? 0 : max(0,(int)$p->expected_date->diffInDays($today,false));
                $bucket=$p->status==='matched' ? 'Matched' : match(true){$days<=7=>'0-7 days',$days<=30=>'8-30 days',$days<=90=>'31-90 days',default=>'90+ days'};
                $hint=$hints[$p->id] ?? null;
                $stmtState=$p->status==='matched' ? 'Reconciled' : ($hint ? 'Cleared in Statement ('.$hint['value_date'].', Row '.$hint['source_row'].')' : 'Unpresented / Not in Statement');
                \App\Support\SafeCsv::write($out,[
                    $p->erp_bank_name ?: '',
                    $p->debit_account_no,
                    $p->bank_type,
                    $p->reference,
                    $p->expected_date->toDateString(),
                    $days,
                    $bucket,
                    $p->amount,
                    $p->beneficiary_name,
                    $p->job_code ?: '',
                    $p->status,
                    $stmtState,
                    $p->transaction?->transaction_id ?: '',
                    $p->match_rule ?: '',
                    $p->match_explanation ?: '',
                    $p->review_note ?: '',
                ]);
            }
            fclose($out);
        },'erp-brs-ageing-pack-'.now()->format('Ymd-Hi').'.csv',['Content-Type'=>'text/csv; charset=UTF-8']);
    }
    public function registerUpload(Request $request){
        Gate::authorize('operate-payments');$request->validate(['register'=>'required|file|max:10240']);
        $handle=fopen($request->file('register')->getRealPath(),'r');if($handle===false){throw ValidationException::withMessages(['register'=>'Could not read the uploaded CSV file.']);}$headers=fgetcsv($handle,0,',','"','');$required=['reference','bank_type','amount','debit_account_no','beneficiary_account_no','expected_date','beneficiary_name'];$requiredWithJob=array_merge($required,['job_code']);
        if($headers) $headers[0]=ltrim($headers[0],"\xEF\xBB\xBF");
        if(!in_array($headers,[$required,$requiredWithJob],true)){fclose($handle);throw ValidationException::withMessages(['register'=>'Use the exact columns in the downloadable CSV template.']);}
        $batch=(string)Str::uuid();$line=1;
        try { DB::transaction(function() use($handle,$headers,$batch,&$line){
            while(($row=fgetcsv($handle,0,',','"',''))!==false){$line++;if($row===[null])continue;if($line>10001)throw new \RuntimeException('Maximum 10,000 rows per register.');if(count($row)!==count($headers))throw new \RuntimeException("Invalid column count on row $line.");
                $data=array_combine($headers,$row);
                $validator=validator($data,['reference'=>'required|string|max:100','bank_type'=>'required|in:ICICI,SBI','amount'=>['required','regex:/^\d{1,16}(\.\d{1,2})?$/','numeric','gt:0'],'debit_account_no'=>'required|string|max:50','beneficiary_account_no'=>'required|string|max:50','expected_date'=>'required|date_format:Y-m-d','beneficiary_name'=>'nullable|string|max:255','job_code'=>'nullable|string|max:60']);
                if($validator->fails())throw new \RuntimeException("Row $line: ".$validator->errors()->first());
                if(ExpectedPayment::where('user_id',auth()->id())->where('bank_type',$data['bank_type'])->where('reference',$data['reference'])->exists())throw new \RuntimeException("Row $line: duplicate register reference; existing instructions were preserved.");
                $data['job_code']=isset($data['job_code']) && trim($data['job_code'])!=='' ? trim($data['job_code']) : null;
                ExpectedPayment::create($data+['user_id'=>auth()->id(),'batch_id'=>$batch]);
            }
            if($line===1)throw new \RuntimeException('The register contains no payment instructions.');
            AuditLog::create(['user_id'=>auth()->id(),'action'=>'expected_register_imported','metadata'=>['batch_id'=>$batch,'rows'=>$line-1]]);
        });} catch(\Throwable $e){throw ValidationException::withMessages(['register'=>$e->getMessage()]);}finally{fclose($handle);}
        app(\App\Services\JobModuleLinkService::class)->syncOwner(auth()->id());
        return back()->with('status','Expected-payment register imported. Run reconciliation to compare responses.');
    }
    public function reconcile(Request $request,ReconciliationService $service){
        Gate::authorize('operate-payments');
        $data=$request->validate(['date_tolerance'=>'nullable|integer|min:0|max:7']);
        $tolerance=(int)($data['date_tolerance']??3);
        $count=ExpectedPayment::when(!auth()->user()->canViewAllData(),fn($q)=>$q->where('user_id',auth()->id()))->count();
        if($count>200){
            \App\Jobs\ReconcilePayments::dispatch(auth()->id(),$tolerance);
            AuditLog::create(['user_id'=>auth()->id(),'action'=>'reconciliation_queued','metadata'=>['date_tolerance'=>$tolerance]]);
            return back()->with('status','Reconciliation queued. Refresh this page for completion and row results.');
        }
        try { $count=$service->run(auth()->user(),$tolerance); }
        catch(\RuntimeException $e){throw ValidationException::withMessages(['date_tolerance'=>$e->getMessage()]);}
        AuditLog::create(['user_id'=>auth()->id(),'action'=>'reconciliation_run','metadata'=>['checked'=>$count,'date_tolerance'=>$tolerance]]);
        return back()->with('status',"Checked $count expected payments.");
    }
    public function reviewExpected(Request $request,ExpectedPayment $payment){Gate::authorize('operate-payments');abort_unless(auth()->user()->canViewAllData()||$payment->user_id===auth()->id(),403);$data=$request->validate(['review_note'=>'required|string|max:4000']);$payment->update($data);AuditLog::create(['user_id'=>auth()->id(),'action'=>'reconciliation_review','entity_type'=>'ExpectedPayment','entity_id'=>$payment->id,'metadata'=>$data]);return back()->with('status','Review note saved. Matching status was not overridden.');}
    public function registerTemplate(){return response("reference,bank_type,amount,debit_account_no,beneficiary_account_no,expected_date,beneficiary_name\n",200,['Content-Type'=>'text/csv','Content-Disposition'=>'attachment; filename=expected_payments_template.csv']);}
    public function exports(){abort_unless(auth()->user()->hasAccess('exports.view'),403);$exports=ExportsLog::latest()->paginate(25);return view('operations.exports',compact('exports'));}
    public function downloadExport(ExportsLog $export){abort_unless(auth()->user()->hasAccess('exports.download'),403);abort_unless($export->status==='SUCCESS' && basename($export->export_filename)===$export->export_filename,404);$path=storage_path(config('bankfiles.export_outbox').'/'.$export->export_filename);abort_unless(is_file($path),404);return response()->download($path);}
}
