"""Interactive, read-only TEST refresh. Each OU publishes independently."""
import argparse
import runpy
import sys
from pathlib import Path

UNITS = {103: "HOWRAH-OU", 104: "CORPORATE-OU", 105: "SITES-OU"}


def collect(cursor, units, datasets, refresh):
    first = True
    for org in units:
        for accounting in datasets:
            if not first:
                cursor.connection.rollback()
            first = False
            print(UNITS[org], org, "accounting" if accounting else "suppliers", flush=True)
            refresh(cursor, accounting=accounting, org=org)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--org", type=int, choices=UNITS, help="Default is all three units")
    group = parser.add_mutually_exclusive_group()
    group.add_argument("--accounting", action="store_true", help="Only ledger, chart, periods and ageing")
    group.add_argument("--all", action="store_true", help="Both suppliers and accounting")
    group.add_argument("--ap",action="store_true",help="Accounting, invoice activity and standard invoice Forms review")
    group.add_argument("--setup",action="store_true",help="Read DEV APPS setup and split-owner object visibility")
    group.add_argument("--forms",action="store_true",help="Only standard invoice Forms review")
    group.add_argument("--status",metavar="REFERENCE",help="Compare one TEST invoice reference. Requires --org")
    args = parser.parse_args()
    if args.setup and args.org:
        parser.error("--setup checks the whole DEV installation. Omit --org.")
    if args.status and not args.org:
        parser.error("--status requires --org")
    if not sys.stdin.isatty():
        raise SystemExit("Run interactively.")
    base = Path(__file__).resolve().parent
    source = runpy.run_path(str(base/"test_snapshot.py"))
    diagnostic = runpy.run_path(str(base.parent/"Tests/check_erp_test.py"))
    datasets = [] if args.accounting or args.ap or args.forms else [None]
    if args.all or args.accounting or args.ap:
        datasets.append(runpy.run_path(str(base/"accounting.py"))["extract"])
    units = [args.org] if args.org else list(UNITS)
    if args.setup:
        print("Read-only CDBDEV APPS setup check. No invoice submission.")
    else:
        print("Read Oracle TEST for", ", ".join(UNITS[i] for i in units), "· each snapshot publishes separately.")
    sys.argv = [sys.argv[0],"--apps-test"]
    try:
        if args.setup:
            check = runpy.run_path(str(base/"read_setup.py"))["check"]
            diagnostic["main"](refresh=lambda cursor: check(cursor,source))
        elif args.status:
            check = runpy.run_path(str(base/"test_status.py"))["check"]
            diagnostic["main"](refresh=lambda cursor: check(cursor,source,args.org,args.status))
        else:
            def run(cursor):
                if datasets:
                    collect(cursor,units,datasets,source["refresh"])
                if args.forms or args.ap:
                    if datasets:
                        cursor.connection.rollback()
                    runpy.run_path(str(base/"forms_review.py"))["review"](cursor,source)
            diagnostic["main"](refresh=run)
    except source["Failed"] as exc:
        raise SystemExit(f"STOP: {exc}") from None
