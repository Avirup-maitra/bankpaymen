"""Offline checks for the review-only CDBDEV package. No Oracle session."""
import re
import sqlite3
import unittest
from pathlib import Path

folder = Path(__file__).resolve().parents[4]/'oracle-scripts/dev_invoice_workflow'
body = (folder/'03_xxbnr_web_inv_iface_pkg.pkb').read_text()
spec = (folder/'03_xxbnr_web_inv_iface_pkg.pks').read_text()


class ImportContract(unittest.TestCase):
    def test_fresh_dev_install_defaults_to_stop(self):
        script = (folder/'32_dev_install_disabled.sql').read_text()
        before, includes = script.split('@@', 1)
        for guard in ("whenever sqlerror exit failure rollback", "approved_owner constant varchar2(128) := null",
                      "approved_owner is null", "SESSION_USER", "CURRENT_SCHEMA", "CDBDEV", "CON_NAME",
                      "SERVICE_NAME", "all_objects", "user_constraints", "WEB_INVOICE_PORTAL"):
            self.assertIn(guard, before)
        self.assertEqual(re.findall(r'^@@(.+)$', script, re.M), [
            '01_create_staging_tables.sql', '03_xxbnr_web_inv_iface_pkg.pks', '03_xxbnr_web_inv_iface_pkg.pkb'])
        self.assertIn('if n <> 7', includes)
        self.assertNotRegex((spec+body).lower(), r'create\s+or\s+replace')
        self.assertNotRegex(script.lower(), r'\b(drop|grant|insert|update|delete|submit_ap_import)\b')
        for switch in ('c_test_ready', 'c_reference_verified', 'c_form_rules_verified'):
            self.assertIn(switch+' constant boolean := false;', body)

    def test_readiness_with_minimal_lookup_view(self):
        # Exercise the lookup projections offline, including an absent source.
        db=sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        db.row_factory=sqlite3.Row
        context=dict(DB_UNIQUE_NAME='CDBDEV',CON_NAME='DEV',SERVICE_NAME='dev')
        db.create_function('sys_context',2,lambda _,key:context[key])
        db.executescript("""
            attach database ':memory:' as apps;
            create table apps.ap_lookup_codes(lookup_type,lookup_code,displayed_field);
            create table dual(dummy);
            insert into dual values(1);
            create table all_objects(object_name,object_type,status);
            create table all_tab_columns(owner,table_name,column_name,data_length);
        """)
        query=(folder/'24_test_ap_argument_check.sql').read_text()
        counts=query.split(';')[0]
        detail=query.split('-- C.')[1].split('select l.*')[1]
        detail='select l.*'+detail
        lookup=next(s for s in (folder/'22_test_ap_readiness.sql').read_text().split(';')
                    if 'from apps.ap_lookup_codes' in s)
        for expected in (0,1):
            if expected:
                db.execute("insert into apps.ap_lookup_codes values('SOURCE','WEB_INVOICE_PORTAL','Test')")
            self.assertEqual(db.execute(counts).fetchone()['source_rows'],expected)
            self.assertEqual(len(db.execute(lookup).fetchall()),expected)
            self.assertEqual(len(db.execute(detail).fetchall()),expected)
        context['CON_NAME']='OTHER'
        self.assertIsNone(db.execute(counts).fetchone())
        self.assertIsNone(db.execute(detail).fetchone())

    def test_reference_and_install_reports(self):
        db=sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        db.row_factory=sqlite3.Row
        context=dict(DB_UNIQUE_NAME='CDBDEV',CON_NAME='DEV',SERVICE_NAME='dev')
        db.create_function('sys_context',2,lambda _,key:context[key])
        db.executescript("""
            attach database ':memory:' as apps;
            create table dual(dummy);
            insert into dual values(1);
            create table apps.ap_lookup_codes(lookup_type,lookup_code);
            create table apps.fnd_descr_flex_column_usages(application_id,descriptive_flexfield_name,application_column_name,enabled_flag);
            create table apps.ap_invoices_all(org_id,attribute15);
            create table apps.ap_invoices_interface(org_id,attribute15);
            create table all_objects(owner,object_name,object_type,status);
            create table all_errors(owner,name,type,line,position,attribute,text,sequence);
            create table all_indexes(owner,table_name,index_name,status,uniqueness);
            create table all_constraints(owner,table_name,constraint_name,status,validated);
            insert into apps.ap_invoices_all values(999,'irrelevant');
        """)
        reference=(folder/'26_test_ap_reference_check.sql').read_text()
        checks=[stmt for stmt in (folder/'27_test_ap_after_install.sql').read_text().split(';') if stmt.strip()]
        self.assertEqual(tuple(db.execute(reference).fetchone())[3:],(0,0,'N','N',0))
        self.assertEqual([len(db.execute(q).fetchall()) for q in checks],[7,0,0])
        db.executescript("""
            insert into apps.fnd_descr_flex_column_usages values(200,'AP_INVOICES','ATTRIBUTE15','Y');
            insert into apps.fnd_descr_flex_column_usages values(200,'AP_INVOICES','ATTRIBUTE15','N');
            insert into apps.ap_invoices_all values(104,'existing');
            insert into apps.ap_invoices_interface values(103,'pending');
            insert into apps.ap_lookup_codes values('SOURCE','WEB_INVOICE_PORTAL');
            insert into all_objects values('TEST','XXBNR_WEB_INV_IFACE_PKG','PACKAGE BODY','INVALID');
            insert into all_errors values('TEST','XXBNR_WEB_INV_IFACE_PKG','PACKAGE BODY',1,2,'ERROR','fixture',1);
            insert into all_indexes values('TEST','XXBNR_WEB_INV_HDR_STG','IDX','VALID','UNIQUE');
        """)
        self.assertEqual(tuple(db.execute(reference).fetchone())[3:],(2,1,'Y','Y',1))
        self.assertIn('INVALID',[r['object_status'] for r in db.execute(checks[0])])
        self.assertEqual([len(db.execute(q).fetchall()) for q in checks],[7,1,1])
        context['DB_UNIQUE_NAME']='OTHER'
        for q in [reference,*checks]:
            self.assertIsNone(db.execute(q).fetchone())

    def test_reference_key_coverage(self):
        db=sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        context=dict(DB_UNIQUE_NAME='CDBDEV',CON_NAME='DEV',SERVICE_NAME='dev')
        db.create_function('sys_context',2,lambda _,key:context[key])
        db.executescript('''
            attach database ':memory:' as apps;
            create table dual(dummy);
            insert into dual values(1);
            create table apps.ap_invoices_all(org_id,attribute15,reference_key1,reference_key2,reference_key3,reference_key4,reference_key5);
            create table apps.ap_invoices_interface as select * from apps.ap_invoices_all where 1=0;
            insert into apps.ap_invoices_all(org_id,attribute15,reference_key1) values(103,'private','private');
            insert into apps.ap_invoices_interface(org_id,reference_key5) values(105,'private'),(111,'private');
        ''')
        query=(folder/'28_test_ap_reference_keys.sql').read_text()
        rows=db.execute(query).fetchall()
        self.assertEqual(len(rows),6)
        self.assertEqual(rows[0],(103,'AP',1,1,1,0,0,0,0))
        self.assertEqual(rows[2],(104,'AP',0,0,0,0,0,0,0))
        self.assertEqual(rows[-1],(105,'INTERFACE',1,0,0,0,0,0,1))
        context['SERVICE_NAME']='other'
        self.assertFalse(db.execute(query).fetchall())

    def test_reference_proof(self):
        db=sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        context=dict(DB_UNIQUE_NAME='CDBDEV',CON_NAME='DEV',SERVICE_NAME='dev')
        db.create_function('sys_context',2,lambda _,key:context[key])
        db.create_function('dump',2,lambda value,fmt:value.encode().hex() if value else None)
        db.create_function('regexp_like',3,lambda value,pattern,flags:bool(re.fullmatch(pattern,value or '')))
        db.executescript("""
            attach database ':memory:' as apps;
            create table dual(dummy);
            insert into dual values(1);
            create table apps.ap_invoices_all(invoice_id,source,org_id,vendor_id,invoice_num,
            vendor_site_id,invoice_amount,invoice_currency_code,invoice_type_lookup_code,
            invoice_date,accts_pay_code_combination_id,reference_key5,cancelled_date);
            create table apps.ap_invoices_interface as select * from apps.ap_invoices_all where 1=0;
        """)
        sql=(folder/'29_test_ap_reference_proof.sql').read_text()
        ref='INVREQ-20261230-AAAAAAAAAAAAAAAA'
        def result(org=103):
            row=db.execute(sql,dict(org_id=org,web_ref=ref)).fetchone()
            return row[-1] if row else None
        self.assertEqual(result(101),'INVALID INPUT')
        self.assertEqual(result(),'INTERFACE EVIDENCE MISSING')
        db.execute("""insert into apps.ap_invoices_interface values(11,'WEB_INVOICE_PORTAL',
                   103,1,'TEST-01',2,500,'INR','STANDARD','2026-08-20',10,?,null)""",(ref,))
        self.assertEqual(result(),'AP HEADER NOT FOUND')
        db.execute("insert into apps.ap_invoices_all select * from apps.ap_invoices_interface")
        db.execute("update apps.ap_invoices_all set invoice_id=99")
        self.assertEqual(result(),'REFERENCE PRESERVED')
        for field,value,expected in [('reference_key5',None,'REFERENCE DROPPED'),
                ('reference_key5',ref.lower(),'REFERENCE CHANGED'),('invoice_amount',501,'HEADER MISMATCH'),
                ('cancelled_date','2026-08-21','CANCELLED')]:
            db.execute('savepoint fixture')
            db.execute('update apps.ap_invoices_all set '+field+'=?',(value,))
            self.assertEqual(result(),expected)
            db.execute('rollback to fixture')
            db.execute('release fixture')
        db.execute("insert into apps.ap_invoices_all select * from apps.ap_invoices_interface")
        db.execute("update apps.ap_invoices_all set org_id=104 where invoice_id=11")
        self.assertEqual(result(),'DUPLICATE REFERENCE')
        db.execute("update apps.ap_invoices_all set org_id=103,reference_key5=null where invoice_id=11")
        self.assertEqual(result(),'AMBIGUOUS AP HEADERS')
        context['DB_UNIQUE_NAME']='OTHER'
        self.assertIsNone(result())

    def test_positions(self):
        call = body.split('fnd_request.submit_request(')[1].split('));')[0]+')'
        args = re.findall(r'argument(\d+)=>([^,\n]+)',call)
        expected = ['to_char(p_org_id)','c_source','to_char(p_group_id)','batch_arg',
                    'null','null','null',"'N'","'N'","'N'","'N'","'1000'",
                    'to_char(fnd_global.user_id)','to_char(login_key)',"'N'",'chr(0)']
        self.assertEqual(args,[(str(i),v) for i,v in enumerate(expected,1)])
        self.assertIn('AP_USE_INV_BATCH_CONTROLS',body)
        self.assertIn('control_sum=p_control_total',body)
        self.assertIn('n=p_control_count',body)

    def test_dba_check_covers_both_insert_lists(self):
        check=(folder/'25_test_ap_install_check.sql').read_text()
        projections=re.findall(r"select '([A-Z_]+)' table_name,'([A-Z0-9_]+)' column_name",check)
        tables=re.findall(r'insert into (ap_invoice\w+_interface)\s*\((.*?)\)\s*values', body,re.S)
        self.assertEqual(len(tables),2)
        self.assertEqual(projections,[(table.upper(),col.strip().upper()) for table,cols in tables for col in cols.split(',')])
        self.assertEqual(check.count("sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'"),3)

    def test_liability_mapping(self):
        self.assertIn('accts_pay_code_combination_id number not null', (folder/'01_create_staging_tables.sql').read_text())
        self.assertIn('v.accts_pay_code_combination_id=h.accts_pay_code_combination_id',body)
        self.assertIn("g.account_type='L'",body)
        self.assertIn('lengthb(row_name) between 1 and 50',body)
        columns,values=re.search(r'insert into ap_invoices_interface\s*\((.*?)\)\s*values\((.*?)\);',body,re.S).groups()
        mapping=dict(zip(map(str.strip,columns.split(',')),map(str.strip,values.split(',')),strict=True))
        self.assertEqual(mapping['accts_pay_code_combination_id'],'h.accts_pay_code_combination_id')
        self.assertEqual(mapping['reference_key5'],'h.web_invoice_ref_id')
        self.assertNotIn('attribute15',body.lower())
        self.assertIn('c_reference_verified constant boolean := false;',body)
        self.assertIn('ensure(c_reference_verified,',body)
        self.assertIn('c_form_rules_verified constant boolean := false;',body)
        self.assertIn('ensure(c_form_rules_verified,',body)
        status=(folder/'23_test_ap_status.sql').read_text().lower()
        self.assertNotIn('attribute15',status)
        self.assertEqual(status.count('reference_key5=:ref'),2)

    def test_guard(self):
        self.assertIn('c_test_ready constant boolean := false;',body)
        self.assertIn("='CDBDEV'",body)
        methods=re.findall(r'procedure [^;]+?\);',spec)
        self.assertEqual(len(methods),3)
        for method in methods:
            implementation=body.split(method[:-1]+' is')[1]
            self.assertTrue(implementation.split('begin',1)[1].lstrip().startswith('require_test;'))
        self.assertIn('matches<>1 or valid_rows<>1',body)
        self.assertIn("h.sandbox_flag='N'",body)

    def test_split_owner_option_a_scripts_default_to_stop(self):
        part1 = (folder/'33_dev_split_xxbnr_objects_disabled.sql').read_text()
        part2 = (folder/'34_dev_split_apps_package_disabled.sql').read_text()
        for text, owner, marker, includes in (
            (part1, "'XXBNR'", "'APPROVED_XXBNR_DEV'", ['01_create_staging_tables.sql']),
            (part2, "'APPS'", "'APPROVED_APPS_DEV'", ['03_xxbnr_web_inv_iface_pkg.pks', '03_xxbnr_web_inv_iface_pkg.pkb']),
        ):
            before, after = text.split('@@', 1)
            for guard in ('whenever oserror exit failure rollback', 'whenever sqlerror exit failure rollback',
                          'dba_approved_install constant varchar2(32) := null;', marker,
                          'CDBDEV', 'CON_NAME', 'SERVICE_NAME', 'SESSION_USER', 'CURRENT_SCHEMA', owner):
                self.assertIn(guard, before)
            self.assertEqual(re.findall(r'^@@(.+)$', text, re.M), includes)
            executable = '\n'.join(line for line in text.splitlines() if not line.lstrip().startswith('--'))
            self.assertNotRegex(executable.lower(), r'\b(drop|grant|insert|update|delete|submit_ap_import|create\s+or\s+replace)\b')
        for prereq in ('WEB_INVOICE_PORTAL', "enabled_flag='Y'", "owner='XXBNR'", "owner='APPS' and table_owner='XXBNR'",
                       'all_synonyms', 'all_tab_columns', 'if n <> 5', 'if n <> 2'):
            self.assertIn(prereq, part2)
        self.assertIn('if n <> 5', part1.split('@@', 1)[1])

    def test_step3_refproof_scripts_default_to_stop(self):
        proof = (folder/'35_dev_refproof_synthetic_disabled.sql').read_text()
        reconcile = (folder/'36_test_ap_refproof_reconcile.sql').read_text()
        for guard in ('whenever oserror exit failure rollback', 'whenever sqlerror exit failure rollback',
                      'ap_owner_approved constant varchar2(32) := null;',
                      'c_ebs_user_id     constant number       := null;',
                      'c_web_ref         constant varchar2(32) := null;',
                      'c_invoice_num     constant varchar2(50) := null;',
                      'c_batch_name      constant varchar2(50) := null;',
                      "'APPROVED_REFPROOF_DEV'", 'c_ebs_user_id <= 0', '50272, 50263',
                      'INVREQ-20261230-727E60D070EA37DF', 'WEB-DEV-PILOT-261230-01', 'TEST-SAIL-261230-01',
                      "argument8   => 'N'", "argument15  => 'N'", "argument1   => to_char(c_org_id)",
                      "argument2   => c_source", "argument3   => to_char(l_group_id)", "argument16  => chr(0)"):
            self.assertIn(guard, proof)
        executable = '\n'.join(line for line in proof.splitlines() if not line.lstrip().startswith('--'))
        self.assertNotIn('attribute15', executable.lower())
        self.assertNotIn('xxbnr_web_inv_iface_pkg', executable.lower())
        self.assertNotRegex(executable.lower(), r'\b(drop|grant|update|delete|ap_invoices_all\s*values)\b')
        rec_exec = '\n'.join(line for line in reconcile.splitlines() if not line.lstrip().startswith('--'))
        self.assertNotRegex(rec_exec.lower(), r'\b(insert|update|delete|drop|grant|alter|create|commit|submit_request)\b')
        self.assertEqual(rec_exec.count("sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'"), 7)

if __name__=='__main__':
    unittest.main()
