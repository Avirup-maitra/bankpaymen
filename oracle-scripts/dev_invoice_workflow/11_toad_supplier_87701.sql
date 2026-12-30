-- Use after verifying accessible columns in 10. Run each SELECT separately.
-- No full bank accounts, beneficiary names, PAN, phone, email or GST numbers.
-- A. Compare the registry display, TCA party ID and vendor ID.
select s.vendor_id,s.segment1 vendor_num,s.party_id,p.party_number registry_candidate,
       s.vendor_type_lookup_code,s.organization_type_lookup_code,s.enabled_flag,
       s.start_date_active,s.end_date_active,s.hold_flag,s.hold_all_payments_flag,
       s.hold_unmatched_invoices_flag,s.hold_future_payments_flag,s.small_business_flag,
       s.women_owned_flag,s.terms_id,s.payment_priority,s.last_update_date
  from ap_suppliers s left join hz_parties p on p.party_id=s.party_id
 where s.vendor_id=5872354 and s.segment1='87701';

-- B. Preserve site and party site IDs separately from OU and location IDs.
select s.vendor_id,s.org_id,s.vendor_site_id,s.vendor_site_code,s.party_site_id,s.location_id,
       s.ship_to_location_id,st.location_code ship_to_code,s.bill_to_location_id,bl.location_code bill_to_code,
       s.ship_via_lookup_code,s.pay_on_code,s.default_pay_site_id,s.pay_site_flag,s.purchasing_site_flag,
       s.inactive_date,s.terms_id,s.payment_method_lookup_code,s.payment_priority,
       s.pay_group_lookup_code,s.accts_pay_code_combination_id,s.prepay_code_combination_id,s.last_update_date
  from ap_supplier_sites_all s
  left join hr_locations_all st on st.location_id=s.ship_to_location_id
  left join hr_locations_all bl on bl.location_id=s.bill_to_location_id
 where s.vendor_id=5872354 and s.org_id=105
 order by s.vendor_site_id;

-- C. Payment account assignment keys. This does not infer a primary account or its owner.
select v.vendor_id,v.party_id,p.ext_payee_id,p.org_id,p.supplier_site_id,p.party_site_id,p.payment_function,
       u.instrument_payment_use_id,u.instrument_id,u.instrument_type,u.payment_flow,
       u.payment_function instrument_function,
       (select count(*) from iby_account_owners o
         where o.ext_bank_account_id=b.ext_bank_account_id
           and o.account_owner_party_id=v.party_id) matching_owner_rows,
       u.order_of_preference,u.start_date assignment_start,u.end_date assignment_end,
       b.ext_bank_account_id,b.bank_id,b.branch_id,b.currency_code,
       case when regexp_like(trim(b.masked_bank_account_num),'[0-9]{4}$')
            then '****'||substr(trim(b.masked_bank_account_num),-4) end masked_account,
       b.start_date account_start,b.end_date account_end
  from ap_suppliers v
  join iby_external_payees_all p on p.payee_party_id=v.party_id
  join iby_pmt_instr_uses_all u on u.ext_pmt_party_id=p.ext_payee_id
  join iby_ext_bank_accounts b on b.ext_bank_account_id=u.instrument_id
 where v.vendor_id=5872354 and v.segment1='87701'
   and (p.org_id=105 or p.org_id is null)
   and (p.supplier_site_id is null or exists
       (select 1 from ap_supplier_sites_all s where s.vendor_id=v.vendor_id and s.org_id=105
         and s.vendor_site_id=p.supplier_site_id))
   and u.instrument_type='BANKACCOUNT' and u.payment_flow='DISBURSEMENTS'
 order by p.ext_payee_id,u.order_of_preference,u.instrument_payment_use_id;

-- D. Candidate JAI registration keys, types, dates and state prefixes only.
-- Validate both ID domains. Do not infer site ownership from equal numbers.
select v.vendor_id,v.party_id tca_party,r.party_reg_id,r.party_type_code,r.supplier_flag,r.site_flag,
       r.party_id registration_party,r.party_site_id,r.org_id,l.party_reg_line_id,l.line_context,
       l.registration_type_code,l.sec_registration_type_code,l.effective_from,l.effective_to,
       case when regexp_like(trim(l.registration_number),'^[0-9]{2}[A-Z0-9]{13}$')
            then substr(trim(l.registration_number),1,2) end primary_state,
       case when regexp_like(trim(l.secondary_registration_number),'^[0-9]{2}[A-Z0-9]{13}$')
            then substr(trim(l.secondary_registration_number),1,2) end secondary_state
  from ap_suppliers v join jai_party_regs r on r.party_id in (v.vendor_id,v.party_id)
  join jai_party_reg_lines l on l.party_reg_id=r.party_reg_id
 where v.vendor_id=5872354 and v.segment1='87701' and (r.org_id is null or r.org_id in (105,-1,0))
 order by r.party_reg_id,l.party_reg_line_id;
