import sqlite3
import unittest
from pathlib import Path


class RequestContext(unittest.TestCase):
    def test_failed_request_survives_context_mismatch(self):
        root = Path(__file__).resolve().parents[4] / 'oracle-scripts/dev_invoice_workflow'
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx = dict(DB_UNIQUE_NAME='CDBDEV', CON_NAME='DEV', CON_ID='3', SESSION_USER='APPS')
        db.create_function('sys_context', 2, lambda _, key: ctx.get(key))
        db.create_function('to_number', 1, int)
        db.executescript("""
        attach ':memory:' as apps;
        create table apps.fnd_concurrent_requests as select 28309701 request_id,
        20003 program_application_id,1 concurrent_program_id,0 requested_by,
        50265 responsibility_id,200 responsibility_application_id,5 oracle_session_id,
        '7' oracle_process_id,10 actual_start_date,'C' phase_code,'E' status_code,
        'ORA-20001' completion_text;
        create table apps.fnd_concurrent_programs as select 20003 application_id,
        1 concurrent_program_id,'XXBNR_DEV_AP_CHECK' concurrent_program_name;
        create table gv$session(username,service_name,con_id,audsid,logon_time,inst_id,paddr);
        create table gv$process as select 1 inst_id,2 addr,'7' spid;
        """)
        def run(num=68):
            return db.execute(next(root.glob(f'{num}_*.sql')).read_text()).fetchone()
        self.assertEqual(run(67)[-3:], ('NO', 'YES', 'YES'))
        self.assertEqual(run()[4:8], ('NO', 'NO', 'YES', 0))
        db.execute("insert into gv$session values('APPS','other',3,5,9,1,2)")
        self.assertEqual(run()[-4:], (1, 'APPS', 'other', 'REVIEW CURRENT VALUES'))
        db.execute('update gv$session set logon_time=11')
        self.assertEqual(run()[-1], 'NO LIVE MATCH')
        db.execute('update gv$session set logon_time=9')
        db.execute('insert into gv$session select * from gv$session')
        self.assertEqual(run()[-4:], (2, None, None, 'AMBIGUOUS'))
        retry = (root / '69_dev_check_retry.sql').read_text()
        db.execute('update apps.fnd_concurrent_requests set request_id=99, requested_by=1361, responsibility_id=50272')
        db.execute('delete from gv$session')
        self.assertIsNone(db.execute(retry, {'check_request_id': 28309701}).fetchone())
        row = db.execute(retry, {'check_request_id': 99}).fetchone()
        self.assertEqual(row[4:10], ('YES', 'YES', 'YES', 'C', 'E', 'YES'))
        self.assertEqual(row[-1], 'NO LIVE MATCH')
        ctx['CON_ID'] = '3'
        db.executescript('''
          create table apps.fnd_responsibility_vl as select 200 application_id,
            50299 responsibility_id,'Corporate' responsibility_name;
          update apps.fnd_concurrent_requests set request_id=28310095,responsibility_id=50299;
          alter table gv$session add column program;
        ''')
        self.assertEqual(run(72)[5:], ('NO', None, None, None))
        db.execute("insert into gv$session values('APPS','hint',3,7,9,1,2,'FNDLIBR')")
        self.assertEqual(run(72)[5:], ('NO', 'hint', 0, 1))
        db.execute('update apps.fnd_concurrent_requests set responsibility_id=50272')
        db.execute("insert into gv$session values('APPS','candidate',3,5,9,1,2,'other')")
        self.assertEqual(run(72)[5:], ('YES', 'candidate', 1, 0))
        ctx['CON_NAME'] = 'PROD'
        self.assertIsNone(run(72))
        self.assertIsNone(db.execute(retry, {'check_request_id': 99}).fetchone())
        self.assertIsNone(run())
        self.assertIsNone(run(67))


if __name__ == '__main__':
    unittest.main()
