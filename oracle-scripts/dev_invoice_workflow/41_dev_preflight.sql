-- APPS / DEV. Run each SELECT separately. No change is made.
-- A. Confirm identity, edition and existence of XXBNR.
select sys_context('USERENV','DB_UNIQUE_NAME') db_name,
       sys_context('USERENV','CON_NAME') pdb_name,
       sys_context('USERENV','SERVICE_NAME') service_name,
       sys_context('USERENV','SESSION_USER') login_schema,
       sys_context('USERENV','CURRENT_EDITION_NAME') edition_name,
       (select count(*) from all_users where username='XXBNR') owner_count
from dual;

-- B. DBA must verify two positional string inputs to AD_ZD_TABLE.UPGRADE
-- and that any remaining inputs have defaults. Stop if the local API differs.
select owner,package_name,object_name,overload,position,argument_name,data_type,in_out,defaulted
from all_arguments
where owner='APPS' and package_name='AD_ZD_TABLE' and object_name='UPGRADE'
 and data_level=0 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV' and sys_context('USERENV','SERVICE_NAME')='dev'
order by overload,sequence;

-- C. Bind :tester_name to the approved DEV username, never a password.
-- A direct assignment only. Review inherited access separately in System Administrator.
select u.user_id,r.application_id,r.responsibility_id,r.responsibility_name,
       r.request_group_id,r.group_application_id
from apps.fnd_user u join apps.fnd_user_resp_groups_direct g on g.user_id=u.user_id
join apps.fnd_responsibility_vl r on r.application_id=g.responsibility_application_id
 and r.responsibility_id=g.responsibility_id
where u.user_name=upper(trim(:tester_name)) and u.user_id>0 and u.user_name<>'SYSADMIN'
 and r.application_id=200 and r.responsibility_id=50272
 and trunc(sysdate) between trunc(u.start_date) and nvl(trunc(u.end_date),date '4712-12-31')
 and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date '4712-12-31')
 and trunc(sysdate) between trunc(g.start_date) and nvl(trunc(g.end_date),date '4712-12-31')
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV' and sys_context('USERENV','SERVICE_NAME')='dev';
