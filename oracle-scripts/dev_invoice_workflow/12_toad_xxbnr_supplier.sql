-- Run each SELECT separately with read-only access. No account numbers, contact
-- details or registration numbers requested. Return labels A-F and zero counts.
-- A. Unique indexes even when constraint metadata is unavailable.
select i.table_owner,i.table_name,i.index_name,i.status,c.column_position,c.column_name
from all_indexes i join all_ind_columns c
  on c.index_owner=i.owner and c.index_name=i.index_name
where i.uniqueness='UNIQUE' and rtrim(i.table_name,'#') in
 ('XXCUST_SUPPLIER_MASTER','XXCUST_SUPPLIER_ADD_BANK_STG','XXCUST_SUPPLIER_MULTI_BANK_STG',
  'AP_SUPPLIERS','AP_SUPPLIER_SITES_ALL','IBY_ACCOUNT_OWNERS','IBY_EXTERNAL_PAYEES_ALL',
  'IBY_EXT_BANK_ACCOUNTS','IBY_PMT_INSTR_USES_ALL','JAI_PARTY_REGS','JAI_PARTY_REG_LINES')
order by 1,2,3,5;

-- B. Is SUPPLIER_ID populated and unique? Compare two possible AP links separately.
with x as (
 select supplier_id,seed_supplier_id,trim(supplier_no) supplier_no,org_id,status
 from apps.xxcust_supplier_master
), v as (
 select segment1,count(*) n,min(vendor_id) vendor_id from ap_suppliers group by segment1
)
select count(*) total_rows,count(x.supplier_id) with_id,count(distinct x.supplier_id) distinct_ids,
 count(x.supplier_no) numbered,count(case when v.n=1 then 1 end) unique_num_matches,
 count(case when v.n>1 then 1 end) ambiguous_numbers,
 count(case when v.n=1 and x.seed_supplier_id=v.vendor_id then 1 end) seed_matches,
 count(case when v.n=1 and x.supplier_id=v.vendor_id then 1 end) custom_id_matches
from x left join v on v.segment1=x.supplier_no;

-- C. Inspect the two site name candidates and the separate remittance link for 87701.
select x.supplier_id,x.seed_supplier_id,x.supplier_no,x.org_id,x.status,x.remit_vendor_id,
 x.msme_context,x.msme_vendor_category,x.msme_sub_category,x.msme_category,x.msme_women,
 case when trim(x.msme_registration_no) is not null then 'Y' else 'N' end has_msme_no,
 (select count(*) from ap_supplier_sites_all s where s.vendor_id=5872354 and s.org_id=x.org_id
    and s.vendor_site_code=trim(x.site_name)) site_name_hits,
 (select count(*) from ap_supplier_sites_all s where s.vendor_id=5872354 and s.org_id=x.org_id
    and s.vendor_site_code=trim(x.supp_site_name)) supp_site_name_hits
from apps.xxcust_supplier_master x
where trim(x.supplier_no)='87701' or x.seed_supplier_id=5872354 or x.supplier_id=5872354;

-- D. Discover actual status and classification values before building conversion rules.
select status,msme_context,msme_category,msme_women,count(*) row_count,
 count(trim(msme_registration_no)) with_registration
from apps.xxcust_supplier_master
group by status,msme_context,msme_category,msme_women order by 1,2,3,4;

-- E. Does either staging source link the custom ID to an AP vendor unambiguously?
with stg as (
 select 'ADD' src,supplier_id,vendor_id,org_id,site_name from apps.xxcust_supplier_add_bank_stg
 union all
 select 'MULTI',supplier_id,vendor_id,org_id,site_name from apps.xxcust_supplier_multi_bank_stg
), x as (
 select supplier_id,count(*) n,min(trim(supplier_no)) supplier_no
 from apps.xxcust_supplier_master group by supplier_id
), sites as (
 select vendor_id,org_id,vendor_site_code,count(*) n from ap_supplier_sites_all
 where org_id=105 group by vendor_id,org_id,vendor_site_code
)
select b.src,count(*) row_count,count(v.vendor_id) ap_matches,
 count(case when x.n=1 and x.supplier_no=v.segment1 then 1 end) confirmed_number,
 count(case when s.n=1 then 1 end) unique_site_matches
from stg b left join x on x.supplier_id=b.supplier_id
left join ap_suppliers v on v.vendor_id=b.vendor_id
left join sites s on s.vendor_id=b.vendor_id and s.org_id=b.org_id and s.vendor_site_code=trim(b.site_name)
where b.org_id=105 group by b.src;

-- F. Argument metadata only. No execution of any supplier package.
select package_name,object_name,overload,sequence,argument_name,in_out,data_type,
 type_owner,type_name,type_subname,defaulted
from all_arguments where owner='APPS' and data_level=0 and
 ((package_name='XXCUST_SUPPLIER_PUB_PKG' and object_name='CREATE_SUPPLIER_BANK')
 or (package_name='AP_VENDOR_PUB_PKG' and object_name in
 ('CREATE_VENDOR','CREATE_VENDOR_SITE','UPDATE_VENDOR_PUBLIC','UPDATE_VENDOR_SITE_PUBLIC'))
 or (package_name='IBY_DISBURSEMENT_SETUP_PUB' and object_name='SET_PAYEE_INSTR_ASSIGNMENT'))
order by package_name,object_name,overload,sequence;
