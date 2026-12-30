-- Read one TEST web reference in one operating unit. Do not infer success from a concurrent request.
-- dataset status
select 'AP' origin,a.org_id,a.reference_key5,a.invoice_id,a.invoice_num,a.vendor_id,a.vendor_site_id,
       a.invoice_currency_code,to_char(a.invoice_amount,'TM9','NLS_NUMERIC_CHARACTERS=''.,'''),
       to_char(a.invoice_date,'YYYY-MM-DD'),a.accts_pay_code_combination_id,case when a.cancelled_date is not null then 'CANCELLED' else 'FOUND' end
from apps.ap_invoices_all a
where a.org_id=:org and a.source='WEB_INVOICE_PORTAL' and a.reference_key5=:ref
union all
select 'INTERFACE',i.org_id,i.reference_key5,i.invoice_id,i.invoice_num,i.vendor_id,i.vendor_site_id,
       i.invoice_currency_code,to_char(i.invoice_amount,'TM9','NLS_NUMERIC_CHARACTERS=''.,'''),
       to_char(i.invoice_date,'YYYY-MM-DD'),i.accts_pay_code_combination_id,
       case when exists (select 1 from apps.ap_interface_rejections r
         where (r.parent_table='AP_INVOICES_INTERFACE' and r.parent_id=i.invoice_id)
            or (r.parent_table='AP_INVOICE_LINES_INTERFACE' and exists
               (select 1 from apps.ap_invoice_lines_interface l where l.invoice_id=i.invoice_id
                 and l.invoice_line_id=r.parent_id))) then 'REJECTED' else 'FOUND' end
from apps.ap_invoices_interface i
where i.org_id=:org and i.source='WEB_INVOICE_PORTAL' and i.reference_key5=:ref;
