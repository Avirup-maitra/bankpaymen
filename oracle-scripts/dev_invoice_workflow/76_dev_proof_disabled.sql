-- REVIEW ONLY. Optional TOAD F9 compile check in a dedicated APPS@DEV session.
-- New object only. DDL implicitly commits. Do not register or submit this disabled build.
-- Neither this installer nor calling its disabled procedure can import an invoice.
declare
  confirmation constant varchar2(60) := :confirm_disabled_build;
  n number;
begin
  if nvl(confirmation,'?') <> 'COMPILE_DISABLED_28310104' then
    raise_application_error(-20160,'Disabled compile confirmation missing');
  end if;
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
 select (select count(*) from apps.fnd_concurrent_requests r
 join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
 and p.concurrent_program_id=r.concurrent_program_id
 where r.request_id=28310104 and r.requested_by=1361 and r.responsibility_id=50272
 and r.responsibility_application_id=200 and p.application_id=20003
 and p.concurrent_program_name='XXBNR_DEV_AP_CHECK' and r.phase_code='C'
 and r.status_code='C' and r.actual_completion_date is not null) check_pass,
 (select count(*) from apps.ap_invoices_all i where
 (i.vendor_id=5872354 and i.invoice_num=t.invoice_num) or i.reference_key5=t.web_ref) ap_hits,
 (select count(*) from apps.ap_invoices_interface i where
 (i.vendor_id=5872354 and i.invoice_num=t.invoice_num) or i.reference_key5=t.web_ref) interface_hits,
 (select count(*) from apps.ap_batches_all b where b.batch_name=t.batch_name) batch_hits,
 (select count(*) from all_objects where object_name='XXBNR_DEV_AP_PROOF') proof_objects,
 (select count(*) from apps.fnd_executables where executable_name='XXBNR_DEV_AP_PROOF') proof_exes,
 (select count(*) from apps.fnd_concurrent_programs where concurrent_program_name='XXBNR_DEV_AP_PROOF') proof_programs,
 (select count(*) from all_tab_privs where table_schema='SYS' and table_name='DBMS_LOCK'
 and privilege='EXECUTE' and grantee in ('APPS','PUBLIC')) lock_grants,
 (select count(distinct table_name) from all_tab_columns where owner='AP'
 and table_name in ('AP_INVOICES_ALL','AP_INVOICES_INTERFACE')
 and column_name='REFERENCE_KEY5' and data_length>=32) ref_columns,
 to_char(sysdate,'YYYY-MM-DD') db_day, t.*
 from pilot t
)
select count(*) into n from facts where check_pass=1 and ap_hits=0 and interface_hits=0
 and batch_hits=0 and proof_objects=0 and proof_exes=0 and proof_programs=0
 and lock_grants>0 and ref_columns=2;
  if n<>1 then raise_application_error(-20161,'Stop. Recheck 75 and DEV edition.'); end if;
  execute immediate 'create procedure XXBNR_DEV_AP_PROOF(errbuf out varchar2, retcode out varchar2) authid definer is
  payments_isolated constant boolean := false;
  ap_owner_approved constant varchar2(32) := null;
  c_ebs_user_id     constant number       := 1361;
  c_resp_id         constant number       := 50272;
  c_web_ref         constant varchar2(32) := ''INVREQ-20261231-7D51A963CB028FE4'';
  c_invoice_num     constant varchar2(50) := ''WEB-DEV-SAIL-28310104'';
  c_batch_name      constant varchar2(50) := ''TEST-SAIL-28310104'';

  c_org_id          constant number       := 105;
  c_vendor_id       constant number       := 5872354;
  c_vendor_site_id  constant number       := 352204;
  c_terms_id        constant number       := 10000;
  c_liability_ccid  constant number       := 8271514;
  c_dist_ccid       constant number       := 8253705;
  c_gl_date         constant date         := date ''2026-08-20'';
  c_amount          constant number(18,2) := 100.00;
  c_source          constant varchar2(30) := ''WEB_INVOICE_PORTAL'';

  approved_day constant date := null;
  l_n          number;
  l_group_id   number;
  l_inv_id     number;
  l_line_id    number;
  l_login_id   number;
  l_batch_arg  varchar2(100);
  l_req_id     number;
begin
  if nvl(sys_context(''USERENV'',''SESSION_USER''),''?'') <> ''APPS''
     or nvl(sys_context(''USERENV'',''DB_UNIQUE_NAME''),''?'') <> ''CDBDEV''
     or nvl(sys_context(''USERENV'',''CON_NAME''),''?'') <> ''DEV''
     or nvl(sys_context(''USERENV'',''SERVICE_NAME''),''?'') <> ''ebs_DEV''
     or nvl(sys_context(''USERENV'',''CURRENT_EDITION_NAME''),''?'') <> ''V_20261229_1141'' then
    raise_application_error(-20001,''Wrong DEV target'');
  end if;
  raise_application_error(-20027,''Disabled build. Payment isolation is unconfirmed.'');
  if approved_day is null or trunc(sysdate)<>approved_day then
    raise_application_error(-20022,''Outside approved DEV proof day'');
  end if;
  if nvl(ap_owner_approved,''?'') <> ''APPROVED_REFPROOF_DEV'' then
    raise_application_error(-20002,''Step 3 synthetic proof disabled pending AP owner approval copy'');
  end if;
  if payments_isolated is null or not payments_isolated then
    raise_application_error(-20019,''DEV payment exclusion must be independently verified'');
  end if;
  if c_ebs_user_id is null or c_ebs_user_id <> 1361 then
    raise_application_error(-20003,''Expected DEV tester 1361'');
  end if;
  if c_resp_id is null or c_resp_id <> 50272 then
    raise_application_error(-20004,''Use an approved SITES-OU 105 Payables responsibility (50272)'');
  end if;
  if c_web_ref is null or length(c_web_ref) <> 32
     or not regexp_like(c_web_ref,''^INVREQ-[0-9]{8}-[A-F0-9]{16}$'',''c'')
     or c_web_ref = ''INVREQ-20261230-727E60D070EA37DF'' then
    raise_application_error(-20005,''Fresh 32-char INVREQ reference required (cannot reuse MOCK draft)'');
  end if;
  if trim(c_invoice_num) is null or c_invoice_num <> upper(trim(c_invoice_num)) or lengthb(c_invoice_num) not between 1 and 50
     or upper(trim(c_invoice_num)) = ''WEB-DEV-PILOT-261230-01'' then
    raise_application_error(-20006,''Fresh invoice_num required (cannot reuse MOCK draft)'');
  end if;
  if trim(c_batch_name) is null or c_batch_name <> upper(trim(c_batch_name)) or lengthb(c_batch_name) not between 1 and 50
     or upper(trim(c_batch_name)) = ''TEST-SAIL-261230-01'' then
    raise_application_error(-20007,''Fresh batch_name (<=50 bytes) required (cannot reuse MOCK draft)'');
  end if;

  -- Require the actual running EBS request and its assigned context before DML.
  l_login_id := apps.fnd_global.login_id;
  if nvl(apps.fnd_global.user_id,-1) <> c_ebs_user_id
     or nvl(apps.fnd_global.resp_id,-1) <> c_resp_id
     or nvl(apps.fnd_global.resp_appl_id,-1) <> 200
     or nvl(apps.fnd_global.conc_request_id,0) <= 0 or nvl(l_login_id,0) <= 0 then
    raise_application_error(-20014,''Authenticated EBS concurrent request required'');
  end if;
  select count(*) into l_n from apps.fnd_concurrent_requests r
    join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
      and p.concurrent_program_id=r.concurrent_program_id
    join apps.fnd_executables e on e.application_id=p.executable_application_id
      and e.executable_id=p.executable_id
    where p.application_id=20003 and e.application_id=20003 and e.execution_method_code=''I''
      and e.executable_name=''XXBNR_DEV_AP_PROOF'' and upper(e.execution_file_name)=''XXBNR_DEV_AP_PROOF''
      and p.concurrent_program_name=''XXBNR_DEV_AP_PROOF'' and p.enabled_flag=''Y''
      and r.request_id=apps.fnd_global.conc_request_id and r.requested_by=c_ebs_user_id
      and r.responsibility_id=c_resp_id and r.responsibility_application_id=200 and r.phase_code=''R'';
  if l_n <> 1 then
    raise_application_error(-20018,''Running request and responsibility mismatch'');
  end if;
  select count(*) into l_n from apps.fnd_user u
   join apps.fnd_user_resp_groups_direct d on d.user_id=u.user_id
   join apps.fnd_responsibility r on r.application_id=d.responsibility_application_id
    and r.responsibility_id=d.responsibility_id
   where u.user_id=c_ebs_user_id and u.user_name=''B''||chr(38)||''R-USER6A''
    and r.application_id=200 and r.responsibility_id=c_resp_id
    and trunc(sysdate) between trunc(d.start_date) and nvl(trunc(d.end_date),date ''4712-12-31'')
    and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date ''4712-12-31'')
    and trunc(sysdate) between trunc(u.start_date) and nvl(trunc(u.end_date),date ''4712-12-31'');
  if l_n<>1 then raise_application_error(-20024,''Expected active named tester''); end if;
  apps.mo_global.init(''SQLAP'');
  if nvl(apps.mo_global.check_access(c_org_id),''N'') <> ''Y'' then
    raise_application_error(-20013,''Responsibility lacks access to OU 105'');
  end if;
  apps.mo_global.set_policy_context(''S'', c_org_id);

  select count(*) into l_n from apps.ap_lookup_codes
    where lookup_type=''SOURCE'' and lookup_code=c_source and enabled_flag=''Y''
      and nvl(start_date_active,date ''1900-01-01'') <= trunc(sysdate)
      and nvl(inactive_date,date ''4712-12-31'') > trunc(sysdate);
  if l_n <> 1 then
    raise_application_error(-20008,''Expected one active Payables SOURCE WEB_INVOICE_PORTAL'');
  end if;

  select count(*) into l_n from apps.hr_operating_units o join apps.gl_ledgers g
    on g.ledger_id=o.set_of_books_id where o.organization_id=c_org_id
    and g.ledger_id=1001 and g.chart_of_accounts_id=101 and g.currency_code=''INR'';
  if l_n<>1 then raise_application_error(-20025,''OU and INR ledger mismatch''); end if;

  select count(*) into l_n from apps.ap_suppliers s
    join apps.ap_supplier_sites_all v on v.vendor_id=s.vendor_id
    where s.vendor_id=c_vendor_id and s.segment1=''87701''
      and v.vendor_site_id=c_vendor_site_id and v.org_id=c_org_id
      and v.vendor_site_code=''51282'' and v.pay_site_flag=''Y''
      and s.enabled_flag=''Y'' and nvl(s.hold_all_payments_flag,''N'')=''N''
      and trunc(sysdate) between nvl(s.start_date_active,date ''1900-01-01'') and nvl(s.end_date_active,date ''4712-12-31'')
      and (v.inactive_date is null or v.inactive_date > trunc(sysdate))
      and v.accts_pay_code_combination_id=c_liability_ccid
      and nvl(v.terms_id,s.terms_id)=c_terms_id;
  if l_n <> 1 then
    raise_application_error(-20009,''SAIL supplier/pay-site/terms/liability check failed'');
  end if;

  select count(distinct application_id) into l_n from apps.gl_period_statuses
    where set_of_books_id=1001 and application_id in (101,200) and closing_status=''O''
      and adjustment_period_flag=''N'' and c_gl_date between start_date and end_date;
  if l_n <> 2 then
    raise_application_error(-20010,''AP and GL periods must both be open for 2026-08-20'');
  end if;

  select count(*) into l_n from apps.gl_code_combinations
    where chart_of_accounts_id=101 and enabled_flag=''Y'' and summary_flag=''N''
      and detail_posting_allowed_flag=''Y''
      and c_gl_date between nvl(start_date_active,date ''1900-01-01'') and nvl(end_date_active,date ''4712-12-31'')
      and ((code_combination_id=c_liability_ccid and account_type=''L'')
        or (code_combination_id=c_dist_ccid and segment2=''71160'' and account_type=''E''));
  if l_n <> 2 then
    raise_application_error(-20011,''Liability or distribution CCID check failed'');
  end if;

  -- Fixed site-reserved user lock. Release on transaction end. Never release another session''s lock.
  l_n:=sys.dbms_lock.request(id=>817421053,lockmode=>6,timeout=>0,release_on_commit=>true);
  if nvl(l_n,-1)<>0 then raise_application_error(-20023,''Proof lock unavailable''); end if;
  select count(*) into l_n from (
    select 1 from apps.ap_invoices_all
      where (vendor_id=c_vendor_id and invoice_num=upper(trim(c_invoice_num)))
         or (reference_key5=c_web_ref)
    union all
    select 1 from apps.ap_invoices_interface
      where (vendor_id=c_vendor_id and invoice_num=upper(trim(c_invoice_num)))
         or (reference_key5=c_web_ref));
  if l_n <> 0 then
    raise_application_error(-20012,''Duplicate invoice_num or REFERENCE_KEY5 already exists'');
  end if;

  if nvl(apps.fnd_profile.value(''AP_USE_INV_BATCH_CONTROLS''),''?'') <> ''Y'' then
    raise_application_error(-20016,''Expected enabled DEV batch controls'');
  end if;
  select count(*) into l_n from apps.ap_batches_all where batch_name=c_batch_name;
  if l_n <> 0 then
    raise_application_error(-20017,''Proof batch name already exists'');
  end if;
  l_batch_arg := c_batch_name;

  select count(*) into l_n from apps.fnd_concurrent_programs
   where application_id=200 and concurrent_program_name=''APXIIMPT'' and enabled_flag=''Y'';
  if l_n<>1 then raise_application_error(-20021,''Check APXIIMPT''); end if;
  l_group_id := apps.ap_interface_groups_s.nextval;
  select count(*) into l_n from apps.ap_invoices_interface
   where source=c_source and group_id=to_char(l_group_id);
  if l_n<>0 then raise_application_error(-20026,''Existing interface group''); end if;
  l_inv_id   := apps.ap_invoices_interface_s.nextval;
  l_line_id  := apps.ap_invoice_lines_interface_s.nextval;

  insert into apps.ap_invoices_interface
    (invoice_id, org_id, invoice_num, invoice_type_lookup_code, vendor_id, vendor_site_id,
     invoice_amount, invoice_currency_code, invoice_date, gl_date, terms_id,
     accts_pay_code_combination_id, description, source, group_id, reference_key5,
     created_by, creation_date, last_updated_by, last_update_date)
  values
    (l_inv_id, c_org_id, upper(trim(c_invoice_num)), ''STANDARD'', c_vendor_id, c_vendor_site_id,
     c_amount, ''INR'', c_gl_date, c_gl_date, c_terms_id,
     c_liability_ccid, ''DEV synthetic REFERENCE_KEY5 proof (no payment)'', c_source, to_char(l_group_id), c_web_ref,
     c_ebs_user_id, sysdate, c_ebs_user_id, sysdate);

  insert into apps.ap_invoice_lines_interface
    (invoice_id, invoice_line_id, line_number, line_type_lookup_code, amount, description,
     accounting_date, dist_code_combination_id, org_id,
     created_by, creation_date, last_updated_by, last_update_date)
  values
    (l_inv_id, l_line_id, 1, ''ITEM'', c_amount, ''DEV synthetic proof line (1:1)'',
     c_gl_date, c_dist_ccid, c_org_id,
     c_ebs_user_id, sysdate, c_ebs_user_id, sysdate);

  -- Exact 16-position APXIIMPT call matching 03_xxbnr_web_inv_iface_pkg.pkb:
  -- OU=105, Source=WEB_INVOICE_PORTAL, explicit Group, Batch, Purge=N, SkipValidation=N.
  l_req_id := apps.fnd_request.submit_request(
    application => ''SQLAP'',
    program     => ''APXIIMPT'',
    argument1   => to_char(c_org_id),
    argument2   => c_source,
    argument3   => to_char(l_group_id),
    argument4   => l_batch_arg,
    argument5   => null,
    argument6   => null,
    argument7   => null,
    argument8   => ''N'',
    argument9   => ''N'',
    argument10  => ''N'',
    argument11  => ''N'',
    argument12  => ''1000'',
    argument13  => to_char(apps.fnd_global.user_id),
    argument14  => to_char(l_login_id),
    argument15  => ''N'',
    argument16  => chr(0));

  if nvl(l_req_id, 0) <= 0 then
    rollback;
    raise_application_error(-20015,''APXIIMPT submission failed - '' || apps.fnd_message.get);
  end if;

  -- Log identifiers before commit. If commit is uncertain, reconcile before any action.
  apps.fnd_file.put_line(apps.fnd_file.log,''PENDING COMMIT. Check the following identifiers before any retry.'');
  apps.fnd_file.put_line(apps.fnd_file.log, ''  REQUEST_ID      = '' || l_req_id);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  GROUP_ID        = '' || l_group_id);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  INTERFACE_INV   = '' || l_inv_id);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  INTERFACE_LINE  = '' || l_line_id);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  WEB_REF         = '' || c_web_ref);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  INVOICE_NUM     = '' || upper(trim(c_invoice_num)));
  apps.fnd_file.put_line(apps.fnd_file.log, ''  BATCH_NAME      = '' || l_batch_arg);
  commit;
  retcode:=''0'';
  errbuf:=''APXIIMPT submitted. Reconcile child request ''||l_req_id;
exception when others then
  rollback;
  retcode:=''2'';
  errbuf:=substr(''STOP. Reconcile before retry. ''||sqlerrm,1,220);
end XXBNR_DEV_AP_PROOF;';
  select count(*) into n from user_objects where object_name='XXBNR_DEV_AP_PROOF'
    and object_type='PROCEDURE' and edition_name='V_20261229_1141' and status='VALID';
  if n<>1 then raise_application_error(-20162,'Review 47 B. Do not retry DDL.'); end if;
  dbms_output.put_line('Disabled proof compiled. Verify with 77. Do not register.');
end;
