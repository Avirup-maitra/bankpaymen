-- APPS@DEV TOAD F9. Read-only. Configuration evidence only. Never authorizes submission.
with target as (
 select 'BNR DEV NO PAY' hold_code from dual
 where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
), facts as (
 select t.hold_code,
 (select count(*) from apps.ap_hold_codes c where upper(trim(c.hold_lookup_code))=t.hold_code) code_rows,
 (select count(*) from apps.ap_hold_codes c where c.hold_lookup_code=t.hold_code
  and c.hold_type='INVOICE HOLD REASON' and c.inactive_date is null) active_rows,
 (select count(*) from apps.ap_lookup_codes l where l.lookup_type='HOLD CODE'
  and l.lookup_code=t.hold_code and l.displayed_field=t.hold_code and l.enabled_flag='Y'
  and (l.start_date_active is null or l.start_date_active<=sysdate)
  and (l.inactive_date is null or l.inactive_date>sysdate)) lookup_rows,
 (select max(c.user_releaseable_flag) from apps.ap_hold_codes c
  where c.hold_lookup_code=t.hold_code) manual_release,
 (select count(*) from apps.fnd_concurrent_programs where concurrent_program_name='XXBNR_DEV_AP_PROOF') proof_programs
 from target t
)
select case when proof_programs<>0 then 'REVIEW PROOF REGISTRATION'
 when code_rows=0 and lookup_rows=0 then 'HOLD MISSING'
 when code_rows=1 and active_rows=1 and lookup_rows=1 then 'HOLD CONFIGURED'
 else 'REVIEW HOLD SETUP' end result, f.*, 'DISABLED' required_submission_state
from facts f;
