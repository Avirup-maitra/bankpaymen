<style>
.brs-admin {font-variant-numeric:tabular-nums;--bd-accent:var(--ink)}
.brs-admin :is(.bd-head,.bd-actions,.bd-nav,.bd-title,.bd-tools) {display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.brs-admin :is(.bd-head,.bd-title) {justify-content:space-between}
.brs-admin .bd-head h1 {margin:0;font-size:clamp(22px,2vw,28px)}
.brs-admin .bd-nav {gap:6px 24px;margin:10px 0 18px;border-bottom:1px solid var(--line)}
.brs-admin .bd-nav a {padding:10px 0;color:var(--muted);font-size:14px;font-weight:600;border-bottom:3px solid transparent}
.brs-admin .bd-nav a:is(:hover,[aria-current]) {color:var(--bd-accent);border-color:#2973bb}
.brs-admin .bd-stats {display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:14px}
.brs-admin .bd-stats>* {display:grid;align-content:start;gap:5px;padding:16px 18px;background:var(--surface);border:1px solid var(--line);border-radius:12px;overflow-wrap:anywhere}
.brs-admin .bd-stats span {font-size:14px;font-weight:600}
.brs-admin .bd-stats strong {font-size:25px;line-height:1.25}
.brs-admin .bd-stats small,.brs-admin .bd-meta {font-size:13px;color:var(--muted);font-weight:400}
.brs-admin .bd-review {color:var(--bd-accent);box-shadow:inset 4px 0 #2973bb}
.brs-admin .bd-review:hover {border-color:#5185bd}
.brs-admin .bd-work {padding:13px 18px;margin-bottom:14px}
.brs-admin summary {cursor:pointer;font-weight:600}
.brs-admin .bd-work>summary span {margin-left:10px}
.brs-admin #accounts {scroll-margin-top:76px;padding:18px}
.brs-admin .bd-title h2 {font-size:18px;margin:0}
.brs-admin .bd-tools {margin:12px 0 16px;align-items:end}
.brs-admin .bd-tools label {margin:0!important;min-width:0;display:grid;gap:4px;font-size:13px;font-weight:600;flex:1 1 120px}
.brs-admin .bd-tools label:first-child {flex:3 1 230px}
.brs-admin .bd-tools label:last-of-type {flex:1 1 170px}
.brs-admin .bd-tools :is(input,select,button) {min-width:0;min-height:42px;height:42px;margin:0}
.brs-admin .bd-tools a {line-height:42px}
.brs-admin .bd-link,.brs-admin .bd-more>summary {font-size:13px;color:var(--bd-accent);font-weight:600}
.brs-admin .bd-link:hover {text-decoration:underline}
.brs-admin .brs-bank-accordion[open] {border-color:#5185bd}
.brs-admin .brs-bank-accordion>summary {padding:14px 12px}
.brs-admin .brs-bank-sum-name {overflow-wrap:anywhere}
.brs-admin .brs-bank-sum-meta {min-width:145px}
.brs-admin .bd-more {padding:5px 0;min-width:75px}
.brs-admin .bd-more[open] {flex-basis:100%}
.brs-admin .bd-more .bd-link {display:block;padding:5px 0}
.brs-admin .brs-period-table td {vertical-align:top}
.brs-admin .brs-period-table td:last-child {min-width:165px}
.brs-admin .bd-period summary {font-weight:400;color:var(--muted);font-size:12px}
.brs-admin .bd-break {color:#93350e;font-weight:600;background:#fff2df;border-radius:4px;padding:2px 4px}
@media(max-width:1100px){
.brs-admin .bd-stats {grid-template-columns:repeat(2,minmax(0,1fr))}
.brs-admin .bd-stats>* {padding:12px}
.brs-admin .bd-stats strong {font-size:21px}
}
@media(max-width:680px){
.brs-admin #accounts {padding:12px}
.brs-admin .bd-stats {gap:8px}
.brs-admin .bd-nav {gap:0 14px}
.brs-admin .brs-bank-sum-right {flex-wrap:wrap}
.brs-admin .brs-period-table :is(tbody,tr,td) {display:block;width:auto;white-space:normal}
.brs-admin .brs-period-table {min-width:0;width:100%}
.brs-admin .brs-period-table thead {display:none}
.brs-admin .brs-period-table td {padding:5px;border:none}
.brs-admin .brs-period-table tr {padding:10px 0;border-top:1px solid var(--line)}
.brs-admin .brs-period-table td[data-title]::before {content:attr(data-title);font-weight:600;display:block}
}
</style>
