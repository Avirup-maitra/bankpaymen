"""Offline contract and transaction tests for the APPS-only staging check."""
import re
import sqlite3
import unittest
from pathlib import Path

sql = (Path(__file__).resolve().parents[4]/'oracle-scripts/dev_invoice_workflow/50_dev_apps_stage_rollback.sql').read_text().lower()


class AppsRollback(unittest.TestCase):
    def test_scope(self):
        self.assertNotRegex(sql,r'\b(commit|delete|drop|truncate|nextval|submit_request|execute immediate)\b')
        self.assertEqual(set(re.findall(r'(?:insert into|update) ([a-z0-9_.]+)',sql)),
                         {'apps.xxbnr_web_inv_hdr_stg','apps.xxbnr_web_inv_line_stg'})
        self.assertEqual(sql.count('rollback to xxbnr_qa50_start;'),2)
        self.assertLess(sql.index('exclusive mode nowait'),sql.index('test_header(-502'))
        for guard in ('cdbdev','v_20261229_1141','user_triggers','user_source','current_schema','session_user'):
            self.assertLess(sql.index(guard),sql.index('test_header(-502'))

    def test_constraints(self):
        db=sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        db.executescript("""
          pragma foreign_keys=on;
          create table h(id primary key,ref unique,org,vendor,num,amount,unique(org,vendor,num));
          create table l(id primary key,hdr references h(id),amount);
          savepoint xxbnr_qa50_start;
          insert into h values(-502,'QA',105,5872354,'QA',100);
          insert into l values(-503,-502,100);
        """)
        self.assertEqual(db.execute('select count(*) from h join l on hdr=h.id and h.amount=l.amount').fetchone(),(1,))
        with self.assertRaisesRegex(sqlite3.IntegrityError,'UNIQUE'):
            db.execute("insert into h values(-504,'QA-2',105,5872354,'QA',100)")
        with self.assertRaisesRegex(sqlite3.IntegrityError,'FOREIGN KEY'):
            db.execute('insert into l values(-505,-599,100)')
        db.execute('rollback to xxbnr_qa50_start')
        self.assertEqual(db.execute('select (select count(*) from h)+(select count(*) from l)').fetchone(),(0,))


if __name__=='__main__':
    unittest.main()
