<style>
.inv:has(.sm){max-width:1680px;padding:18px 24px}
.inv:has(.sm) .heading{margin-bottom:12px}
.inv:has(.sm) .eyebrow{margin:0 0 3px}
.inv:has(.sm) h1{font-size:25px}
.inv:has(.sm) .tabs{margin-bottom:14px;border-radius:6px;padding:3px;gap:3px}
.inv:has(.sm) .tabs a{font-size:13px;padding:8px 12px;border-radius:4px}
.sm{--line:#d2dce7;--navy:#183652;--blue:#145897;font-size:13px;font-variant-numeric:tabular-nums}
.sm [hidden]{display:none!important}
.sm .sm-box{background:#fff;border:1px solid #bdcddd;border-radius:7px;overflow:hidden;box-shadow:0 2px 4px #17345209;margin:0 0 14px}
.sm .sm-row,.sm .sm-group,.sm .sm-pages,.sm .sm-pager,.sm .sm-tools{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.sm .sm-row,.sm .sm-tools{padding:11px 15px;justify-content:space-between}
.sm .sm-row{border-bottom:1px solid var(--line)}
.sm .sm-tools{background:var(--soft);border-top:1px solid var(--line)}
.sm form.sm-group{flex:1;gap:8px}
.sm .sm-find{position:relative;flex:1 1 235px;max-width:470px}
.sm .sm-find svg{position:absolute;left:10px;top:50%;transform:translateY(-50%);color:#506b84}
.inv .sm .sm-find input:not([type=hidden]):not([type=checkbox]),.inv .sm select{height:34px;min-height:34px;border-radius:4px;padding:5px 30px 5px 10px;border-color:#a9bbce;margin:0;font-size:13px}
.inv .sm .sm-find input:not([type=hidden]):not([type=checkbox]){padding:5px 9px 5px 34px}
.sm button,.sm .sm-outline,.sm .sm-reset{font-size:13px;border-radius:4px;min-height:34px;padding:6px 13px;gap:6px}
.sm button{background:var(--blue)}
.sm button:disabled{opacity:.55;cursor:default}
.sm .sm-outline{background:white;color:#174e80;border:1px solid #9db5cc}
.sm .sm-reset{color:#345671;display:inline-flex;align-items:center;padding:4px 8px}
.sm .sm-bar{background:var(--navy);color:white;padding:10px 15px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.sm .sm-bar h2,.sm .sm-tools h2{display:flex;align-items:center;gap:9px;margin:0;font-size:15px}
.sm .sm-bar h2{color:white}
.sm .sm-name{border-left:1px solid #7190aa;padding-left:14px;color:#e1edfa;overflow-wrap:anywhere;font-size:13px;font-weight:600}
.sm .sm-bar .sm-outline{border:1px solid #7891a9;background:#ffffff10;color:white;min-height:30px;padding:4px 11px}
.sm .sm-caption{color:#53697c;font-size:12px}
.sm .sm-pager{gap:4px}
.sm .sm-pager a,.sm .sm-pager span{width:27px;height:26px;border:1px solid #b7c8d9;background:white;border-radius:4px;display:grid;place-items:center;color:#174e80}
.sm .sm-pager span{opacity:.42}
.sm .sm-scroll{overflow:auto;max-height:368px;scrollbar-color:#93acc4 #f0f5fa;scrollbar-width:thin}
.sm .sm-master{max-height:230px}
.sm .sm-master table :is(th,td){padding-inline:9px}
.sm select[name=gst_state]{max-width:160px}
.sm table{border-spacing:0;border-collapse:separate;font-size:13px}
.sm table th,.sm table td{padding:7px 13px;text-align:left;line-height:1.38;white-space:nowrap;border:0;border-right:1px solid #e6edf4;border-bottom:1px solid #e1e9f0}
.sm table th{position:sticky;top:0;background:#e9f0f7;color:#334d65;z-index:1;font-weight:650;font-size:12px;border-color:#cfdae6}
.sm table td:last-child,.sm table th:last-child{border-right:none}
.sm table tbody tr:last-child td{border-bottom:none}
.sm table tbody tr:nth-child(even){background:#f8fafc}
.sm table tbody tr:hover{background:#eef6fd}
.sm table .sm-text{white-space:normal;overflow-wrap:anywhere;min-width:150px;max-width:460px}
.sm .sm-master tr[data-link]{cursor:pointer}
.sm .sm-master table tr[aria-selected=true]{background:#e1efff}
.sm .sm-master table tr[aria-selected=true] td:first-child{box-shadow:inset 4px 0 var(--blue)}
.sm .sm-master td a{color:#124d82;font-weight:700}
.sm table .sm-end{text-align:right}
.sm .sm-code{font-weight:650;color:#214364}
.sm .sm-dot{display:inline-flex;align-items:center;gap:6px;border-radius:4px;font-size:12px;font-weight:600;color:#50657a;background:#e9eef4;padding:2px 8px;white-space:nowrap}
.sm .sm-dot:before{content:'';width:6px;height:6px;border-radius:50%;background:currentColor}
.sm .sm-dot.yes{background:#dcf5ec;color:#116048}
.sm .sm-dot.wait{background:#fff0cd;color:#814809}
.sm .sm-segments{display:inline-flex;flex-wrap:wrap;gap:4px}
.sm .sm-segments button{background:transparent;color:#435d75;border:1px solid transparent;min-height:31px;padding:4px 9px;font-size:12px}
.sm .sm-segments button[aria-pressed=true]{background:#e1efff;border-color:#accced;color:#124c86}
.sm .sm-segments b{font-variant-numeric:tabular-nums}
.sm .sm-row .sm-site-search{max-width:330px}
.sm .sm-blank{padding:22px;color:#486078;text-align:center;border-top:1px solid var(--line)}
.sm dialog{width:min(760px,94vw);max-height:90vh;background:white;color:var(--ink);margin:auto;padding:0;border:0;border-radius:9px;box-shadow:0 12px 50px #10294242}
.sm dialog::backdrop{background:#0e213970}
.sm .sm-body{padding:20px}
.sm .sm-body p{margin:0 0 14px}
.sm .sm-body .bar{margin:12px 0 0}
.sm .sm-body form:not(#erp-import) .bar{justify-content:flex-end}
.sm .sm-body #erp-import{align-items:end;margin:18px 0}
.sm .sm-body #erp-import label{flex:1 1 250px}
.sm .sm-body #master-report p{margin:4px 0}
.sm .sm-body .gridform{grid-template-columns:repeat(2,minmax(0,1fr))}
.sm .sm-body input:not([type=hidden]):not([type=checkbox]),.sm .sm-body select{font-size:13px;border-radius:4px;min-height:36px;margin-top:5px;padding-block:6px}
.sm .sm-compact{display:none}
@container invoices (max-width:710px){
.sm .sm-compact{display:block;color:#476079;font-size:11px;font-weight:400;margin-top:3px;white-space:normal;overflow-wrap:anywhere}
.sm .sm-master tr>:is(:nth-child(3),:nth-child(4),:nth-child(5),:nth-child(n+7)),.sm #site-scroll tr>:is(:nth-child(2),:nth-child(3),:nth-child(5),:nth-child(7)){display:none}
.sm .sm-scroll table .sm-text{min-width:0;white-space:normal;overflow-wrap:anywhere}
.sm .sm-scroll table :is(td,th):first-child{width:24%;white-space:normal;overflow-wrap:anywhere}
.sm .sm-scroll table :is(th,td):nth-child(6){width:26%;text-align:right}
.sm .sm-scroll table{table-layout:fixed}
.sm .sm-scroll table th{white-space:normal}
.sm .sm-scroll table .sm-dot{font-size:11px;padding:2px 4px;gap:3px}
.sm .sm-scroll table .sm-dot:before{display:none}
.sm .sm-master{max-height:265px}
}
@container invoices (max-width:780px){
.sm .sm-row,.sm .sm-tools,.sm .sm-bar{padding:10px;gap:8px}
.sm .sm-find{min-width:100%;max-width:none}
.sm form.sm-group{flex-basis:100%}
.sm .sm-bar .sm-group{flex:1}
.sm .sm-name{border:0;padding:0;flex-basis:100%}
.sm .sm-body .gridform{grid-template-columns:1fr}
.sm table th,.sm table td{padding:7px 9px}
.sm .sm-master .sm-text{min-width:195px}
.sm table{font-size:12px}
.sm .sm-segments button{padding:4px 6px}
}
@media(max-width:720px){.inv:has(.sm){padding:10px}.inv:has(.sm) .tabs a{padding:6px 2px;font-size:12px}}
</style>
