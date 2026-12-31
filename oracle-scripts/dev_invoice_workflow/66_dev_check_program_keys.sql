-- TOAD F9, APPS@DEV. Use only with named fields in Concurrent Programs instance details.
select p.application_id,p.concurrent_program_id,p.concurrent_program_name,
       p.enabled_flag,p.srs_flag
from apps.fnd_concurrent_programs p
where p.application_id=20003
 and p.concurrent_program_name='XXBNR_DEV_AP_CHECK'
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
 and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141';
