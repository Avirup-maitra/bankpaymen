"""Read one CDBDEV reference without touching the workflow ledger."""
import re
from pathlib import Path

SQL = Path(__file__).resolve().parents[4]/"oracle-scripts/dev_invoice_workflow/23_test_ap_status.sql"
DIGEST = "e86a757941603ac3ca4011f8c448974ad9636014c20c8540c67a3de0dfb75f22"
FIELDS = "origin org ref id number vendor site currency amount date liability state".split()


def check(cursor, source, org, ref):
    failed = source["Failed"]
    if org not in (103,104,105) or not re.fullmatch(r"INVREQ-[0-9]{8}-[A-F0-9]{16}",ref):
        raise failed("Invalid unit or reference")
    cursor.execute("SET TRANSACTION READ ONLY")
    cursor.execute("select sys_context('USERENV','DB_UNIQUE_NAME'),sys_context('USERENV','CON_NAME'),sys_context('USERENV','SERVICE_NAME') from dual")
    if cursor.fetchone()!=("CDBDEV","DEV","dev"):
        raise failed("Wrong TEST session")
    cursor.execute(source["queries"](SQL,DIGEST,["status"])["status"],org=org,ref=ref)
    rows = []
    for values in cursor:
        row = dict(zip(FIELDS,values,strict=True))
        if row["org"]!=org or row["ref"]!=ref:
            raise failed("Unexpected Oracle identity")
        rows.append(row)
        if len(rows)>2:
            break
    target = source["STORE"] if org==105 else source["STORE"]/str(org)
    source["publish"](target/(ref+".json"),dict(mapping="REFERENCE_KEY5",org=org,ref=ref,checked=source["now"](),rows=rows))
    print("TEST status captured. Reload the invoice to compare. No workflow state changed.")
