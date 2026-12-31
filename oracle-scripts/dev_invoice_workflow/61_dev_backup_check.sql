-- Read-only. TOAD F9 as APPS in DEV before script 60.
-- Save the full PROCEDURE_DDL CLOB from the first row privately.
-- Export all remaining columns for every row as the grant inventory.
-- No rows, null DDL or a truncated export means STOP.
with target as (
 select object_name, edition_name, last_ddl_time
 from user_objects
 where object_name='XXBNR_DEV_AP_CHECK' and object_type='PROCEDURE'
   and status='VALID' and edition_name='V_20261229_1141'
   and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
   and sys_context('USERENV','CON_NAME')='DEV'
   and sys_context('USERENV','SERVICE_NAME')='dev'
   and sys_context('USERENV','SESSION_USER')='APPS'
   and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
   and sys_context('USERENV','CURRENT_EDITION_NAME')=edition_name
), backup_data as (
 select t.*, dbms_metadata.get_ddl('PROCEDURE',t.object_name,'APPS') procedure_ddl
 from target t
)
select b.object_name,b.edition_name,b.last_ddl_time,
       dbms_lob.getlength(b.procedure_ddl) ddl_chars,
       count(g.grantee) over () grant_rows,
       g.grantee,g.grantor,g.privilege,g.grantable,g.hierarchy,
       b.procedure_ddl
from backup_data b
left join user_tab_privs_made g on g.table_name=b.object_name
order by g.grantee,g.privilege;
