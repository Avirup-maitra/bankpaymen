-- Read-only TEST pre-install check. Run each SELECT in TOAD.
-- A. Verify every AP column referenced by the two INSERT lists in script 03.
-- Report any missing columns before the DBA compiles the package.
with required_columns as (
 select 'AP_INVOICES_INTERFACE' table_name,'INVOICE_ID' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'ORG_ID' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'INVOICE_NUM' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'INVOICE_TYPE_LOOKUP_CODE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'VENDOR_ID' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'VENDOR_SITE_ID' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'INVOICE_AMOUNT' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'INVOICE_CURRENCY_CODE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'INVOICE_DATE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'GL_DATE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'TERMS_ID' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'ACCTS_PAY_CODE_COMBINATION_ID' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'DESCRIPTION' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'EXCHANGE_RATE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'EXCHANGE_RATE_TYPE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'EXCHANGE_DATE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'PAY_GROUP_LOOKUP_CODE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'PAYMENT_METHOD_CODE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'SOURCE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'GROUP_ID' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'REFERENCE_KEY5' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'CREATED_BY' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'CREATION_DATE' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'LAST_UPDATED_BY' column_name from dual union all
 select 'AP_INVOICES_INTERFACE' table_name,'LAST_UPDATE_DATE' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'INVOICE_ID' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'INVOICE_LINE_ID' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'LINE_NUMBER' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'LINE_TYPE_LOOKUP_CODE' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'AMOUNT' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'DESCRIPTION' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'ACCOUNTING_DATE' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'DIST_CODE_COMBINATION_ID' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'ORG_ID' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'QUANTITY_INVOICED' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'UNIT_PRICE' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'PO_NUMBER' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'PO_LINE_NUMBER' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'PO_SHIPMENT_NUM' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'RECEIPT_NUMBER' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'TAX_CLASSIFICATION_CODE' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'CREATED_BY' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'CREATION_DATE' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'LAST_UPDATED_BY' column_name from dual union all
 select 'AP_INVOICE_LINES_INTERFACE' table_name,'LAST_UPDATE_DATE' column_name from dual
), checked as (
 select r.table_name,r.column_name,c.column_id
 from required_columns r left join all_tab_columns c
 on c.owner='AP' and c.table_name=r.table_name and c.column_name=r.column_name
)
select table_name,count(*) required_count,count(column_id) visible_count,
       listagg(case when column_id is null then column_name end,', ')
         within group(order by column_name) missing_or_invisible
from checked
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
group by table_name order by table_name;

-- B. Confirm sequence resolution and check for existing objects, synonyms
-- or invalid package versions. Missing custom names are expected before install.
with wanted as (
 select 'AP_INTERFACE_GROUPS_S' object_name from dual union all
 select 'AP_INVOICES_INTERFACE_S' from dual union all
 select 'AP_INVOICE_LINES_INTERFACE_S' from dual union all
 select 'XXBNR_WEB_INV_HDR_STG' from dual union all
 select 'XXBNR_WEB_INV_LINE_STG' from dual union all
 select 'XXBNR_WEB_INV_BATCH_S' from dual union all
 select 'XXBNR_WEB_INV_HDR_S' from dual union all
 select 'XXBNR_WEB_INV_LINE_S' from dual union all
 select 'XXBNR_WEB_INV_IFACE_PKG' from dual
)
select w.object_name,o.owner,o.object_type,nvl(o.status,'NOT VISIBLE') object_status
from wanted w left join all_objects o on o.object_name=w.object_name
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by w.object_name,o.owner,o.object_type;

-- C. Inspect any AP header descriptive flexfield assignments for historical ATTRIBUTE15 usage.
select descriptive_flex_context_code, end_user_column_name, enabled_flag, required_flag
from apps.fnd_descr_flex_column_usages
where application_id=200 and descriptive_flexfield_name='AP_INVOICES'
  and application_column_name='ATTRIBUTE15'
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by descriptive_flex_context_code;
