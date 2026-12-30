-- Fixed TEST queries. The operator runner checks CDBDEV / DEV / dev before reading.
-- One read-only Oracle transaction. No unrestricted bank numbers or tax identifiers.
-- dataset suppliers
select v.vendor_id, v.segment1, v.vendor_name, v.party_id, p.party_number,
       case when v.enabled_flag='Y' and (v.start_date_active is null or v.start_date_active<=:asof)
          and (v.end_date_active is null or v.end_date_active>:asof) then 'Y' else 'N' end,
       v.terms_id, v.payment_priority, v.hold_all_payments_flag,
       d.context, d.msme_vendor_category, d.msme_vendor_sub_category, d.msme_category, d.women_y_n_,
       case when d.row_id is null then 'No row' when trim(d.msme_registration_no) is null then 'Blank' else 'Present' end
from apps.ap_suppliers v
left join apps.hz_parties p on p.party_id=v.party_id
left join apps.po_vendors_dfv d on d.row_id=v.rowid
where exists (select 1 from apps.ap_supplier_sites_all s where s.vendor_id=v.vendor_id and s.org_id=:org);
-- dataset sites
select s.vendor_site_id,s.vendor_id,s.vendor_site_code,s.party_site_id,
       case when s.inactive_date is null or s.inactive_date>:asof then 'Y' else 'N' end,
       nvl(s.pay_site_flag,'N'), s.purchasing_site_flag,
       trim(s.address_line1||' '||s.address_line2||' '||s.address_line3||' '||s.address_line4),
       s.city, coalesce(s.state,s.province), s.zip,s.ship_to_location_id,s.bill_to_location_id,
       s.terms_id,s.accts_pay_code_combination_id,s.prepay_code_combination_id,s.org_id
from apps.ap_supplier_sites_all s where s.org_id=:org;
-- dataset banks
select u.instrument_payment_use_id,v.vendor_id,b.ext_bank_account_id,p.ext_payee_id,p.supplier_site_id,
       b.bank_id,bk.party_name,b.branch_id,br.party_name,
       case when regexp_like(trim(b.masked_bank_account_num),'[0-9]{4}$')
            then '****'||substr(trim(b.masked_bank_account_num),-4) end,
       u.order_of_preference,to_char(u.start_date,'YYYY-MM-DD'),to_char(u.end_date,'YYYY-MM-DD'),
       to_char(b.start_date,'YYYY-MM-DD'),to_char(b.end_date,'YYYY-MM-DD'),
       (select count(*) from apps.iby_account_owners o where o.ext_bank_account_id=b.ext_bank_account_id
         and o.account_owner_party_id=v.party_id),p.party_site_id,p.org_id
from apps.ap_suppliers v
join apps.iby_external_payees_all p on p.payee_party_id=v.party_id
join apps.iby_pmt_instr_uses_all u on u.ext_pmt_party_id=p.ext_payee_id
join apps.iby_ext_bank_accounts b on b.ext_bank_account_id=u.instrument_id
left join apps.hz_parties bk on bk.party_id=b.bank_id
left join apps.hz_parties br on br.party_id=b.branch_id
where p.payment_function='PAYABLES_DISB' and u.payment_function='PAYABLES_DISB'
 and u.instrument_type='BANKACCOUNT' and u.payment_flow='DISBURSEMENTS'
 and (p.org_id=:org or p.org_id is null)
 and exists (select 1 from apps.ap_supplier_sites_all s where s.vendor_id=v.vendor_id and s.org_id=:org
             and (p.supplier_site_id is null or s.vendor_site_id=p.supplier_site_id)
             and (p.party_site_id is null or s.party_site_id=p.party_site_id));
-- dataset gst
select l.party_reg_line_id,r.party_id,r.party_reg_id,r.party_site_id,r.org_id,
       case when regexp_like(trim(l.registration_number),'^[0-9]{2}[A-Z0-9]{13}$')
            then substr(trim(l.registration_number),1,2) end,
       to_char(l.effective_from,'YYYY-MM-DD'),to_char(l.effective_to,'YYYY-MM-DD')
from apps.jai_party_regs r join apps.jai_party_reg_lines l on l.party_reg_id=r.party_reg_id
where r.supplier_flag='Y' and r.party_type_code='THIRD_PARTY_SITE'
 and l.line_context='REGISTRATIONS' and l.registration_type_code='GST'
 and (r.org_id is null or r.org_id in (:org,-1,0))
 and exists (select 1 from apps.ap_supplier_sites_all s where s.vendor_id=r.party_id and s.org_id=:org
             and (r.party_site_id is null or r.party_site_id=s.vendor_site_id));
