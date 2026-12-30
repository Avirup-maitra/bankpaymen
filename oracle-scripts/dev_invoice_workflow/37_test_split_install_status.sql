-- One read-only TOAD statement. Run in CDBDEV with APPS visibility.
-- No rows means wrong target. Missing visibility requires DBA review.
-- Also inspect script 27 B and C. Source activation must be checked in EBS.
with expected as (
 select 'XXBNR_WEB_INV_BATCH_S' obj, 'SEQUENCE' kind from dual union all
 select 'XXBNR_WEB_INV_HDR_S','SEQUENCE' from dual union all
 select 'XXBNR_WEB_INV_LINE_S','SEQUENCE' from dual union all
 select 'XXBNR_WEB_INV_HDR_STG','TABLE' from dual union all
 select 'XXBNR_WEB_INV_LINE_STG','TABLE' from dual
), mappings as (
 select e.obj,e.kind,b.status base_status,s.table_name target_name,s.table_owner target_owner,
   case when exists (select 1 from all_objects x where x.owner='APPS'
                        and x.object_name=e.obj and x.object_type in ('TABLE','SEQUENCE','VIEW'))
        then 'APPS COLLISION'
        when s.synonym_name is null then 'MISSING'
        when s.db_link is not null then 'REMOTE'
        when s.table_owner='XXBNR' and t.status='VALID' and
         ((s.table_name=e.obj and t.object_type=e.kind)
           or (e.kind='TABLE' and s.table_name=e.obj||'#' and t.object_type='VIEW'))
        then 'OK' else 'CHECK' end mapping
 from expected e left join all_objects b on b.owner='XXBNR' and b.object_name=e.obj and b.object_type=e.kind
 left join all_synonyms s on s.owner='APPS' and s.synonym_name=e.obj
 left join all_objects t on t.owner=s.table_owner and t.object_name=s.table_name and t.object_type in ('TABLE','VIEW','SEQUENCE')
), pkg as (
 select count(*) valid_parts from all_objects where owner='APPS' and object_name='XXBNR_WEB_INV_IFACE_PKG'
  and object_type in ('PACKAGE','PACKAGE BODY') and status='VALID'
), switches as (
 select count(distinct lower(regexp_substr(text,'c_(test_ready|reference_verified|form_rules_verified)',1,1,'i'))) disabled_count
 from all_source where owner='APPS' and name='XXBNR_WEB_INV_IFACE_PKG' and type='PACKAGE BODY'
  and regexp_like(text,'^[[:space:]]*c_(test_ready|reference_verified|form_rules_verified)[[:space:]]+constant[[:space:]]+boolean[[:space:]]*:=[[:space:]]*false;[[:space:]]*$','i')
)
select sys_context('USERENV','CURRENT_EDITION_NAME') edition_name,
 m.obj,nvl(m.base_status,'NOT VISIBLE') base_status,m.target_owner,m.target_name,m.mapping,
 p.valid_parts,s.disabled_count
from mappings m cross join pkg p cross join switches s
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
order by m.obj;
