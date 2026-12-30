-- DBA REVIEW ONLY. SQL*Plus script for a new, single custom owner installation.
-- Use a dedicated, clean CDBDEV session. DDL commits. Never resume blindly.
-- Edit the NULL below in a reviewed deployment copy only. No credential prompts.
whenever oserror exit failure rollback
whenever sqlerror exit failure rollback
set define off
set serveroutput on
declare
  approved_owner constant varchar2(128) := null;
  n number;
begin
  if nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?') <> 'CDBDEV'
     or nvl(sys_context('USERENV','CON_NAME'),'?') <> 'DEV'
     or nvl(sys_context('USERENV','SERVICE_NAME'),'?') <> 'dev' then
    raise_application_error(-20001,'Wrong DEV target');
  end if;
  if approved_owner is null or approved_owner in ('APPS','APPLSYS','AP','GL','SYS','SYSTEM')
     or approved_owner <> sys_context('USERENV','SESSION_USER')
     or approved_owner <> sys_context('USERENV','CURRENT_SCHEMA') then
    raise_application_error(-20002,'Approved custom owner session required');
  end if;
  select count(*) into n from all_objects
    where object_name in ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S',
      'XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG','XXBNR_WEB_INV_IFACE_PKG',
      'XXBNR_WEB_INV_BATCH_IX','XXBNR_WEB_INV_GROUP_IX','XXBNR_WEB_INV_SUPPLIER_UK','XXBNR_WEB_INV_LINE_UK');
  if n <> 0 then raise_application_error(-20003,'Existing objects visible. Stop for DBA review.'); end if;
  select count(*) into n from user_constraints
    where constraint_name in ('XXBNR_WEB_INV_SUPPLIER_UK','XXBNR_WEB_INV_LINE_UK');
  if n <> 0 then raise_application_error(-20004,'Constraint name collision'); end if;
  select count(*) into n from ap_lookup_codes
    where lookup_type='SOURCE' and lookup_code='WEB_INVOICE_PORTAL';
  if n <> 1 then raise_application_error(-20005,'Expected one visible Payables source'); end if;
end;
/
@@01_create_staging_tables.sql
@@03_xxbnr_web_inv_iface_pkg.pks
show errors package xxbnr_web_inv_iface_pkg
@@03_xxbnr_web_inv_iface_pkg.pkb
show errors package body xxbnr_web_inv_iface_pkg
declare
  n number;
begin
  select count(*) into n from user_objects where status='VALID' and (
    (object_type='SEQUENCE' and object_name in ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S'))
    or (object_type='TABLE' and object_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG'))
    or (object_type in ('PACKAGE','PACKAGE BODY') and object_name='XXBNR_WEB_INV_IFACE_PKG'));
  if n <> 7 then raise_application_error(-20006,'Incomplete installation. Review 27 before further action.'); end if;
  dbms_output.put_line('Seven DEV objects valid. Run 27 and 31. No invoice submitted.');
end;
/
