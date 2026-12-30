-- Review-only R12.2 extract. Use a read-only, OU-authorized reporting account.
-- Bind :p_org_id to the approved operating unit. Export as UTF-8 CSV with headers.
-- Preserve supplier numbers and postal codes as text. Review incomplete addresses.
-- Replace NULL PAN and GSTIN with verified effective-dated India localization
-- mappings for the installed patch level. Do not infer tax IDs from names.
-- Keep one row per site. Do not join multiple historical registrations per site.
select v.vendor_id,
       v.segment1 vendor_num,
       v.vendor_name,
       cast(null as varchar2(10)) pan,
       case when v.enabled_flag='Y'
                  and trunc(sysdate) between nvl(v.start_date_active,date '1900-01-01')
                                         and nvl(v.end_date_active,date '4712-12-31')
            then 'Y' else 'N' end supplier_active,
       s.org_id,
       s.vendor_site_id,
       s.vendor_site_code,
       trim(s.address_line1||' '||s.address_line2||' '||s.address_line3) address,
       s.city,
       coalesce(s.state,s.province) state,
       s.zip pin,
       cast(null as varchar2(15)) gstin,
       nvl(s.pay_site_flag,'N') pay_site,
       case when s.inactive_date is null or s.inactive_date>trunc(sysdate)
            then 'Y' else 'N' end site_active
  from ap_suppliers v
  join ap_supplier_sites_all s on s.vendor_id=v.vendor_id
 where s.org_id=:p_org_id
 order by v.vendor_id,s.vendor_site_id;
