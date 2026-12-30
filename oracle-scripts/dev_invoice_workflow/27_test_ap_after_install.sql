-- Read-only checks after an EBS DBA installs the disabled TEST artifacts.
-- Run separately in TOAD. Verify actual owners against the DBA deployment plan.
-- A. Expect all seven objects to be VALID in their designated owners.
with expected as (
 select 'XXBNR_WEB_INV_BATCH_S' object_name,'SEQUENCE' object_type from dual union all
 select 'XXBNR_WEB_INV_HDR_S','SEQUENCE' from dual union all
 select 'XXBNR_WEB_INV_LINE_S','SEQUENCE' from dual union all
 select 'XXBNR_WEB_INV_HDR_STG','TABLE' from dual union all
 select 'XXBNR_WEB_INV_LINE_STG','TABLE' from dual union all
 select 'XXBNR_WEB_INV_IFACE_PKG','PACKAGE' from dual union all
 select 'XXBNR_WEB_INV_IFACE_PKG','PACKAGE BODY' from dual
)
select e.object_name,e.object_type,o.owner,coalesce(o.status,'NOT VISIBLE') object_status
from expected e left join all_objects o
 on o.object_name=e.object_name and o.object_type=e.object_type
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by e.object_type,e.object_name,o.owner;

-- B. Review compilation diagnostics. Empty results alone do not establish validity.
select owner,type,line,position,attribute,text
from all_errors
where name='XXBNR_WEB_INV_IFACE_PKG' and type in ('PACKAGE','PACKAGE BODY')
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by owner,type,sequence;

-- C. Confirm each approved owner has valid indexes and enabled validated constraints.
select owner,table_name,'INDEX' kind,index_name object_name,status,uniqueness detail
from all_indexes
where table_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
union all
select owner,table_name,'CONSTRAINT',constraint_name,status,validated
from all_constraints
where table_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by 1,2,3,4;
