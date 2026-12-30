-- DBA review only. APPS-owned DEV staging, edition confirmed by script 49.
-- Use a fresh, idle DEV session. TOAD F5 as a script. Do not run fragments.
-- Temporary DML only on the two empty custom tables. No sequence calls.
-- Uses explicit negative IDs, checks two constraints and rolls back on every path.
set serveroutput on
declare
  v_ref constant varchar2(40) := 'QA-'||rawtohex(sys_guid());
  v_count number;
  v_phase varchar2(50) := 'target verification';
  missing_parent exception;
  pragma exception_init(missing_parent,-2291);

  procedure require_true(ok boolean, reason varchar2) is
  begin
    if ok is null or not ok then raise_application_error(-20150,reason); end if;
  end;

  procedure check_empty is
  begin
    select (select count(*) from apps.xxbnr_web_inv_hdr_stg)
         + (select count(*) from apps.xxbnr_web_inv_line_stg)
      into v_count from dual;
    require_true(v_count=0,'Staging is not empty. Stop and inspect script 49.');
  end;

  procedure test_header(p_id number,p_ref varchar2) is
  begin
    insert into apps.xxbnr_web_inv_hdr_stg
      (hdr_id,stg_batch_id,web_invoice_ref_id,chain_tip_hash,chain_verified_flag,sandbox_flag,
       created_by,org_id,vendor_id,vendor_site_id,invoice_num,invoice_type,invoice_date,gl_date,
       invoice_currency_code,header_amount,accts_pay_code_combination_id,payload_json)
    values(p_id,-501,p_ref,rpad('0',64,'0'),'N','Y',-1,105,5872354,352204,v_ref,'STANDARD',
       date '2026-08-20',date '2026-08-20','INR',100,8271514,'{"test":"rollback"}');
  end;
begin
  savepoint xxbnr_qa50_start;
  require_true(sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
    and sys_context('USERENV','CON_NAME')='DEV'
    and sys_context('USERENV','SERVICE_NAME')='dev'
    and sys_context('USERENV','SESSION_USER')='APPS'
    and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
    and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141',
    'Unexpected session. Recheck the DEV target and edition.');
  select count(*) into v_count from user_objects
   where object_type='TABLE' and status='VALID'
     and object_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG');
  require_true(v_count=2,'Expected both APPS base tables.');
  v_phase:='empty table and trigger checks';
  lock table apps.xxbnr_web_inv_hdr_stg, apps.xxbnr_web_inv_line_stg in exclusive mode nowait;
  check_empty;
  select count(*) into v_count from user_triggers
    where table_owner='APPS' and status='ENABLED'
      and table_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG');
  require_true(v_count=0,'Enabled trigger found. DBA review required.');
  select count(distinct lower(regexp_substr(text,'c_(test_ready|reference_verified|form_rules_verified)',1,1,'i')))
    into v_count from user_source where name='XXBNR_WEB_INV_IFACE_PKG' and type='PACKAGE BODY'
      and regexp_like(text,'^[[:space:]]*c_(test_ready|reference_verified|form_rules_verified)[[:space:]]+constant[[:space:]]+boolean[[:space:]]*:=[[:space:]]*false;[[:space:]]*$','i');
  require_true(v_count=3,'Cannot confirm all three disabled constants.');
  v_phase:='header and line';
  test_header(-502,v_ref);
  insert into apps.xxbnr_web_inv_line_stg
    (line_id,hdr_id,line_number,line_type,line_amount,code_combination_id)
  values(-503,-502,1,'ITEM',100,8253705);
  update apps.xxbnr_web_inv_hdr_stg set description='DEV TEST ONLY' where hdr_id=-502;
  update apps.xxbnr_web_inv_line_stg set description='DEV TEST ONLY' where line_id=-503;
  select count(*) into v_count from apps.xxbnr_web_inv_hdr_stg h
    join apps.xxbnr_web_inv_line_stg l on l.hdr_id=h.hdr_id
    where h.web_invoice_ref_id=v_ref and h.header_amount=l.line_amount and h.header_amount=100
      and h.interface_status='PENDING' and h.sandbox_flag='Y' and h.chain_verified_flag='N'
      and h.description=l.description and h.description='DEV TEST ONLY'
      and h.accts_pay_code_combination_id=8271514 and l.code_combination_id=8253705;
  require_true(v_count=1,'Header and line validation failed.');
  v_phase:='duplicate invoice';
  begin
    test_header(-504,v_ref||'-2');
    raise_application_error(-20151,'Duplicate supplier invoice was accepted.');
  exception when dup_val_on_index then
    if instr(upper(sqlerrm),'XXBNR_WEB_INV_SUPPLIER_UK')=0 then raise; end if;
  end;
  v_phase:='orphan line';
  begin
    insert into apps.xxbnr_web_inv_line_stg
      (line_id,hdr_id,line_number,line_type,line_amount,code_combination_id)
    values(-505,-599,2,'ITEM',100,8253705);
    raise_application_error(-20152,'Orphan line was accepted.');
  exception when missing_parent then null;
  end;
  v_phase:='rollback verification';
  rollback to xxbnr_qa50_start;
  check_empty;
  dbms_output.put_line('PASS: header and line matched. Duplicate and orphan blocked. Zero staging rows retained.');
exception when others then
  rollback to xxbnr_qa50_start;
  dbms_output.put_line('STOP: '||v_phase||'. Check the Oracle error and run 49.');
  raise;
end;
/
