-- DEV APPS, TOAD F9. Read-only. Run before registration and after any approved change.
-- Shows active responsibilities sharing the Sites group and other groups with a
-- direct CHECK entry or an all-programs XXBNR entry. Does not enumerate users.
with sites as (
 select group_application_id,request_group_id
 from apps.fnd_responsibility where application_id=200 and responsibility_id=50272
), rights_by_group as (
 select u.application_id,u.request_group_id,
        max(case when u.request_unit_type='A' then 1 else 0 end) all_xxbnr,
        max(case when u.request_unit_type='P' and p.concurrent_program_id is not null then 1 else 0 end) check_entry
 from apps.fnd_request_group_units u
 left join apps.fnd_concurrent_programs p on p.application_id=u.unit_application_id
   and p.concurrent_program_id=u.request_unit_id and p.concurrent_program_name='XXBNR_DEV_AP_CHECK'
 where u.unit_application_id=20003
   and (u.request_unit_type='A' or (u.request_unit_type='P' and p.concurrent_program_id is not null))
 group by u.application_id,u.request_group_id
)
select g.request_group_name, g.application_id group_app_id, r.responsibility_id,
       r.responsibility_name,
       case when r.application_id=200 and r.responsibility_id=50272 then 'TARGET'
            else 'OTHER' end scope_role,
       nvl(x.all_xxbnr,0) all_xxbnr,nvl(x.check_entry,0) check_entry
from apps.fnd_responsibility_vl r
join apps.fnd_request_groups g on g.application_id=r.group_application_id
 and g.request_group_id=r.request_group_id
left join rights_by_group x on x.application_id=g.application_id and x.request_group_id=g.request_group_id
cross join sites s
where ((g.application_id=s.group_application_id and g.request_group_id=s.request_group_id)
       or x.application_id is not null)
 and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date '4712-12-31')
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
order by g.request_group_name,r.responsibility_id;
