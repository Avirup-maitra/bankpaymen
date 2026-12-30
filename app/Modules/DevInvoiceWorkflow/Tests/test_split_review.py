"""Read-only SQLite fixtures for the split-owner Oracle review scripts."""
from pathlib import Path
import re
import sqlite3
import unittest

root = Path(__file__).resolve().parents[4]/'oracle-scripts/dev_invoice_workflow'


def script(pattern):
    return next(root.glob(pattern)).read_text()


class SplitReview(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(':memory:')
        self.addCleanup(self.db.close)
        self.context = dict(DB_UNIQUE_NAME='CDBDEV', CON_NAME='DEV', SERVICE_NAME='dev')
        self.db.create_function('sys_context', 2, lambda _, k: self.context.get(k))
        self.db.create_function('nvl', 2, lambda x,y: x if x is not None else y)
        self.db.create_function('regexp_like', 3, lambda s,p,_: s is not None and bool(re.search(p.replace('[[:space:]]',r'\s'),s,re.I)))
        self.db.create_function('regexp_substr', 5, lambda s,p,*_: re.search(p,s,re.I).group())
        self.db.executescript("""
          create table dual(x); insert into dual values(1);
          create table all_objects(owner,object_name,object_type,status);
          create table all_synonyms(owner,synonym_name,table_owner,table_name,db_link);
          create table all_source(owner,name,type,text);
          create table all_tab_columns(owner,table_name,column_name);
        """)
        for name in ['BATCH_S','HDR_S','LINE_S','HDR_STG','LINE_STG']:
            key = 'XXBNR_WEB_INV_'+name
            self.db.execute("insert into all_objects values ('XXBNR',?,?,'VALID')",
                            (key,'TABLE' if key.endswith('_STG') else 'SEQUENCE'))
            self.db.execute("insert into all_synonyms values ('APPS',?,'XXBNR',?,null)",(key,key))
            if key.endswith('_STG'):
                self.db.execute("insert into all_tab_columns values ('XXBNR',?,?)",(key,name.split('_')[0]+'_ID'))
        for kind in ('PACKAGE','PACKAGE BODY'):
            self.db.execute("insert into all_objects values ('APPS','XXBNR_WEB_INV_IFACE_PKG',?,'VALID')",(kind,))
        self.db.executemany("insert into all_source values ('APPS','XXBNR_WEB_INV_IFACE_PKG','PACKAGE BODY',?)",
                            [(s,) for s in script('03*pkb').splitlines()])

    def test_inventory_distinguishes_owner_and_catalog_visibility(self):
        a,b = [q for q in script('38*sql').split(';') if q.strip()]
        self.db.executescript("""
          attach ':memory:' as sys;
          create table sys.dba_objects_ae(owner,object_name,object_type,status,edition_name);
          create view user_objects as select * from all_objects where owner='XXBNR';
          create table user_tab_privs_made(table_name,privilege,grantee);
          insert into user_tab_privs_made values('XXBNR_WEB_INV_BATCH_S','SELECT','APPS');
        """)
        self.assertEqual([r[-1] for r in self.db.execute(a)],['ABSENT']*12)
        self.db.execute("insert into sys.dba_objects_ae select *, 'OTHER_EDITION' from all_objects")
        self.assertEqual(sum(r[-1]=='VALID' for r in self.db.execute(a)),7)
        self.assertFalse(self.db.execute(b).fetchall())
        self.context.update(SESSION_USER='XXBNR',CURRENT_SCHEMA='XXBNR')
        rows = self.db.execute(b).fetchall()
        self.assertEqual([r[2] for r in rows],['VALID']*5)
        self.assertEqual([r[4] for r in rows],['Y','N','N','N','N'])
        self.db.execute("delete from all_objects where object_type='SEQUENCE'")
        self.assertEqual(sum(r[2]=='ABSENT' for r in self.db.execute(b)),3)
        self.context['DB_UNIQUE_NAME']='OTHER'
        for q in (a,b):
            self.assertFalse(self.db.execute(q).fetchall())

    def test_apps_base_conflict_and_data_review(self):
        self.context.update(SESSION_USER='APPS',CURRENT_SCHEMA='APPS')
        self.db.executescript("""
          delete from all_synonyms;
          update all_objects set owner='APPS' where owner='XXBNR';
          create table all_dependencies(referenced_owner,referenced_name,referenced_type);
          create table all_triggers(table_owner,table_name,status);
          attach ':memory:' as apps;
          create table apps.xxbnr_web_inv_hdr_stg(hdr_id,group_id,interface_invoice_id,ebs_request_id,ebs_invoice_id);
          create table apps.xxbnr_web_inv_line_stg(hdr_id,interface_line_id);
          create table user_constraints(constraint_name,table_name,constraint_type,r_owner,r_constraint_name,status,validated);
          create table user_cons_columns(constraint_name,column_name,position);
          insert into user_constraints values('PK','XXBNR_WEB_INV_HDR_STG','P',null,null,'ENABLED','VALIDATED');
          insert into user_constraints values('FK','XXBNR_WEB_INV_LINE_STG','R','APPS','PK','ENABLED','VALIDATED');
          insert into user_cons_columns values('PK','HDR_ID',1),('FK','HDR_ID',1);
        """)
        a,b=[q for q in script('48*sql').split(';') if q.strip()]
        self.assertEqual([r[5] for r in self.report()],['APPS COLLISION']*5)
        self.assertEqual(sum(r[5]=='STOP - APPS BASE OBJECT' for r in self.db.execute(a)),5)
        self.assertEqual(self.db.execute(b).fetchone(),(0,0,0,0,0,1))
        self.db.execute('insert into apps.xxbnr_web_inv_hdr_stg values(1,12,null,null,null)')
        self.db.execute('insert into apps.xxbnr_web_inv_line_stg values(1,34),(2,null)')
        self.assertEqual(self.db.execute(b).fetchone(),(1,2,1,1,1,1))
        self.db.executescript('''
          create view user_source as select rowid as line,* from all_source;
          create table user_errors(name,attribute);
          create view user_triggers as select * from all_triggers;
          create table user_dependencies(name,type,referenced_owner,referenced_type,referenced_name);
        ''')
        check = script('49*sql')
        self.assertEqual(self.db.execute(check).fetchone()[1:], ('FALSE',)*3+(0,0,0,1,2,1,1,1,1))
        self.db.execute("update all_source set text=replace(text,'false','true') where text like '%c_test_ready constant%'")
        self.db.execute("delete from all_source where text like '%c_reference_verified constant%'")
        self.assertEqual(self.db.execute(check).fetchone()[1:4], ('TRUE','UNKNOWN','FALSE'))
        self.context['CON_NAME']='OTHER'
        self.assertFalse(self.db.execute(a).fetchall())
        self.assertFalse(self.db.execute(b).fetchall())
        self.assertFalse(self.db.execute(check).fetchall())

    def report(self):
        return self.db.execute(script('37*sql')).fetchall()

    def checks(self):
        sql = script('34*sql').split('-- Check the object')[1]
        return [self.db.execute('select count(*) '+s).fetchone()[0]
                for s in re.findall(r'select count\(\*\) into n (from all_synonyms.*?|from \(.*?);',sql,re.S)]

    def test_valid_and_edition_view(self):
        self.assertEqual([r[-3:] for r in self.report()],[('OK',2,3)]*5)
        self.assertEqual(self.checks(),[5,2])
        self.db.executescript("""
          insert into all_objects values('XXBNR','XXBNR_WEB_INV_HDR_STG#','VIEW','VALID');
          update all_synonyms set table_name=table_name||'#' where synonym_name='XXBNR_WEB_INV_HDR_STG';
        """)
        self.assertEqual(self.checks(),[5,1])
        self.db.execute("insert into all_tab_columns values ('XXBNR','XXBNR_WEB_INV_HDR_STG#','HDR_ID')")
        self.assertEqual(self.checks(),[5,2])

    def test_wrong_targets(self):
        self.db.executescript("""
          update all_synonyms set table_name='XXBNR_WEB_INV_LINE_S' where synonym_name='XXBNR_WEB_INV_HDR_S';
          delete from all_synonyms where synonym_name='XXBNR_WEB_INV_BATCH_S';
          update all_synonyms set db_link='REMOTE' where synonym_name='XXBNR_WEB_INV_LINE_STG';
        """)
        self.assertCountEqual([r[-3] for r in self.report()],['CHECK','MISSING','REMOTE','OK','OK'])
        self.assertEqual(self.checks(),[2,1])
        self.context['CON_NAME']='OTHER'
        self.assertFalse(self.report())

    def test_retained_evidence_must_link_to_same_group_and_line(self):
        self.db.create_function('to_char',1,str)
        self.db.executescript('''
          attach ':memory:' as apps;
          create table apps.ap_invoices_interface(org_id,source,group_id,invoice_id,invoice_num,reference_key5,
            vendor_id,vendor_site_id,invoice_amount,invoice_currency_code,invoice_type_lookup_code,
            invoice_date,gl_date,terms_id,accts_pay_code_combination_id);
          insert into apps.ap_invoices_interface values(105,'WEB_INVOICE_PORTAL','99',45,'TEST','REF',
            5872354,352204,100,'INR','STANDARD','2026-08-20','2026-08-20',10000,8271514);
          create table apps.ap_invoices_all as select * from apps.ap_invoices_interface;
          create table apps.ap_invoice_lines_interface(invoice_id,invoice_line_id,line_number,org_id,
            line_type_lookup_code,amount,accounting_date,dist_code_combination_id);
          insert into apps.ap_invoice_lines_interface values(45,77,1,105,'ITEM',100,'2026-08-20',8253705);
        ''')
        sql = script('36*sql').split('-- D.')[1].split('\n',1)[1].replace("date '","'")
        args=dict(org_id=105,invoice_num='TEST',web_ref='REF',group_id=99,interface_inv=45,interface_line=77)
        self.assertEqual(self.db.execute(sql,args).fetchone(),(1,)*8)
        self.assertEqual(self.db.execute(sql,dict(args,group_id=98)).fetchone()[0],0)
        self.db.execute('update apps.ap_invoice_lines_interface set dist_code_combination_id=1')
        self.assertEqual(self.db.execute(sql,args).fetchone()[1],0)

    def test_flags_and_request_context(self):
        self.db.execute("update all_source set text=replace(text,'false','true') where text like '%c_test_ready constant%'")
        self.assertEqual(self.report()[0][-1],2)
        for f in ['35*sql','03*pkb']:
            sql=script(f).lower()
            self.assertNotIn('apps_initialize(',sql)
            self.assertLess(sql.index('conc_request_id'),sql.index('fnd_request.submit_request'))
            self.assertIn('responsibility_application_id',sql)
        self.assertIn("nvl(apps.mo_global.check_access(c_org_id),'N')",script('35*sql'))
        self.assertIn('expected_lines<>actual_dists',script('03*pkb'))


if __name__=='__main__':
    unittest.main()
