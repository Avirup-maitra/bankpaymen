-- Run A-D separately. Read only. No account or registration numbers.
-- A. Return as text. Compare the party number with the Registry ID displayed in Quick Update.
select a.vendor_id,a.segment1 supplier_no,a.party_id,h.party_number registry_candidate,
       a.attribute_category,a.small_business_flag,a.women_owned_flag
from ap_suppliers a join hz_parties h on h.party_id=a.party_id
where a.vendor_id=5872354 and a.segment1='87701';

-- B. Check names and owner identities. A missing bank or branch name stays unresolved.
select u.instrument_payment_use_id,b.ext_bank_account_id,b.bank_id,bk.party_name bank_name,
       b.branch_id,br.party_name branch_name,b.bank_account_type,b.currency_code,
       o.account_owner_id,o.primary_flag owner_primary,o.end_date owner_end,
       p.inactive_date payee_inactive
from ap_suppliers a
join iby_external_payees_all p on p.payee_party_id=a.party_id
join iby_pmt_instr_uses_all u on u.ext_pmt_party_id=p.ext_payee_id
join iby_ext_bank_accounts b on b.ext_bank_account_id=u.instrument_id
left join hz_parties bk on bk.party_id=b.bank_id
left join hz_parties br on br.party_id=b.branch_id
left join iby_account_owners o on o.ext_bank_account_id=b.ext_bank_account_id
 and o.account_owner_party_id=a.party_id
where a.vendor_id=5872354 and a.party_id=6078235 and p.ext_payee_id=331222
 and p.payment_function='PAYABLES_DISB' and u.payment_function='PAYABLES_DISB'
 and u.instrument_type='BANKACCOUNT' and u.payment_flow='DISBURSEMENTS'
order by u.order_of_preference,o.account_owner_id;

-- C. Check the AP flexfield instead of guessing an XXCUST link.
-- If the reporting synonym does not support ROWID, return the error for C.
select a.vendor_id,d.context,d.msme_vendor_category,d.msme_vendor_sub_category,
       d.msme_category,d.women_y_n_,
       case when d.row_id is null then 'NO DFV ROW'
            when trim(d.msme_registration_no) is null then 'BLANK' else 'PRESENT' end registration_status
from ap_suppliers a left join po_vendors_dfv d on d.row_id=a.rowid
where a.vendor_id=5872354 and a.segment1='87701';

-- D. Compare the two state 19 registrations within Oracle, without exporting either number.
select s.party_reg_line_id site_line,h.party_reg_line_id unscoped_line,
       case when trim(s.registration_number) is null or trim(h.registration_number) is null then 'UNKNOWN'
            when trim(s.registration_number)=trim(h.registration_number) then 'SAME'
            else 'DIFFERENT' end gst_comparison
from jai_party_reg_lines s join jai_party_reg_lines h on h.party_reg_id=43328
where s.party_reg_id=43316 and s.party_reg_line_id=53220 and h.party_reg_line_id=51460
 and s.registration_type_code='GST' and h.registration_type_code='GST';
