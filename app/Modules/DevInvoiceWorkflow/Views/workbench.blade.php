<style>
.inv [hidden]{display:none!important}
.inv .wb-nav{display:flex;gap:4px;flex-wrap:wrap;padding:6px;background:#183850;border-radius:10px}
.inv .wb-nav button{background:transparent;color:white;min-height:36px;padding:7px 15px;transition:none}
.inv .wb-nav button[aria-pressed=true]{background:#fff;color:#123d59}
.inv .wb-nav button:hover{background:#30556e;color:white}
.inv .wb-nav button:last-child{margin-left:auto;border:1px solid #86b0c8}
.inv .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:1px;background:var(--edge);border:1px solid var(--edge);border-radius:10px;overflow:hidden;margin:12px 0}
.inv .summary-grid div{padding:12px 16px;background:white;color:var(--muted);font-size:12px}
.inv .summary-grid b{display:block;font-size:17px;color:var(--ink);overflow-wrap:anywhere;font-variant-numeric:tabular-nums}
.inv .summary-grid .mismatch{color:#a13142}
.inv .wb-grid{display:grid;gap:12px;grid-template-columns:repeat(5,minmax(0,1fr))}
.inv .wb-grid .wide{grid-column:span 2}
.inv .wb-panel details{margin-top:14px}
.inv .wb-panel summary{padding:5px 0}
.inv .wb-panel .bar{margin:10px 0;align-items:end}
.inv .wb-panel button{padding:7px 12px;font-size:13px}
.inv .secondary{background:var(--wash);color:var(--accent)}
.inv .wb-panel .amount{min-width:0;max-width:100%;overflow-wrap:anywhere;white-space:normal;margin-left:auto;font-variant-numeric:tabular-nums;font-size:16px}
.inv .wb-panel article{border-top:2px solid var(--edge)}
.inv .wb-panel article:first-child{margin-top:10px}
.inv .set-tools{padding:12px;border:1px solid var(--edge);background:var(--soft);border-radius:8px}
.inv .totals{box-shadow:0 -4px 12px #24405a0d;border-radius:6px}
.inv #checks{white-space:pre-line;display:block;margin-top:12px;font-size:14px}
@container invoices (max-width:850px){.inv .wb-grid,.inv .summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@container invoices (max-width:510px){.inv .wb-nav button{flex:auto;padding:7px 9px}.inv .wb-grid{grid-template-columns:1fr}.inv .wb-grid .wide{grid-column:auto}.inv .wb-panel .bar label{width:100%;flex-basis:100%!important}.inv .wb-panel .amount{font-size:13px;margin:0}.inv .wb-panel button{padding:7px 9px}.inv .wb-panel .bar{gap:7px}.inv .summary-grid div{padding:8px}.inv .summary-grid b{font-size:15px}}
</style>
<div class="wb-nav" aria-label="Invoice entry">
@foreach(['Header','Lines','Distributions','Tax & withholding','Documents'] as $tab=>$text)
<button type="button" data-tab="{{$tab}}" aria-pressed="{{$tab===0?'true':'false'}}">{{$text}}</button>
@endforeach
<button type="button" id="validate-entry">Validate invoice</button>
</div>
<div class="summary-grid">
@foreach(['Invoice amount','Line total','Distributed','Unallocated'] as $k=>$caption)
<div>{{$caption}}<b id="balance-{{$k}}">0.00</b></div>
@endforeach
</div>
<div role="status" id="checks" tabindex="-1" hidden></div>
<noscript>Enable JavaScript to edit and validate invoice lines.</noscript>
