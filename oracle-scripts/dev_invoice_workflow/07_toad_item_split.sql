-- Run each SELECT separately in the same authorized reporting session as Q04.
-- Scope is invoice 3396445 in SITES-OU. Keep "no rows" results separate.
-- No supplier names, registration numbers, bank details or document numbers.

-- A. Header context and distribution flexfields. Preserve placeholders and nulls.
select i.attribute_category, i.attribute7 itc, i.attribute12 pos,
       i.attribute13 reverse_charge, i.attribute14 supply_type,
       case when i.attribute10 is null then 'N' else 'Y' end supplier_gstin_present,
       case when i.attribute11 is null then 'N' else 'Y' end recipient_gstin_present,
       d.invoice_line_number, d.distribution_line_number, d.invoice_distribution_id,
       d.line_type_lookup_code, d.amount, d.dist_code_combination_id ccid,
       d.assets_tracking_flag, d.attribute_category dist_context,
       case when d.attribute4 is null then 'N' else 'Y' end supplier_attr_present,
       d.attribute6 gst_rate_code, d.attribute7 hsn, d.attribute8 sac
  from ap_invoices_all i join ap_invoice_distributions_all d
    on d.invoice_id=i.invoice_id and d.org_id=i.org_id
 where i.invoice_id=3396445 and i.org_id=105
 order by d.invoice_line_number,d.distribution_line_number;

-- B. Identify account names, retaining the dependent value's parent.
select g.code_combination_id ccid,g.segment2 job_code,g.segment6 account_control,
       g.segment7 account_code,v.parent_flex_value_low parent_code,
       v.description account_description,v.enabled_flag
  from gl_code_combinations g
  left join fnd_flex_values_vl v on v.flex_value_set_id=1009950
       and v.flex_value=g.segment7 and v.parent_flex_value_low=g.segment6
 where g.chart_of_accounts_id=101
   and g.code_combination_id in (159914,8253705,8255979,8255980,8251497)
 order by g.code_combination_id;

-- C. Distribution withholding records, including deleted or superseded flags.
select t.invoice_line_number,t.distribution_line_number,t.invoice_distribution_id,
       t.section_type,t.actual_section_code,t.actual_tax_id,t.tax_type,
       t.amount,t.tax_amount,t.calc_tax_amount,t.process_status,t.user_deleted_tax_flag
  from jai_ap_tds_inv_taxes t
 where t.invoice_id=3396445
   and exists (select 1 from ap_invoices_all i where i.invoice_id=t.invoice_id and i.org_id=105)
 order by t.invoice_line_number,t.distribution_line_number,t.tds_inv_tax_id;

-- D. Invoice withholding and reversals.
select t.invoice_id,t.tds_section,t.tds_tax_id,t.tds_tax_rate,t.tds_amount,
       t.amt_reversed,t.amt_of_tds,t.amt_of_surcharge,t.amt_of_cess
  from jai_ap_tds_invoices t
 where t.invoice_id=3396445
   and exists (select 1 from ap_invoices_all i where i.invoice_id=t.invoice_id and i.org_id=105);

-- E. Candidate India tax lines. Confirm the entity and event before interpreting them.
select t.entity_code,t.event_class_code,t.trx_line_number,t.tax_regime_code,
       t.tax_type_id,t.tax_rate_code,t.tax_rate_percentage,t.rounded_tax_amt_trx_curr,
       t.manual_tax_line_flag,t.reporting_only_flag
  from jai_tax_lines t
 where t.org_id=105 and t.application_id=200 and t.ledger_id=1001 and t.trx_id=3396445
 order by t.trx_line_number,t.tax_line_id;
