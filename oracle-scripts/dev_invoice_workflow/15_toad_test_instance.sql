-- TEST only. Run A first in a read-only TOAD session. No application or account data.
-- Verify the three values with the DBA's TEST connection details before running B.
-- A clone may share a database name or supplier IDs with production.
-- A. Return this single row as text.
select sys_context('USERENV','DB_UNIQUE_NAME') db_unique_name,
       sys_context('USERENV','CON_NAME') container_name,
       sys_context('USERENV','SERVICE_NAME') service_name
from dual;

-- B. Use only after confirming TEST. Pinned to the reported CDBDEV / DEV / dev session. No bind prompts.
-- Zero rows means STOP and check the session, permissions and TEST supplier availability.
-- No PAN, GSTIN or account numbers. Do not import this file in the live portal.
-- Save all rows as test_87701.csv, comma-separated UTF-8 with headers and quoted text.
with origin as (
 select sys_context('USERENV','DB_UNIQUE_NAME') db_unique_name,
        sys_context('USERENV','CON_NAME') container_name,
        sys_context('USERENV','SERVICE_NAME') service_name
 from dual
)
select x.db_unique_name,x.container_name,x.service_name,
       v.vendor_id,v.segment1 vendor_num,v.vendor_name,
       case when v.enabled_flag='Y'
             and (v.start_date_active is null or v.start_date_active<=sysdate)
             and (v.end_date_active is null or v.end_date_active>sysdate)
            then 'Y' else 'N' end supplier_active,
       s.org_id,s.vendor_site_id,s.vendor_site_code,
       trim(s.address_line1||' '||s.address_line2||' '||s.address_line3||' '||s.address_line4) address,
       s.city,coalesce(s.state,s.province) state,s.zip pin,
       nvl(s.pay_site_flag,'N') pay_site,
       case when s.inactive_date is null or s.inactive_date>sysdate then 'Y' else 'N' end site_active,
       count(*) over () expected_rows
from origin x cross join apps.ap_suppliers v
join apps.ap_supplier_sites_all s on s.vendor_id=v.vendor_id
where x.db_unique_name='CDBDEV'
 and x.container_name='DEV'
 and x.service_name='dev'
 and v.segment1='87701' and s.org_id=105
order by s.vendor_site_id;
