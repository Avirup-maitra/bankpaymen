"""Inventory Forms configuration as inert data. Only aggregate counts go to the portal."""
from pathlib import Path
import json
import os
import tempfile
import fcntl

SQL = Path(__file__).resolve().parents[4]/"oracle-scripts/dev_invoice_workflow/30_test_invoice_forms.sql"
DIGEST = "49126cd72fcacdff22d3aaed95fcb1e08b57bcb7c0e08ba67c1b5a090b2115de"
FIELDS = {
    "rules":"id form function sequence enabled event object enter_query description condition",
    "actions":"rule_id sequence enabled type target property value message_type text builtin arguments language menu_action short_arg long_arg",
    "scopes":"rule_id level_id level_value application_id",
}


def review(cursor,source):
    store=source["STORE"]
    failed=source["Failed"]
    with (store/"forms.lock").open("a") as lock:
        try:
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        except BlockingIOError:
            raise failed("Forms review already running") from None
        cursor.execute("SET TRANSACTION READ ONLY")
        cursor.execute("select sys_context('USERENV','DB_UNIQUE_NAME'),sys_context('USERENV','CON_NAME'),sys_context('USERENV','SERVICE_NAME') from dual")
        if cursor.fetchone()!=("CDBDEV","DEV","dev"):
            raise failed("Wrong TEST session")
        config={"captured":source["now"](),"form":"APXINWKB"}
        for name,sql in source["queries"](SQL,DIGEST,FIELDS).items():
            print("Reading Forms",name,flush=True)
            cursor.execute(sql)
            config[name]=[dict(zip(FIELDS[name].split(),row,strict=True)) for row in cursor]
        ids={r["id"] for r in config["rules"]}
        if len(ids)!=len(config["rules"]) or any(a["rule_id"] not in ids for k in ("actions","scopes") for a in config[k]):
            raise failed("Ambiguous Forms inventory")
        active={r["id"] for r in config["rules"] if r["enabled"]=="Y"}
        counts={key:len(config[key]) for key in FIELDS}
        counts["enabled_rules"]=len(active)
        counts["enabled_actions"]=sum(a["rule_id"] in active and a["enabled"]=="Y" for a in config["actions"])
        with tempfile.TemporaryDirectory(dir=store) as tmp:
            path=Path(tmp)/"review.json"
            with path.open("x",encoding="utf8") as f:
                os.fchmod(f.fileno(),0o600)
                json.dump(config,f,ensure_ascii=False,default=str)
            os.replace(path,store/"forms-private.json")
        source["publish"](store/"forms-summary.json",dict(counts,captured=config["captured"]))
        print("APXINWKB captured for review only.",counts)
