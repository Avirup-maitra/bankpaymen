import json
import runpy
import tempfile
import unittest
from pathlib import Path

folder = Path(__file__).resolve().parents[1]/"Integration"
status = runpy.run_path(str(folder/"test_status.py"))
source = runpy.run_path(str(folder/"test_snapshot.py"))
REF = 'INVREQ-20261230-AAAAAAAAAAAAAAAA'


class Cursor:
    identity = ("CDBDEV","DEV","dev")
    org = 103
    def execute(self,sql,**kwargs):
        if kwargs:
            assert kwargs=={"org":103,"ref":REF}
            assert "ap_interface_rejections" in sql
        else:
            assert sql=="SET TRANSACTION READ ONLY" or sql.startswith("select sys_context")

    def fetchone(self):
        return self.identity

    def __iter__(self):
        return iter([("AP",self.org,REF,71,"ABC",45,102,"INR","10.01","2025-12-11",10,"FOUND")])


class Checks(unittest.TestCase):
    def test_status(self):
        with tempfile.TemporaryDirectory() as d:
            path=Path(d)/"103"
            path.mkdir()
            snapshot=dict(source,STORE=Path(d))
            cursor=Cursor()
            status["check"](cursor,snapshot,103,REF)
            result=path/(REF+".json")
            before=result.read_bytes()
            self.assertEqual(json.loads(before)["mapping"],"REFERENCE_KEY5")
            self.assertEqual(json.loads(before)["rows"][0]["id"],71)
            cursor.org=104
            with self.assertRaises(source["Failed"]):
                status["check"](cursor,snapshot,103,REF)
            cursor.identity=("OTHER","DEV","dev")
            with self.assertRaises(source["Failed"]):
                status["check"](cursor,snapshot,103,REF)
            self.assertEqual(before,result.read_bytes())

    def test_all(self):
        calls=[]
        class Connection:
            def rollback(self):
                calls.append("rollback")
        c=Cursor()
        c.connection=Connection()
        runner=runpy.run_path(str(folder/"refresh_test.py"))
        runner["collect"](c,runner["UNITS"],[None,True],lambda c,accounting,org:calls.append((org,accounting)))
        self.assertEqual(calls[::2],[(org,kind) for org in (103,104,105) for kind in (None,True)])
        self.assertEqual(calls[1::2],["rollback"]*5)


if __name__=="__main__":
    unittest.main()
