-- Read only. In TOAD select ONE statement through its semicolon and press F9.
-- A. Preferred for a DEV DBA or existing catalog-authorized session.
-- Do not request extra grants. On ORA-00942 or ORA-01031 use the DBA or B.
-- Every name appears even if absent. Inspect ALL owners, editions and types.
-- A missing edition name may indicate a noneditioned object.
with names as (
 select 'XXBNR_WEB_INV_BATCH_S' obj from dual union all
 select 'XXBNR_WEB_INV_HDR_S' from dual union all
 select 'XXBNR_WEB_INV_LINE_S' from dual union all
 select 'XXBNR_WEB_INV_HDR_STG' from dual union all
 select 'XXBNR_WEB_INV_LINE_STG' from dual union all
 select 'XXBNR_WEB_INV_HDR_STG#' from dual union all
 select 'XXBNR_WEB_INV_LINE_STG#' from dual union all
 select 'XXBNR_WEB_INV_IFACE_PKG' from dual union all
 select 'XXBNR_WEB_INV_BATCH_IX' from dual union all
 select 'XXBNR_WEB_INV_GROUP_IX' from dual union all
 select 'XXBNR_WEB_INV_SUPPLIER_UK' from dual union all
 select 'XXBNR_WEB_INV_LINE_UK' from dual
)
select sys_context('USERENV','CURRENT_EDITION_NAME') session_edition,
 n.obj, o.owner, o.object_type, o.edition_name object_edition,
 case when o.object_name is null then 'ABSENT' else o.status end object_status
from names n left join sys.dba_objects_ae o on o.object_name=n.obj
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
order by n.obj,o.owner,o.object_type,o.edition_name;

-- B. Fallback for an authorized XXBNR owner session only. No schema switching.
-- Checks base objects and direct grants to APPS on base objects and possible # views.
-- An empty result means STOP and verify login and target. This is not an all-owner check.
with expected as (
 select 'XXBNR_WEB_INV_BATCH_S' obj,'SEQUENCE' kind from dual union all
 select 'XXBNR_WEB_INV_HDR_S','SEQUENCE' from dual union all
 select 'XXBNR_WEB_INV_LINE_S','SEQUENCE' from dual union all
 select 'XXBNR_WEB_INV_HDR_STG','TABLE' from dual union all
 select 'XXBNR_WEB_INV_LINE_STG','TABLE' from dual
), rights_by_object as (
 select table_name,
  max(case when privilege='SELECT' then 'Y' else 'N' end) can_select,
  max(case when privilege='INSERT' then 'Y' else 'N' end) can_insert,
  max(case when privilege='UPDATE' then 'Y' else 'N' end) can_update
 from user_tab_privs_made where grantee='APPS'
 group by table_name
)
select sys_context('USERENV','CURRENT_EDITION_NAME') session_edition,
 e.obj, nvl(b.status,'ABSENT') base_status, v.status hash_view_status,
 nvl(g.can_select,'N') base_select, g.can_insert base_insert, g.can_update base_update,
 h.can_select view_select,h.can_insert view_insert,h.can_update view_update
from expected e
left join user_objects b on b.object_name=e.obj and b.object_type=e.kind
left join user_objects v on e.kind='TABLE' and v.object_name=e.obj||'#' and v.object_type='VIEW'
left join rights_by_object g on g.table_name=e.obj
left join rights_by_object h on h.table_name=v.object_name
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='XXBNR'
 and sys_context('USERENV','CURRENT_SCHEMA')='XXBNR'
order by e.obj;
