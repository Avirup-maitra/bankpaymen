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
-- APPS only. Site DBA must approve the local UPGRADE API and edition first.
declare
 n number;
begin
 select count(*) into n from all_objects where owner='APPS' and object_name in
  ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S',
   'XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG','XXBNR_WEB_INV_IFACE_PKG');
 if n<>0 then raise_application_error(-20102,'Existing APPS objects. Inspect 37 and 38.'); end if;
 select count(*) into n from all_objects where owner='XXBNR' and status='VALID' and
  ((object_type='TABLE' and object_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG'))
  or (object_type='SEQUENCE' and object_name in ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S')));
 if n<>5 then raise_application_error(-20103,'Check owner grants and base objects'); end if;
 select count(*) into n from all_objects where owner='XXBNR'
  and object_name in ('XXBNR_WEB_INV_HDR_STG#','XXBNR_WEB_INV_LINE_STG#');
 if n<>0 then raise_application_error(-20104,'Editioning views already present. Stop.'); end if;
end;
/
begin
 apps.ad_zd_table.upgrade('XXBNR','XXBNR_WEB_INV_HDR_STG');
 apps.ad_zd_table.upgrade('XXBNR','XXBNR_WEB_INV_LINE_STG');
end;
/
-- Require local editioning synonyms from the EBS API. Never bypass a missing EV.
declare
 n number;
begin
 select count(*) into n from user_synonyms s join all_objects t
  on t.owner=s.table_owner and t.object_name=s.table_name
 where s.synonym_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')
 and s.db_link is null and s.table_owner='XXBNR' and s.table_name=s.synonym_name||'#'
 and t.object_type='VIEW' and t.status='VALID';
 if n<>2 then raise_application_error(-20105,'Verify local EV names and grants before continuing'); end if;
end;
/
create synonym xxbnr_web_inv_batch_s for xxbnr.xxbnr_web_inv_batch_s;
create synonym xxbnr_web_inv_hdr_s for xxbnr.xxbnr_web_inv_hdr_s;
create synonym xxbnr_web_inv_line_s for xxbnr.xxbnr_web_inv_line_s;
prompt Check script 37 for five VALID objects and five OK mappings.
