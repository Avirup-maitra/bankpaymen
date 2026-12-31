from pathlib import Path
import sqlite3
import unittest


class Activity(unittest.TestCase):
    def test_import_scope_and_bank_history(self):
        base = Path(__file__).resolve().parents[4] / 'oracle-scripts/dev_invoice_workflow'
        sql = (base/'79_dev_transfer_import_review.sql').read_text().replace('sysdate', '100')
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx = dict(DB_UNIQUE_NAME='CDBDEV', CON_NAME='DEV', SESSION_USER='APPS')
        db.create_function('sys_context', 2, lambda _, key: ctx[key])
        db.create_function('to_char', 2, lambda v, _: v)
        db.executescript("""
        attach ':memory:' as apps;
        create table apps.fnd_concurrent_programs(application_id,concurrent_program_id,
          concurrent_program_name,enabled_flag);
        insert into apps.fnd_concurrent_programs values
          (200,1,'APXIIMPT','Y'), (20003,2,'XXBNR_BANKFILE_COPY_PRG','Y');
        create table apps.fnd_concurrent_requests(program_application_id,concurrent_program_id,
          request_id,phase_code,status_code,hold_flag,requested_start_date,actual_start_date,
          actual_completion_date,argument1,argument2,argument3);
        insert into apps.fnd_concurrent_requests values
          (200,1,1,'P','Q','N',20,null,null,null,'WEB_INVOICE_PORTAL',null),
          (200,1,2,'P','Q','N',21,null,null,'105','WEB_INVOICE_PORTAL',null),
          (200,1,3,'P','Q','N',25,null,null,'105','WEB_INVOICE_PORTAL','55'),
          (200,1,4,'P','Q','N',25,null,null,'105','OTHER',null),
          (20003,2,5,'P','Q','Y',110,null,null,null,null,null),
          (20003,2,6,'C','C','N',90,91,92,null,null,null),
          (20003,2,7,'C','C','N',30,31,32,null,null,null);
        """)
        rows = db.execute(sql).fetchall()
        self.assertEqual(len(rows), 5)
        self.assertIn(('PORTAL - NO GROUP', 2, None, 2), [r[6:10] for r in rows])
        self.assertEqual(rows[-1][5:10], ('Y', 'BANK PROGRAM', 1, 5, 0))
        self.assertEqual(rows[-2][-1], 92)
        ctx['CON_NAME'] = 'PROD'
        self.assertEqual(db.execute(sql).fetchall(), [])


if __name__ == '__main__':
    unittest.main()
