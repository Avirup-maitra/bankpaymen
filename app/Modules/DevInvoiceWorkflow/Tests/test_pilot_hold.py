from pathlib import Path
import sqlite3
import unittest

root = Path(__file__).resolve().parents[4] / 'oracle-scripts/dev_invoice_workflow'


class PilotHold(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(':memory:')
        self.addCleanup(self.db.close)
        self.ctx = dict(SESSION_USER='APPS', CURRENT_SCHEMA='APPS', DB_UNIQUE_NAME='CDBDEV',
                        CON_NAME='DEV', SERVICE_NAME='dev')
        self.db.create_function('sys_context', 2, lambda _, key: self.ctx[key])
        self.db.executescript("""
        attach ':memory:' as apps;
        create table dual(x); insert into dual values(1);
        create table apps.ap_hold_codes(hold_lookup_code,hold_type,inactive_date,user_releaseable_flag);
        create table apps.ap_lookup_codes(lookup_type,lookup_code,displayed_field,enabled_flag,start_date_active,inactive_date);
        create table apps.fnd_concurrent_programs(concurrent_program_name);
        create table apps.ap_invoices_all(invoice_id,payment_status_flag,amount_paid,cancelled_date,
          org_id,vendor_id,vendor_site_id,invoice_num,reference_key5,source,invoice_currency_code,invoice_amount,invoice_date);
        create table apps.ap_holds_all(invoice_id,hold_lookup_code,release_lookup_code);
        create table apps.ap_invoice_payments_all(invoice_id);
        """)

    def result(self, number):
        sql = next(root.glob(f'{number}_*.sql')).read_text().replace('sysdate','10')
        row = self.db.execute(sql.replace('nvl(', 'ifnull(').replace("date '2026-", "'2026-")).fetchone()
        return row and row[0]

    def test_config(self):
        self.assertEqual(self.result(81), 'HOLD MISSING')
        self.db.execute("insert into apps.ap_hold_codes values('BNR DEV NO PAY','INVOICE HOLD REASON',null,'Y')")
        self.assertEqual(self.result(81), 'REVIEW HOLD SETUP')
        self.db.execute("insert into apps.ap_lookup_codes values('HOLD CODE','BNR DEV NO PAY','BNR DEV NO PAY','Y',1,null)")
        self.assertEqual(self.result(81), 'HOLD CONFIGURED')
        self.db.execute('update apps.ap_hold_codes set inactive_date=5')
        self.assertEqual(self.result(81), 'REVIEW HOLD SETUP')
        self.ctx['CON_NAME'] = 'PROD'
        self.assertIsNone(self.result(81))

    def test_evidence(self):
        self.assertEqual(self.result(82), 'NO AP INVOICE')
        self.db.execute("""insert into apps.ap_invoices_all values(1,'N',0,null,105,5872354,352204,
          'WEB-DEV-SAIL-28310104','INVREQ-20261231-7D51A963CB028FE4','WEB_INVOICE_PORTAL','INR',100,'2026-08-20')""")
        self.assertEqual(self.result(82), 'STOP - REVIEW HOLD')
        self.db.execute("insert into apps.ap_holds_all values(1,'BNR DEV NO PAY',null)")
        self.assertEqual(self.result(82), 'UNPAID WITH ACTIVE HOLD')
        self.db.execute("update apps.ap_holds_all set release_lookup_code='RELEASED'")
        self.assertEqual(self.result(82), 'STOP - REVIEW HOLD')
        self.db.execute('insert into apps.ap_invoice_payments_all values(1)')
        self.assertEqual(self.result(82), 'REVIEW HEADER OR PAYMENT')
        self.ctx['SERVICE_NAME'] = 'other'
        self.assertIsNone(self.result(82))

    def test_future_template(self):
        s = next(root.glob('46_*.sql')).read_text()
        self.assertIn('payments_isolated constant boolean := false', s)
        self.assertLess(s.index('-20028'), s.index('apps.ap_interface_groups_s.nextval'))
        self.assertIn('argument5   => c_hold_code', s)
        self.assertIn('argument6   => c_hold_reason', s)


if __name__ == '__main__':
    unittest.main()
