-- TOAD. Read only. Run each statement separately in CDBDEV / DEV / dev.
-- Stop if any identity differs.
select sys_context('USERENV','DB_UNIQUE_NAME') db_unique_name,
       sys_context('USERENV','CON_NAME') container_name,
       sys_context('USERENV','SERVICE_NAME') service_name from dual;

-- Custom package and staging objects. No rows means absent or not visible.
select owner,object_name,object_type,status from all_objects
where object_name in ('XXBNR_WEB_INV_IFACE_PKG','XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG',
                      'XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S')
order by owner,object_name,object_type;

-- Visibility only. Script 24 C exposes the available status fields for this source.
select lookup_code,displayed_field
from apps.ap_lookup_codes where lookup_type='SOURCE' and lookup_code='WEB_INVOICE_PORTAL';

-- Confirm APXIIMPT parameter order, defaults and value sets before any submission.
select application_id,descriptive_flexfield_name,column_seq_num,application_column_name,
       end_user_column_name,required_flag,display_flag,default_type,default_value,flex_value_set_id
from apps.fnd_descr_flex_column_usages
where descriptive_flexfield_name='$SRS$.APXIIMPT' and enabled_flag='Y'
order by application_id,column_seq_num;

-- Check ATTRIBUTE15 availability and the distribution interface options in this release.
select owner,table_name,column_name,data_type,data_length
from all_tab_columns
where owner='AP' and table_name in ('AP_INVOICES_ALL','AP_INVOICES_INTERFACE','AP_INVOICE_LINES_INTERFACE')
and column_name in ('ATTRIBUTE15','DIST_CODE_COMBINATION_ID','DISTRIBUTION_SET_ID',
                    'DISTRIBUTION_SET_NAME','ACCTS_PAY_CODE_COMBINATION_ID','ORG_ID','GROUP_ID','REQUEST_ID')
order by table_name,column_name;
