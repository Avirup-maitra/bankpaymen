@extends('devInvoice::layout')
@section('title', ($print?'Approval audit certificate':$i->invoice_num).' · '.$ref)
@section('invoice')
@php
$admin=\App\Modules\DevInvoiceWorkflow\Scope::admin();
$mine=$i->maker===\App\Modules\DevInvoiceWorkflow\Scope::email();
$batchId=json_decode($i->header)->batch_id??null;

$pass=$check['status']==='VERIFIED';
$steps=\App\Modules\DevInvoiceWorkflow\Ledger::rows('approval_steps',$ref);
@endphp
<div class="bar"><b>{{$i->status}}</b><span class="{{$pass?'ok':'bad'}}">{{$check['status']}}</span>
@if(!$pass) Block {{$check['block_index']}} · {{$check['field']}} @endif
@if($i->sandbox)<span class="flag">SIMULATED · Not valid for Oracle transfer</span>@endif</div>
@if(!$print && $pass && isset($oracleStatus))
<section><h2>Oracle TEST · Header reconciliation</h2>
<p><b>{{$oracleStatus['message']}}</b> {{$oracleStatus['checked']}}</p>
<p>Submission disabled · TEST staging and reference mapping pending. REFERENCE_KEY5 is provisional. Local MOCK actions simulate the workflow.</p>
<details><summary>Check Oracle by reference from a private terminal</summary>
<code>bash /var/www/pay_transaction/app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --org {{$i->org_id}} --status {{$ref}}</code>
<p>Reload after checking. This compares the AP header and interface evidence only. It does not change approvals or verify distribution posting.</p></details></section>
@endif
@if(!$print)
<div class="bar tools"><a href="{{route('devinv.verify',$ref)}}">Verify chain (JSON)</a>
<a href="{{route('devinv.certificate',$ref)}}">Audit certificate</a>
@if($pass && $mine && in_array($i->status,['DRAFT','RETURNED']))<a href="{{route('devinv.edit',$ref)}}">Edit invoice</a>@endif</div>
@else<button class="tools" onclick="window.print()">Print / Save PDF</button>@endif
<section><h2>Invoice details</h2><div class="gridform">
@foreach(json_decode($i->header,true)??[] as $k=>$v)@if($v!==null)<div>{{strtoupper(str_replace('_',' ',$k))}}<br><b>{{$v}}</b></div>@endif @endforeach</div>
@foreach(\App\Modules\DevInvoiceWorkflow\Ledger::rows('invoice_lines',$ref) as $line)<article><b>Line {{$line['position']}} · {{$line['type']}} · {{$line['description']}}</b>
<p>@if(isset($line['manual_amount']))Manual amount @else{{$line['quantity']}} × {{$line['price']}} = @endif{{$line['amount']}}</p>
@foreach(array_filter($line,fn($v)=>$v!==null) as $k=>$v)@if(!in_array($k,['position','type','description','quantity','price','manual_amount','amount','distributions'])) {{$k}} <b>{{$v}}</b> · @endif @endforeach
@if(isset($line['distributions']))
<h2>Distributions</h2><table><thead><tr><th>Distribution</th><th>Account / CCID</th><th>GL date</th><th>Allocation</th><th>Amount</th><th>Details</th></tr></thead><tbody>
@foreach($line['distributions'] as $d)
<tr><td>{{$line['position']}}.{{$d['number']}}</td>
<td>{{implode('-',array_map(fn($k)=>$d[$k]??'?',config('devInvoice.segments')))}}<br>CCID {{$d['ccid']}}</td>
<td>{{$d['gl_date']}}</td><td>{{isset($d['percentage'])?$d['percentage'].'%':'Amount'}}</td><td>{{$d['amount']}}</td>
<td>@foreach([...\App\Modules\DevInvoiceWorkflow\Distributions::FIELDS,'account_description','line_type_lookup_code','period_snapshot','gst_component','tds_amount'] as $key)@if(filled($d[$key]??null))<div>{{str_replace('_',' ',$key)}} · {{$d[$key]}}</div>@endif @endforeach</td></tr>
@endforeach
</tbody></table>
@endif
</article>@endforeach
@foreach(DB::table('dev_inv_attachments')->where('ref',$ref)->get() as $file)<p><a href="{{route('devinv.download',[$ref,$file->id])}}">Document {{$file->position}}</a> <code>{{json_decode($file->data)->digest}}</code></p>@endforeach</section>
@if($batchId && $i->status==='DRAFT' && !$print)
<div class="bar"><a href="{{route('devinv.batches')}}">Open batch to submit all vouchers</a></div>
@elseif($pass && !$print && (in_array($i->status,['DRAFT','RETURNED'])?$mine:$admin) && !in_array($i->status,['REJECTED','IMPORTED_IN_EBS']))
<section class="tools"><h2>Workflow</h2>
<form method="post" action="{{route('devinv.action',$ref)}}">@csrf
<input type="hidden" name="version" value="{{$i->version}}">
@if($i->status==='PENDING_APPROVAL')
<p>Step {{$i->step}} · {{$steps[$i->step-1]['role']}}</p>
@if(config('devInvoice.sandbox') && $i->mode==='MOCK')
<div class="bar"><label class="flag"><input type="checkbox" value="1" name="simulate"> Admin Sandbox Mode · simulate approval</label>
<label>Act as<select name="role">@foreach($steps as $step)<option @selected($step['position']==$i->step)>{{$step['role']}}</option>@endforeach</select></label></div>@endif
<label>Comments (required to return or reject)<textarea name="comments" maxlength="1000"></textarea></label>
<div class="bar"><button name="event" value="APPROVE">Approve</button><button name="event" value="RETURN">Return for correction</button><button class="danger" name="event" value="REJECT">Reject</button></div>
@elseif($i->mode==='STAGING_ONLY' && $i->status==='STAGED')Waiting for manual pull.
@elseif($i->status==='EBS_ERROR' && ($stage?->interface_status==='UNKNOWN' || ($i->mode!=='MOCK' && $stage?->interface_status==='REJECTED_EBS')))
<p class="flag">Automatic retry is disabled for uncertain or EBS-rejected outcomes. Reconcile by web reference ({{$ref}}) in Oracle before taking further action.</p>
@else
@if($i->status==='PUSHED_TO_EBS' && $i->mode==='MOCK')<label><input type="checkbox" name="reject_mock" value="1"> Simulate Oracle rejection</label>@endif
@php([$event,$label]=match($i->status){'DRAFT'=>['SUBMIT','Submit for approval'],'RETURNED'=>['SUBMIT','Resubmit'],'APPROVED'=>['STAGE','Verify and stage'],'STAGED'=>['PUSH','Push to interface'],'PUSHED_TO_EBS'=>['SYNC','Sync import status'],'EBS_ERROR'=>['RETRY','Retry handoff']})
<button name="event" value="{{$event}}">{{($i->mode==='MOCK' && in_array($event,['STAGE','PUSH','RETRY','SYNC'])?'MOCK · ':'').$label}}</button>
@endif
</form></section>@endif
@if($stage)<section><h2>{{$i->mode}} · EBS staging · {{$stage->interface_status}}</h2>
Batch {{$stage->stg_batch_id}} · Group {{$stage->group_id}} · Request {{$stage->ebs_request_id}} · AP invoice {{$stage->ebs_invoice_id}} · Retries {{$stage->retry_count}}
<p>{{$stage->error_message}}</p></section>@endif
<section><h2>Approval ledger · UTC</h2>
@foreach($blocks as $b)
<article><b>#{{$b->block_index}} · {{$b->action}} · Step {{$b->step_no}} / {{$b->role_code}}</b>
@if($b->is_sandbox_simulation)<span class="flag">SIMULATED</span>@endif
<p>{{$b->timestamp_utc}} · {{$b->actor_name}} ({{$b->actor_email}})</p>
<p>{{$b->comments}}</p><p>{{$b->otp_mode}} · {{$b->otp_verification_status}} {{$b->otp_challenge_id}} {{$b->otp_verified_at}}</p>
@foreach(['payload_snapshot_hash','previous_hash','current_hash'] as $key)<div>{{$key}} <code>{{$b->$key}}</code></div>@endforeach</article>
@endforeach</section>
@endsection
