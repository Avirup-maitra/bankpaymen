"""Read an OU's local TEST files. Only selected AP fields leave this process."""
import json
import runpy
import sqlite3
import sys
from contextlib import closing
from pathlib import Path

helpers = runpy.run_path(str(Path(__file__).with_name("read_accounting.py")))
segments = ("company","job","sub","zone","division","control","account","future")


def connect(path, org):
    db = sqlite3.connect(path.as_uri()+"?mode=ro&immutable=1", uri=True)
    db.row_factory = sqlite3.Row
    meta = json.loads(db.execute("select data from metadata").fetchone()[0])
    if meta.get("org",105) != org or meta["status"] != "Complete":
        db.close()
        raise ValueError("Wrong TEST snapshot")
    return db, meta["finish"]


def suppliers(db, p):
    term = p.get("term") or ""
    if not p.get("supplier"):
        rows = db.execute("""select body from suppliers where
            (id=? or json_extract(body,'$.number')=? or instr(upper(json_extract(body,'$.name')),upper(?))>0)
            and json_extract(body,'$.active')='Y' and coalesce(json_extract(body,'$.hold'),'N')<>'Y'
            order by id=? desc,json_extract(body,'$.number')=? desc,id limit 40""",(term,term,term,term,term))
        return [dict(id=v["vendor_id"],label=v["name"],vendor_num=v["number"]) for v in
                (json.loads(r[0]) for r in rows)]
    vendor = db.execute("select body from suppliers where id=?", (p["supplier"],)).fetchone()
    if not vendor:
        return []
    v = json.loads(vendor[0])
    if v["active"]!="Y" or v["hold"]=="Y":
        return []
    results = []
    rows = db.execute("""select body from sites where vendor=? and
        (id=? or instr(upper(json_extract(body,'$.code')),upper(?))>0)
        and json_extract(body,'$.active')='Y' and json_extract(body,'$.pay')='Y'
        order by id=? desc,id limit 40""",(p["supplier"],term,term,term))
    for row in rows:
        s = json.loads(row[0])
        if s["vendor_id"] != v["vendor_id"]:
            raise ValueError("Wrong supplier")
        results.append(dict(id=s["site_id"],label=s["code"],vendor=v["name"],vendor_num=v["number"],
                            terms=s["terms"] or v["terms"],liability=s["liability"],
                            **{k:s[k] for k in ("address","city","state","pin")}))
    return results


def read(path,p):
    org = p["org"]
    out = {}
    if p.get("action")=="segments":
        db,_=connect(path/"accounts.sqlite",org)
        with closing(db):
            result={}
            for ccid in p["ids"]:
                row=db.execute("select * from combinations where ccid=?",(ccid,)).fetchone()
                if row:
                    result[str(ccid)]=[str(row[k] or "") for k in segments]
            return {"segments":result}
    if p.get("action")!="options":
        db,out["master"] = connect(path/"master.sqlite",org)
        with closing(db):
            out["rows"] = suppliers(db,p)
        if not p.get("supplier") or not out["rows"]:
            return out
    db,out["chart"] = connect(path/"accounts.sqlite",org)
    with closing(db):
        if "rows" in out and db.execute("select 1 from sqlite_master where type='table' and name='terms'").fetchone():
            for site in out["rows"]:
                term=db.execute("select name,start,end from terms where id=?", (site["terms"],)).fetchone()
                site["terms_name"]=term["name"] if term else None
                if p["action"]=="validate":
                    d=p["invoice_date"]
                    out["terms_ok"]=bool(term and (not term["start"] or term["start"]<=d)
                                         and (not term["end"] or d<=term["end"]))
        if p["action"]=="search":
            return out
        date = p["date"]
        if p.get("action")=="validate":
            site = out["rows"][0]
            liability = helpers["combinations"](db,dict(ccid=site["liability"],date=date)) if site["liability"] else []
            out["liability_ok"] = len(liability)==1 and liability[0]["kind"]=="L" and liability[0]["valid"]
            out["periods"] = {}
            for day in set([date]+p["dates"]):
                period = helpers["calendar"](db,day)
                if period["open"]:
                    out["periods"][day] = period["matches"][0]["name"]
        out["accounts"] = []
        active = helpers["active"]
        descriptions = {}
        for r in db.execute("select * from descriptions"):
            descriptions.setdefault((r["control"],r["account"]),[]).append(r)
        projects = helpers["projects"](db)
        needed={key.split("-")[1] for key in p.get("checks",{})}
        for job in p["jobs"]:
            if needed and job not in needed:
                continue
            if projects is not None and job not in projects:
                continue
            if needed:
                query = "select * from combinations where posting='Y' and "+" and ".join(k+"=?" for k in segments)
                records = (row for key in p["checks"] if key.split("-")[1]==job
                           for row in db.execute(query,key.split("-")))
            else:
                records = db.execute("select * from combinations where job=? and posting='Y' order by ccid",(job,))
            for row in records:
                label = "-".join(str(row[k] or "") for k in segments)
                desc = descriptions.get((row["control"],row["account"]),[])
                days = p.get("checks",{}).get(label,[]) if p["action"]=="validate" else [date]
                if days and len(desc)==1 and all(active(row,d) and active(desc[0],d)
                        and (projects is None or active(projects[job],d)) for d in days):
                    out["accounts"].append([row["ccid"],label,desc[0]["label"]])
    return out


if __name__=="__main__":
    print(json.dumps(read(Path(sys.argv[1]).resolve(),json.loads(sys.stdin.readline()))))
