-- TEST CDBDEV / DEV / dev only. Operator checks the identity first.
-- dataset ledger
select o.organization_id, l.ledger_id, l.chart_of_accounts_id, l.currency_code,
       to_char(sysdate,'YYYY-MM-DD')
from apps.hr_operating_units o join apps.gl_ledgers l on l.ledger_id=o.set_of_books_id
where o.organization_id=:org;
-- dataset segments
select segment_num, application_column_name, flex_value_set_id
from apps.fnd_id_flex_segments
where application_id=101 and id_flex_code='GL#' and id_flex_num=101 and enabled_flag='Y'
order by segment_num;
-- dataset periods
select application_id,period_name,to_char(start_date,'YYYY-MM-DD'),to_char(end_date,'YYYY-MM-DD'),
       closing_status,adjustment_period_flag
from apps.gl_period_statuses
where set_of_books_id=1001 and application_id in (101,200);
-- dataset descriptions
select parent_flex_value_low,flex_value,description,enabled_flag,summary_flag,
       to_char(start_date_active,'YYYY-MM-DD'),to_char(end_date_active,'YYYY-MM-DD')
from apps.fnd_flex_values_vl where flex_value_set_id=1009950;
-- dataset terms
select term_id,name,to_char(start_date_active,'YYYY-MM-DD'),to_char(end_date_active,'YYYY-MM-DD')
from apps.ap_terms_vl;
-- dataset projects
select flex_value,description,enabled_flag,summary_flag,
       to_char(start_date_active,'YYYY-MM-DD'),to_char(end_date_active,'YYYY-MM-DD')
from apps.fnd_flex_values_vl where flex_value_set_id=1009916;
-- dataset ageing
with open_items as (
 select i.invoice_currency_code curr,p.amount_remaining balance,p.hold_flag,p.due_date,p.last_update_date,i.invoice_date,
        trunc(to_date(:asof,'YYYY-MM-DD'))-trunc(p.due_date) days_late
 from apps.ap_invoices_all i join apps.ap_payment_schedules_all p
   on p.invoice_id=i.invoice_id and p.org_id=i.org_id
 where i.org_id=:org and i.set_of_books_id=1001 and i.cancelled_date is null
   and p.amount_remaining<>0
), buckets as (
 select curr,balance,hold_flag,due_date,last_update_date,invoice_date,
        case when days_late is null then 6 when days_late<=0 then 1
             when days_late<=30 then 2 when days_late<=60 then 3
             when days_late<=90 then 4 else 5 end band
 from open_items
)
select curr,nvl(band,0),count(*),
       to_char(sum(balance),'TM9','NLS_NUMERIC_CHARACTERS=''.,'''),
       count(case when hold_flag='Y' then 1 end),
       count(case when curr='INR' and balance<>round(balance,2) then 1 end),
       to_char(sum(case when balance<0 then balance else 0 end),'TM9','NLS_NUMERIC_CHARACTERS=''.,'''),
       to_char(min(due_date),'YYYY-MM-DD'),to_char(max(due_date),'YYYY-MM-DD'),
       to_char(max(invoice_date),'YYYY-MM-DD'),to_char(max(last_update_date),'YYYY-MM-DD HH24:MI:SS')
from buckets group by grouping sets ((curr,band),(curr));
-- dataset activity
select to_char(i.invoice_date,'YYYY-MM'),i.invoice_currency_code,count(*),
       to_char(sum(i.invoice_amount),'TM9','NLS_NUMERIC_CHARACTERS=''.,'''),
       count(case when i.payment_status_flag='Y' then 1 end),
       count(case when i.payment_status_flag='P' then 1 end)
from apps.ap_invoices_all i
where i.org_id=:org and i.set_of_books_id=1001 and i.cancelled_date is null
  and i.invoice_date>=add_months(trunc(to_date(:asof,'YYYY-MM-DD'),'MM'),-11)
  and i.invoice_date<to_date(:asof,'YYYY-MM-DD')+1
group by to_char(i.invoice_date,'YYYY-MM'),i.invoice_currency_code;
-- dataset interface
select nvl(i.status,'UNSET'),count(*)
from apps.ap_invoices_interface i where i.org_id=:org
group by nvl(i.status,'UNSET');
-- dataset combinations
select code_combination_id,segment1,segment2,segment3,segment4,segment5,segment6,segment7,segment8,
       enabled_flag,summary_flag,detail_posting_allowed_flag,
       to_char(start_date_active,'YYYY-MM-DD'),to_char(end_date_active,'YYYY-MM-DD'),account_type
from apps.gl_code_combinations where chart_of_accounts_id=101;
