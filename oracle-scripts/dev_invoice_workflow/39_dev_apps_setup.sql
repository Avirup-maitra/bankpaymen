-- One read-only DEV APPS statement. Visibility only. Validate effective access in EBS.
-- dataset setup
select sys_context('USERENV','CURRENT_EDITION_NAME') edition_name,
 (select count(*) from apps.ap_lookup_codes
   where lookup_type='SOURCE' and lookup_code='WEB_INVOICE_PORTAL') source_rows,
 (select count(*) from apps.ap_lookup_codes
   where lookup_type='SOURCE' and lookup_code='WEB_INVOICE_PORTAL'
     and enabled_flag='Y' and nvl(trunc(start_date_active),date '1900-01-01') <= trunc(sysdate)
     and (inactive_date is null or inactive_date > trunc(sysdate))) active_source,
 (select count(*) from apps.fnd_concurrent_programs
   where application_id=200 and concurrent_program_name='APXIIMPT' and enabled_flag='Y') import_program,
 (select count(*) from apps.fnd_responsibility
   where application_id=200 and responsibility_id=50272 and trunc(sysdate) between
   trunc(start_date) and nvl(trunc(end_date),date '4712-12-31')) sites_resp,
 (select count(distinct organization_id) from apps.hr_operating_units
   where organization_id in (103,104,105) and set_of_books_id=1001) ledger_units
from dual
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS';
