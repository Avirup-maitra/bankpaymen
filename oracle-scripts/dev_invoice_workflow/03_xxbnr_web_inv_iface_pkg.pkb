-- REVIEW ONLY. No autonomous commits. Caller commits accepted outcomes including
-- per-invoice errors, rolls back unexpected exceptions, and commits request submission
-- before polling. Use a dedicated trusted integration account, never public grants.
create package body xxbnr_web_inv_iface_pkg as
 c_source constant varchar2(30):='WEB_INVOICE_PORTAL';
 c_test_ready constant boolean := false;
 -- REFERENCE_KEY5 is provisional. Block even if general readiness changes.
 c_reference_verified constant boolean := false;
 c_form_rules_verified constant boolean := false;
 procedure ensure(p_ok boolean,p_reason varchar2) is
 begin
  if p_ok is null or not p_ok then raise_application_error(-20001,p_reason); end if;
 end;

 -- Keep writes blocked until the TEST DBA verifies the source, request values,
 -- responsibility, India localization and distribution mapping.
 procedure require_test is
 begin
  ensure(sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
    and sys_context('USERENV','CON_NAME')='DEV'
    and sys_context('USERENV','SERVICE_NAME')='dev','Unexpected TEST instance');
  ensure(c_reference_verified,'TEST reference mapping unverified');
  ensure(c_form_rules_verified,'Standard invoice Forms validation mapping pending');
  ensure(c_test_ready,'TEST integration awaiting DBA validation');
 end;

 procedure push_approved_to_interface(p_batch_id number,x_group_id out number,x_status out varchar2,x_msg out varchar2) is
  n number; ledger number; coa number; currency varchar2(15); total number;
  iid number; lid number; terms_key number; err varchar2(4000);
  good number:=0; bad number:=0;
 begin
  require_test;
  select count(distinct org_id) into n from xxbnr_web_inv_hdr_stg where stg_batch_id=p_batch_id;
  ensure(n=1,'Expected one operating unit per batch');
  x_group_id:=null;
  for h in (select * from xxbnr_web_inv_hdr_stg where stg_batch_id=p_batch_id
            and interface_status='PENDING' order by hdr_id for update nowait) loop
   savepoint one_invoice;
   begin
    update xxbnr_web_inv_hdr_stg set interface_status='VALIDATING' where hdr_id=h.hdr_id;
    ensure(length(h.web_invoice_ref_id)=32 and
       regexp_like(h.web_invoice_ref_id,'^INVREQ-[0-9]{8}-[A-F0-9]{16}$','c'),'Malformed portal reference');
    select count(*) into n from (
     select 1 from ap_invoices_all where source=c_source and reference_key5=h.web_invoice_ref_id
     union all
     select 1 from ap_invoices_interface where source=c_source and reference_key5=h.web_invoice_ref_id);
    ensure(n=0,'Reference already used. Reconcile before retry.');
    ensure(h.org_id in (103,104,105),'Unsupported operating unit');
    ensure(h.sandbox_flag='N' and h.chain_verified_flag='Y' and h.chain_tip_hash is not null
       and regexp_like(h.chain_tip_hash,'^[0-9a-f]{64}$'),'Invalid approval proof or simulation');
    select count(*) into n from (
     select 1 from ap_invoices_all where org_id=h.org_id and vendor_id=h.vendor_id and invoice_num=h.invoice_num
     union all
     select 1 from ap_invoices_interface where org_id=h.org_id and vendor_id=h.vendor_id and invoice_num=h.invoice_num);
    ensure(n=0,'Duplicate supplier invoice in AP or interface');
    begin
     select g.ledger_id,g.chart_of_accounts_id,g.currency_code into ledger,coa,currency
     from hr_operating_units o join gl_ledgers g on g.ledger_id=o.set_of_books_id
     where o.organization_id=h.org_id and trunc(sysdate) between o.date_from and nvl(o.date_to,date '4712-12-31');
    exception when no_data_found then raise_application_error(-20002,'Invalid operating unit or ledger'); end;
    ensure(ledger=1001 and coa=101 and currency='INR','Unexpected TEST ledger');
    select count(*) into n from ap_suppliers s join ap_supplier_sites_all v on v.vendor_id=s.vendor_id
     where s.vendor_id=h.vendor_id and v.vendor_site_id=h.vendor_site_id and v.org_id=h.org_id
     and s.enabled_flag='Y' and v.pay_site_flag='Y' and nvl(s.hold_all_payments_flag,'N')='N'
     and v.accts_pay_code_combination_id=h.accts_pay_code_combination_id
     and trunc(sysdate) between nvl(s.start_date_active,date '1900-01-01') and nvl(s.end_date_active,date '4712-12-31')
     and (v.inactive_date is null or v.inactive_date>trunc(sysdate));
    ensure(n=1,'Invalid supplier or pay site');
    select count(*) into n from gl_code_combinations g
     where g.code_combination_id=h.accts_pay_code_combination_id and g.chart_of_accounts_id=coa
       and g.account_type='L' and g.enabled_flag='Y' and g.summary_flag='N' and g.detail_posting_allowed_flag='Y'
       and h.gl_date between nvl(g.start_date_active,date '1900-01-01') and nvl(g.end_date_active,date '4712-12-31');
    ensure(n=1,'Invalid pay site liability account');
    select count(*) into n from fnd_currencies where currency_code=h.invoice_currency_code and enabled_flag='Y'
     and h.invoice_date between nvl(start_date_active,date '1900-01-01') and nvl(end_date_active,date '4712-12-31');
    ensure(n=1,'Invalid currency');
    ensure(currency=h.invoice_currency_code or (h.exchange_rate>0 and h.rate_type is not null and h.rate_date is not null),'Exchange details required');
    select count(distinct application_id) into n from gl_period_statuses
     where application_id in (101,200) and set_of_books_id=ledger and closing_status='O'
     and adjustment_period_flag='N' and h.gl_date between start_date and end_date;
    ensure(n=2,'AP or GL period closed');
    terms_key:=null;
    if h.terms_id is not null or h.terms_name is not null then
     select count(*),min(term_id) into n,terms_key from ap_terms_vl
      where (h.terms_id is null or term_id=h.terms_id) and (h.terms_name is null or name=h.terms_name)
      and h.invoice_date between nvl(start_date_active,date '1900-01-01') and nvl(end_date_active,date '4712-12-31');
     ensure(n=1,'Invalid or ambiguous terms');
    end if;
    ensure(h.invoice_type in ('STANDARD','CREDIT','DEBIT','PREPAYMENT'),'Unsupported invoice type');
    if x_group_id is null then x_group_id:=ap_interface_groups_s.nextval; end if;
    iid:=ap_invoices_interface_s.nextval;
    insert into ap_invoices_interface
     (invoice_id,org_id,invoice_num,invoice_type_lookup_code,vendor_id,vendor_site_id,
      invoice_amount,invoice_currency_code,invoice_date,gl_date,terms_id,accts_pay_code_combination_id,description,
      exchange_rate,exchange_rate_type,exchange_date,pay_group_lookup_code,payment_method_code,
      source,group_id,reference_key5,created_by,creation_date,last_updated_by,last_update_date)
    values(iid,h.org_id,h.invoice_num,h.invoice_type,h.vendor_id,h.vendor_site_id,
      h.header_amount,h.invoice_currency_code,h.invoice_date,h.gl_date,terms_key,h.accts_pay_code_combination_id,h.description,
      h.exchange_rate,h.rate_type,h.rate_date,h.pay_group,h.payment_method,
      c_source,to_char(x_group_id),h.web_invoice_ref_id,h.created_by,sysdate,h.created_by,sysdate);
    total:=0;
    for l in (select * from xxbnr_web_inv_line_stg where hdr_id=h.hdr_id order by line_number for update nowait) loop
     select count(*) into n from gl_code_combinations where code_combination_id=l.code_combination_id
      and chart_of_accounts_id=coa and enabled_flag='Y' and summary_flag='N' and detail_posting_allowed_flag='Y'
      and h.gl_date between nvl(start_date_active,date '1900-01-01') and nvl(end_date_active,date '4712-12-31');
     ensure(n=1,'Invalid posting combination at line '||l.line_number);
     ensure(l.line_type in ('ITEM','TAX','FREIGHT','MISCELLANEOUS'),'Invalid line type');
     total:=total+l.line_amount;
     lid:=ap_invoice_lines_interface_s.nextval;
     insert into ap_invoice_lines_interface
      (invoice_id,invoice_line_id,line_number,line_type_lookup_code,amount,description,
       accounting_date,dist_code_combination_id,org_id,quantity_invoiced,unit_price,po_number,
       po_line_number,po_shipment_num,receipt_number,tax_classification_code,
       created_by,creation_date,last_updated_by,last_update_date)
     values(iid,lid,l.line_number,l.line_type,l.line_amount,l.description,h.gl_date,l.code_combination_id,
       h.org_id,l.quantity,l.unit_price,coalesce(l.po_number,h.po_number),l.po_line_number,
       l.po_shipment_number,l.receipt_number,l.tax_classification_code,h.created_by,sysdate,h.created_by,sysdate);
     update xxbnr_web_inv_line_stg set interface_line_id=lid where line_id=l.line_id;
    end loop;
    ensure(total=h.header_amount and total<>0,'Line sum differs from header or is zero');
    update xxbnr_web_inv_hdr_stg set group_id=x_group_id,interface_invoice_id=iid,
      interface_status='PUSHED_TO_EBS_INTF',error_message=null,last_updated_date=sysdate where hdr_id=h.hdr_id;
    good:=good+1;
   exception when others then
    err:=substr(sqlerrm,1,1000);
    rollback to one_invoice;
    update xxbnr_web_inv_hdr_stg set interface_status='ERROR',error_message=err,last_updated_date=sysdate where hdr_id=h.hdr_id;
    bad:=bad+1;
   end;
  end loop;
  if good=0 then x_group_id:=null; end if;
  x_status:=case when good=0 then 'ERROR' when bad>0 then 'PARTIAL' else 'SUCCESS' end;
  x_msg:='Pushed '||good||', failed '||bad||'. Check staging by web reference before replay.';
 end;

 procedure submit_ap_import(p_group_id number,p_org_id number,p_control_count number,p_control_total number,p_user_id number,p_resp_id number,p_resp_appl_id number,x_request_id out number,x_status out varchar2,x_msg out varchar2) is
  n number:=0; staged_count number; n_lines number; control_sum number:=0; batch_key number;
  batch_arg varchar2(4000); portal_name varchar2(4000); row_name varchar2(4000);
  currency_key varchar2(3); login_key number; batch_limit number;
 begin
  require_test;
  x_request_id:=null;
  ensure(p_org_id in (103,104,105) and p_group_id>0,'Invalid OU or group');
  for h in (select * from xxbnr_web_inv_hdr_stg where group_id=p_group_id order by hdr_id for update nowait) loop
   ensure(h.org_id=p_org_id and h.interface_status='PUSHED_TO_EBS_INTF' and h.ebs_request_id is null,'Invalid or already submitted group');
   ensure(h.chain_verified_flag='Y' and h.sandbox_flag='N','Unverified or simulated approval');
   select json_value(h.payload_json,'$.header.batch_name' returning varchar2(4000) error on error)
     into row_name from dual;
   ensure(lengthb(row_name) between 1 and 50,'Invalid portal batch name length');
   if n=0 then
    batch_key:=h.stg_batch_id; portal_name:=row_name; currency_key:=h.invoice_currency_code;
   end if;
   ensure(h.stg_batch_id=batch_key and trim(row_name) is not null and row_name=portal_name
     and h.invoice_currency_code=currency_key,'Expected one named batch and currency');
   select count(*) into staged_count from xxbnr_web_inv_line_stg where hdr_id=h.hdr_id;
   select count(*) into n_lines from ap_invoice_lines_interface where invoice_id=h.interface_invoice_id;
   ensure(staged_count>0 and staged_count=n_lines,'Interface line count mismatch');
   select count(*) into n_lines from xxbnr_web_inv_line_stg l join ap_invoice_lines_interface i
    on i.invoice_id=h.interface_invoice_id and i.invoice_line_id=l.interface_line_id
    and i.org_id=h.org_id and i.line_number=l.line_number and i.line_type_lookup_code=l.line_type
    and i.amount=l.line_amount and i.accounting_date=h.gl_date and i.dist_code_combination_id=l.code_combination_id
    where l.hdr_id=h.hdr_id;
   ensure(n_lines=staged_count,'Interface line or account mismatch');
   control_sum:=control_sum+h.header_amount;
   n:=n+1;
  end loop;
  ensure(n>0 and n=p_control_count and control_sum=p_control_total,'Batch count or total mismatch');
  select count(*) into staged_count from xxbnr_web_inv_hdr_stg where stg_batch_id=batch_key;
  ensure(n=staged_count,'Partial staging batch');
  select count(*) into staged_count from ap_invoices_interface
   where source=c_source and group_id=to_char(p_group_id);
  ensure(n=staged_count,'Interface group count mismatch');
  select count(*) into staged_count from xxbnr_web_inv_hdr_stg h join ap_invoices_interface i
    on i.invoice_id=h.interface_invoice_id and i.org_id=h.org_id and i.invoice_num=h.invoice_num
    and i.vendor_id=h.vendor_id and i.vendor_site_id=h.vendor_site_id and i.invoice_amount=h.header_amount
    and i.accts_pay_code_combination_id=h.accts_pay_code_combination_id
    and i.invoice_type_lookup_code=h.invoice_type and i.invoice_date=h.invoice_date and i.gl_date=h.gl_date
    and i.invoice_currency_code=h.invoice_currency_code and i.reference_key5=h.web_invoice_ref_id
    and i.group_id=to_char(h.group_id) and i.source=c_source where h.group_id=p_group_id;
  ensure(n=staged_count,'Interface header mismatch');
  -- A caller-supplied identity cannot establish an authenticated EBS request.
  ensure(fnd_global.user_id=p_user_id and p_user_id>0 and fnd_global.resp_id=p_resp_id
    and fnd_global.resp_appl_id=p_resp_appl_id and fnd_global.conc_request_id>0,
    'Unexpected EBS request context');
  select count(*) into staged_count from fnd_concurrent_requests
   where request_id=fnd_global.conc_request_id and requested_by=p_user_id
     and responsibility_id=p_resp_id and responsibility_application_id=p_resp_appl_id and phase_code='R';
  ensure(staged_count=1,'No matching running EBS request');
  mo_global.init('SQLAP');
  ensure(mo_global.check_access(p_org_id)='Y','Responsibility lacks org access');
  mo_global.set_policy_context('S',p_org_id);
  login_key:=fnd_global.login_id;
  ensure(login_key>0,'No authenticated TEST EBS login context');
  if nvl(fnd_profile.value('AP_USE_INV_BATCH_CONTROLS'),'N')='N' then
   select displayed_field into batch_arg from ap_lookup_codes
    where lookup_type='NLS REPORT PARAMETER' and lookup_code='NA';
  else
   batch_arg:=portal_name;
   select data_length into batch_limit from all_tab_columns
    where owner='AP' and table_name='AP_BATCHES_ALL' and column_name='BATCH_NAME';
   ensure(lengthb(batch_arg)<=batch_limit,'Batch name exceeds AP length');
  end if;
  ensure(trim(batch_arg) is not null,'Missing APXIIMPT batch parameter');
  -- APP 200, $SRS$.APXIIMPT, sequences 10 through 150. See script 24
  -- for stored argument values. Hold and GL overrides are intentionally empty.
  x_request_id:=fnd_request.submit_request(application=>'SQLAP',program=>'APXIIMPT',
     argument1=>to_char(p_org_id),argument2=>c_source,argument3=>to_char(p_group_id),
     argument4=>batch_arg,argument5=>null,argument6=>null,argument7=>null,
     argument8=>'N',argument9=>'N',argument10=>'N',argument11=>'N',
     argument12=>'1000',argument13=>to_char(fnd_global.user_id),
     argument14=>to_char(login_key),argument15=>'N',argument16=>chr(0));
  if nvl(x_request_id,0)=0 then x_status:='ERROR';x_msg:=fnd_message.get;return;end if;
  update xxbnr_web_inv_hdr_stg set ebs_request_id=x_request_id,last_updated_date=sysdate where group_id=p_group_id;
  x_status:='SUCCESS';x_msg:='Commit caller transaction to release request';
 end;

 procedure sync_import_status(p_group_id number,x_status out varchar2,x_msg out varchar2) is
  iid number; expected_lines number; actual_lines number; actual_dists number; matches number; valid_rows number; err varchar2(4000); pending number:=0; rejected number:=0; processed number:=0;
 begin
  require_test;
  for h in (select * from xxbnr_web_inv_hdr_stg where group_id=p_group_id
    and interface_status='PUSHED_TO_EBS_INTF' and ebs_request_id is not null for update nowait) loop
   processed:=processed+1;
   select count(*),min(invoice_id),count(case when org_id=h.org_id and invoice_num=h.invoice_num
     and vendor_id=h.vendor_id and vendor_site_id=h.vendor_site_id and invoice_amount=h.header_amount
     and accts_pay_code_combination_id=h.accts_pay_code_combination_id
     and invoice_type_lookup_code=h.invoice_type and invoice_currency_code=h.invoice_currency_code and trunc(invoice_date)=trunc(h.invoice_date)
     and cancelled_date is null then 1 end)
    into matches,iid,valid_rows from ap_invoices_all where source=c_source
    and reference_key5=h.web_invoice_ref_id;
   if matches>0 and (matches<>1 or valid_rows<>1) then
    update xxbnr_web_inv_hdr_stg set interface_status='ERROR',
      error_message='Ambiguous, cancelled or mismatched TEST AP header',last_updated_date=sysdate where hdr_id=h.hdr_id;
    rejected:=rejected+1;
   elsif matches=1 then
    select count(*) into valid_rows from fnd_concurrent_requests r
      join fnd_concurrent_programs p on p.concurrent_program_id=r.concurrent_program_id
       and p.application_id=r.program_application_id
      where r.request_id=h.ebs_request_id and p.application_id=200 and p.concurrent_program_name='APXIIMPT'
       and r.argument1=to_char(h.org_id) and r.argument2=c_source and r.argument3=to_char(h.group_id)
       and r.phase_code='C' and r.status_code='C';
    if valid_rows<>1 then
      pending:=pending+1;
      continue;
    end if;
    -- Supported scope is exactly one accounting distribution for each staged line.
    select count(*) into expected_lines from xxbnr_web_inv_line_stg where hdr_id=h.hdr_id;
    select count(*) into actual_lines from ap_invoice_lines_all where invoice_id=iid;
    select count(*) into actual_dists from ap_invoice_distributions_all where invoice_id=iid;
    select count(distinct l.line_number) into valid_rows from xxbnr_web_inv_line_stg l
     join ap_invoice_lines_all a on a.invoice_id=iid and a.line_number=l.line_number
      and a.line_type_lookup_code=l.line_type and a.amount=l.line_amount and a.accounting_date=h.gl_date
      and nvl(a.cancelled_flag,'N')='N' and nvl(a.discarded_flag,'N')='N'
     join ap_invoice_distributions_all d on d.invoice_id=a.invoice_id and d.invoice_line_number=a.line_number
      and d.dist_code_combination_id=l.code_combination_id and d.amount=l.line_amount
      and d.line_type_lookup_code=l.line_type and d.accounting_date=h.gl_date and nvl(d.reversal_flag,'N')='N'
     where l.hdr_id=h.hdr_id;
    if expected_lines=0 or expected_lines<>actual_lines or expected_lines<>actual_dists or expected_lines<>valid_rows then
     update xxbnr_web_inv_hdr_stg set interface_status='ERROR',
       error_message='AP lines or distributions differ. Reconcile before any retry.',last_updated_date=sysdate where hdr_id=h.hdr_id;
     rejected:=rejected+1;
     continue;
    end if;
    update xxbnr_web_inv_hdr_stg set interface_status='IMPORTED',ebs_invoice_id=iid,
      error_message=null,last_updated_date=sysdate where hdr_id=h.hdr_id;
   else
    select listagg(r.reject_lookup_code||' '||coalesce(a.description,a.displayed_field,'Check import report'),'; ' on overflow truncate)
     within group(order by r.parent_table,r.parent_id,r.reject_lookup_code) into err
     from ap_interface_rejections r left join ap_lookup_codes a
      on a.lookup_type='REJECT CODE' and a.lookup_code=r.reject_lookup_code
     where (r.parent_table='AP_INVOICES_INTERFACE' and exists
       (select 1 from ap_invoices_interface i where i.invoice_id=h.interface_invoice_id and i.invoice_id=r.parent_id))
      or (r.parent_table='AP_INVOICE_LINES_INTERFACE' and exists
       (select 1 from ap_invoice_lines_interface l where l.invoice_id=h.interface_invoice_id and l.invoice_line_id=r.parent_id));
    if err is not null then
     update xxbnr_web_inv_hdr_stg set interface_status='REJECTED_EBS',error_message=err,
       last_updated_date=sysdate where hdr_id=h.hdr_id;
     rejected:=rejected+1;
    else pending:=pending+1; end if;
   end if;
  end loop;
  x_status:=case when rejected>0 then 'REJECTED_EBS' when pending>0 then 'PENDING' when processed=0 then 'NO_CHANGE' else 'SUCCESS' end;
  x_msg:='Processed '||processed||', pending '||pending||', rejected '||rejected;
 end;
end xxbnr_web_inv_iface_pkg;
/
