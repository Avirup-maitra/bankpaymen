-- REVIEW ONLY. Run the complete file in a fresh SQL*Plus session after sign-off.
whenever oserror exit failure rollback
whenever sqlerror exit failure rollback
set define off
set serveroutput on
declare
 approved_edition constant varchar2(128) := null;
begin
 if nvl(sys_context('USERENV','DB_UNIQUE_NAME'),'?') <> 'CDBDEV'
    or nvl(sys_context('USERENV','CON_NAME'),'?') <> 'DEV'
    or nvl(sys_context('USERENV','SERVICE_NAME'),'?') <> 'dev'
    or nvl(sys_context('USERENV','SESSION_USER'),'?') <> 'APPS'
    or nvl(sys_context('USERENV','CURRENT_SCHEMA'),'?') <> 'APPS'
    or approved_edition is null
    or nvl(sys_context('USERENV','CURRENT_EDITION_NAME'),'?') <> approved_edition then
  raise_application_error(-20100,'Requires reviewed APPS deployment copy and approved DEV edition');
 end if;
end;
/
-- APPS. Dedicated session. Synthetic custom staging only. Sequence values are consumed.
declare
 b number; h number; l number; n number;
 ref varchar2(40):='QA-'||rawtohex(sys_guid());
begin
 savepoint dev_smoke;
 select count(*) into n from user_synonyms where table_owner='XXBNR' and db_link is null and
 ((synonym_name in ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S') and table_name=synonym_name)
 or (synonym_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG') and table_name=synonym_name||'#'));
 if n<>5 then raise_application_error(-20106,'Unexpected synonym targets'); end if;
 b:=xxbnr_web_inv_batch_s.nextval;
 h:=xxbnr_web_inv_hdr_s.nextval;
 l:=xxbnr_web_inv_line_s.nextval;
 insert into xxbnr_web_inv_hdr_stg
  (hdr_id,stg_batch_id,web_invoice_ref_id,chain_tip_hash,chain_verified_flag,sandbox_flag,
   created_by,org_id,vendor_id,vendor_site_id,invoice_num,invoice_type,invoice_date,gl_date,
   invoice_currency_code,header_amount,accts_pay_code_combination_id,payload_json)
 values(h,b,ref,rpad('0',64,'0'),'N','Y',-1,105,5872354,352204,ref,'STANDARD',
  date '2026-08-20',date '2026-08-20','INR',100,8271514,'{"test":"rollback"}');
 insert into xxbnr_web_inv_line_stg
  (line_id,hdr_id,line_number,line_type,line_amount,code_combination_id)
 values(l,h,1,'ITEM',100,8253705);
 update xxbnr_web_inv_line_stg set description='ROLLBACK ONLY' where line_id=l;
 update xxbnr_web_inv_hdr_stg set description='ROLLBACK ONLY' where hdr_id=h;
 select count(*) into n from xxbnr_web_inv_hdr_stg a join xxbnr_web_inv_line_stg d on d.hdr_id=a.hdr_id
 where a.hdr_id=h and d.line_id=l and a.stg_batch_id=b and a.web_invoice_ref_id=ref
  and a.header_amount=d.line_amount and a.header_amount=100 and a.sandbox_flag='Y'
  and a.chain_verified_flag='N' and a.description=d.description and d.description='ROLLBACK ONLY';
 if n<>1 then raise_application_error(-20107,'Test data mismatch'); end if;
 rollback to dev_smoke;
 select count(*) into n from (
   select hdr_id from xxbnr_web_inv_hdr_stg where hdr_id=h
   union all select hdr_id from xxbnr_web_inv_line_stg where line_id=l);
 if n<>0 then raise_application_error(-20108,'Unexpected rows after rollback'); end if;
 dbms_output.put_line('PASS: header and line verified. Zero test rows retained.');
exception when others then rollback to dev_smoke; raise;
end;
/
