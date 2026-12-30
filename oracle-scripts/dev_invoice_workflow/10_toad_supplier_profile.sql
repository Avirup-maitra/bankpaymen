-- Run A to F separately in a read-only R12 reporting session.
-- Return column metadata, function names and counts. Keep live account data in ERP.
-- The prompts use supplier 87701 (VENDOR_ID 5872354), OU 105.

-- A. Identify the registered form and function behind Supplier Details.
select distinct f.form_name, ft.user_form_name, ff.function_name, ffl.user_function_name
  from fnd_form f
  join fnd_form_tl ft on ft.form_id=f.form_id and ft.application_id=f.application_id
                       and ft.language=userenv('LANG')
  left join fnd_form_functions ff on ff.form_id=f.form_id and ff.application_id=f.application_id
  left join fnd_form_functions_tl ffl on ffl.function_id=ff.function_id and ffl.language=userenv('LANG')
 where regexp_like(upper(f.form_name||' '||ft.user_form_name||' '||ffl.user_function_name),
                   '(SUPPLIER|VENDOR)[ _-]*(DETAIL|MASTER|REGIST|CREAT|APPROV)')
 order by 1,3;

-- B. Discover customer extension tables and the fields used to link them.
with candidates as (
 select owner,table_name
 from all_tab_columns
 where owner not in ('SYS','SYSTEM')
   and (column_name like '%MSME%' or column_name like '%UDYAM%'
        or (regexp_like(table_name,'(SUPPLIER|VENDOR|MSME|UDYAM)')
            and regexp_like(column_name,'(EPF|ESIC|MICR|IFSC|AUTHORIZED_PERSON|AUTHORISED_PERSON|WOMEN|REJECT_REMARK)')))
 group by owner,table_name
)
select c.owner,c.table_name,c.column_id,c.column_name,c.data_type,c.data_length,c.data_precision,c.data_scale,c.nullable
  from all_tab_columns c join candidates k on k.owner=c.owner and k.table_name=c.table_name
 order by c.owner,c.table_name,c.column_id;

-- C. Verify deployed columns for the payment projections and classifications.
select owner,table_name,column_id,column_name,data_type,data_length,data_precision,data_scale,nullable
  from all_tab_columns
 where rtrim(table_name,'#') in ('IBY_EXTERNAL_PAYEES_ALL','IBY_EXT_BANK_ACCOUNTS',
      'IBY_PMT_INSTR_USES_ALL','IBY_ACCOUNT_OWNERS','HZ_PARTIES','HZ_PARTY_SITES',
      'POS_SUPPLIER_MAPPINGS','POS_BUS_CLASS_ATTR','POS_BUSINESS_CLASSIFICATIONS',
      'AP_SUPPLIERS_INT','AP_SUPPLIER_SITES_INT')
 order by owner,table_name,column_id;

-- D. Validate primary and unique keys, including composite key ordering.
select c.owner,c.table_name,c.constraint_type,c.constraint_name,k.position,k.column_name
 from all_constraints c join all_cons_columns k on k.owner=c.owner and k.constraint_name=c.constraint_name
 where c.constraint_type in ('P','U') and
   (rtrim(c.table_name,'#') in ('AP_SUPPLIERS','AP_SUPPLIER_SITES_ALL','HZ_PARTIES','HZ_PARTY_SITES',
   'IBY_EXT_BANK_ACCOUNTS','IBY_EXTERNAL_PAYEES_ALL','IBY_PMT_INSTR_USES_ALL','IBY_ACCOUNT_OWNERS',
   'JAI_PARTY_REGS','JAI_PARTY_REG_LINES','POS_BUS_CLASS_ATTR','POS_SUPPLIER_MAPPINGS')
   or regexp_like(c.table_name,'^XX.*(SUPPLIER|VENDOR|MSME|UDYAM)'))
 order by c.owner,c.table_name,c.constraint_name,k.position;

-- E. Supplier and site flexfields, including custom classifications and holds.
select f.application_table_name,f.descriptive_flexfield_name,u.descriptive_flex_context_code,
       u.application_column_name,u.end_user_column_name,u.required_flag,u.display_flag,u.flex_value_set_id
  from fnd_descriptive_flexs f
  join fnd_descr_flex_column_usages u on u.application_id=f.application_id
       and u.descriptive_flexfield_name=f.descriptive_flexfield_name
 where u.enabled_flag='Y' and (f.application_table_name in ('AP_SUPPLIERS','AP_SUPPLIER_SITES_ALL',
       'PO_VENDORS','PO_VENDOR_SITES_ALL','HZ_PARTIES','IBY_EXT_BANK_ACCOUNTS')
       or regexp_like(upper(u.end_user_column_name),'MSME|UDYAM'))
 order by 1,2,3,u.column_seq_num;

-- F. Discover available APIs only. No package execution or source extraction.
select owner,object_name,procedure_name,overload
  from all_procedures
 where object_name in ('AP_VENDOR_PUB_PKG','IBY_EXT_BANKACCT_PUB','IBY_DISBURSEMENT_SETUP_PUB',
      'POS_VENDOR_PUB_PKG','POS_SUPPLIER_API') or regexp_like(object_name,'^XX.*(SUPPLIER|VENDOR|MSME|UDYAM).*PKG$')
 order by owner,object_name,procedure_name,overload;
