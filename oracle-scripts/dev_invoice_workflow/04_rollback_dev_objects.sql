-- DBA REVIEW ONLY. Confirm ownership, preserve audit records, disable gateway,
-- stop pending requests and reconcile all interface records before teardown.
-- DDL commits implicitly. The default confirmation prevents accidental execution.
whenever sqlerror exit failure rollback
define teardown = NO
begin
 if '&&teardown' <> 'APPROVED_ARCHIVED' then
  raise_application_error(-20010,'Teardown disabled');
 end if;
end;
/
drop package xxbnr_web_inv_iface_pkg;
drop table xxbnr_web_inv_line_stg;
drop table xxbnr_web_inv_hdr_stg;
drop sequence xxbnr_web_inv_line_s;
drop sequence xxbnr_web_inv_hdr_s;
drop sequence xxbnr_web_inv_batch_s;
