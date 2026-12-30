"""Local TEST accounting lookup. No Oracle credentials or connections."""
import json
import sqlite3
import sys
from pathlib import Path


def rows(db, query, values=()):
    return [dict(row) for row in db.execute(query,values)]


def calendar(db, date):
    periods=rows(db,"""select * from periods where start<=? and end>=? and adjustment='N'
                        order by app""",(date,date))
    valid=(len(periods)==2 and [p['app'] for p in periods]==[101,200]
           and all(p["status"]=="O" for p in periods)
           and all(periods[0][field]==periods[1][field] for field in ("name","start","end")))
    return {"matches":periods,"open":valid}


def active(row,date):
    return (row["enabled"]=="Y" and row["summary"]=="N"
            and (not row["start"] or row["start"]<=date)
            and (not row["end"] or date<=row["end"]))


def projects(db):
    if not db.execute("select 1 from sqlite_master where type='table' and name='projects'").fetchone():
        return None
    return {r["job"]:dict(r) for r in db.execute("select * from projects")}


def combinations(db,params):
    args=[]
    where=[]
    if params.get("ids"):
        args.extend(params["ids"])
        where.append("ccid in ("+",".join("?" for _ in args)+")")
    for field in ("job","account","ccid"):
        if params.get(field):
            where.append(field+"=?")
            args.append(params[field])
    if not where:
        return []
    sql="select * from combinations where "+" and ".join(where)+" order by ccid limit 101"
    result=rows(db,sql,args)
    for r in result:
        values=rows(db,"select * from descriptions where control=? and account=?",(r["control"],r["account"]))
        r["label"]=values[0]["label"] if len(values)==1 else None
        r["valid"]=bool(r["posting"]=="Y" and active(r,params['date']) and len(values)==1
                        and active(values[0],params['date']))
        r["segments"]="-".join(str(r[k] or "") for k in
                              ("company","job","sub","zone","division","control","account","future"))
    return result


def read(path,params):
    data={"history":[],"last":None,"accounts":[],"jobs":{}}
    log=path/"accounts.json"
    if log.exists():
        data["history"]=json.loads(log.read_text())
    if params.get("supplier") and (path/"master.sqlite").exists():
        db=sqlite3.connect((path/"master.sqlite").as_uri()+"?mode=ro&immutable=1",uri=True)
        try:
            meta=json.loads(db.execute("select data from metadata").fetchone()[0])
            if meta.get("org",105)!=params.get("org",105):
                raise ValueError("Wrong master")
            data["master_time"]=meta["finish"]
            found=db.execute("select body from suppliers where json_extract(body,'$.number')=?",(params["supplier"],)).fetchone()
            if found:
                data["supplier"]=json.loads(found[0])
                data["sites"]=[json.loads(row[0]) for row in db.execute(
                    "select body from sites where vendor=? order by id",(data["supplier"]["vendor_id"],))]
                data["gst_states"]=[row[0] for row in db.execute(
                    "select distinct json_extract(body,'$.state') from gst where vendor=? order by 1",(data["supplier"]["vendor_id"],)) if row[0]]
        finally:
            db.close()
    file=path/"accounts.sqlite"
    if not file.exists():
        return data
    db=sqlite3.connect(file.as_uri()+"?mode=ro&immutable=1",uri=True)
    db.row_factory=sqlite3.Row
    try:
        data["last"]=json.loads(db.execute("select data from metadata").fetchone()[0])
        if data["last"].get("org",105)!=params.get("org",105):
            raise ValueError("Wrong ledger scope")
        data["calendar"]=calendar(db,params["date"])
        opened=rows(db,"""select name,start,end from periods where adjustment='N' and status='O'
                         and app in (101,200) group by name,start,end having count(distinct app)=2
                         order by start desc""")
        data["latest_open"]=next((r for r in opened if calendar(db,r["start"])["open"]
                                    and calendar(db,r["end"])["open"]),None)
        data["periods"]=rows(db,"""select name,start,end,max(case when app=101 then status end) gl,
            max(case when app=200 then status end) ap from periods where adjustment='N'
            and substr(start,1,4)=? group by name,start,end order by start""",(params["date"][:4],))
        data["jobs"]={r["job"]:r["n"] for r in db.execute("select job,n from jobs") if r["job"]}
        values=projects(db)
        if values is not None:
            data["projects"]={job:dict(r,valid=active(r,params["date"])) for job,r in values.items()
                              if job in params.get("mapped",[])}
        data["accounts"]=combinations(db,params)
        for row in data["accounts"]:
            if values is not None and (row["job"] not in values or not active(values[row["job"]],params["date"])):
                row["valid"]=False
        data["ageing"]=rows(db,"select * from ageing order by currency,band")
        return data
    finally:
        db.close()


if __name__=="__main__":
    print(json.dumps(read(Path(sys.argv[1]).resolve(),json.loads(sys.stdin.readline()))))
