from pathlib import Path
import tempfile
import unittest
import runpy
import sqlite3

reader=runpy.run_path(str(Path(__file__).resolve().parents[1]/"Integration/read_accounting.py"))

base=Path(__file__).resolve().parents[1]/"Integration"
a=runpy.run_path(str(base/"accounting.py"))
s=runpy.run_path(str(base/"test_snapshot.py"))


class Cursor:
    def __init__(self):
        self.queries=s["queries"](a["SQL"],a["DIGEST"],a["ORDER"])
        self.data={
            "ledger":[(105,1001,101,"INR","2025-12-11")],
            "segments":[(i,"SEGMENT"+str(i),v) for i,v in enumerate(a["SETS"],1)],
            "periods":[(i,"DEC-25","2025-12-01","2025-12-31","O","N") for i in (101,200)],
            "terms":[(10000,"IMMEDIATE",None,None)],
            "projects":[(job,"Job","Y","N",None,None) for job in ("71160","99999","51217")],
            "ageing":[row+(None,)*4 for row in [("INR",0,2,"1.10",1,1,"-1.05"),("INR",1,1,"2.15",1,1,"0"),("INR",3,1,"-1.05",0,0,"-1.05")]],
            "descriptions":[("1","10001","Material","Y","N",None,None)],
            "activity":[("2025-12","INR",5,"10000.55",1,2)],
            "interface":[("REJECTED",2)],
            "combinations":[(8253705,"1","71160","0","3","2","1","10001","00000","Y","N","Y",None,None,"E")]
        }
    def execute(self,q,**kw):
        if q.startswith("select sys_context") or q=="SET TRANSACTION READ ONLY":
            return
        if ":org" in q:
            assert kw["org"] == self.data["ledger"][0][0]
        self.rows=self.data[next(k for k,v in self.queries.items() if q==v)].copy()
    def __iter__(self):
        return iter(self.rows)
    def fetchone(self):
        return ("CDBDEV","DEV","dev")
    def fetchmany(self,n):
        batch,self.rows=self.rows[:n],self.rows[n:]
        return batch


class TestAccounting(unittest.TestCase):
    def test_three_units(self):
        with tempfile.TemporaryDirectory() as d:
            for org in (103,104,105):
                path=Path(d)
                target=path if org==105 else path/str(org)
                target.mkdir(exist_ok=True)
                c=Cursor()
                c.data["ledger"][0]=(org,1001,101,"INR","2025-12-11")
                s["refresh"](c,path,a["extract"],org=org)
                self.assertEqual(reader["read"](target,{"org":org,"date":"2025-12-11"})["last"]["org"],org)

    def test_lookup(self):
        with tempfile.TemporaryDirectory() as d:
            path=Path(d)
            c=Cursor()
            s["refresh"](c,path,a["extract"])
            data=reader["read"](path,{"date":"2025-12-11","job":"71160","mapped":["51217","51312"]})
            self.assertTrue(data["projects"]["51217"]["valid"])
            self.assertNotIn("51312",data["projects"])
            self.assertEqual(data["ageing"][0]["fractional"],1)
            self.assertEqual(data["latest_open"]["name"],"DEC-25")
            self.assertTrue(data["calendar"]["open"])
            self.assertEqual(data["accounts"][0]["segments"],"1-71160-0-3-2-1-10001-00000")
            self.assertTrue(data["accounts"][0]["valid"])
            self.assertFalse(reader["read"](path,{"date":"2026-01-01"})["calendar"]["open"])
            with sqlite3.connect(path/"accounts.sqlite") as db:
                db.execute("update periods set status='C' where app=200")
                db.execute("update combinations set posting='N'")
            data=reader["read"](path,{"date":"2025-12-11","ids":[8253705]})
            self.assertIsNone(data["latest_open"])
            self.assertFalse(data["calendar"]["open"])
            self.assertFalse(data["accounts"][0]["valid"])

    def test_rollback(self):
        with tempfile.TemporaryDirectory() as d:
            path=Path(d)
            c=Cursor()
            s["refresh"](c,path,a["extract"])
            self.assertFalse((path/"master.sqlite").exists())
            original=(path/"accounts.sqlite").read_bytes()
            for key in ("ageing","segments","ledger","combinations"):
                cursor=Cursor()
                cursor.data[key].pop()
                with self.assertRaises(s["Failed"]):
                    s["refresh"](cursor,path,a["extract"])
                self.assertEqual(original,(path/"accounts.sqlite").read_bytes())


if __name__=="__main__":
    unittest.main()
