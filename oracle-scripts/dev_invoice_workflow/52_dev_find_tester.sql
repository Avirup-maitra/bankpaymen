-- TOAD F9 as APPS on DEV. Bind :tester_name as VARCHAR2 without quotes.
-- Enter your named DEV EBS application login or exact registered email. Never a password.
-- Match by email only for discovery. Always verify the actual username before using 51.
with target as (
 select upper(trim(:tester_name)) sought, trunc(sysdate) as_of_day
 from dual
 where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
   and sys_context('USERENV','CON_NAME')='DEV'
   and sys_context('USERENV','SERVICE_NAME')='dev'
   and sys_context('USERENV','SESSION_USER')='APPS'
   and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
), candidates as (
 select t.sought,t.as_of_day,u.user_id,u.user_name,u.start_date,u.end_date,
        count(u.user_id) over () match_count
 from target t left join apps.fnd_user u
   on upper(u.user_name)=t.sought
   or (instr(t.sought,'@')>0 and upper(trim(u.email_address))=t.sought)
), facts as (
 select c.*,
   (select count(*) from apps.fnd_user_resp_groups_direct d
    where d.user_id=c.user_id and d.responsibility_application_id=200
      and d.responsibility_id=50272 and c.as_of_day between
      trunc(d.start_date) and nvl(trunc(d.end_date),date '4712-12-31')) direct_count
 from candidates c
)
select case
 when sought is null then 'ENTER EBS LOGIN'
 when match_count=0 then 'NO MATCH IN DEV'
 when match_count>1 then 'MULTIPLE MATCHES - VERIFY LOGIN'
 when user_id<=0 or upper(user_name) in ('SYSADMIN','APPS','GUEST','ANONYMOUS') then 'USE NAMED TESTER'
 when start_date is null then 'CHECK USER START DATE'
 when trunc(start_date)>as_of_day then 'USER NOT YET ACTIVE'
 when trunc(end_date)<as_of_day then 'USER END DATED'
 when direct_count=0 then 'VERIFY SITES ACCESS IN SYSADMIN'
 when direct_count>1 then 'REVIEW MULTIPLE ASSIGNMENTS'
 else 'VERIFY LOGIN THEN RUN 51' end next_step,
 match_count,user_name,user_id,start_date,end_date,
 case when user_id is not null then direct_count end direct_sites_50272
from facts
order by user_name;
