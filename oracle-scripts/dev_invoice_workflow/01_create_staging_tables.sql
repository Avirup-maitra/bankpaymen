-- Included by the owner installer. Block accidental standalone APPS creation.
whenever sqlerror exit failure rollback
declare
 n number;
begin
 if nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?')<>'CDBDEV'
    or nvl(sys_context('USERENV','CON_NAME'),'?')<>'DEV'
    or nvl(sys_context('USERENV','SERVICE_NAME'),'?')<>'dev'
    or nvl(sys_context('USERENV','SESSION_USER'),'?') in ('APPS','APPLSYS','AP','GL','SYSTEM','SYS')
    or sys_context('USERENV','CURRENT_SCHEMA')<>sys_context('USERENV','SESSION_USER') then
   raise_application_error(-20111,'Custom owner in DEV required. Never run 01 as APPS.');
 end if;
 select count(*) into n from all_objects where owner='APPS' and object_name in
   ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S','XXBNR_WEB_INV_BATCH_S');
 if n<>0 then raise_application_error(-20112,'APPS namespace conflict. Review 48.'); end if;
end;
/
-- REVIEW ONLY. Register custom schema/synonyms and editioning with the R12.2 DBA.
-- The gateway supplies one org per sealed batch, one currency per invoice.
create sequence xxbnr_web_inv_batch_s nocycle;
create sequence xxbnr_web_inv_hdr_s nocycle;
create sequence xxbnr_web_inv_line_s nocycle;
create table xxbnr_web_inv_hdr_stg (
 hdr_id number default xxbnr_web_inv_hdr_s.nextval primary key,
 stg_batch_id number not null, web_invoice_ref_id varchar2(40) not null unique,
 interface_status varchar2(25) default 'PENDING' not null
 check(interface_status in ('PENDING','VALIDATING','PUSHED_TO_EBS_INTF','IMPORTED','REJECTED_EBS','ERROR')),
 chain_tip_hash varchar2(64) not null, chain_verified_flag char(1) default 'N' not null check(chain_verified_flag in ('Y','N')),
 sandbox_flag char(1) default 'Y' not null check(sandbox_flag in ('Y','N')),
 group_id number, interface_invoice_id number unique, ebs_invoice_id number, ebs_request_id number,
 error_message varchar2(4000), retry_count number default 0 not null,
 created_by number not null, creation_date date default sysdate not null, last_updated_date date default sysdate not null,
 org_id number not null, vendor_id number not null, vendor_site_id number not null,
 invoice_num varchar2(50) not null, invoice_type varchar2(25) not null,
 invoice_date date not null, gl_date date not null, invoice_currency_code varchar2(3) not null,
 exchange_rate number, rate_type varchar2(30), rate_date date, header_amount number(18,2) not null,
 accts_pay_code_combination_id number not null,
 terms_id number, terms_name varchar2(50), pay_group varchar2(25), payment_method varchar2(30),
 description varchar2(240), po_number varchar2(30), payload_json clob not null check(payload_json is json),
 constraint xxbnr_web_inv_supplier_uk unique(org_id,vendor_id,invoice_num)
);
create index xxbnr_web_inv_batch_ix on xxbnr_web_inv_hdr_stg(stg_batch_id,interface_status);
create index xxbnr_web_inv_group_ix on xxbnr_web_inv_hdr_stg(group_id,org_id);
-- Control columns live once on the header. Lines inherit them through hdr_id.
create table xxbnr_web_inv_line_stg (
 line_id number default xxbnr_web_inv_line_s.nextval primary key,
 hdr_id number not null references xxbnr_web_inv_hdr_stg(hdr_id),
 line_number number not null, line_type varchar2(25) not null,
 description varchar2(240), quantity number, unit_price number, line_amount number(18,2) not null,
 code_combination_id number not null, po_number varchar2(30), po_line_number number,
 po_shipment_number number, receipt_number varchar2(30), tax_classification_code varchar2(50),
 interface_line_id number unique, constraint xxbnr_web_inv_line_uk unique(hdr_id,line_number)
);
