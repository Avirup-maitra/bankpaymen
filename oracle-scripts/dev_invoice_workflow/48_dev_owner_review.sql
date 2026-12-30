-- CDBDEV / DEV / dev. APPS. Read-only. In TOAD run A, then B separately.
-- Never run a fresh installation or teardown on the strength of these counts.
-- A. Check actual owners, invalid objects and dependencies visible in the current edition.
with wanted as (
 select 'XXBNR_WEB_INV_HDR_STG' obj from dual union all
 select 'XXBNR_WEB_INV_LINE_STG' from dual union all
 select 'XXBNR_WEB_INV_BATCH_S' from dual union all
 select 'XXBNR_WEB_INV_HDR_S' from dual union all
 select 'XXBNR_WEB_INV_LINE_S' from dual union all
 select 'XXBNR_WEB_INV_IFACE_PKG' from dual
)
select sys_context('USERENV','CURRENT_EDITION_NAME') session_edition,
 w.obj,o.owner,o.object_type,o.status,
 case when o.owner='APPS' and o.object_type in ('TABLE','SEQUENCE') then 'STOP - APPS BASE OBJECT'
      when o.object_name is null then 'NOT VISIBLE'
      when o.object_type='SYNONYM' then 'CHECK TARGET IN 37'
      else 'REVIEW OWNER' end finding,
 (select count(*) from all_dependencies d
    where d.referenced_owner=o.owner and d.referenced_name=o.object_name
      and d.referenced_type=o.object_type) visible_dependencies,
 (select count(*) from all_triggers t where t.table_owner=o.owner and t.table_name=o.object_name
    and t.status='ENABLED' and o.object_type='TABLE') enabled_triggers
from wanted w left join all_objects o on o.object_name=w.obj
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS'
order by w.obj,o.owner,o.object_type;

-- B. ONLY when A identifies both APPS names as TABLE. A zero count does not authorize removal.
select (select count(*) from apps.xxbnr_web_inv_hdr_stg) header_rows,
       (select count(*) from apps.xxbnr_web_inv_line_stg) line_rows,
       (select count(*) from apps.xxbnr_web_inv_hdr_stg
         where group_id is not null or interface_invoice_id is not null
            or ebs_request_id is not null or ebs_invoice_id is not null) linked_headers,
       (select count(*) from apps.xxbnr_web_inv_line_stg
         where interface_line_id is not null) linked_lines,
       (select count(*) from apps.xxbnr_web_inv_line_stg l
         where not exists (select 1 from apps.xxbnr_web_inv_hdr_stg h where h.hdr_id=l.hdr_id)) orphan_lines,
       (select count(*) from user_constraints c
         join user_constraints p on p.constraint_name=c.r_constraint_name
         join user_cons_columns k on k.constraint_name=c.constraint_name
         join user_cons_columns pk on pk.constraint_name=p.constraint_name and pk.position=k.position
         where c.table_name='XXBNR_WEB_INV_LINE_STG' and c.constraint_type='R'
           and c.r_owner='APPS' and p.table_name='XXBNR_WEB_INV_HDR_STG'
           and k.column_name='HDR_ID' and pk.column_name='HDR_ID'
           and c.status='ENABLED' and c.validated='VALIDATED') validated_header_fk
from dual
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS';
