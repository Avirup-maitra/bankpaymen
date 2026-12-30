"""Local read-only viewer. No Oracle driver, credentials, or network access."""
import json
import sqlite3
import sys
from pathlib import Path


def view(directory, term, vendor, org=None):
    log=directory/"runs.json"
    file=directory/"master.sqlite"
    result=dict(history=json.loads(log.read_text()) if log.exists() else [],
                last=None, suppliers=[], selected=None)
    if not file.exists():
        return result
    db=sqlite3.connect(file.as_uri()+"?mode=ro&immutable=1",uri=True)
    try:
        db.execute("pragma trusted_schema=off")
        result["last"]=json.loads(db.execute("select data from metadata").fetchone()[0])
        if org and result["last"].get("org",105)!=org:
            raise ValueError("Wrong master")
        if term:
            records=db.execute("""select body from suppliers where id=? or json_extract(body,'$.number')=?
                or instr(upper(json_extract(body,'$.name')),upper(?))>0
                order by json_extract(body,'$.number')=? desc, id limit 26""",(term,term,term,term))
        else:
            records=db.execute("select body from suppliers order by id limit 26")
        result["suppliers"]=[json.loads(r[0]) for r in records]
        if vendor:
            row=db.execute("select body from suppliers where id=?",(vendor,)).fetchone()
            if row:
                result["selected"]=json.loads(row[0])
                for name,order in (("sites","id"),("banks","json_extract(body,'$.preference') is null,json_extract(body,'$.preference'),id"),("gst","id")):
                    result[name]=[json.loads(r[0]) for r in db.execute(
                        f"select body from {name} where vendor=? order by {order} limit 101",(vendor,))]
    finally:
        db.close()
    return result


if __name__=="__main__":
    params=json.loads(sys.stdin.readline())
    print(json.dumps(view(Path(sys.argv[1]),params.get("q"),params.get("vendor"),params.get("org"))))
