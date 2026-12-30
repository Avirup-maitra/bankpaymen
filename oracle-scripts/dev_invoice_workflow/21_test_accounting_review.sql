-- Read-only CDBDEV / DEV / dev. Run each SELECT separately in TEST.
-- A. Compare the latest TEST activity with the ageing cut-off.
-- Match the scope of script 20. All amounts are signed and grouped by currency.
with schedules as (
 select i.invoice_currency_code currency_code,i.invoice_date,p.due_date,p.last_update_date,
        p.amount_remaining balance,p.hold_flag
 from apps.ap_invoices_all i join apps.ap_payment_schedules_all p
   on p.invoice_id=i.invoice_id and p.org_id=i.org_id
 where i.org_id=105 and i.set_of_books_id=1001 and i.cancelled_date is null
   and p.amount_remaining<>0
   and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
   and sys_context('USERENV','CON_NAME')='DEV'
   and sys_context('USERENV','SERVICE_NAME')='dev'
)
select currency_code,trunc(sysdate) as_of_date,count(*) instalments,
       min(due_date) earliest_due,max(due_date) latest_due,max(invoice_date) latest_invoice,
       max(last_update_date) latest_schedule_change,
       count(case when due_date is null then 1 end) missing_due,
       count(case when trunc(due_date)>=trunc(sysdate)-90 then 1 end) within_90_or_future,
       count(case when hold_flag='Y' then 1 end) held,
       count(case when currency_code='INR' and balance<>round(balance,2) then 1 end) fractional_paise_rows,
       sum(balance) exact_net,sum(case when balance<0 then balance else 0 end) credits
from schedules group by currency_code;

-- B. Check exact project value membership separately from CCID availability.
with wanted as (
 select '51217' job from dual union all select '51218' from dual
 union all select '51312' from dual union all select '51329' from dual
)
select w.job,v.flex_value,v.description,v.enabled_flag,v.start_date_active,v.end_date_active,
       (select count(*) from apps.gl_code_combinations g
        where g.chart_of_accounts_id=101 and g.segment2=w.job) combination_count
from wanted w left join apps.fnd_flex_values_vl v
 on v.flex_value_set_id=1009916 and v.flex_value=w.job
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
order by w.job;

-- C. Inspect individual sub-paise schedule balances for all units in TEST.
-- Display exact text so TOAD grid rounding cannot hide a residual.
select i.org_id,i.invoice_id,p.payment_num,p.due_date,p.hold_flag,
       to_char(p.amount_remaining,'TM9','NLS_NUMERIC_CHARACTERS=''.,''') exact_inr,
       to_char(p.amount_remaining-round(p.amount_remaining,2),'TM9',
               'NLS_NUMERIC_CHARACTERS=''.,''') sub_paise_inr,
       p.last_update_date
from apps.ap_invoices_all i join apps.ap_payment_schedules_all p
  on p.invoice_id=i.invoice_id and p.org_id=i.org_id
where i.org_id in (103,104,105) and i.set_of_books_id=1001 and i.cancelled_date is null
  and i.invoice_currency_code='INR' and p.amount_remaining<>round(p.amount_remaining,2)
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by i.org_id,i.invoice_id,p.payment_num;
