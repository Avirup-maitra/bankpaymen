-- TOAD F9. Enter the new BNR DEV AP Check request ID as a number.
-- Read only. APPS@DEV if permitted, otherwise an authorized DEV DBA in the DEV PDB.
-- These are CURRENT session attributes. Do not use them alone to change the allowlist.
with req as (
 select r.request_id,r.requested_by,r.responsibility_id,r.responsibility_application_id,
        r.oracle_session_id,r.oracle_process_id,r.actual_start_date,
        r.phase_code,r.status_code,case when instr(r.completion_text,'ORA-20001')>0
        then 'YES' else 'NO' end target_error
 from apps.fnd_concurrent_requests r
 join apps.fnd_concurrent_programs cp on cp.application_id=r.program_application_id
  and cp.concurrent_program_id=r.concurrent_program_id
 where r.request_id=:check_request_id and cp.application_id=20003
  and cp.concurrent_program_name='XXBNR_DEV_AP_CHECK'
), candidates as (
 select s.username,s.service_name from req r
 join gv$session s on s.audsid=r.oracle_session_id and s.logon_time<=r.actual_start_date
 join gv$process p on p.inst_id=s.inst_id and p.addr=s.paddr and p.spid=r.oracle_process_id
 where s.con_id=to_number(sys_context('USERENV','CON_ID'))
)
select r.request_id,r.requested_by,r.responsibility_id,r.responsibility_application_id,
 case when r.requested_by=1361 then 'YES' else 'NO' end user_ok,
 case when r.responsibility_id=50272 then 'YES' else 'NO' end sites_ok,
 case when r.responsibility_application_id=200 then 'YES' else 'NO' end app_ok,
 r.phase_code,r.status_code,r.target_error,summary_row.*
from req r cross join (select count(*) candidate_count,
 case when count(*)=1 then max(username) end current_login,
 case when count(*)=1 then max(service_name) end current_service,
 case when count(*)=0 then 'NO LIVE MATCH'
      when count(*)>1 then 'AMBIGUOUS'
      when max(username)='APPS' and max(service_name)='ebs_DEV' then 'MATCHES CHECK 73 SERVICE'
      else 'REVIEW CURRENT VALUES' end result
from candidates
) summary_row
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV';
