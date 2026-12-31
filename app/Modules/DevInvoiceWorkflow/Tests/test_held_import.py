import sqlite3
import hashlib
import re
import unittest
import sys
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parent))
import test_pilot_hold as hold
root = hold.root

def sql(n):
    return next(root.glob(f'{n}_*.sql')).read_text()

class HeldImport(unittest.TestCase):
    def test_source(self):
        installer=sql(84)
        self.assertIn(sql(77).split('with expected as (')[1].split('), stripped as')[0], installer)
        ddl=installer.split("execute immediate 'create or replace ")[1].split(";';\n")[0]+';'
        ddl=ddl.replace("''","'")
        lines=[s.strip() for s in ddl.splitlines() if s.strip() and not s.strip().startswith('--')]
        lines[0]=lines[0].replace('procedure ','PROCEDURE ',1)
        self.assertEqual([hashlib.sha256(s.encode()).hexdigest().upper() for s in lines],
                         re.findall("'([A-F0-9]{64})' digest", sql(85)))
        self.assertEqual(re.findall('insert into (\\w+\\.\\w+)',ddl.lower()),
          ['apps.ap_invoices_interface','apps.ap_invoice_lines_interface'])
        for arg,value in [(5,'c_hold_code'),(6,'c_hold_reason'),(8,"'N'"),(15,"'N'")]:
            self.assertRegex(ddl,fr'argument{arg}\s*=> {value},')
        for guard in ['ebs_DEV','dbms_lock.request','-20028','-20029','approved_day','-20012']:
            self.assertLess(ddl.index(guard),ddl.index('insert into'))

    def test_registration(self):
        sql=next(root.glob('86_*.sql')).read_text()
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx = dict(DB_UNIQUE_NAME='CDBDEV', CON_NAME='DEV', SERVICE_NAME='dev',
                   SESSION_USER='APPS', CURRENT_SCHEMA='APPS', CURRENT_EDITION_NAME='V_20261229_1141')
        db.create_function('sys_context', 2, lambda _, k: ctx[k])
        db.create_function('trunc', 1, lambda x: x)
        db.create_function('chr', 1, chr)
        db.executescript("""
        attach ':memory:' as apps;
        create table dual(x); insert into dual values(1);
        create table user_objects as select 'XXBNR_DEV_AP_PROOF' object_name,'PROCEDURE' object_type,
          'VALID' status,'V_20261229_1141' edition_name;
        create table apps.fnd_concurrent_programs as select 20003 application_id,1 concurrent_program_id,
          20003 executable_application_id,2 executable_id,'XXBNR_DEV_AP_PROOF' concurrent_program_name,
          'Y' srs_flag,'N' enabled_flag;
        create table apps.fnd_executables as select 20003 application_id,2 executable_id,
          'XXBNR_DEV_AP_PROOF' executable_name,'I' execution_method_code,'XXBNR_DEV_AP_PROOF' execution_file_name;
        create table apps.fnd_request_groups as select 200 application_id,3 request_group_id,'All Reports' request_group_name;
        insert into apps.fnd_request_groups values(200,4,'REPORT USER6');
        create table apps.fnd_request_group_units as select 200 application_id,3 request_group_id,
          20003 unit_application_id,'P' request_unit_type,1 request_unit_id;
        create table apps.fnd_responsibility as select 200 application_id,50272 responsibility_id,
          200 group_application_id,4 request_group_id,1 start_date,3 end_date;
        create table apps.fnd_user as select 1361 user_id,'B&R-USER6A' user_name,1 start_date,3 end_date;
        create table apps.fnd_user_resp_groups_direct as select 1361 user_id,200 responsibility_application_id,
          50272 responsibility_id,1 start_date,3 end_date;
        """)
        query = sql.replace('sysdate', '2').replace("date '4712-12-31'", '9').replace('nvl(', 'ifnull(')
        def result():
            return db.execute(query).fetchone()
        db.create_function('to_char',2,lambda x,f:'2026-12-31')
        db.execute("create table apps.fnd_concurrent_requests(program_application_id,concurrent_program_id,requested_by,responsibility_id,argument2,argument4,phase_code)")
        self.assertEqual(result()[0],'REVIEW GROUP LINKS')
        db.execute('update apps.fnd_request_group_units set request_group_id=4')
        self.assertEqual(result()[0],'GROUP LINKED - DISABLED')
        db.execute("update apps.fnd_concurrent_programs set enabled_flag='Y'")
        self.assertEqual(result()[0],'REGISTRATION OK')
        db.execute("insert into apps.fnd_concurrent_requests values(20003,1,1361,50272,null,null,'C')")
        self.assertEqual(result()[0],'STOP - REVIEW REQUESTS')

    def test_status(self):
        hold.PilotHold.setUp(self)
        db=self.db
        db.create_function('regexp_like',2,lambda x,r:bool(re.match(r,x)))
        db.executescript("""
        alter table apps.fnd_concurrent_programs add application_id;
        alter table apps.fnd_concurrent_programs add concurrent_program_id;
        insert into apps.fnd_concurrent_programs values('APXIIMPT',200,12);
        create table apps.fnd_concurrent_requests(request_id,phase_code,status_code,requested_by,
          responsibility_id,responsibility_application_id,program_application_id,concurrent_program_id,
          argument1,argument2,argument3,argument4,argument5,argument6,argument8,argument15);
        create table apps.ap_invoices_interface(invoice_id,status,invoice_num,reference_key5,source,group_id,
          org_id,vendor_id,vendor_site_id,invoice_amount,invoice_currency_code);
        create table apps.ap_invoice_lines_interface(invoice_id,invoice_line_id);
        create table apps.ap_interface_rejections(parent_table,parent_id,reject_lookup_code);
        alter table apps.ap_invoices_all add batch_id;
        alter table apps.ap_invoices_all add gl_date;
        alter table apps.ap_invoices_all add terms_id;
        alter table apps.ap_invoices_all add accts_pay_code_combination_id;
        alter table apps.ap_invoices_all add attribute15;
        alter table apps.ap_invoices_all add invoice_type_lookup_code;
        create table apps.ap_batches_all(batch_id,batch_name);
        create table apps.ap_invoice_lines_all(invoice_id,line_number,line_type_lookup_code,amount);
        create table apps.ap_invoice_distributions_all(invoice_id,invoice_line_number,line_type_lookup_code,amount,
          dist_code_combination_id,accounting_date);
        """)
        def check(expected):
            self.assertEqual(hold.PilotHold.result(self,87),expected)
        check('NO IMPORT REQUEST - CHECK PROOF LOG')
        db.execute("""insert into apps.fnd_concurrent_requests values(3,'P','Q',1361,50272,200,200,12,
          '105','WEB_INVOICE_PORTAL','7','TEST-SAIL-28310104','BNR DEV NO PAY',
          'DEV synthetic invoice - exclude from payment','N','N')""")
        check('PENDING')
        db.executescript("""
        update apps.fnd_concurrent_requests set phase_code='C',status_code='C';
        insert into apps.ap_invoices_interface values(11,'PROCESSED','WEB-DEV-SAIL-28310104',
          'INVREQ-20261231-7D51A963CB028FE4','WEB_INVOICE_PORTAL','7',105,5872354,352204,100,'INR');
        insert into apps.ap_invoice_lines_interface values(11,16);
        """)
        check('REVIEW REQUEST AND ROWS')
        db.execute("insert into apps.ap_interface_rejections values('AP_INVOICE_LINES_INTERFACE',16,'X')")
        check('REJECTED - REVIEW IMPORT REPORT')
        db.executescript("""
        delete from apps.ap_interface_rejections;
        insert into apps.ap_invoices_all values(60,'N',0,null,105,5872354,352204,'WEB-DEV-SAIL-28310104',
          'INVREQ-20261231-7D51A963CB028FE4','WEB_INVOICE_PORTAL','INR',100,'2026-08-20',
          55,'2026-08-20',10000,8271514,null,'STANDARD');
        insert into apps.ap_batches_all values(55,'TEST-SAIL-28310104');
        insert into apps.ap_invoice_lines_all values(60,1,'ITEM',100);
        insert into apps.ap_invoice_distributions_all values(60,1,'ITEM',100,8253705,'2026-08-20');
        """)
        check('STOP - PAYMENT OR HOLD')
        db.execute("insert into apps.ap_holds_all values(60,'BNR DEV NO PAY',null)")
        check('HELD IMPORT VERIFIED')
        for stmt,expected in [
          ('insert into apps.ap_invoice_payments_all values(60)','STOP - PAYMENT OR HOLD'),
          ('update apps.ap_invoices_all set reference_key5=null','STOP - CHECK AP HEADER'),
          ('update apps.ap_invoice_distributions_all set amount=99','REVIEW REQUEST AND ROWS'),
          ('update apps.fnd_concurrent_requests set argument5=null','STOP - CHECK REQUEST ARGUMENTS'),
          ('insert into apps.ap_invoices_interface select * from apps.ap_invoices_interface','STOP - MULTIPLE MATCHES')]:
            db.execute('savepoint scenario')
            db.execute(stmt)
            check(expected)
            db.execute('rollback to scenario')
        self.ctx['CON_NAME']='PROD'
        check(None)

if __name__=='__main__':
    unittest.main()
