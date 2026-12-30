from pathlib import Path
import json
import runpy
import tempfile
import unittest

folder = Path(__file__).resolve().parents[1]/"Integration"
forms = runpy.run_path(str(folder/"forms_review.py"))
source = runpy.run_path(str(folder/"test_snapshot.py"))


class Cursor:
    identity=("CDBDEV","DEV","dev")
    rule=8
    def execute(self,sql):
        if sql.startswith("select sys_context") or sql=="SET TRANSACTION READ ONLY":
            return
        assert "APXINWKB" in sql and "CDBDEV" in sql
        if "custom_actions" in sql:
            self.rows=[(self.rule,10,"Y","M",None,None,None,"E","PRIVATE",None,None,None,None,None,None)]
        elif "custom_scopes" in sql:
            self.rows=[(8,10001,1002,200)]
        else:
            self.rows=[(8,"APXINWKB","APXINWKB",10,"Y","EVT",None,"N","PRIVATE","PRIVATE")]
    def fetchone(self):
        return self.identity
    def __iter__(self):
        return iter(self.rows)


class Review(unittest.TestCase):
    def test_summary_is_separate(self):
        with tempfile.TemporaryDirectory() as d:
            path=Path(d)
            c=Cursor()
            context=dict(source,STORE=path)
            forms["review"](c,context)
            file=path/"forms-private.json"
            self.assertEqual(file.stat().st_mode & 0o777,0o600)
            self.assertIn("PRIVATE",file.read_text())
            summary=(path/"forms-summary.json").read_text()
            self.assertNotIn("PRIVATE",summary)
            self.assertEqual(json.loads(summary)["enabled_actions"],1)
            c.rule=999
            with self.assertRaises(source["Failed"]):
                forms["review"](c,context)
            c.identity=("CDBPROD","DEV","dev")
            with self.assertRaises(source["Failed"]):
                forms["review"](c,context)
            self.assertEqual(summary,(path/"forms-summary.json").read_text())


if __name__=="__main__":
    unittest.main()
