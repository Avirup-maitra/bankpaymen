"""Interactive Oracle TEST reader. Only the local snapshot is writable."""
from contextlib import closing
from datetime import datetime, timezone
from pathlib import Path
import fcntl
import hashlib
import json
import os
import re
import sqlite3
import tempfile
import time

ROOT = Path(__file__).resolve().parents[4]
STORE = ROOT / "storage/app/private/dev_invoice_workflow/erp-test"
SQL = ROOT / "oracle-scripts/dev_invoice_workflow/19_test_supplier_snapshot.sql"
DIGEST = "9946ca4e8812611cbd2580b94c550c9f8fa6c8ef461a9cdccfcbe9010bb814ca"
FIELDS = {
    "suppliers": "vendor_id number name party_id registry active terms priority hold context category subcategory msme women registration",
    "sites": "site_id vendor_id code party_site active pay purchasing address city state pin ship bill terms liability prepay org",
    "banks": "assignment_id vendor_id account_id payee_id site_id bank_id bank branch_id branch masked preference start end account_from account_to owners party_site org",
    "gst": "line_id vendor_id reg_id site_id org state start end",
}


class Failed(Exception):
    pass


def queries(path=SQL, digest=DIGEST, fields=FIELDS):
    raw = path.read_bytes()
    if hashlib.sha256(raw).hexdigest() != digest:
        raise Failed("Snapshot SQL changed. Review before running.")
    parts = re.split(r"^-- dataset (\w+)\s*$", raw.decode().strip(), flags=re.M)
    statements = dict(zip(parts[1::2], (x.strip().removesuffix(";") for x in parts[2::2])))
    if list(statements) != list(fields) or any(not q.startswith(("select ", "with open_items as (")) or ";" in q for q in statements.values()):
        raise Failed("Unexpected query list.")
    return statements


def now():
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def publish(path, data):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False, mode="w") as file:
        json.dump(data, file)
        os.fchmod(file.fileno(), 0o640)
    os.replace(file.name, path)


def extract(cursor, db, run):
    cursor.arraysize = 500
    cursor.execute("select sysdate from dual")
    asof = cursor.fetchone()[0]
    for name, sql in queries().items():
        run["stage"] = name
        print("Reading", name, flush=True)
        columns = FIELDS[name].split()
        db.execute(f"create table {name}(id integer primary key,vendor integer not null,body text not null)")
        db.execute(f"create index {name}_vendor on {name}(vendor)")
        if name == "suppliers":
            db.execute("create unique index supplier_number on suppliers(json_extract(body,'$.number'))")
        if name == "sites":
            db.execute("create unique index site_code on sites(vendor,json_extract(body,'$.code'))")
        cursor.execute(sql, org=run["org"], **({"asof": asof} if ":asof" in sql else {}))
        for row in cursor:
            data = dict(zip(columns, row, strict=True))
            if not all(type(k) is int and k > 0 for k in (row[0], data["vendor_id"])):
                raise Failed("Invalid Oracle key.")
            if name == "suppliers" and (not data["number"] or not data["name"]):
                raise Failed("Missing supplier identity.")
            if name == "sites" and data.pop("org") != run["org"]:
                raise Failed("Wrong site operating unit.")
            if name == "banks" and data["org"] not in (None, run["org"]):
                raise Failed("Wrong payee operating unit.")
            if name == "gst" and data["org"] not in (None, -1, 0, run["org"]):
                raise Failed("Wrong GST operating unit.")
            if name == "sites" and not data["code"]:
                raise Failed("Missing site code.")
            if name == "banks" and data["masked"] is not None and not re.fullmatch(r"\*{4}[0-9]{4}", data["masked"]):
                raise Failed("Invalid account mask.")
            try:
                db.execute(f"insert into {name} values(?,?,?)", (row[0],data["vendor_id"],json.dumps(data,ensure_ascii=False)))
            except sqlite3.IntegrityError:
                raise Failed("Duplicate or ambiguous key. Check Oracle joins.") from None
        run["counts"][name] = db.execute(f"select count(*) from {name}").fetchone()[0]
        if name in ("suppliers","sites") and not run["counts"][name]:
            raise Failed("Empty operating unit master.")
        if name != "suppliers" and db.execute(f"select 1 from {name} a left join suppliers b on b.id=a.vendor where b.id is null limit 1").fetchone():
            raise Failed("Missing supplier reference.")
    run["stage"] = "reconcile"
    if db.execute("""select 1 from banks b left join sites s on s.vendor=b.vendor
            and s.id=json_extract(b.body,'$.site_id') where json_extract(b.body,'$.site_id') is not null
            and s.id is null limit 1""").fetchone():
        raise Failed("Bank site ownership mismatch.")
    if db.execute("""select 1 from suppliers v where not exists
            (select 1 from sites s where s.vendor=v.id) limit 1""").fetchone():
        raise Failed("Missing operating unit sites.")
    run["eligible"] = db.execute("""select count(*) from sites s join suppliers v on s.vendor=v.id
        where json_extract(s.body,'$.active')='Y' and json_extract(s.body,'$.pay')='Y'
        and json_extract(v.body,'$.active')='Y'""").fetchone()[0]
    run["missing_address"] = db.execute("select count(*) from sites where json_extract(body,'$.address') is null").fetchone()[0]
    run["msme_present"] = db.execute("select count(*) from suppliers where json_extract(body,'$.registration')='Present'").fetchone()[0]


def compare(db, previous, run):
    if previous.exists():
        db.execute("attach database ? as old", (previous.as_uri()+"?mode=ro&immutable=1",))
    for table,count in run["counts"].items():
        same = changed = absent = 0
        if previous.exists():
            same,changed = db.execute(f"""select count(*) filter(where a.body=b.body),
               count(*) filter(where a.body<>b.body) from main.{table} a join old.{table} b using(id)""").fetchone()
            absent = db.execute(f"select count(*) from old.{table}").fetchone()[0]-same-changed
            if db.execute(f"select 1 from main.{table} a join old.{table} b using(id) where a.vendor<>b.vendor limit 1").fetchone():
                raise Failed("Existing key changed supplier. Review before publishing.")
            if count == 0 and absent:
                raise Failed("Previously populated dataset is now empty.")
        run["changes"][table] = dict(added=count-same-changed,updated=changed,unchanged=same,absent=absent)


def refresh(cursor, directory=STORE, accounting=None, org=105):
    if type(org) is not int or org not in (103,104,105):
        raise Failed("Invalid operating unit.")
    if org != 105:
        directory = directory/str(org)
    if not directory.is_dir():
        raise Failed("Private TEST directory unavailable.")
    with (directory/"run.lock").open("a") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise Failed("Another TEST refresh is running.") from None
        history = directory/("accounts.json" if accounting else "runs.json")
        events = json.loads(history.read_text()) if history.exists() else []
        run = dict(org=org,start=now(),status="Running",counts={},changes={},stage="identity")
        publish(history,[run]+events[:29])
        start = time.monotonic()
        target = directory/("accounts.sqlite" if accounting else "master.sqlite")
        try:
            cursor.execute("SET TRANSACTION READ ONLY")
            cursor.execute("select sys_context('USERENV','DB_UNIQUE_NAME'),sys_context('USERENV','CON_NAME'),sys_context('USERENV','SERVICE_NAME') from dual")
            if cursor.fetchone() != ("CDBDEV","DEV","dev"):
                raise Failed("Unexpected Oracle session. No business query ran.")
            run["verified"] = now()
            with tempfile.TemporaryDirectory(dir=directory) as tmp:
                path = Path(tmp)/"master.sqlite"
                with closing(sqlite3.connect(path,uri=True)) as db:
                    db.execute("pragma temp_store=file" if accounting else "pragma temp_store=memory")
                    db.execute("begin")
                    if accounting:
                        accounting(cursor,db,run,queries,publish,history,events,Failed)
                    else:
                        extract(cursor, db, run)
                        compare(db,target,run)
                    run.update(stage="publish",finish=now(),seconds=round(time.monotonic()-start,1))
                    db.execute("create table metadata(data text)")
                    db.execute("insert into metadata values(?)",(json.dumps(dict(run,status="Complete")),))
                    db.commit()
                    if db.execute("pragma quick_check").fetchone()!=("ok",):
                        raise Failed("Snapshot validation failed.")
                path.chmod(0o640)
                os.replace(path,target)
                run["status"]="Complete"
        except BaseException as error:
            code = getattr(error.args[0],"full_code","") if error.args else ""
            reason = str(error) if isinstance(error,Failed) else (code if re.fullmatch(r"(ORA|DPY|DPI)-[0-9]+",code or "") else "Refresh interrupted or failed")
            run.update(status="Failed",finish=now(),error=reason)
            raise Failed(f"{run['stage']}: {reason}") from None
        finally:
            publish(history,[run]+events[:29])
        print("TEST snapshot published.",run["counts"])
