-- One read-only TOAD statement for the observed APPS-owned DEV installation.
-- No sequence increments, package calls, DDL, DML or approval changes.
-- Switch results are source-text observations only. UNKNOWN requires DBA review.
with flags as (
 select 'c_test_ready' flag_name from dual union all
 select 'c_reference_verified' from dual union all
 select 'c_form_rules_verified' from dual
), declarations as (
 select f.flag_name,
 case when count(s.line)<>1 then 'UNKNOWN'
      when max(case when regexp_like(s.text,':=[[:space:]]*false[[:space:]]*;[[:space:]]*(--.*)?$','i') then 1 else 0 end)=1 then 'FALSE'
      when max(case when regexp_like(s.text,':=[[:space:]]*true[[:space:]]*;[[:space:]]*(--.*)?$','i') then 1 else 0 end)=1 then 'TRUE'
      else 'UNKNOWN' end flag_value
 from flags f left join user_source s
   on s.name='XXBNR_WEB_INV_IFACE_PKG' and s.type='PACKAGE BODY'
   and regexp_like(s.text,'^[[:space:]]*'||f.flag_name||'[[:space:]]+constant[[:space:]]+boolean[[:space:]]*:=','i')
 group by f.flag_name
)
select sys_context('USERENV','CURRENT_EDITION_NAME') edition_name,
       (select flag_value from declarations where flag_name='c_test_ready') test_ready,
       (select flag_value from declarations where flag_name='c_reference_verified') reference_verified,
       (select flag_value from declarations where flag_name='c_form_rules_verified') form_rules_verified,
       (select count(*) from user_errors where name='XXBNR_WEB_INV_IFACE_PKG'
         and attribute='ERROR') compile_errors,
       (select count(*) from user_triggers where table_owner='APPS' and status='ENABLED'
         and table_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')) enabled_triggers,
       (select count(distinct referenced_name) from user_dependencies
         where name='XXBNR_WEB_INV_IFACE_PKG' and type='PACKAGE BODY'
         and referenced_owner='APPS' and referenced_type='TABLE'
         and referenced_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')) staging_table_dependencies,
       (select count(*) from apps.xxbnr_web_inv_hdr_stg) header_rows,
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
