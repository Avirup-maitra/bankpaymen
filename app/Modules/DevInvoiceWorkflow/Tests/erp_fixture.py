"""Build synthetic TEST masters in the PHPUnit scratch directory only."""
import runpy
from pathlib import Path

folder=Path(__file__).resolve().parent
master=runpy.run_path(str(folder/"test_snapshot_reader.py"))
account=runpy.run_path(str(folder/"test_accounting.py"))
path=folder/".runtime"/"erp-entry"/"erp-test"
(path/"104").mkdir(parents=True,exist_ok=True)
c=master["FixtureCursor"]()
c.datasets["sites"][0]=c.datasets["sites"][0][:-1]+(104,)
c.datasets["gst"]=[]
master["snapshot"]["refresh"](c,path,org=104)
a=account["Cursor"]()
a.data["ledger"]=[(104,1001,101,"INR","2025-12-11")]
row=a.data["combinations"][0]
a.data["combinations"]=[row[:2]+("99999",)+row[3:],(10,)+row[1:-1]+("L",)]
master["snapshot"]["refresh"](a,path,account["a"]["extract"],org=104)
