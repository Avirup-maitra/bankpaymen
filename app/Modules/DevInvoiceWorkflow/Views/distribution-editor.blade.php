<section class="wb-panel" data-panel="2" hidden>
<h2>Distribution lines</h2>
<p class="subtle" id="job-status"></p>
<datalist id="mapped-jobs"></datalist>
<div class="bar">
<label style="flex:1">Invoice line<select id="line-picker"></select></label>
<button class="secondary" type="button" id="back-lines">Back to lines</button>
</div>
<div class="set-tools" @if(isset($h['erp'])) hidden @endif>
<div class="bar">
<label style="flex:1">Distribution set<select id="set-choice"></select></label>
<button class="secondary" type="button" id="apply-set">Apply set</button>
</div>
@if($admin && !isset($h['erp']))
<details id="new-set"><summary>Save accounts as a reusable SBU set</summary>
<div class="bar"><label>Set name<input id="set-name" maxlength="60"></label><label>Type<select id="set-kind"><option value="FULL">Full · percentages</option><option value="SKELETON">Skeleton · accounts only</option></select></label><button type="button" id="save-set">Save set</button></div>
</details>
@endif
<p class="subtle">Full sets use fixed percentages. Skeleton sets leave amounts for entry. Sets are available for non-PO lines only.</p>
</div>
<p class="subtle">Use Amount for signed ITEM splits. For OUs 103–105, enter the GST rate code, HSN and SAC on each distribution. Keep leading zeroes.</p>
<button type="button" class="secondary" id="item-template" hidden>Use material, IGST and TDS accounts</button>
<div id="allocations"></div>
<button type="button" id="add-dist">+ Add distribution</button>
</section>
<template id="allocation">
<div>
<div class="bar">
<label>Allocation method<select data-mode><option value="PERCENT">Percentage</option><option value="AMOUNT">Amount</option></select></label>
<button type="button" data-remainder class="secondary">Fill remaining balance</button>
<b class="amount" data-result></b>
</div>
<div class="summary-grid" data-postings hidden></div>
<div data-rows></div>
</div>
</template>
<template id="distribution">
<article>
<div class="bar"><strong data-number></strong><button type="button" class="secondary" data-copy>Duplicate</button><button type="button" class="danger" data-remove>Remove</button><b class="amount" data-share></b></div>
<strong data-account-name></strong><div class="wb-grid">
<label>Find by CCID<input data-ccid inputmode="numeric" autocomplete="off" placeholder="Oracle account ID"></label>
<label class="wide">GL combination<select required data-combination></select></label>
<label>GL date · defaults to header<input type="date" data-d="gl_date" @if(!config('devInvoice.future')) max="{{today()->toDateString()}}" @endif></label>
<label data-percent>Percentage<input data-d="percentage" inputmode="decimal" placeholder="0.0000"></label>
<label data-fixed>Amount<input data-d="amount" inputmode="decimal" placeholder="0.00"></label>
<label>Description<input data-d="description" maxlength="100"></label>
@foreach(config('devInvoice.segments') as $k)
<label>{{$label($k)}}<input data-d="{{$k}}" @if($k==='project') list="mapped-jobs" placeholder="Mapped job" @endif pattern="{{$chart::PATTERNS[$k]}}" autocomplete="off"></label>
@endforeach
@foreach(['gst_rate_code'=>'GST rate code · Attr 6','hsn_code'=>'HSN code · Attr 7','sac_code'=>'SAC code · Attr 8'] as $key=>$text)
<label>{{$text}}<input data-flex data-d="{{$key}}" maxlength="100"></label>
@endforeach
<label>Supplier · Attr 4<input data-d="distribution_supplier" maxlength="100"></label>
<label>Track as asset<select data-d="assets_tracking_flag"><option value="">Default</option><option value="Y">Yes</option><option value="N">No</option></select></label>
</div>
<details><summary>Project, expenditure, assets and tax codes</summary><div class="gridform">
@foreach(['project_number'=>'Project number','task_number'=>'Task number','expenditure_type'=>'Expenditure type','expenditure_org'=>'Expenditure organisation','expenditure_date'=>'Expenditure date','tax_code'=>'Tax code','tds_code'=>'TDS code','asset_book'=>'Asset book','asset_category'=>'Asset category','po_distribution_id'=>'PO distribution ID'] as $key=>$text)
<label>{{$text}}<input type="{{$key==='expenditure_date'?'date':'text'}}" data-d="{{$key}}" maxlength="100"></label>
@endforeach
</div></details>
</article>
</template>
