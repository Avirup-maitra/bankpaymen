"""Admin AP dashboard. Read only the selected OU's published TEST files."""
from contextlib import closing
from pathlib import Path
import json
import runpy
import sys

helpers = runpy.run_path(str(Path(__file__).with_name("read_accounting.py")))
connect = runpy.run_path(str(Path(__file__).with_name("read_workbench.py")))["connect"]


def dashboard(path,params):
    org=params["org"]
    out={}
    for table,key in (("master","runs"),("accounts","accounts")):
        history=path/(key+".json")
        if history.is_file():
            events=json.loads(history.read_text())
            if events:
                out[table+"_status"]=events[0]["status"]
        file=path/(table+".sqlite")
        if not file.is_file():
            continue
        db,stamp=connect(file,org)
        with closing(db):
            meta=json.loads(db.execute("select data from metadata").fetchone()[0])
            out[table]=meta
            if table=="accounts":
                out["period"]=helpers["calendar"](db,params["date"])
                out["age"]=helpers["rows"](db,"select * from ageing order by currency,band")
                out["jobs"]=[r[0] for r in db.execute("select job from jobs")]
                if db.execute("select 1 from sqlite_master where type='table' and name='activity'").fetchone():
                    out["activity"]=helpers["rows"](db,"select * from activity order by month desc,currency")
                    out["interface"]=helpers["rows"](db,"select * from interface order by n desc")
    return out


if __name__=="__main__":
    print(json.dumps(dashboard(Path(sys.argv[1]).resolve(),json.loads(sys.stdin.readline()))))
