-- One read-only TOAD statement. No invoice numbers, user IDs or reference values.
-- Stop if no result row is returned. The identity guard only admits TEST.
-- A positive usage flag requires review, even if no DFF assignment is visible.
with instance_check as (
 select sys_context('USERENV','DB_UNIQUE_NAME') db_name,
        sys_context('USERENV','CON_NAME') container_name,
        sys_context('USERENV','SERVICE_NAME') service_name from dual
), assignments as (
 select count(*) assigned_rows,
        count(case when enabled_flag='Y' then 1 end) enabled_rows
 from apps.fnd_descr_flex_column_usages
 where application_id=200 and descriptive_flexfield_name='AP_INVOICES'
   and application_column_name='ATTRIBUTE15'
)
select d.db_name,d.container_name,d.service_name,a.assigned_rows,a.enabled_rows,
 case when exists (
   select 1 from apps.ap_invoices_all i
   where i.org_id in (103,104,105) and i.attribute15 is not null
 ) then 'Y' else 'N' end invoice_ref_in_use,
 case when exists (
   select 1 from apps.ap_invoices_interface i
   where i.org_id in (103,104,105) and i.attribute15 is not null
 ) then 'Y' else 'N' end interface_ref_in_use,
 (select count(*) from apps.ap_lookup_codes
  where lookup_type='SOURCE' and lookup_code='WEB_INVOICE_PORTAL') source_rows
from instance_check d cross join assignments a
where d.db_name='CDBDEV' and d.container_name='DEV' and d.service_name='dev';
