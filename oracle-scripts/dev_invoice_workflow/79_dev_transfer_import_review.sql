-- APPS@DEV F9. Read only. Times use the database clock. No file paths or raw arguments.
-- A completed request does not prove delivery. Missing history does not prove isolation.
with programs as (
 select application_id, concurrent_program_id, concurrent_program_name, enabled_flag
 from apps.fnd_concurrent_programs
 where ((application_id=20003 and concurrent_program_name in ('XXBNR_BANKFILE_COPY_PRG','BR_BANKADV_SBI'))
     or (application_id=200 and concurrent_program_name='APXIIMPT'))
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SESSION_USER')='APPS'
), activity as (
 select p.concurrent_program_name,p.enabled_flag,r.request_id,r.phase_code,r.status_code,
        r.hold_flag,r.requested_start_date,r.actual_start_date,r.actual_completion_date,
        case when p.concurrent_program_name='APXIIMPT' then
          case when trim(r.argument2) is null then 'UNKNOWN SOURCE'
               when upper(trim(r.argument2))<>'WEB_INVOICE_PORTAL' then 'OTHER SOURCE'
               when trim(r.argument1) is not null and trim(r.argument1)<>'105' then 'CHECK OTHER OU'
               when trim(r.argument3) is null then 'PORTAL - NO GROUP'
               else 'PORTAL - GROUP SET' end
        else 'BANK PROGRAM' end scope_hint
 from programs p join apps.fnd_concurrent_requests r
 on r.program_application_id=p.application_id and r.concurrent_program_id=p.concurrent_program_id
 where r.phase_code in ('P','R','I') or
 (p.application_id=20003 and r.phase_code='C' and r.actual_completion_date>=sysdate-30)
)
select to_char(sysdate,'YYYY-MM-DD HH24:MI:SS') db_now, concurrent_program_name,enabled_flag,
 phase_code,status_code,hold_flag,scope_hint,count(*) request_count,
 case when count(*)=1 then min(request_id) end single_request_id,
 sum(case when phase_code='P' and requested_start_date<=sysdate then 1 else 0 end) pending_due,
 to_char(min(case when phase_code='P' then requested_start_date end),'YYYY-MM-DD HH24:MI:SS') first_pending,
 to_char(max(actual_start_date),'YYYY-MM-DD HH24:MI:SS') latest_start,
 to_char(max(actual_completion_date),'YYYY-MM-DD HH24:MI:SS') latest_completion
from activity
group by concurrent_program_name,enabled_flag,phase_code,status_code,hold_flag,scope_hint
order by concurrent_program_name,phase_code,scope_hint,status_code,hold_flag;
