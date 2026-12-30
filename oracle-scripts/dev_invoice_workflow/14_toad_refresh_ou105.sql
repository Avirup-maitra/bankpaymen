-- ERP to portal, OU 105. Run A and B separately in the same read-only reporting session.
-- Use numeric bind :p_vendor_id = 5872354 for both pilot queries (supplier 87701).
-- Use 0 for a full OU 105 review export only after checking the pilot.
-- Save each result as UTF-8 comma-separated CSV with headers and double-quoted text.
-- Do not re-save through Excel. No PAN, GST numbers or banking data in this export.
-- Use the same scope for both files. No automatic deletion or removal of absent rows.
-- Do not import a full extract until previously held identity exceptions are reconciled.

-- A. 01_suppliers.csv. One header per AP vendor with at least one OU 105 site.
select v.vendor_id,
       v.segment1 vendor_num,
       v.vendor_name,
       case when v.enabled_flag='Y'
                  and (v.start_date_active is null or v.start_date_active <= sysdate)
                  and (v.end_date_active is null or v.end_date_active > sysdate)
            then 'Y' else 'N' end supplier_active
from ap_suppliers v
where (:p_vendor_id=0 or v.vendor_id=:p_vendor_id)
  and exists (select 1 from ap_supplier_sites_all s
              where s.vendor_id=v.vendor_id and s.org_id=105)
order by v.vendor_id;

-- B. 02_sites.csv. Keep inactive sites so the portal can update status.
-- Missing address or oversized values should be reviewed in Preview CSV, never truncated.
select s.vendor_id,
       s.org_id,
       s.vendor_site_id,
       s.vendor_site_code,
       trim(s.address_line1||' '||s.address_line2||' '||s.address_line3||' '||s.address_line4) address,
       s.city,
       coalesce(s.state,s.province) state,
       s.zip pin,
       nvl(s.pay_site_flag,'N') pay_site,
       case when s.inactive_date is null or s.inactive_date>sysdate
            then 'Y' else 'N' end site_active
from ap_supplier_sites_all s
join ap_suppliers v on v.vendor_id=s.vendor_id
where s.org_id=105 and (:p_vendor_id=0 or s.vendor_id=:p_vendor_id)
order by s.vendor_id,s.vendor_site_id;
