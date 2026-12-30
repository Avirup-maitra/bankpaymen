-- One read-only TOAD statement in CDBDEV. Counts only. No reference values.
-- The two TEST exports list REFERENCE_KEY1 through REFERENCE_KEY5 as VARCHAR2(150).
-- A zero count does not establish ownership or prove import propagation.
with target as (
 select sys_context('USERENV','DB_UNIQUE_NAME') db_name,
        sys_context('USERENV','CON_NAME') container_name,
        sys_context('USERENV','SERVICE_NAME') service_name from dual
), units as (
 select 103 org_id from dual union all select 104 from dual union all select 105 from dual
), usage_counts as (
 select 'AP' origin,org_id,count(*) row_count,count(attribute15) attr15_used,
        count(reference_key1) key1_used,count(reference_key2) key2_used,
        count(reference_key3) key3_used,count(reference_key4) key4_used,
        count(reference_key5) key5_used
 from apps.ap_invoices_all
 where org_id in (103,104,105) group by org_id
 union all
 select 'INTERFACE',org_id,count(*),count(attribute15),
        count(reference_key1),count(reference_key2),count(reference_key3),
        count(reference_key4),count(reference_key5)
 from apps.ap_invoices_interface
 where org_id in (103,104,105) group by org_id
), origins as (
 select 'AP' origin from dual union all select 'INTERFACE' from dual
)
select u.org_id,o.origin,coalesce(c.row_count,0) row_count,
       coalesce(c.attr15_used,0) attr15_used,
       coalesce(c.key1_used,0) key1_used,coalesce(c.key2_used,0) key2_used,
       coalesce(c.key3_used,0) key3_used,coalesce(c.key4_used,0) key4_used,
       coalesce(c.key5_used,0) key5_used
from target t cross join units u cross join origins o
left join usage_counts c on c.org_id=u.org_id and c.origin=o.origin
where t.db_name='CDBDEV' and t.container_name='DEV' and t.service_name='dev'
order by u.org_id,o.origin;
