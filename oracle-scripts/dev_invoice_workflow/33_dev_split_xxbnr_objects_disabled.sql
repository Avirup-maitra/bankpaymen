-- DBA REVIEW ONLY — Option A (Split-Owner EBS R12.2: XXBNR data objects).
-- Part 1 of 2: Run once in a fresh SQL*Plus session connected as XXBNR ONLY.
-- Do NOT run as APPS. DDL commits permanently; never rerun blindly on error.
-- Keep 01_create_staging_tables.sql in the same directory as this file.
-- Edit dba_approved_install in a reviewed deployment copy only.
--
-- Pre-run DBA checks (outside this script):
--   1. Confirm zero collisions in DBA_OBJECTS across all schemas/editions for
--      XXBNR_WEB_INV_* (not only objects visible to XXBNR).
--   2. Confirm tablespace/quota for XXBNR and backup/recovery plan in CDBDEV.
--   3. Confirm EBS R12.2 AD_ZD compatibility for DEFAULT seq.nextval on HDR_ID/LINE_ID
--      and CHECK (payload_json IS JSON) on Oracle 19c before running AD_ZD_TABLE.UPGRADE.
--   4. After this script succeeds, apply site-approved AD_ZD upgrade (if required),
--      least-privilege object privileges (no PUBLIC, no base AP edits), and APPS
--      synonyms for all 5 XXBNR objects before running 34_dev_split_apps_package_disabled.sql.
--      (See OPTION_A_SPLIT_OWNER_HANDOFF.md for the exact object list.)
whenever oserror exit failure rollback
whenever sqlerror exit failure rollback
set define off
set serveroutput on
declare
  dba_approved_install constant varchar2(32) := null;
  n number;
begin
  if nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?') <> 'CDBDEV'
     or nvl(sys_context('USERENV','CON_NAME'),'?') <> 'DEV'
     or nvl(sys_context('USERENV','SERVICE_NAME'),'?') <> 'dev' then
    raise_application_error(-20001,'Wrong DEV target');
  end if;
  if nvl(dba_approved_install,'?') <> 'APPROVED_XXBNR_DEV' then
    raise_application_error(-20002,'Option A XXBNR install disabled pending DBA approval copy');
  end if;
  if nvl(sys_context('USERENV','SESSION_USER'),'?') <> 'XXBNR'
     or nvl(sys_context('USERENV','CURRENT_SCHEMA'),'?') <> 'XXBNR' then
    raise_application_error(-20003,'Connect directly as custom owner XXBNR');
  end if;
  select count(*) into n from all_objects
    where object_name in ('XXBNR_WEB_INV_HDR_STG#','XXBNR_WEB_INV_LINE_STG#','XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S',
      'XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG','XXBNR_WEB_INV_IFACE_PKG',
      'XXBNR_WEB_INV_BATCH_IX','XXBNR_WEB_INV_GROUP_IX','XXBNR_WEB_INV_SUPPLIER_UK','XXBNR_WEB_INV_LINE_UK');
  if n <> 0 then
    raise_application_error(-20004,'Existing objects visible. Stop for DBA review.');
  end if;
  select count(*) into n from user_constraints
    where constraint_name in ('XXBNR_WEB_INV_SUPPLIER_UK','XXBNR_WEB_INV_LINE_UK');
  if n <> 0 then
    raise_application_error(-20005,'Constraint name collision in XXBNR');
  end if;
  dbms_output.put_line('Target CDBDEV/DEV/dev edition ' ||
    nvl(sys_context('USERENV','CURRENT_EDITION_NAME'),'?') || ' verified for XXBNR.');
end;
/
@@01_create_staging_tables.sql
declare
  n number;
begin
  select count(*) into n from user_objects where status='VALID' and (
    (object_type='SEQUENCE' and object_name in ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S'))
    or (object_type='TABLE' and object_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')));
  if n <> 5 then
    raise_application_error(-20006,'Incomplete XXBNR install. Inspect user_objects/user_constraints before further action.');
  end if;
  dbms_output.put_line('Five XXBNR objects VALID. Apply approved AD_ZD/synonyms/privileges, then run 34 as APPS.');
end;
/
