-- APPS@DEV TOAD F9. One read-only statement after 77. No submission or approval.
-- Name-based candidates across all OUs may include reports and miss custom jobs.
-- No EBS query here verifies bank connectivity or manual payment exclusion.
with pilot as (
 select 'WEB-DEV-SAIL-28310104' invoice_num,'TEST-SAIL-28310104' batch_name,
        'INVREQ-20261231-7D51A963CB028FE4' web_ref
 from dual
 where sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141'
), facts as (
 select (select count(*) from apps.ap_invoices_all i where
 (i.vendor_id=5872354 and i.invoice_num=t.invoice_num) or i.reference_key5=t.web_ref) ap_hits,
 (select count(*) from apps.ap_invoices_interface i where
 (i.vendor_id=5872354 and i.invoice_num=t.invoice_num) or i.reference_key5=t.web_ref) interface_hits,
 (select count(*) from apps.ap_batches_all b where b.batch_name=t.batch_name) batch_hits,
 (select count(*) from apps.fnd_executables where executable_name='XXBNR_DEV_AP_PROOF'
 or upper(execution_file_name) in ('XXBNR_DEV_AP_PROOF','APPS.XXBNR_DEV_AP_PROOF')) proof_exes,
 (select count(*) from apps.fnd_concurrent_programs where concurrent_program_name='XXBNR_DEV_AP_PROOF') proof_programs
 from pilot t
), activity as (
 select p.application_id,p.concurrent_program_name,p.user_concurrent_program_name,
 sum(case when r.phase_code='P' then 1 else 0 end) pending_count,
 sum(case when r.phase_code='R' then 1 else 0 end) running_count,
 sum(case when r.phase_code='I' then 1 else 0 end) inactive_count,
 min(case when r.phase_code='P' then r.requested_start_date end) earliest_pending
 from apps.fnd_concurrent_requests r
 join apps.fnd_concurrent_programs_vl p on p.application_id=r.program_application_id
 and p.concurrent_program_id=r.concurrent_program_id
 where r.phase_code in ('P','R','I')
 and regexp_like(p.concurrent_program_name||' '||p.user_concurrent_program_name,
 'PAYMENT|PAYABLE|DISBURS|BANK|TRANSMIT|TRANSFER|H2H|SFTP|NEFT|RTGS|IBY|PPR|APXPA','i')
 group by p.application_id,p.concurrent_program_name,p.user_concurrent_program_name
)
select case when f.ap_hits+f.interface_hits+f.batch_hits+f.proof_exes+f.proof_programs>0
 then 'REVIEW PILOT RECORDS' else 'KEEP DISABLED' end result,
 f.*,a.*
from facts f left join activity a on 1=1
order by a.running_count desc,a.pending_count desc,a.concurrent_program_name;
