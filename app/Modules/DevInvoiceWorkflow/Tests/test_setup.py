import json
from pathlib import Path
import runpy
import tempfile
import unittest

folder = Path(__file__).resolve().parents[1]/'Integration'
reader = runpy.run_path(str(folder/'read_setup.py'))
src = runpy.run_path(str(folder/'test_snapshot.py'))


class Cursor:
    def __init__(self):
        self.row = ('DEV_EDITION',1,1,1,1,3)
        self.rows = [('DEV_EDITION',name,'NOT VISIBLE',None,None,'MISSING',0,0)
                     for name in reader['NAMES']]
        self.sql = []

    def execute(self, query):
        self.sql.append(query)

    def fetchone(self):
        return self.row

    def __iter__(self):
        return iter(self.rows)


class Setup(unittest.TestCase):
    def test_missing_and_valid(self):
        with tempfile.TemporaryDirectory() as path:
            s = dict(src,STORE=Path(path))
            c = Cursor()
            reader['check'](c,s)
            self.assertEqual(c.sql[0],'SET TRANSACTION READ ONLY')
            self.assertIn("SESSION_USER')='APPS'",c.sql[1])
            self.assertIn('all_synonyms',c.sql[2])
            data = s['STORE']/'setup-summary.json'
            self.assertEqual(json.loads(data.read_text())['mapped'],0)
            c.rows = [(r[0],r[1],'VALID','XXBNR',r[1],'OK',2,3) for r in c.rows]
            reader['check'](c,s)
            summary = json.loads(data.read_text())
            self.assertEqual((summary['mapped'],summary['base_valid'],summary['disabled']),(5,5,3))
            self.assertNotIn('XXBNR_WEB_INV',data.read_text())

    def test_reject_missing_context_and_ambiguous_results(self):
        with tempfile.TemporaryDirectory() as path:
            s = dict(src,STORE=Path(path))
            for case in ['no_identity','duplicate','wrong_edition']:
                c = Cursor()
                if case=='no_identity':
                    c.row=None
                elif case=='duplicate':
                    c.rows.append(c.rows[0])
                else:
                    c.rows[0]=('other',*c.rows[0][1:])
                with self.assertRaises(src['Failed']):
                    reader['check'](c,s)
            self.assertFalse(list(Path(path).iterdir()))


if __name__=='__main__':
    unittest.main()
