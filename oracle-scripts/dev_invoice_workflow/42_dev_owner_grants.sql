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
    or nvl(sys_context('USERENV','SESSION_USER'),'?') <> 'XXBNR'
    or nvl(sys_context('USERENV','CURRENT_SCHEMA'),'?') <> 'XXBNR'
    or approved_edition is null
    or nvl(sys_context('USERENV','CURRENT_EDITION_NAME'),'?') <> approved_edition then
  raise_application_error(-20100,'Requires reviewed XXBNR deployment copy and approved DEV edition');
 end if;
end;
/
-- XXBNR only. Review direct owner-to-APPS grants under the site's EBS patch policy.
-- These grants apply only to newly created custom objects. No DELETE or public access.
declare
 n number;
begin
 select count(*) into n from user_objects where status='VALID' and
  ((object_type='TABLE' and object_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG'))
  or (object_type='SEQUENCE' and object_name in ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S')));
 if n<>5 then raise_application_error(-20101,'Inspect 33 first'); end if;
end;
/
grant select,insert,update on xxbnr_web_inv_hdr_stg to apps;
grant select,insert,update on xxbnr_web_inv_line_stg to apps;
grant select on xxbnr_web_inv_batch_s to apps;
grant select on xxbnr_web_inv_hdr_s to apps;
grant select on xxbnr_web_inv_line_s to apps;
