-- Site-only UTF-8 CSV for existing supplier headers. Bind :p_org_id to 105 for SITES-OU.
-- Each row keeps the original Oracle vendor and site identifiers.
-- Leave GSTIN blank until independently verified for this site. Preserve PIN as text.
select s.vendor_id,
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
  from ap_supplier_sites_all s
 where s.org_id=:p_org_id
 order by s.vendor_id,s.vendor_site_id;
