-- Read-only OU 105 diagnostics. Run A, B and C separately.
-- Share the aggregate results only. No tax IDs, supplier IDs or names are returned.
-- These are candidate joins. Compare the counts before selecting the ERP mapping.
-- The same registration can match multiple hypotheses. Do not add their totals.

-- A. Size and address completeness of the supplier export.
select count(*) site_rows, count(distinct s.vendor_id) suppliers,
       count(case when s.pay_site_flag='Y' and
          (s.inactive_date is null or s.inactive_date>trunc(sysdate))
          and v.enabled_flag='Y' and trunc(sysdate) between
          nvl(v.start_date_active,date '1900-01-01') and nvl(v.end_date_active,date '4712-12-31')
          then 1 end) active_pay_sites,
       count(case when trim(s.address_line1||' '||s.address_line2||' '||s.address_line3) is null
          or trim(s.city) is null or trim(coalesce(s.state,s.province)) is null
          or trim(s.zip) is null then 1 end) incomplete_addresses
  from ap_supplier_sites_all s join ap_suppliers v on v.vendor_id=s.vendor_id
 where s.org_id=105;

-- B. Candidate supplier and site keys by party type, flag and registration OU.
with sites as (
  select s.vendor_id, s.vendor_site_id, v.party_id, s.party_site_id
    from ap_supplier_sites_all s join ap_suppliers v on v.vendor_id=s.vendor_id
   where s.org_id=105
), keys_to_test as (
  select 'VENDOR_ID' key_type, vendor_id k, vendor_site_id vs, party_site_id ps from sites
  union all
  select 'PARTY_ID', party_id, vendor_site_id, party_site_id from sites
), candidates as (
  select k.key_type, r.party_type_code, r.supplier_flag, r.site_flag, r.org_id,
         r.party_reg_id, k.vs,
         case when r.party_site_id is null or r.party_site_id in (0,-1) then 'HEADER CANDIDATE'
              when r.party_site_id=k.vs and r.party_site_id=k.ps then 'BOTH SITE KEYS'
              when r.party_site_id=k.vs then 'VENDOR_SITE_ID'
              when r.party_site_id=k.ps then 'PARTY_SITE_ID' end site_key
    from keys_to_test k join jai_party_regs r on r.party_id=k.k
   where (r.org_id is null or r.org_id in (105,0,-1))
     and (r.party_site_id is null or r.party_site_id in (0,-1,k.vs,k.ps))
)
select key_type,party_type_code,supplier_flag,site_flag,org_id,site_key,
       count(distinct party_reg_id) registrations,count(distinct vs) covered_sites
  from candidates
 group by key_type,party_type_code,supplier_flag,site_flag,org_id,site_key
 order by 1,2,3,4,5,6;

-- C. Types and lengths of currently effective registration values, without values.
with supplier_keys as (
  select vendor_id k from ap_supplier_sites_all where org_id=105
  union
  select v.party_id from ap_suppliers v join ap_supplier_sites_all s on s.vendor_id=v.vendor_id
   where s.org_id=105
)
select r.party_type_code,r.supplier_flag,r.site_flag,r.org_id,l.line_context,
       l.registration_type_code,l.sec_registration_type_code,
       length(trim(l.registration_number)) primary_length,
       length(trim(l.secondary_registration_number)) secondary_length,
       count(*) line_count,count(distinct r.party_reg_id) reg_count
  from supplier_keys k join jai_party_regs r on r.party_id=k.k
  join jai_party_reg_lines l on l.party_reg_id=r.party_reg_id
 where (r.org_id is null or r.org_id in (105,0,-1))
   and (l.effective_from is null or l.effective_from<trunc(sysdate)+1)
   and (l.effective_to is null or l.effective_to>=trunc(sysdate))
 group by r.party_type_code,r.supplier_flag,r.site_flag,r.org_id,l.line_context,
          l.registration_type_code,l.sec_registration_type_code,
          length(trim(l.registration_number)),length(trim(l.secondary_registration_number))
 order by 1,2,3,4,5,6,7;
