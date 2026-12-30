-- REVIEW ONLY. Run the complete file in a fresh SQL*Plus session after sign-off.
whenever oserror exit failure rollback
whenever sqlerror exit failure rollback
set define off
set serveroutput on
declare
 approved_edition constant varchar2(128) := null;
begin
 if nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?') <> 'CDBDEV'
    or nvl(sys_context('USERENV','CON_NAME'),'?') <> 'DEV'
    or nvl(sys_context('USERENV','SERVICE_NAME'),'?') <> 'dev'
    or nvl(sys_context('USERENV','SESSION_USER'),'?') <> 'APPS'
    or nvl(sys_context('USERENV','CURRENT_SCHEMA'),'?') <> 'APPS'
    or approved_edition is null
    or nvl(sys_context('USERENV','CURRENT_EDITION_NAME'),'?') <> approved_edition then
  raise_application_error(-20100,'Requires reviewed APPS deployment copy and approved DEV edition');
 end if;
end;
/
-- Fresh CHECK install only. Use this instead of 45 for the selected tester.
-- Script 53 confirmed user 1361. Recheck both ID and name at installation and execution.
declare
 n number;
begin
 select count(*) into n from apps.fnd_user u
 join apps.fnd_user_resp_groups_direct d on d.user_id=u.user_id
 join apps.fnd_responsibility r on r.application_id=d.responsibility_application_id
  and r.responsibility_id=d.responsibility_id
 where u.user_name='B'||chr(38)||'R-USER6A' and u.user_id=1361
  and r.application_id=200 and r.responsibility_id=50272
  and trunc(sysdate) between trunc(u.start_date) and nvl(trunc(u.end_date),date '4712-12-31')
  and trunc(sysdate) between trunc(d.start_date) and nvl(trunc(d.end_date),date '4712-12-31')
  and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date '4712-12-31');
 if n<>1 then raise_application_error(-20112,'Expected one active tester assignment. Review 53.'); end if;
 select count(*) into n from apps.fnd_application
  where application_id=20003 and application_short_name='XXBNR';
 if n<>1 then raise_application_error(-20114,'Verify XXBNR custom application ID in DEV'); end if;
 select count(*) into n from all_objects where object_name='XXBNR_DEV_AP_CHECK';
 if n<>0 then raise_application_error(-20109,'Object already visible. Inspect before proceeding.'); end if;
 select count(*) into n from (
   select 1 from apps.fnd_executables where executable_name='XXBNR_DEV_AP_CHECK'
   union all
   select 1 from apps.fnd_concurrent_programs where concurrent_program_name='XXBNR_DEV_AP_CHECK');
 if n<>0 then raise_application_error(-20113,'Existing CHECK registration. Inspect 53 before installation.'); end if;
end;
/
create procedure XXBNR_DEV_AP_CHECK(errbuf out varchar2, retcode out varchar2) authid definer is
  l_tester_id number;
  c_resp_id         constant number       := 50272;
  c_org_id          constant number       := 105;
  c_vendor_id       constant number       := 5872354;
  c_vendor_site_id  constant number       := 352204;
  c_terms_id        constant number       := 10000;
  c_liability_ccid  constant number       := 8271514;
  c_dist_ccid       constant number       := 8253705;
  c_gl_date         constant date         := date '2026-08-20';
  c_source          constant varchar2(30) := 'WEB_INVOICE_PORTAL';

  l_n          number;
  l_login_id   number;
begin
  if nvl(sys_context('USERENV','SESSION_USER'),'?') <> 'APPS'
     or nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?') <> 'CDBDEV'
     or nvl(sys_context('USERENV','CON_NAME'),'?') <> 'DEV'
     or nvl(sys_context('USERENV','SERVICE_NAME'),'?') <> 'dev' then
    raise_application_error(-20001,'Wrong DEV target');
  end if;
  select case when count(*)=1 then min(u.user_id) end into l_tester_id from apps.fnd_user u
 join apps.fnd_user_resp_groups_direct d on d.user_id=u.user_id
 join apps.fnd_responsibility r on r.application_id=d.responsibility_application_id
  and r.responsibility_id=d.responsibility_id
 where u.user_name='B'||chr(38)||'R-USER6A' and u.user_id=1361
  and r.application_id=200 and r.responsibility_id=50272
  and trunc(sysdate) between trunc(u.start_date) and nvl(trunc(u.end_date),date '4712-12-31')
  and trunc(sysdate) between trunc(d.start_date) and nvl(trunc(d.end_date),date '4712-12-31')
  and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date '4712-12-31');
  if l_tester_id is null then
    raise_application_error(-20003,'Expected one active selected tester assignment for Sites');
  end if;
  if c_resp_id is null or c_resp_id<>50272 then
    raise_application_error(-20004,'Use Sites responsibility 50272');
  end if;
  -- Require the actual running EBS request and its assigned context.
  l_login_id := apps.fnd_global.login_id;
  if nvl(apps.fnd_global.user_id,-1) <> l_tester_id
     or nvl(apps.fnd_global.resp_id,-1) <> c_resp_id
     or nvl(apps.fnd_global.resp_appl_id,-1) <> 200
     or nvl(apps.fnd_global.conc_request_id,0) <= 0 or nvl(l_login_id,0) <= 0 then
    raise_application_error(-20014,'Authenticated EBS concurrent request required');
  end if;
  select count(*) into l_n from apps.fnd_concurrent_requests r
    join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
      and p.concurrent_program_id=r.concurrent_program_id
    join apps.fnd_executables e on e.application_id=p.executable_application_id
      and e.executable_id=p.executable_id
    where p.application_id=20003 and e.application_id=20003
      and e.executable_name='XXBNR_DEV_AP_CHECK' and upper(e.execution_file_name)='XXBNR_DEV_AP_CHECK'
      and p.concurrent_program_name='XXBNR_DEV_AP_CHECK' and p.enabled_flag='Y'
      and r.request_id=apps.fnd_global.conc_request_id and r.requested_by=l_tester_id
      and r.responsibility_id=c_resp_id and r.responsibility_application_id=200 and r.phase_code='R';
  if l_n <> 1 then
    raise_application_error(-20018,'Running request and responsibility mismatch');
  end if;
  select count(*) into l_n from apps.fnd_user u
   where u.user_id=l_tester_id and u.user_name<>'SYSADMIN'
    and trunc(sysdate) between trunc(u.start_date) and nvl(trunc(u.end_date),date '4712-12-31');
  if l_n<>1 then raise_application_error(-20024,'Expected active named tester'); end if;
  apps.mo_global.init('SQLAP');
  if nvl(apps.mo_global.check_access(c_org_id),'N') <> 'Y' then
    raise_application_error(-20013,'Responsibility lacks access to OU 105');
  end if;
  apps.mo_global.set_policy_context('S', c_org_id);

  select count(*) into l_n from apps.ap_lookup_codes
    where lookup_type='SOURCE' and lookup_code=c_source and enabled_flag='Y'
      and nvl(start_date_active,date '1900-01-01') <= trunc(sysdate)
      and nvl(inactive_date,date '4712-12-31') > trunc(sysdate);
  if l_n <> 1 then
    raise_application_error(-20008,'Expected one active Payables SOURCE WEB_INVOICE_PORTAL');
  end if;

  select count(*) into l_n from apps.hr_operating_units o join apps.gl_ledgers g
    on g.ledger_id=o.set_of_books_id where o.organization_id=c_org_id
    and g.ledger_id=1001 and g.chart_of_accounts_id=101 and g.currency_code='INR';
  if l_n<>1 then raise_application_error(-20025,'OU and INR ledger mismatch'); end if;

  select count(*) into l_n from apps.ap_suppliers s
    join apps.ap_supplier_sites_all v on v.vendor_id=s.vendor_id
    where s.vendor_id=c_vendor_id and s.segment1='87701'
      and v.vendor_site_id=c_vendor_site_id and v.org_id=c_org_id
      and v.vendor_site_code='51282' and v.pay_site_flag='Y'
      and s.enabled_flag='Y' and nvl(s.hold_all_payments_flag,'N')='N'
      and trunc(sysdate) between nvl(s.start_date_active,date '1900-01-01') and nvl(s.end_date_active,date '4712-12-31')
      and (v.inactive_date is null or v.inactive_date > trunc(sysdate))
      and v.accts_pay_code_combination_id=c_liability_ccid
      and nvl(v.terms_id,s.terms_id)=c_terms_id;
  if l_n <> 1 then
    raise_application_error(-20009,'SAIL supplier/pay-site/terms/liability check failed');
  end if;

  select count(distinct application_id) into l_n from apps.gl_period_statuses
    where set_of_books_id=1001 and application_id in (101,200) and closing_status='O'
      and adjustment_period_flag='N' and c_gl_date between start_date and end_date;
  if l_n <> 2 then
    raise_application_error(-20010,'AP and GL periods must both be open for 2026-08-20');
  end if;

  select count(*) into l_n from apps.gl_code_combinations
    where chart_of_accounts_id=101 and enabled_flag='Y' and summary_flag='N'
      and detail_posting_allowed_flag='Y'
      and c_gl_date between nvl(start_date_active,date '1900-01-01') and nvl(end_date_active,date '4712-12-31')
      and ((code_combination_id=c_liability_ccid and account_type='L')
        or (code_combination_id=c_dist_ccid and segment2='71160' and account_type='E'));
  if l_n <> 2 then
    raise_application_error(-20011,'Liability or distribution CCID check failed');
  end if;

  if nvl(apps.fnd_profile.value('AP_USE_INV_BATCH_CONTROLS'),'?') <> 'Y' then
    raise_application_error(-20016,'Expected enabled DEV batch controls');
  end if;
  select count(*) into l_n from apps.fnd_concurrent_programs where application_id=200
    and concurrent_program_name='APXIIMPT' and enabled_flag='Y';
  if l_n<>1 then raise_application_error(-20021,'Check APXIIMPT'); end if;
  apps.fnd_file.put_line(apps.fnd_file.log,'PASS: DEV EBS context, OU 105, supplier, period, accounts, batch profile. No invoice or import.');
  retcode:='0';
  errbuf:='Read-only DEV check passed';
exception when others then
  retcode:='2';
  errbuf:=substr(sqlerrm,1,220);
end XXBNR_DEV_AP_CHECK;
/
show errors procedure XXBNR_DEV_AP_CHECK
declare
 n number;
begin
 select count(*) into n from user_objects where object_name='XXBNR_DEV_AP_CHECK' and object_type='PROCEDURE' and status='VALID';
 if n<>1 then raise_application_error(-20110,'Invalid procedure. Review USER_ERRORS.'); end if;
end;
/
