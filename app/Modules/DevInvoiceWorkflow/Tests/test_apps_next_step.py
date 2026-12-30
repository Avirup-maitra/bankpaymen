import sqlite3
import unittest
from pathlib import Path


class AppsNextStep(unittest.TestCase):
    def test_actions(self):
        sql = (Path(__file__).resolve().parents[4]/'oracle-scripts/dev_invoice_workflow/40_dev_apps_next_step.sql').read_text()
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx = dict(DB_UNIQUE_NAME='CDBDEV', CON_NAME='DEV', SERVICE_NAME='dev', SESSION_USER='APPS')
        db.create_function('sys_context',2,lambda _,k:ctx.get(k))
        db.create_function('trunc',1,lambda x:x)
        db.executescript("""
          attach ':memory:' as apps;
          create table dual(n); insert into dual values(1);
          create table apps.ap_lookup_codes(lookup_type,lookup_code,enabled_flag,start_date_active,inactive_date);
          create table apps.fnd_concurrent_programs(application_id,concurrent_program_id,concurrent_program_name,enabled_flag);
          create table apps.fnd_responsibility(application_id,responsibility_id,group_application_id,request_group_id,start_date,end_date);
          create table apps.fnd_request_group_units(application_id,request_group_id,unit_application_id,request_unit_type,request_unit_id);
          create table apps.hr_operating_units(organization_id,set_of_books_id);
          create table all_objects(owner,status,object_name,object_type);
          create table all_synonyms(owner,synonym_name);
          insert into apps.fnd_concurrent_programs values(200,84,'APXIIMPT','Y');
          insert into apps.fnd_responsibility values(200,50272,201,17,1,null);
          insert into apps.hr_operating_units values(105,1001);
        """)
        def run():
            return db.execute(sql.replace('sysdate','10')).fetchone()
        self.assertIn('SOURCE',run()[0])
        db.execute("insert into apps.ap_lookup_codes values('SOURCE','WEB_INVOICE_PORTAL','Y',1,null)")
        self.assertIn('request group',run()[0])
        db.execute("insert into apps.fnd_request_group_units values(201,17,200,'P',84)")
        self.assertIn('38 A',run()[0])
        db.execute("update apps.fnd_request_group_units set request_unit_id=85")
        self.assertIn('request group',run()[0])
        db.execute("update apps.fnd_request_group_units set request_unit_type='A'")
        self.assertIn('38 A',run()[0])
        ctx['SESSION_USER']='OTHER'
        self.assertIsNone(run())
        ctx.update(SESSION_USER='APPS', CON_NAME='OTHER')
        self.assertIsNone(run())


if __name__=='__main__':
    unittest.main()
