import sqlite3
import unittest
from pathlib import Path


class PilotDetails(unittest.TestCase):
    def test_trace_and_hold(self):
        sql = (Path(__file__).resolve().parents[4] /
               'oracle-scripts/dev_invoice_workflow/88_dev_import_detail.sql').read_text()
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx = dict(DB_UNIQUE_NAME='CDBDEV', CON_NAME='DEV', SERVICE_NAME='dev',
                   SESSION_USER='APPS', CURRENT_SCHEMA='APPS')
        db.create_function('sys_context', 2, lambda _, k: ctx[k])
        db.executescript("""
        attach ':memory:' as apps;
        create table dual(x); insert into dual values(1);
        create table apps.ap_invoices_interface(invoice_id,invoice_num,reference_key5,source,group_id,org_id,vendor_id,vendor_site_id);
        create table apps.ap_invoice_lines_interface(invoice_id,invoice_line_id,dist_code_combination_id,amount);
        create table apps.fnd_concurrent_requests(request_id,argument3,argument2,phase_code,status_code);
        create table apps.ap_invoices_all(invoice_id,invoice_num,reference_key5,source,org_id,vendor_id,vendor_site_id,
          batch_id,invoice_date,gl_date,invoice_currency_code,invoice_amount,terms_id,terms_date,payment_method_code,
          payment_status_flag,amount_paid,wfapproval_status,accts_pay_code_combination_id,attribute_category,attribute10,attribute11);
        create table apps.ap_batches_all(batch_id,batch_name);
        create table apps.ap_suppliers(vendor_id,segment1,vendor_name);
        create table apps.ap_supplier_sites_all(vendor_id,vendor_site_id,org_id,vendor_site_code);
        create table apps.gl_code_combinations(code_combination_id,segment1,segment2,segment3,segment4,segment5,segment6,segment7,segment8);
        create table apps.ap_invoice_lines_all(invoice_id,line_number,line_type_lookup_code,amount,accounting_date);
        create table apps.ap_invoice_distributions_all(invoice_id,invoice_line_number,invoice_distribution_id,amount,
          dist_code_combination_id,accounting_date,period_name,match_status_flag,posted_flag,attribute6,attribute7,attribute8);
        create table apps.ap_payment_schedules_all(invoice_id,gross_amount,amount_remaining,due_date);
        create table apps.ap_holds_all(invoice_id,hold_lookup_code,release_lookup_code);
        create table apps.ap_invoice_payments_all(invoice_id);
        """)
        def check(expected):
            row = db.execute(sql.replace('nvl(', 'ifnull(')).fetchone()
            self.assertEqual(row and row[0], expected)
        check('NO AP HEADER')
        db.executescript("""
        insert into apps.ap_invoices_interface values(3161576,'WEB-DEV-SAIL-28310104','INVREQ-20261231-7D51A963CB028FE4',
        'WEB_INVOICE_PORTAL','2707812',105,5872354,352204);
        insert into apps.ap_invoice_lines_interface values(3161576,12931790,8253705,100);
        insert into apps.fnd_concurrent_requests values(28312666,'2707812','WEB_INVOICE_PORTAL','C','C');
        insert into apps.ap_invoices_all(invoice_id,invoice_num,reference_key5,source,org_id,vendor_id,vendor_site_id,payment_status_flag)
        select 50,invoice_num,reference_key5,source,org_id,vendor_id,vendor_site_id,'N' from apps.ap_invoices_interface;
        """)
        check('STOP - CHECK PAYMENT OR HOLD')
        db.execute("insert into apps.ap_holds_all values(50,'BNR DEV NO PAY',null)")
        check('NO STORED DISTRIBUTION')
        db.execute("insert into apps.ap_invoice_lines_all values(50,1,'ITEM',100,null)")
        db.execute('insert into apps.ap_invoice_distributions_all(invoice_id,invoice_line_number,invoice_distribution_id) values(50,1,3)')
        check('MISSING PORTAL FIELDS')
        db.execute("update apps.ap_invoice_distributions_all set attribute6='0',attribute7='0',attribute8='0'")
        check('REVIEW SCHEDULE')
        db.execute('insert into apps.ap_payment_schedules_all values(50,100,100,null)')
        check('COMPARE WITH 87')
        db.execute("update apps.ap_invoices_all set reference_key5=null")
        check('REVIEW TRACE')
        ctx['CON_NAME']='PROD'
        check(None)


if __name__ == '__main__':
    unittest.main()
