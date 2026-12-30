import re
import sqlite3
import unittest
from pathlib import Path

sql = (Path(__file__).resolve().parents[4]/'oracle-scripts/dev_invoice_workflow/51_dev_check_registration.sql').read_text()


class Registration(unittest.TestCase):
    def test_discover_tester(self):
        lookup = (Path(__file__).resolve().parents[4]/'oracle-scripts/dev_invoice_workflow/52_dev_find_tester.sql').read_text()
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx = dict(DB_UNIQUE_NAME='CDBDEV',CON_NAME='DEV',SERVICE_NAME='dev',SESSION_USER='APPS',CURRENT_SCHEMA='APPS')
        db.create_function('sys_context',2,lambda _,k:ctx.get(k))
        db.create_function('nvl',2,lambda a,b:b if a is None else a)
        db.create_function('trunc',1,lambda a:a)
        db.executescript("""
        attach ':memory:' as apps;
        create table dual(dummy); insert into dual values(1);
        create table apps.fnd_user(user_id,user_name,email_address,start_date,end_date);
        create table apps.fnd_user_resp_groups_direct(user_id,responsibility_application_id,responsibility_id,start_date,end_date);
        insert into apps.fnd_user values(0,'SYSADMIN',null,1,null),(10,'TEST','example@test',1,null),
          (11,'PAST',null,1,5),(12,'FUTURE',null,15,null);
        """)
        def run(value):
            return db.execute(lookup.replace("date '4712-12-31'","20").replace('sysdate','10'),dict(tester_name=value)).fetchone()
        self.assertEqual(run(None)[0],'ENTER EBS LOGIN')
        self.assertIsNone(run('missing')[-1])
        self.assertEqual(run('SYSADMIN')[0],'USE NAMED TESTER')
        self.assertEqual(run('past')[0],'USER END DATED')
        self.assertEqual(run('future')[0],'USER NOT YET ACTIVE')
        self.assertEqual(run('example@test')[-1],0)
        db.execute("insert into apps.fnd_user_resp_groups_direct values(10,200,50272,1,null)")
        self.assertEqual(run(' Example@Test ')[0],'VERIFY LOGIN THEN RUN 51')
        db.execute("update apps.fnd_user set email_address='example@test' where user_id=11")
        self.assertEqual(run('example@test')[1],2)
        ctx['CON_NAME']='OTHER'
        self.assertIsNone(run('test'))

    def test_lifecycle(self):
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx = dict(DB_UNIQUE_NAME='CDBDEV',CON_NAME='DEV',SERVICE_NAME='dev',SESSION_USER='APPS',CURRENT_SCHEMA='APPS')
        db.create_function('sys_context',2,lambda _,k:ctx.get(k))
        db.create_function('nvl',2,lambda a,b:b if a is None else a)
        db.create_function('trunc',1,lambda a:a)
        db.executescript("""
        attach ':memory:' as apps;
        create table dual(dummy); insert into dual values(1);
        create table apps.fnd_user(user_id,user_name,start_date,end_date);
        create table apps.fnd_responsibility_vl(application_id,responsibility_id,responsibility_name,request_group_id,group_application_id,start_date,end_date);
        create table apps.fnd_request_groups(application_id,request_group_id,request_group_name);
        create table apps.fnd_application_vl(application_id,application_name);
        create table apps.fnd_user_resp_groups_direct(user_id,responsibility_application_id,responsibility_id,start_date,end_date);
        create table all_objects(object_name,object_type,status);
        create view user_objects as select * from all_objects;
        create table apps.fnd_executables(executable_name,execution_file_name,application_id,executable_id);
        create table apps.fnd_concurrent_programs(concurrent_program_name,enabled_flag,application_id,concurrent_program_id,executable_application_id,executable_id);
        create table apps.fnd_request_group_units(unit_application_id,request_unit_id,request_unit_type,application_id,request_group_id);
        insert into apps.fnd_user values(15,'TESTER',1,null);
        insert into apps.fnd_responsibility_vl values(200,50272,'Sites',31,200,1,null);
        insert into apps.fnd_request_groups values(200,31,'Sites Group');
        insert into apps.fnd_application_vl values(200,'Payables');
        """)
        def run(name='tester'):
            return db.execute(sql.replace('sysdate','10').replace("date '4712-12-31'","20"),{"tester_name": name}).fetchone()
        self.assertIn('named',run('SYSADMIN')[0])
        self.assertIn('effective',run()[0])
        db.execute('insert into apps.fnd_user_resp_groups_direct values(15,200,50272,1,null)')
        self.assertIn('Fresh',run()[0])
        db.execute("insert into all_objects values('XXBNR_DEV_AP_CHECK','PROCEDURE','VALID')")
        self.assertIn('Register',run()[0])
        db.execute("insert into apps.fnd_executables values('XXBNR_DEV_AP_CHECK','XXBNR_DEV_AP_CHECK',99,1)")
        db.execute("insert into apps.fnd_concurrent_programs values('XXBNR_DEV_AP_CHECK','Y',99,2,99,1)")
        self.assertIn('Review',run()[0])
        db.execute("insert into apps.fnd_request_group_units values(99,2,'P',200,31)")
        self.assertIn('Confirm',run()[0])
        ctx['CON_NAME']='OTHER'
        self.assertIsNone(run())


if __name__=='__main__':
    unittest.main()
