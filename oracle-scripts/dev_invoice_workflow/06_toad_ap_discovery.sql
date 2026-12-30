-- BRIDGE & ROOF | Payables workbench discovery | EBS R12.2 / Oracle 19c
-- SELECT only. Use an authorized reporting connection with EBS synonyms.
-- TOAD Editor: highlight ONE complete SELECT (including WITH) and press F9.
-- Use NUMBER for all bind prompts. Never use an unrestricted OU scope.
-- If a synonym is missing, send query number + ORA error. Do not request DBA access.
-- Export each requested grid as XLSX or UTF-8 CSV with headings. Preserve leading zeroes.
-- No invoice numbers, people, narratives, addresses, bank details or tax IDs required.
-- Share only approved, redacted examples. Prefer representative UAT data if available.
-- Send 01, 02, 04-07 and 08. 00 and 03 are local pickers. 09-12 are optional.
-- Q00 | LOCAL ONLY | Skip when you know your authorized ORG_ID.
-- Restrict the OU name fragment below before execution.
select organization_id as org_id, name as operating_unit, set_of_books_id as ledger_id
from hr_operating_units
where upper(name) like upper(:p_ou_name_part) || '%'
  and :p_ou_name_part is not null
order by organization_id
fetch first 20 rows only;

-- Q01 | OU, ledger and chart. Use the same :p_org_id for all subsequent queries.
select ou.organization_id as org_id, ou.name as operating_unit,
       gl.ledger_id, gl.name as ledger_name, gl.currency_code as ledger_currency,
       gl.chart_of_accounts_id as coa_id, gl.period_set_name, gl.accounted_period_type,
       gl.suspense_allowed_flag
from hr_operating_units ou
join gl_ledgers gl on gl.ledger_id = ou.set_of_books_id
where ou.organization_id = :p_org_id;

-- Q02 | Actual accounting flexfield order, physical columns and value sets.
-- SEGMENT_NUM (display order) need not equal the suffix in APPLICATION_COLUMN_NAME.
select l.chart_of_accounts_id as coa_id, s.segment_num as display_order,
       s.application_column_name, s.segment_name, s.enabled_flag, s.required_flag,
       s.flex_value_set_id, vs.flex_value_set_name, vs.validation_type,
       vs.format_type, vs.maximum_size, vs.number_precision,
       vs.alphanumeric_allowed_flag, vs.numeric_mode_enabled_flag,
       (select listagg(q.segment_attribute_type, ', ') within group(order by q.segment_attribute_type)
        from fnd_segment_attribute_values q
        where q.application_id = s.application_id and q.id_flex_code = s.id_flex_code
          and q.id_flex_num = s.id_flex_num and q.application_column_name = s.application_column_name
          and q.attribute_value = 'Y') as segment_qualifiers
from hr_operating_units ou
join gl_ledgers l on l.ledger_id = ou.set_of_books_id
join fnd_id_flex_segments s on s.application_id = 101 and s.id_flex_code = 'GL#'
                          and s.id_flex_num = l.chart_of_accounts_id
left join fnd_flex_value_sets vs on vs.flex_value_set_id = s.flex_value_set_id
where ou.organization_id = :p_org_id
order by s.segment_num;

-- Q03 | LOCAL ONLY | Pick a few internal INVOICE_ID values, not supplier invoice numbers.
-- Start with a 30-day creation window. If empty, adjust 30 or the selected OU.
-- Counts are discovery hints. Tax may be represented elsewhere in India localization.
with recent as (
 select i.org_id, i.invoice_id, i.invoice_date, i.invoice_type_lookup_code,
        i.source, i.batch_id, i.invoice_currency_code, i.creation_date
 from ap_invoices_all i
 where i.org_id = :p_org_id and i.creation_date >= trunc(sysdate)-30
   and i.cancelled_date is null
 order by i.creation_date desc, i.invoice_id desc
 fetch first 100 rows only
)
select r.invoice_id, to_char(r.invoice_date,'YYYY-MM-DD') as invoice_date,
       r.invoice_type_lookup_code, r.source, r.invoice_currency_code,
       case when r.batch_id is not null then 'Y' else 'N' end as in_batch,
       (select count(*) from ap_invoice_lines_all l
        where l.invoice_id=r.invoice_id and l.org_id=r.org_id) as line_count,
       (select count(*) from ap_invoice_distributions_all d
        where d.invoice_id=r.invoice_id and d.org_id=r.org_id) as dist_count,
       (select max(count(*)) from ap_invoice_distributions_all d
        where d.invoice_id=r.invoice_id and d.org_id=r.org_id and d.line_type_lookup_code='ITEM'
        group by d.invoice_line_number) as max_item_dists,
       (select max(case when d.po_distribution_id is not null then 'Y' else 'N' end)
        from ap_invoice_distributions_all d where d.invoice_id=r.invoice_id and d.org_id=r.org_id) as po_link,
       (select max(case when d.rcv_transaction_id is not null then 'Y' else 'N' end)
        from ap_invoice_distributions_all d where d.invoice_id=r.invoice_id and d.org_id=r.org_id) as receipt_link,
       (select max(case when d.line_type_lookup_code in ('TAX','REC_TAX','NONREC_TAX','AWT')
                              or d.awt_group_id is not null then 'Y' else 'N' end)
        from ap_invoice_distributions_all d where d.invoice_id=r.invoice_id and d.org_id=r.org_id) as tax_or_awt_hint
from recent r
order by r.creation_date desc, r.invoice_id desc;

-- Q04 | Single invoice and related batch. Repeat Q04-Q07 with the SAME two binds per example.
-- Separate grains prevent header/line amounts being multiplied by distributions.
select i.org_id,i.invoice_id,i.set_of_books_id,i.source,i.invoice_type_lookup_code,
       i.invoice_currency_code,i.payment_currency_code,i.invoice_amount,i.base_amount,
       i.exchange_rate_type,i.exchange_rate,to_char(i.exchange_date,'YYYY-MM-DD') as exchange_date,
       to_char(i.invoice_date,'YYYY-MM-DD') as invoice_date,
       to_char(i.gl_date,'YYYY-MM-DD') as gl_date,
       to_char(i.terms_date,'YYYY-MM-DD') as terms_date,
       to_char(i.invoice_received_date,'YYYY-MM-DD') as invoice_received_date,
       to_char(i.goods_received_date,'YYYY-MM-DD') as goods_received_date,
       i.terms_id,i.pay_group_lookup_code,i.payment_method_code,i.payment_status_flag,
       i.wfapproval_status,i.accts_pay_code_combination_id as liability_ccid,
       i.legal_entity_id,i.doc_category_code,i.doc_sequence_id,
       case when i.doc_sequence_value is null then 'N' else 'Y' end as has_document_number,
       case when i.voucher_num is null then 'N' else 'Y' end as has_voucher_number,
       i.attribute_category,i.awt_group_id,i.batch_id,
       to_char(b.batch_date,'YYYY-MM-DD') as batch_date,
       b.control_invoice_count,b.control_invoice_total,b.actual_invoice_count,b.actual_invoice_total,
       b.invoice_currency_code as batch_currency,b.terms_id as batch_terms_id,
       b.payment_priority as batch_priority,b.batch_code_combination_id as batch_ccid
from ap_invoices_all i
left join ap_batches_all b on b.batch_id=i.batch_id and b.org_id=i.org_id
where i.org_id=:p_org_id and i.invoice_id=:p_invoice_id;

-- Q05 | One row per invoice line. Retain cancelled/discarded rows and flags.
select l.invoice_id,l.line_number,l.line_type_lookup_code,l.line_source,
       l.amount,l.base_amount,l.quantity_invoiced,l.unit_price,l.unit_meas_lookup_code,
       to_char(l.accounting_date,'YYYY-MM-DD') as accounting_date,
       l.default_dist_ccid,l.distribution_set_id,l.generate_dists,
       l.match_type,l.po_header_id,l.po_line_id,l.po_line_location_id,l.po_distribution_id,
       l.rcv_transaction_id,l.project_id,l.task_id,l.expenditure_type,l.expenditure_organization_id,
       l.tax_classification_code,l.tax_regime_code,l.tax_rate_code,l.tax_rate,
       l.awt_group_id,l.attribute_category,l.discarded_flag,l.cancelled_flag
from ap_invoice_lines_all l
where l.org_id=:p_org_id and l.invoice_id=:p_invoice_id
order by l.line_number;

-- Q06 | One row per distribution including reversals. Never sum header or line totals here.
select d.invoice_id,d.invoice_line_number,d.distribution_line_number,d.invoice_distribution_id,
       d.line_type_lookup_code,d.amount,d.base_amount,d.dist_code_combination_id as dist_ccid,
       to_char(d.accounting_date,'YYYY-MM-DD') as accounting_date,d.period_name,
       d.project_id,d.task_id,d.expenditure_type,d.expenditure_organization_id,
       to_char(d.expenditure_item_date,'YYYY-MM-DD') as expenditure_item_date,
       d.assets_tracking_flag,d.assets_addition_flag,d.asset_book_type_code,d.asset_category_id,
       d.po_distribution_id,d.rcv_transaction_id,
       d.match_status_flag,d.posted_flag,d.reversal_flag,d.parent_reversal_id,
       d.awt_group_id,d.attribute_category
from ap_invoice_distributions_all d
where d.org_id=:p_org_id and d.invoice_id=:p_invoice_id
order by d.invoice_line_number,d.distribution_line_number,d.invoice_distribution_id;

-- Q07 | Only GL accounts actually used by this sample. Keep segments as text.
-- Q02 tells us which physical segments are enabled. Omit empty columns when sharing.
with sample as (
 select i.invoice_id,i.org_id,i.accts_pay_code_combination_id as liability_ccid
 from ap_invoices_all i where i.org_id=:p_org_id and i.invoice_id=:p_invoice_id
), used_ccids as (
 select liability_ccid as ccid from sample
 union
 select l.default_dist_ccid from ap_invoice_lines_all l
 join sample s on s.invoice_id=l.invoice_id and s.org_id=l.org_id
 union
 select d.dist_code_combination_id from ap_invoice_distributions_all d
 join sample s on s.invoice_id=d.invoice_id and s.org_id=d.org_id
)
select g.code_combination_id as ccid,g.chart_of_accounts_id,g.enabled_flag,
       g.summary_flag,g.detail_posting_allowed_flag,g.account_type,
       to_char(g.start_date_active,'YYYY-MM-DD') as start_date_active,
       to_char(g.end_date_active,'YYYY-MM-DD') as end_date_active,
       g.segment1,g.segment2,g.segment3,g.segment4,g.segment5,g.segment6,g.segment7,g.segment8,
       g.segment9,g.segment10,g.segment11,g.segment12,g.segment13,g.segment14,g.segment15,
       g.segment16,g.segment17,g.segment18,g.segment19,g.segment20,g.segment21,g.segment22,
       g.segment23,g.segment24,g.segment25,g.segment26,g.segment27,g.segment28,g.segment29,g.segment30
from used_ccids x join gl_code_combinations g on g.code_combination_id=x.ccid
order by g.code_combination_id;

-- Q08 | Metadata only. Run once. Identify installed JAI/ZX and optional AP fields.
-- Resolve APPS synonyms and base objects without assuming a specific patch level.
with targets as (
 select owner,table_name as object_name,table_name as logical_name
 from all_tables where owner in ('AP','GL','JAI','ZX')
 union
 select table_owner,table_name,synonym_name from all_synonyms
 where owner in ('APPS',user,'PUBLIC') and db_link is null
)
select distinct t.logical_name,c.owner,c.table_name,c.column_id,c.column_name,
       c.data_type,c.data_length,c.data_precision,c.data_scale,c.nullable
from targets t join all_tab_columns c on c.owner=t.owner and c.table_name=t.object_name
where t.logical_name in (
 'AP_INVOICES_ALL','AP_INVOICE_LINES_ALL','AP_INVOICE_DISTRIBUTIONS_ALL','AP_BATCHES_ALL',
 'AP_INVOICES_INTERFACE','AP_INVOICE_LINES_INTERFACE','AP_SUPPLIERS','AP_SUPPLIER_SITES_ALL',
 'JAI_TAX_LINES','JAI_TAX_DET_FACTORS','JAI_AP_TDS_INVOICES','JAI_AP_TDS_INV_TAXES',
 'JAI_PARTY_REGS','JAI_PARTY_REG_LINES','JAI_AP_INVOICE_LINES','JAI_AP_INVOICE_DISTS',
 'JAI_TAX_TYPES','JAI_TAX_RATES','JAI_TAX_CATEGORIES','ZX_LINES','ZX_REC_NREC_DIST')
order by t.logical_name,c.owner,c.table_name,c.column_id;

-- Q09 | Optional. Configured descriptive flexfield prompts, no DFF values.
-- Especially useful if SBU, job, GST or token information is stored in ATTRIBUTE fields.
select f.application_table_name,f.descriptive_flexfield_name,u.descriptive_flex_context_code,
       u.column_seq_num,u.application_column_name,u.end_user_column_name,
       u.required_flag,u.display_flag,u.flex_value_set_id
from fnd_descriptive_flexs f
join fnd_descr_flex_column_usages u
  on u.application_id=f.application_id and u.descriptive_flexfield_name=f.descriptive_flexfield_name
where f.application_id=200 and u.enabled_flag='Y'
  and f.application_table_name in ('AP_INVOICES_ALL','AP_INVOICE_LINES_ALL',
      'AP_INVOICE_DISTRIBUTIONS_ALL','AP_BATCHES_ALL','AP_SUPPLIERS','AP_SUPPLIER_SITES_ALL')
order by f.application_table_name,u.descriptive_flex_context_code,u.column_seq_num;

-- Q10 | Optional. Payment installments and terms for this one invoice.
select i.invoice_id,t.term_id,t.name as terms_name,p.payment_num,p.payment_priority,
       to_char(p.due_date,'YYYY-MM-DD') as due_date,p.gross_amount,p.amount_remaining,
       p.payment_status_flag,p.hold_flag,to_char(p.discount_date,'YYYY-MM-DD') as discount_date
from ap_invoices_all i
join ap_payment_schedules_all p on p.invoice_id=i.invoice_id and p.org_id=i.org_id
left join ap_terms_vl t on t.term_id=i.terms_id
where i.org_id=:p_org_id and i.invoice_id=:p_invoice_id
order by p.payment_num;

-- Q11 | Optional. Hold and release codes, excluding free text and employee data.
select h.invoice_id,h.hold_lookup_code,to_char(h.hold_date,'YYYY-MM-DD') as hold_date,
       h.release_lookup_code,h.line_location_id
from ap_holds_all h
where h.org_id=:p_org_id and h.invoice_id=:p_invoice_id
order by h.hold_date,h.hold_lookup_code;

-- Q12 | Optional. AP and GL period status NOW for the chosen invoice date.
-- This is not historical evidence of period status at entry time.
select i.invoice_id,case p.application_id when 200 then 'AP' when 101 then 'GL' end as application_name,
       p.period_name,p.closing_status,p.adjustment_period_flag,
       to_char(p.start_date,'YYYY-MM-DD') as period_start,to_char(p.end_date,'YYYY-MM-DD') as period_end
from ap_invoices_all i join gl_period_statuses p on p.set_of_books_id=i.set_of_books_id
where i.org_id=:p_org_id and i.invoice_id=:p_invoice_id and p.application_id in (101,200)
  and i.gl_date >= p.start_date and i.gl_date < p.end_date+1
order by p.application_id,p.period_name;

-- Q13 | Fallback ONLY if Q04-Q07 fail. One row per distribution, retaining
-- lines with no distributions. Header/line amounts repeat and must NOT be summed.
select i.org_id, i.invoice_id, i.invoice_type_lookup_code, i.source,
       i.invoice_currency_code, i.invoice_amount as header_amount,
       l.line_number, l.line_type_lookup_code as line_type, l.amount as line_amount,
       d.distribution_line_number, d.line_type_lookup_code as dist_type,
       d.amount as dist_amount, d.dist_code_combination_id as ccid,
       to_char(d.accounting_date,'YYYY-MM-DD') as dist_gl_date
from ap_invoices_all i
left join ap_invoice_lines_all l
  on l.invoice_id=i.invoice_id and l.org_id=i.org_id
left join ap_invoice_distributions_all d
  on d.invoice_id=l.invoice_id and d.org_id=l.org_id
 and d.invoice_line_number=l.line_number
where i.org_id=:p_org_id and i.invoice_id=:p_invoice_id
order by l.line_number,d.distribution_line_number;
