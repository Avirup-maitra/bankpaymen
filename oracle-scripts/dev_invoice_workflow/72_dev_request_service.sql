-- APPS@DEV TOAD F9. No binds. Only the request log can confirm its historical service.
-- Current FNDLIBR sessions are hints, never a service allowlist.
with req as (
 select r.request_id,r.requested_by,r.responsibility_id,r.responsibility_application_id,
        v.responsibility_name,r.oracle_session_id,r.oracle_process_id,r.actual_start_date
 from apps.fnd_concurrent_requests r
 join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
  and p.concurrent_program_id=r.concurrent_program_id
 left join apps.fnd_responsibility_vl v on v.application_id=r.responsibility_application_id
  and v.responsibility_id=r.responsibility_id
 where r.request_id=28310095 and p.application_id=20003
  and p.concurrent_program_name='XXBNR_DEV_AP_CHECK'
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SESSION_USER')='APPS'
), services as (
 select s.service_name,
        sum(case when s.audsid=r.oracle_session_id and s.logon_time<=r.actual_start_date
                 and p.spid=r.oracle_process_id then 1 else 0 end) session_matches,
        sum(case when upper(s.program) like '%FNDLIBR%' then 1 else 0 end) fndlibr_sessions
 from req r join gv$session s on s.con_id=to_number(sys_context('USERENV','CON_ID'))
 left join gv$process p on p.inst_id=s.inst_id and p.addr=s.paddr
 where s.username='APPS' and (upper(s.program) like '%FNDLIBR%' or
       (s.audsid=r.oracle_session_id and s.logon_time<=r.actual_start_date and p.spid=r.oracle_process_id))
 group by s.service_name
)
select r.request_id,r.requested_by,r.responsibility_id,r.responsibility_name,
       r.responsibility_application_id,
       case when r.requested_by=1361 and r.responsibility_id=50272
            and r.responsibility_application_id=200 then 'YES' else 'NO' end sites_tester,
       s.service_name current_service,s.session_matches,s.fndlibr_sessions
from req r left join services s on 1=1
order by s.session_matches desc,s.service_name;
