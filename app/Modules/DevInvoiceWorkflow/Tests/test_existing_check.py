"""Exercise the registration decisions offline. Oracle compilation remains a DEV check."""
import hashlib
import re
import sqlite3
import unittest
from pathlib import Path

base = Path(__file__).resolve().parents[4]/'oracle-scripts/dev_invoice_workflow'
sql = next(base.glob('57*sql')).read_text()


class ExistingCheck(unittest.TestCase):
    def test_normalized_local_comparison(self):
        compare = next(base.glob('58*sql')).read_text()
        db=sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx=dict(DB_UNIQUE_NAME='CDBDEV',CON_NAME='DEV',SERVICE_NAME='dev',SESSION_USER='APPS',CURRENT_SCHEMA='APPS')
        db.create_function('sys_context',2,lambda _,k:ctx.get(k))
        db.create_function('chr',1,chr)
        db.create_function('regexp_replace',6,lambda t,p,r,*_:re.sub(p.replace('[[:space:]]',r'\s'),r,t,flags=re.I))
        db.create_function('as_raw',2,lambda t,_:t.encode())
        db.create_function('standard_hash',2,lambda b,_:hashlib.sha256(b).digest())
        compare=compare.replace('utl_i18n.string_to_raw','as_raw').replace('rawtohex','hex').replace(
            'where txt is not null', "where txt<>''")
        db.executescript("""
          create table dual(dummy); insert into dual values(1);
          create table user_objects(object_name,object_type,status);
          insert into user_objects values('XXBNR_DEV_AP_CHECK','PROCEDURE','VALID');
          create table user_source(line,text,name default 'XXBNR_DEV_AP_CHECK',type default 'PROCEDURE');
        """)
        def result():
            return db.execute(compare).fetchone()
        self.assertIn('STOP',result()[0])
        body=next(base.glob('54*sql')).read_text().split('create ',1)[1].split('\n/',1)[0]
        edited=body.replace('procedure XXBNR_DEV_AP_CHECK(', 'PROCEDURE apps.xxbnr_dev_ap_check (')
        lines=['-- formatting','']+['  '+x.strip()+'\r\n' for x in edited.splitlines() if x.strip()]
        db.executemany('insert into user_source(line,text) values(?,?)',enumerate(lines,1))
        self.assertEqual(result()[0:4],('MATCH - normalized lines',116,116,0))
        db.execute("update user_source set text=replace(text,'1361','1362')")
        self.assertEqual(result()[3:5],(1,72))
        previous=body.replace('and u.user_id=1361','and u.user_id>0')
        previous=previous[:previous.index('    join apps.fnd_executables e')]+'    where p.concurrent_program_name'+previous.split('      and p.concurrent_program_name',1)[1]
        db.execute('delete from user_source')
        db.executemany('insert into user_source(line,text) values(?,?)', enumerate(previous.splitlines(),1))
        self.assertEqual(result()[1:6],(116,112,72,72,26))
        prior=next(base.glob('59*sql')).read_text()
        update=next(base.glob('60*sql')).read_text()
        self.assertIn(prior[prior.index('with expected'):prior.index('select case when expected_lines')],update)
        self.assertIn('approved_change constant varchar2(40) := null;',update)
        self.assertEqual(update.split("execute immediate q'~create or replace ")[1].split("~';")[0],body)
        compare=prior.replace('utl_i18n.string_to_raw','as_raw').replace('rawtohex','hex').replace(
            'where txt is not null', "where txt<>''")
        ctx['CURRENT_EDITION_NAME']='V_20261229_1141'
        db.executescript("""
          alter table user_objects add column edition_name;
          update user_objects set edition_name='V_20261229_1141';
          attach ':memory:' as apps;
          create table apps.fnd_executables(executable_name);
          create table apps.fnd_concurrent_programs(concurrent_program_name);
        """)
        self.assertEqual(result()[0],'PRIOR MATCH - DBA REVIEW 60')
        db.execute("insert into apps.fnd_executables values('XXBNR_DEV_AP_CHECK')")
        self.assertIn('STOP',result()[0])
        db.execute('delete from apps.fnd_executables')
        db.execute("update user_source set text=replace(text,'50272','50273')")
        self.assertIn('STOP',result()[0])
        ctx['CON_NAME']='OTHER'
        self.assertIsNone(result())

    def test_source_and_decisions(self):
        body = next(base.glob('54*sql')).read_text().split('create ',1)[1].split('\n/',1)[0]
        lines = re.sub('^procedure ', 'PROCEDURE ', body).splitlines()
        def sha(text):
            return hashlib.sha256(text.encode()).hexdigest().upper()
        hashes = [sha('>'+s.rstrip()) for s in lines]
        self.assertEqual(re.findall("'([A-F0-9]{64})' digest",sql), [
            sha(''.join(hashes[i:i+32])) for i in range(0,len(lines),32)])
        db=sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        ctx=dict(DB_UNIQUE_NAME='CDBDEV',CON_NAME='DEV',SERVICE_NAME='dev',SESSION_USER='APPS',CURRENT_SCHEMA='APPS')
        db.create_function('sys_context',2,lambda _,key:ctx.get(key))
        db.executescript("""
        attach ':memory:' as apps;
        create table dual(x); insert into dual values(1);
        create table all_objects(owner,object_type,status,edition_name,last_ddl_time,object_name);
        create table user_errors(name,type,attribute);
        create table apps.fnd_executables(executable_name);
        create table apps.fnd_concurrent_programs(concurrent_program_name);
        create table chunks(chunk_no,n,digest);
        """)
        query=sql[:sql.index('source_lines as (')]+sql[sql.index('expected as ('):]
        def action():
            return db.execute(query).fetchone()[0]
        self.assertIn('login',action())
        db.execute("insert into all_objects values('APPS','PROCEDURE','INVALID','DEV',1,'XXBNR_DEV_AP_CHECK')")
        self.assertIn('47 B',action())
        db.execute("update all_objects set status='VALID'")
        self.assertIn('compare',action())
        for i in range(0,len(lines),32):
            block=hashes[i:i+32]
            db.execute('insert into chunks values(?,?,?)',(i//32,len(block),sha(''.join(block))))
        self.assertIn('register CHECK',action())
        db.execute("insert into apps.fnd_executables values('XXBNR_DEV_AP_CHECK')")
        self.assertIn('existing executable',action())
        db.execute("insert into apps.fnd_concurrent_programs values('XXBNR_DEV_AP_CHECK')")
        self.assertIn('inspect registration',action())
        db.execute("insert into all_objects values('OTHER','PROCEDURE','VALID','DEV',1,'XXBNR_DEV_AP_CHECK')")
        self.assertIn('collision',action())
        ctx['CON_NAME']='OTHER'
        self.assertIsNone(db.execute(query).fetchone())


if __name__=='__main__':
    unittest.main()
