from pathlib import Path
import hashlib
import re
import sqlite3
import unittest

root = Path(__file__).resolve().parents[4] / 'oracle-scripts/dev_invoice_workflow'


class Pilot(unittest.TestCase):
    def test_proof(self):
        install, runtime = next(root.glob('46_*.sql')).read_text().split('create procedure')
        self.assertIn("'SERVICE_NAME'),'?') <> 'dev'", install)
        self.assertIn('approved_edition constant varchar2(128) := null', install)
        guards = runtime.split('insert into apps.ap_invoices_interface')[0]
        for token in ("'SERVICE_NAME'),'?') <> 'ebs_DEV'", 'c_ebs_user_id <> 1361',
                      'c_resp_id <> 50272', 'payments_isolated constant boolean := false',
                      'ap_owner_approved constant varchar2(32) := null', 'Existing interface group',
                      'p.application_id=20003', 'fnd_user_resp_groups_direct'):
            self.assertIn(token, guards)
        self.assertIn("argument15  => 'N'", runtime)

    def test_disabled_build(self):
        install = (root / '76_dev_proof_disabled.sql').read_text()
        verify = (root / '77_verify_disabled_proof.sql').read_text()
        self.assertEqual(install.count('execute immediate'), 1)
        literal = re.search(r"execute immediate '((?:''|[^'])*)';", install)
        body = literal.group(1).replace("''", "'")
        self.assertTrue(body.startswith('create procedure XXBNR_DEV_AP_PROOF('))
        outside = install[:literal.start()] + install[literal.end():]
        self.assertNotRegex(outside.lower(), r'\b(insert|delete|update|submit_request)\b')
        self.assertIn('proof_objects=0 and proof_exes=0 and proof_programs=0', outside)
        before, after = body.split("  raise_application_error(-20027,")
        self.assertTrue(before.endswith("  end if;\n"))
        self.assertIn("payments_isolated constant boolean := false", before)
        self.assertIn("approved_day constant date := null", before)
        self.assertIn("ap_owner_approved constant varchar2(32) := null", before)
        self.assertNotRegex(before.lower(), r'\b(insert|submit_request|nextval|commit)\b')
        self.assertIn('insert into apps.ap_invoices_interface', after)
        self.assertIn('apps.fnd_request.submit_request', after)
        lines = body.replace('create procedure ', 'PROCEDURE ', 1).splitlines()
        hashes = [hashlib.sha256(x.strip().encode()).hexdigest().upper()
                  for x in lines if x.strip() and not x.strip().startswith('--')]
        self.assertEqual(len(hashes), 223)
        self.assertEqual(hashes, re.findall("'([A-F0-9]{64})' digest", verify))

    def test_read_only(self):
        sql = next(root.glob('75_*.sql')).read_text().replace('sysdate', '1')
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx = dict(SESSION_USER='APPS', CURRENT_SCHEMA='APPS', DB_UNIQUE_NAME='CDBDEV',
                   CON_NAME='DEV', SERVICE_NAME='dev', CURRENT_EDITION_NAME='V_20261229_1141')
        db.create_function('sys_context', 2, lambda _, key: ctx[key])
        db.create_function('to_char', 2, lambda *_: '2026-12-31')
        db.executescript("""
        attach ':memory:' as apps;
        create table dual(x); insert into dual values(1);
        create table apps.fnd_concurrent_requests as select 28310104 request_id,1361 requested_by,
          50272 responsibility_id,200 responsibility_application_id,20003 program_application_id,
          1 concurrent_program_id,'C' phase_code,'C' status_code,1 actual_completion_date;
        create table apps.fnd_concurrent_programs as select 20003 application_id,
          1 concurrent_program_id,'XXBNR_DEV_AP_CHECK' concurrent_program_name;
        create table apps.ap_invoices_all(vendor_id,invoice_num,reference_key5);
        create table apps.ap_invoices_interface(vendor_id,invoice_num,reference_key5);
        create table apps.ap_batches_all(batch_name);
        create table all_objects(object_name);
        create table apps.fnd_executables(executable_name);
        create table all_tab_privs(table_schema,table_name,privilege,grantee);
        create table all_tab_columns(owner,table_name,column_name,data_length);
        insert into all_tab_columns values('AP','AP_INVOICES_INTERFACE','REFERENCE_KEY5',150),
          ('AP','AP_INVOICES_ALL','REFERENCE_KEY5',150);
        """)
        def result():
            return db.execute(sql).fetchone()
        self.assertEqual(result()[0], 'REVIEW PREREQUISITES')
        db.execute("insert into all_tab_privs values('SYS','DBMS_LOCK','EXECUTE','APPS')")
        self.assertEqual(result()[0], 'READY FOR REVIEW')
        self.assertEqual(len(result()[-1]), 32)
        activity = (root / '78_dev_pilot_activity.sql').read_text()
        db.create_function('regexp_like', 3, lambda t, pat, _: bool(re.search(pat, t, re.I)))
        db.executescript('''
          alter table apps.fnd_executables add column execution_file_name;
          alter table apps.fnd_concurrent_requests add column requested_start_date;
          create view apps.fnd_concurrent_programs_vl as select *,
          'Bank transfer' user_concurrent_program_name from fnd_concurrent_programs;
        ''')
        self.assertEqual(db.execute(activity).fetchone()[0], 'KEEP DISABLED')
        self.assertIsNone(db.execute(activity).fetchone()[6])
        db.execute("update apps.fnd_concurrent_requests set phase_code='P'")
        self.assertEqual(db.execute(activity).fetchone()[9], 1)
        db.execute("update apps.fnd_concurrent_requests set phase_code='C'")
        db.execute("insert into all_objects values('XXBNR_DEV_AP_PROOF')")
        self.assertEqual(result()[0], 'REVIEW EXISTING PROOF')
        db.execute("insert into apps.ap_invoices_interface values(null,null,?)", (result()[-1],))
        self.assertEqual(result()[0], 'STOP - DUPLICATE')
        self.assertEqual(db.execute(activity).fetchone()[0], 'REVIEW PILOT RECORDS')
        db.execute("update apps.fnd_concurrent_requests set status_code='E'")
        self.assertEqual(result()[0], 'REVIEW CHECK')
        ctx['CON_NAME'] = 'PROD'
        self.assertIsNone(result())
        self.assertIsNone(db.execute(activity).fetchone())


if __name__ == '__main__':
    unittest.main()
