import sqlite3
import unittest
from pathlib import Path


class AllReports(unittest.TestCase):
    def test_group_and_tester(self):
        sql = (Path(__file__).resolve().parents[4] /
               'oracle-scripts/dev_invoice_workflow/65_dev_all_reports_check.sql').read_text()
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
        create table user_objects as select 'XXBNR_DEV_AP_CHECK' object_name,'PROCEDURE' object_type,
          'VALID' status,'V_20261229_1141' edition_name;
        create table apps.fnd_concurrent_programs as select 20003 application_id,1 concurrent_program_id,
          20003 executable_application_id,2 executable_id,'XXBNR_DEV_AP_CHECK' concurrent_program_name,
          'Y' srs_flag,'N' enabled_flag;
        create table apps.fnd_executables as select 20003 application_id,2 executable_id,
          'XXBNR_DEV_AP_CHECK' executable_name,'I' execution_method_code,'XXBNR_DEV_AP_CHECK' execution_file_name;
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
        self.assertEqual(result()[0], 'CHECK SITES GRANT')
        db.execute('update apps.fnd_responsibility set request_group_id=3')
        self.assertEqual(result()[0], 'GROUP LINKED - DISABLED')
        db.execute("update apps.fnd_concurrent_programs set enabled_flag='Y'")
        self.assertEqual(result()[0], 'CHECK SITES REQUEST LIST')
        db.execute('update apps.fnd_responsibility set request_group_id=4')
        db.execute("insert into apps.fnd_request_group_units values(200,4,20003,'P',1)")
        self.assertEqual(result()[0], 'CHECK SITES REQUEST LIST')
        db.execute("update apps.fnd_concurrent_programs set enabled_flag='N'")
        self.assertEqual(result()[0], 'GROUP LINKED - DISABLED')
        db.execute("update apps.fnd_request_group_units set request_unit_type='A' where request_group_id=4")
        self.assertEqual(result()[0], 'REVIEW GROUP LINKS')
        db.execute("update apps.fnd_request_group_units set request_unit_type='P' where request_group_id=4")
        db.execute('update apps.fnd_user set end_date=1')
        self.assertEqual(result()[0], 'REVIEW TESTER')
        db.execute("insert into apps.fnd_request_group_units values(200,4,20003,'A',0)")
        self.assertEqual(result()[0], 'REVIEW GROUP LINKS')
        ctx['CON_NAME'] = 'PROD'
        self.assertIsNone(result())


if __name__ == '__main__':
    unittest.main()
