-- DBA REVIEW ONLY — Option A (Split-Owner EBS R12.2: APPS package, disabled).
-- Part 2 of 2: Run once in a fresh SQL*Plus session connected as APPS ONLY,
-- AFTER 33_dev_split_xxbnr_objects_disabled.sql succeeded AND the DBA applied
-- approved AD_ZD steps (if required), XXBNR -> APPS privileges, and APPS synonyms.
-- Keep 03_xxbnr_web_inv_iface_pkg.pks and .pkb in the same directory as this file.
-- Edit dba_approved_install in a reviewed deployment copy only.
--
-- Leaves c_test_ready, c_reference_verified, and c_form_rules_verified all FALSE.
-- Does NOT modify ATTRIBUTE15, base AP tables, or submit any concurrent request.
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
  if nvl(dba_approved_install,'?') <> 'APPROVED_APPS_DEV' then
    raise_application_error(-20002,'Option A APPS package install disabled pending DBA approval copy');
  end if;
  if nvl(sys_context('USERENV','SESSION_USER'),'?') <> 'APPS'
     or nvl(sys_context('USERENV','CURRENT_SCHEMA'),'?') <> 'APPS' then
    raise_application_error(-20003,'Connect as APPS for Option A Part 2 package compile');
  end if;
  select count(*) into n from all_objects
    where object_name = 'XXBNR_WEB_INV_IFACE_PKG';
  if n <> 0 then
    raise_application_error(-20004,'XXBNR_WEB_INV_IFACE_PKG already visible. Stop for DBA review.');
  end if;
  select count(*) into n from apps.ap_lookup_codes
    where lookup_type='SOURCE' and lookup_code='WEB_INVOICE_PORTAL'
      and enabled_flag='Y'
      and nvl(start_date_active,date '1900-01-01') <= trunc(sysdate)
      and nvl(inactive_date,date '4712-12-31') > trunc(sysdate);
  if n <> 1 then
    raise_application_error(-20005,'Expected one active Payables SOURCE WEB_INVOICE_PORTAL');
  end if;
  -- Check the object actually reached by each private synonym, including EVs.
  select count(*) into n from (
    select synonym_name, table_name from all_synonyms
    where owner='APPS' and table_owner='XXBNR' and db_link is null
  ) s join all_objects o on o.owner='XXBNR' and o.object_name=s.table_name and o.status='VALID'
  where (s.synonym_name in ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S')
          and s.table_name=s.synonym_name and o.object_type='SEQUENCE')
     or (s.synonym_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')
          and ((s.table_name=s.synonym_name and o.object_type='TABLE')
            or (s.table_name=s.synonym_name||'#' and o.object_type='VIEW')));
  if n <> 5 then
    raise_application_error(-20007,'Expected five valid local APPS synonyms with matching XXBNR targets');
  end if;
  select count(*) into n from all_synonyms s join all_tab_columns c
    on c.owner=s.table_owner and c.table_name=s.table_name
    where s.owner='APPS' and s.table_owner='XXBNR' and s.db_link is null
      and ((s.synonym_name='XXBNR_WEB_INV_HDR_STG' and c.column_name='HDR_ID')
        or (s.synonym_name='XXBNR_WEB_INV_LINE_STG' and c.column_name='LINE_ID'));
  if n <> 2 then
    raise_application_error(-20008,'Missing ID columns on the actual APPS synonym targets');
  end if;
  dbms_output.put_line('Target CDBDEV/DEV/dev edition ' ||
    nvl(sys_context('USERENV','CURRENT_EDITION_NAME'),'?') || ' verified for APPS package compile.');
end;
/
@@03_xxbnr_web_inv_iface_pkg.pks
show errors package xxbnr_web_inv_iface_pkg
@@03_xxbnr_web_inv_iface_pkg.pkb
show errors package body xxbnr_web_inv_iface_pkg
declare
  n number;
begin
  select count(*) into n from user_objects
    where status='VALID' and object_name='XXBNR_WEB_INV_IFACE_PKG'
      and object_type in ('PACKAGE','PACKAGE BODY');
  if n <> 2 then
    raise_application_error(-20009,'Package spec or body invalid. Collect 27 A-C; do not rerun blindly.');
  end if;
  select count(distinct lower(regexp_substr(text,'c_(test_ready|reference_verified|form_rules_verified)',1,1,'i')))
    into n from user_source
    where name='XXBNR_WEB_INV_IFACE_PKG' and type='PACKAGE BODY'
    and regexp_like(text,'^[[:space:]]*c_(test_ready|reference_verified|form_rules_verified)[[:space:]]+constant[[:space:]]+boolean[[:space:]]*:=[[:space:]]*false;[[:space:]]*$','i');
  if n <> 3 then
    raise_application_error(-20010,'Cannot confirm disabled package switches. Stop for DBA review.');
  end if;
  dbms_output.put_line('APPS package spec and body VALID (all 3 switches FALSE). Run 27 A-C and 31. No invoice submitted.');
end;
/
