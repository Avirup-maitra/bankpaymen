import json
import runpy
import tempfile
import unittest
from pathlib import Path

folder = Path(__file__).resolve().parents[1]/"Integration"
snapshot = runpy.run_path(str(folder/"test_snapshot.py"))
view = runpy.run_path(str(folder/"read_snapshot.py"))["view"]


class FixtureCursor:
    identity = ("CDBDEV","DEV","dev")

    def __init__(self):
        self.datasets = {
            "suppliers":[(45,"00042","Example",99,"008","Y",10000,99,"N",None,None,None,None,None,"Blank")],
            "sites":[(250,45,"002",900,"Y","Y","Y","India",None,None,None,None,None,10000,10,20,105)],
            "banks":[(300,45,100,200,None,400,"Test Bank",500,"Branch","****0001",1,None,None,None,None,1,None,None)],
            "gst":[(77,45,71,250,105,"01",None,None)],
        }
        self.queries={v:k for k,v in snapshot["queries"]().items()}
        self.reads=0

    def execute(self,sql,**params):
        if sql in self.queries:
            self.reads+=1
            self.rows=self.datasets[self.queries[sql]]
        elif sql=="select sysdate from dual":
            self.row=("2026-12-29",)
        elif sql.startswith("select sys_context"):
            self.row=self.identity
        else:
            assert sql=="SET TRANSACTION READ ONLY"

    def fetchone(self):
        return self.row

    def __iter__(self):
        return iter(self.rows)


class SnapshotTests(unittest.TestCase):
    def setUp(self):
        t=tempfile.TemporaryDirectory()
        self.addCleanup(t.cleanup)
        self.path=Path(t.name)
        self.cursor=FixtureCursor()

    def sync(self):
        snapshot["refresh"](self.cursor,self.path)

    def test_publish_search_replay(self):
        self.sync()
        data=view(self.path,"00042",45)
        self.assertEqual(data["last"]["eligible"],1)
        self.assertEqual(data["suppliers"][0]["vendor_id"],45)
        self.assertEqual(data["banks"][0]["masked"],"****0001")
        self.sync()
        self.assertEqual(view(self.path,"example",45)["last"]["changes"]["banks"]["unchanged"],1)
        row=self.cursor.datasets["sites"][0]
        self.cursor.datasets["sites"][0]=row[:4]+("N",)+row[5:]
        self.sync()
        self.assertEqual(view(self.path,None,None)["last"]["eligible"],0)

    def test_scope(self):
        self.sync()
        for org in (103,104):
            path=self.path/str(org)
            path.mkdir()
            with self.assertRaises(snapshot["Failed"]):
                snapshot["refresh"](self.cursor,self.path,org=org)
            self.cursor.datasets["sites"][0]=(org,)+self.cursor.datasets["sites"][0][1:-1]+(org,)
            self.cursor.datasets["gst"]=[(77,45,71,org,org,"01",None,None)]
            snapshot["refresh"](self.cursor,self.path,org=org)
            self.assertEqual(view(path,None,45)["sites"][0]["site_id"],org)
        self.assertEqual(view(self.path,None,45)["sites"][0]["site_id"],250)
        with self.assertRaises(snapshot["Failed"]):
            snapshot["refresh"](self.cursor,self.path,org=999)

    def test_bad_source(self):
        self.cursor.identity=("OTHER","DEV","dev")
        with self.assertRaises(snapshot["Failed"]):
            self.sync()
        self.assertEqual(self.cursor.reads,0)
        self.assertIsNone(view(self.path,None,None)["last"])

    def test_prior_data_survives_failure(self):
        self.sync()
        for dataset in ("sites","banks","suppliers","gst"):
            self.cursor.datasets[dataset]*=2
            with self.assertRaises(snapshot["Failed"]):
                self.sync()
            self.cursor.datasets[dataset].pop()
            data=view(self.path,"42",45)
            self.assertEqual(data["history"][0]["status"],"Failed")
            self.assertEqual(data["last"]["status"],"Complete")
        row=self.cursor.datasets["banks"][0]
        self.cursor.datasets["banks"][0]=row[:9]+("1234567890",)+row[10:]
        with self.assertRaises(snapshot["Failed"]):
            self.sync()
        self.assertNotIn("1234567890",(self.path/"runs.json").read_text())


if __name__=="__main__":
    unittest.main()
