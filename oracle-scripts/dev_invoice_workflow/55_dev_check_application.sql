-- DEV APPS, TOAD F9. No binds. Candidate custom applications only.
-- GROUP_APPLICATION owns REPORT USER6. The executable uses the DBA-approved
-- custom APPLICATION_NAME. A naming pattern alone cannot select it.
with sites as (
 select r.group_application_id,r.request_group_id,g.request_group_name,
        a.application_name group_application
 from apps.fnd_responsibility r
 join apps.fnd_request_groups g on g.application_id=r.group_application_id
   and g.request_group_id=r.request_group_id
 join apps.fnd_application_vl a on a.application_id=g.application_id
 where r.application_id=200 and r.responsibility_id=50272
), candidates as (
 select a.application_id,a.application_short_name,a.application_name,
        count(e.executable_id) existing_executables
 from apps.fnd_application_vl a
 left join apps.fnd_executables e on e.application_id=a.application_id
 where upper(a.application_short_name) like 'XX%'
   or upper(a.application_short_name) like 'BNR%'
   or regexp_like(a.application_name,'(^|[^[:alnum:]])CUSTOM([^[:alnum:]]|$)','i')
 group by a.application_id,a.application_short_name,a.application_name
)
select s.request_group_name,s.group_application,
 (select count(*) from apps.fnd_responsibility r
   where r.group_application_id=s.group_application_id and r.request_group_id=s.request_group_id
   and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date '4712-12-31')) active_resps_using_group,
 c.application_id,c.application_short_name,c.application_name,c.existing_executables
from sites s left join candidates c on 1=1
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
order by c.application_short_name;
