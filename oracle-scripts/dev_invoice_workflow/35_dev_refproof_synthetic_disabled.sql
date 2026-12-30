-- AP OWNER + DBA REVIEW ONLY — Step 3 Independent Synthetic DEV Proof.
-- Template for an approved EBS concurrent execution context only.
-- Standalone SQL*Plus cannot establish that context. Do not spoof login IDs.
-- DEFAULT-TO-STOP: Do NOT execute without explicit AP Owner authorization for
-- reserving REFERENCE_KEY5 and running one synthetic INR 100.00 NON_PO import.
--
-- Target: CDBDEV / DEV / dev ONLY. NO payment. NO production. NO base AP writes.
-- Leaves c_test_ready, c_reference_verified, c_form_rules_verified all FALSE
-- (does NOT invoke xxbnr_web_inv_iface_pkg) and leaves ATTRIBUTE15 untouched.
-- Never reuse MOCK draft identities:
--   INVREQ-20261230-727E60D070EA37DF / WEB-DEV-PILOT-261230-01 / TEST-SAIL-261230-01
--
-- Suggested fresh unique test values (enter in a reviewed copy only):
--   c_web_ref      := 'INVREQ-20261230-9F4C2A7E1B6D3805'  (32 ASCII chars)
--   c_invoice_num  := 'WEB-DEV-REFPROOF-261230-01'
--   c_batch_name   := 'TEST-REFPROOF-261230-01'           (<= 50 UTF-8 bytes)
--   c_ebs_user_id  := <dedicated non-0 DEV FND user_id>
--   c_resp_id      := 50272  (B&R_AP_USER_SITES; ORG_ID 105; HAS_APXIIMPT = Y)
--
-- After completion, run 29_test_ap_reference_proof.sql and 36_test_ap_refproof_reconcile.sql.
-- On any failure after submit or uncertain outcome, STOP and reconcile; never rerun blindly.
whenever oserror exit failure rollback
whenever sqlerror exit failure rollback
set define off
set serveroutput on
declare
  payments_isolated constant boolean := false;
  ap_owner_approved constant varchar2(32) := null;
  c_ebs_user_id     constant number       := null;
  c_resp_id         constant number       := 50272;
  c_web_ref         constant varchar2(32) := null;
  c_invoice_num     constant varchar2(50) := null;
  c_batch_name      constant varchar2(50) := null;

  c_org_id          constant number       := 105;
  c_vendor_id       constant number       := 5872354;
  c_vendor_site_id  constant number       := 352204;
  c_terms_id        constant number       := 10000;
  c_liability_ccid  constant number       := 8271514;
  c_dist_ccid       constant number       := 8253705;
  c_gl_date         constant date         := date '2026-08-20';
  c_amount          constant number(18,2) := 100.00;
  c_source          constant varchar2(30) := 'WEB_INVOICE_PORTAL';

  l_n          number;
  l_group_id   number;
  l_inv_id     number;
  l_line_id    number;
  l_login_id   number;
  l_batch_arg  varchar2(100);
  l_req_id     number;
begin
  if nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?') <> 'CDBDEV'
     or nvl(sys_context('USERENV','CON_NAME'),'?') <> 'DEV'
     or nvl(sys_context('USERENV','SERVICE_NAME'),'?') <> 'dev' then
    raise_application_error(-20001,'Wrong DEV target');
  end if;
  if nvl(ap_owner_approved,'?') <> 'APPROVED_REFPROOF_DEV' then
    raise_application_error(-20002,'Step 3 synthetic proof disabled pending AP owner approval copy');
  end if;
  if payments_isolated is null or not payments_isolated then
    raise_application_error(-20019,'DEV payment exclusion must be independently verified');
  end if;
  if c_ebs_user_id is null or c_ebs_user_id <= 0 then
    raise_application_error(-20003,'Dedicated non-zero EBS user_id required (do not use SYSADMIN 0)');
  end if;
  if c_resp_id is null or c_resp_id not in (50272, 50263) then
    raise_application_error(-20004,'Use an approved SITES-OU 105 Payables responsibility (50272 or 50263)');
  end if;
  if c_web_ref is null or length(c_web_ref) <> 32
     or not regexp_like(c_web_ref,'^INVREQ-[0-9]{8}-[A-F0-9]{16}$','c')
     or c_web_ref = 'INVREQ-20261230-727E60D070EA37DF' then
    raise_application_error(-20005,'Fresh 32-char INVREQ reference required (cannot reuse MOCK draft)');
  end if;
  if trim(c_invoice_num) is null or c_invoice_num <> upper(trim(c_invoice_num)) or lengthb(c_invoice_num) not between 1 and 50
     or upper(trim(c_invoice_num)) = 'WEB-DEV-PILOT-261230-01' then
    raise_application_error(-20006,'Fresh invoice_num required (cannot reuse MOCK draft)');
  end if;
  if trim(c_batch_name) is null or c_batch_name <> upper(trim(c_batch_name)) or lengthb(c_batch_name) not between 1 and 50
     or upper(trim(c_batch_name)) = 'TEST-SAIL-261230-01' then
    raise_application_error(-20007,'Fresh batch_name (<=50 bytes) required (cannot reuse MOCK draft)');
  end if;

  -- Require the actual running EBS request and its assigned context before DML.
  l_login_id := apps.fnd_global.login_id;
  if nvl(apps.fnd_global.user_id,-1) <> c_ebs_user_id
     or nvl(apps.fnd_global.resp_id,-1) <> c_resp_id
     or nvl(apps.fnd_global.resp_appl_id,-1) <> 200
     or nvl(apps.fnd_global.conc_request_id,0) <= 0 or nvl(l_login_id,0) <= 0 then
    raise_application_error(-20014,'Authenticated EBS concurrent request required');
  end if;
  select count(*) into l_n from apps.fnd_concurrent_requests
    where request_id=apps.fnd_global.conc_request_id and requested_by=c_ebs_user_id
      and responsibility_id=c_resp_id and responsibility_application_id=200 and phase_code='R';
  if l_n <> 1 then
    raise_application_error(-20018,'Running request and responsibility mismatch');
  end if;
  apps.mo_global.init('SQLAP');
  if nvl(apps.mo_global.check_access(c_org_id),'N') <> 'Y' then
    raise_application_error(-20013,'Responsibility lacks access to OU 105');
  end if;
  apps.mo_global.set_policy_context('S', c_org_id);

  select count(*) into l_n from apps.ap_lookup_codes
    where lookup_type='SOURCE' and lookup_code=c_source and enabled_flag='Y'
      and nvl(start_date_active,date '1900-01-01') <= trunc(sysdate)
      and nvl(inactive_date,date '4712-12-31') > trunc(sysdate);
  if l_n <> 1 then
    raise_application_error(-20008,'Expected one active Payables SOURCE WEB_INVOICE_PORTAL');
  end if;

  select count(*) into l_n from apps.ap_suppliers s
    join apps.ap_supplier_sites_all v on v.vendor_id=s.vendor_id
    where s.vendor_id=c_vendor_id and s.segment1='87701'
      and v.vendor_site_id=c_vendor_site_id and v.org_id=c_org_id
      and v.vendor_site_code='51282' and v.pay_site_flag='Y'
      and s.enabled_flag='Y' and nvl(s.hold_all_payments_flag,'N')='N'
      and trunc(sysdate) between nvl(s.start_date_active,date '1900-01-01') and nvl(s.end_date_active,date '4712-12-31')
      and (v.inactive_date is null or v.inactive_date > trunc(sysdate))
      and v.accts_pay_code_combination_id=c_liability_ccid
      and nvl(v.terms_id,s.terms_id)=c_terms_id;
  if l_n <> 1 then
    raise_application_error(-20009,'SAIL supplier/pay-site/terms/liability check failed');
  end if;

  select count(distinct application_id) into l_n from apps.gl_period_statuses
    where set_of_books_id=1001 and application_id in (101,200) and closing_status='O'
      and adjustment_period_flag='N' and c_gl_date between start_date and end_date;
  if l_n <> 2 then
    raise_application_error(-20010,'AP and GL periods must both be open for 2026-08-20');
  end if;

  select count(*) into l_n from apps.gl_code_combinations
    where chart_of_accounts_id=101 and enabled_flag='Y' and summary_flag='N'
      and detail_posting_allowed_flag='Y'
      and c_gl_date between nvl(start_date_active,date '1900-01-01') and nvl(end_date_active,date '4712-12-31')
      and ((code_combination_id=c_liability_ccid and account_type='L')
        or (code_combination_id=c_dist_ccid and segment2='71160' and account_type='E'));
  if l_n <> 2 then
    raise_application_error(-20011,'Liability or distribution CCID check failed');
  end if;

  select count(*) into l_n from (
    select 1 from apps.ap_invoices_all
      where (org_id=c_org_id and vendor_id=c_vendor_id and invoice_num=upper(trim(c_invoice_num)))
         or (source=c_source and reference_key5=c_web_ref)
    union all
    select 1 from apps.ap_invoices_interface
      where (org_id=c_org_id and vendor_id=c_vendor_id and invoice_num=upper(trim(c_invoice_num)))
         or (source=c_source and reference_key5=c_web_ref));
  if l_n <> 0 then
    raise_application_error(-20012,'Duplicate invoice_num or REFERENCE_KEY5 already exists');
  end if;

  if nvl(apps.fnd_profile.value('AP_USE_INV_BATCH_CONTROLS'),'?') <> 'Y' then
    raise_application_error(-20016,'Expected enabled DEV batch controls');
  end if;
  select count(*) into l_n from apps.ap_batches_all where batch_name=c_batch_name and org_id=c_org_id;
  if l_n <> 0 then
    raise_application_error(-20017,'Proof batch name already exists');
  end if;
  l_batch_arg := c_batch_name;

  l_group_id := apps.ap_interface_groups_s.nextval;
  l_inv_id   := apps.ap_invoices_interface_s.nextval;
  l_line_id  := apps.ap_invoice_lines_interface_s.nextval;

  insert into apps.ap_invoices_interface
    (invoice_id, org_id, invoice_num, invoice_type_lookup_code, vendor_id, vendor_site_id,
     invoice_amount, invoice_currency_code, invoice_date, gl_date, terms_id,
     accts_pay_code_combination_id, description, source, group_id, reference_key5,
     created_by, creation_date, last_updated_by, last_update_date)
  values
    (l_inv_id, c_org_id, upper(trim(c_invoice_num)), 'STANDARD', c_vendor_id, c_vendor_site_id,
     c_amount, 'INR', c_gl_date, c_gl_date, c_terms_id,
     c_liability_ccid, 'DEV synthetic REFERENCE_KEY5 proof (no payment)', c_source, to_char(l_group_id), c_web_ref,
     c_ebs_user_id, sysdate, c_ebs_user_id, sysdate);

  insert into apps.ap_invoice_lines_interface
    (invoice_id, invoice_line_id, line_number, line_type_lookup_code, amount, description,
     accounting_date, dist_code_combination_id, org_id,
     created_by, creation_date, last_updated_by, last_update_date)
  values
    (l_inv_id, l_line_id, 1, 'ITEM', c_amount, 'DEV synthetic proof line (1:1)',
     c_gl_date, c_dist_ccid, c_org_id,
     c_ebs_user_id, sysdate, c_ebs_user_id, sysdate);

  -- Exact 16-position APXIIMPT call matching 03_xxbnr_web_inv_iface_pkg.pkb:
  -- OU=105, Source=WEB_INVOICE_PORTAL, explicit Group, Batch, Purge=N, SkipValidation=N.
  l_req_id := apps.fnd_request.submit_request(
    application => 'SQLAP',
    program     => 'APXIIMPT',
    argument1   => to_char(c_org_id),
    argument2   => c_source,
    argument3   => to_char(l_group_id),
    argument4   => l_batch_arg,
    argument5   => null,
    argument6   => null,
    argument7   => null,
    argument8   => 'N',
    argument9   => 'N',
    argument10  => 'N',
    argument11  => 'N',
    argument12  => '1000',
    argument13  => to_char(apps.fnd_global.user_id),
    argument14  => to_char(l_login_id),
    argument15  => 'N',
    argument16  => chr(0));

  if nvl(l_req_id, 0) <= 0 then
    rollback;
    raise_application_error(-20015,'APXIIMPT submission failed: ' || apps.fnd_message.get);
  end if;

  commit;
  apps.fnd_file.put_line(apps.fnd_file.log, 'SUBMITTED DEV PROOF (DO NOT RETRY):');
  apps.fnd_file.put_line(apps.fnd_file.log, '  REQUEST_ID      = ' || l_req_id);
  apps.fnd_file.put_line(apps.fnd_file.log, '  GROUP_ID        = ' || l_group_id);
  apps.fnd_file.put_line(apps.fnd_file.log, '  INTERFACE_INV   = ' || l_inv_id);
  apps.fnd_file.put_line(apps.fnd_file.log, '  INTERFACE_LINE  = ' || l_line_id);
  apps.fnd_file.put_line(apps.fnd_file.log, '  WEB_REF         = ' || c_web_ref);
  apps.fnd_file.put_line(apps.fnd_file.log, '  INVOICE_NUM     = ' || upper(trim(c_invoice_num)));
  apps.fnd_file.put_line(apps.fnd_file.log, '  BATCH_NAME      = ' || l_batch_arg);
  apps.fnd_file.put_line(apps.fnd_file.log, 'Wait for request completion, then run 29 and 36 (read-only).');
end;
/
