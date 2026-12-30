"""Offline contract checks. Oracle compilation and EBS execution are separate DBA steps."""
from pathlib import Path
import re
import unittest

base = Path(__file__).resolve().parents[4]/'oracle-scripts/dev_invoice_workflow'


def sql(n):
    return re.sub(r'(?m)^\s*--.*$', '', next(base.glob(f'{n}_*.sql')).read_text()).lower()


class Install(unittest.TestCase):
    def test_guards(self):
        for n in [42,43,44,45,46]:
            guard,body=sql(n).split('\n/\n',1)
            self.assertIn('whenever sqlerror exit failure rollback',guard)
            self.assertIn('approved_edition constant varchar2(128) := null',guard)
            for item in ['cdbdev','con_name','service_name','current_schema','session_user','current_edition_name',
                         "'xxbnr'" if n==42 else "'apps'"]:
                self.assertIn(item,guard)
            self.assertNotRegex(body,r'\b(drop|truncate|delete|replace|alter)\b')
        for n in [41,47]:
            self.assertNotRegex(sql(n),r'\b(insert|update|delete|commit|create|grant)\b')

    def test_dependencies(self):
        objects=set(re.findall(r'create (?:table|sequence) (\w+)',sql('01')))
        self.assertEqual(len(objects),5)
        grants=re.findall(r'grant ([a-z,]+) on (\w+) to apps;',sql(42))
        self.assertEqual(set(name for _,name in grants),objects)
        for name in objects:
            if name.endswith('_s'):
                self.assertIn(f'create synonym {name} for xxbnr.{name};',sql(43))
            else:
                self.assertIn(f"upgrade('xxbnr','{name}')",sql(43))
        self.assertNotIn('commit;',sql(44))
        self.assertEqual(sql(44).count('rollback to dev_smoke;'),2)
        self.assertEqual(set(re.findall(r'insert into (\w+)',sql(44))),
                         {'xxbnr_web_inv_hdr_stg','xxbnr_web_inv_line_stg'})

    def test_check_and_proof_separated(self):
        self.assertNotRegex(sql(45),r'\b(insert|update|submit_request|commit|nextval)\b')
        for n in [45,46]:
            body=sql(n).split('create procedure ')[1]
            self.assertIn('errbuf out varchar2, retcode out varchar2',body)
            self.assertIn('fnd_global.conc_request_id',body)
            self.assertIn('c_ebs_user_id is null',body)
            self.assertIn('cdbdev',body)
            self.assertNotIn('apps_initialize',body)
        proof=sql(46)
        self.assertEqual(re.findall(r'insert into ([\w.]+)',proof),
                         ['apps.ap_invoices_interface','apps.ap_invoice_lines_interface'])
        for gate in ['payments_isolated constant boolean := false','ap_owner_approved constant varchar2(32) := null',
                     'approved_day is null','dbms_lock.request','duplicate invoice_num','check_access']:
            self.assertLess(proof.index(gate),proof.index('insert into'))
        self.assertEqual(proof.count('submit_request('),1)
        self.assertLess(proof.index('if nvl(l_req_id, 0) <= 0'),proof.index('commit;'))
        self.assertEqual(re.findall(r'argument\d+\s*=>[^\n]+',proof),re.findall(r'argument\d+\s*=>[^\n]+',sql(35)))


if __name__=='__main__':
    unittest.main()
