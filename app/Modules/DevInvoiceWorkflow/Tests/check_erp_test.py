"""Operator-run TEST diagnostic. No Laravel bootstrap, saved credentials or data files."""
import argparse
import warnings
from pathlib import Path
import getpass
import re
import os
import sys

EXPECTED = ("CDBDEV", "DEV", "dev")
IDENTITY = """select sys_context('USERENV','DB_UNIQUE_NAME'),
                     sys_context('USERENV','CON_NAME'),
                     sys_context('USERENV','SERVICE_NAME') from dual"""
COUNTS = """select count(distinct v.vendor_id), count(*),
                   count(case when s.pay_site_flag='Y'
                         and (s.inactive_date is null or s.inactive_date>sysdate)
                         and v.enabled_flag='Y'
                         and (v.start_date_active is null or v.start_date_active<=sysdate)
                         and (v.end_date_active is null or v.end_date_active>sysdate)
                         then 1 end)
            from apps.ap_suppliers v join apps.ap_supplier_sites_all s on s.vendor_id=v.vendor_id
            where v.segment1=:supplier and s.org_id=:ou"""


def check(cursor):
    cursor.execute("SET TRANSACTION READ ONLY")
    cursor.execute(IDENTITY)
    if cursor.fetchone() != EXPECTED:
        raise SystemExit("STOP: unexpected database, container or service. No supplier query ran.")
    print("TEST identity matched: CDBDEV / DEV / dev")
    cursor.execute(COUNTS, supplier="87701", ou=105)
    values = cursor.fetchone()
    print("Suppliers: %d   Sites: %d   Eligible pay sites: %d" % values)
    if values != (1, 10, 3):
        raise SystemExit("REVIEW: counts differ from the TOAD pilot. Check for changes in TEST.")
    print("PASS: TEST counts match the TOAD pilot. No import performed.")


def read_tns(directory, inspect):
    import oracledb

    path = directory / "tnsnames.ora"
    try:
        if re.search(r"(?im)^\s*ifile\s*=", path.read_text(encoding="utf-8-sig")):
            raise SystemExit("Paste the TEST entry itself, without IFILE includes.")
        params = oracledb.ConnectParams(config_dir=str(directory))
        aliases = params.get_network_service_names()
        if len(aliases) != 1:
            raise SystemExit(f"Save exactly one TEST alias in {path}.")
        params.parse_connect_string(aliases[0])
    except (OSError, UnicodeError, oracledb.Error, ValueError) as exc:
        raise SystemExit(f"Cannot read the TEST alias in {path}. Check name and parentheses.") from None
    print(f"Alias: {aliases[0]}   Protocol: {params.protocol}   Port: {params.port}")
    print(f"Service: {params.service_name}   SID: {params.sid}")
    if inspect:
        print("Local file check only. No connection attempted.")
        return
    if params.service_name not in ("DEV", "dev") or params.sid:
        raise SystemExit("Expected SERVICE_NAME=dev. Confirm the TEST descriptor with the DBA.")
    if params.protocol == "tcp":
        if aliases[0].upper() != "DEV" or params.https_proxy or not isinstance(params.host, str) or not isinstance(params.port, int):
            raise SystemExit("Expected a single direct DEV listener.")
        expected = {
            "NAMES.DIRECTORY_PATH=(TNSNAMES)",
            "SQLNET.ENCRYPTION_CLIENT=REQUIRED",
            "SQLNET.ENCRYPTION_TYPES_CLIENT=(AES256,AES192,AES128)",
            "SQLNET.CRYPTO_CHECKSUM_CLIENT=REQUIRED",
            "SQLNET.CRYPTO_CHECKSUM_TYPES_CLIENT=(SHA512,SHA384,SHA256)",
            "SQLNET.OUTBOUND_CONNECT_TIMEOUT=8",
        }
        try:
            lines = (directory / "sqlnet.ora").read_text().splitlines()
            if {line.replace(" ", "") for line in lines} != expected or len(lines) != len(expected):
                raise SystemExit("STOP: unexpected TEST network policy.")
            os.environ["TNS_ADMIN"] = str(directory)
            oracledb.init_oracle_client(config_dir=str(directory))
            if oracledb.is_thin_mode():
                raise SystemExit("STOP: native client required for TCP.")
        except (OSError, oracledb.Error) as exc:
            raise SystemExit("STOP: check the private Oracle Client and TEST sqlnet.ora.") from None
        print("Oracle Client", oracledb.clientversion(), "configured to require encryption and integrity.")
        return oracledb.ConnectParams(host=params.host, port=params.port, service_name=params.service_name,
                                      protocol="tcp", tcp_connect_timeout=8, retry_count=0)
    if params.protocol != "tcps":
        raise SystemExit("Unsupported listener protocol.")
    if not isinstance(params.host, str) or not isinstance(params.port, int) or params.https_proxy:
        raise SystemExit("This check requires a single direct TEST listener.")
    if not params.ssl_server_dn_match:
        raise SystemExit("Use a TEST descriptor with certificate name verification enabled.")
    params.set(ssl_server_dn_match=True, tcp_connect_timeout=8, retry_count=0)
    return params


def verify_apps_target(params, directory):
    try:
        approved = (directory / "dev-endpoint").read_text().strip()
    except OSError:
        raise SystemExit("Missing approved DEV endpoint.") from None
    if (params.protocol != "tcp" or params.service_name not in ("dev", "DEV")
            or f"{params.host}:{params.port}" != approved):
        raise SystemExit("STOP: endpoint differs from the approved DEV listener.")
    print(f"One-time APPS TEST session at {approved} / {params.service_name}.")
    if input("Confirm authorized TEST endpoint by typing CDBDEV: ").strip() != "CDBDEV":
        raise SystemExit("Cancelled before login.")


def main(refresh=None):
    import oracledb

    parser = argparse.ArgumentParser(allow_abbrev=False)
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--inspect-tns", action="store_true")
    mode.add_argument("--tns", action="store_true")
    mode.add_argument("--check-client", action="store_true")
    mode.add_argument("--apps-test", action="store_true",
                      help="Interactive DEV supplier count check only. No saved APPS login.")
    args = parser.parse_args()
    directory = Path.home() / ".config" / "epayment-erp-test"
    if args.inspect_tns or args.tns or args.check_client or args.apps_test:
        params = read_tns(directory, args.inspect_tns)
        if args.check_client:
            print("Client check only. No connection attempted.")
            return
        if args.inspect_tns:
            return
    if not sys.stdin.isatty():
        raise SystemExit("Use an interactive terminal.")
    if not (args.tns or args.apps_test):
        host = input("DBA-confirmed TEST TLS hostname: ").strip()
        port = input("TEST TCPS listener port: ").strip()
        if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9.-]*", host):
            raise SystemExit("Enter the TEST certificate hostname only.")
        if not port.isdecimal() or not 1 <= int(port) <= 65535:
            raise SystemExit("Invalid port.")
        params = oracledb.ConnectParams(host=host, port=int(port), service_name="dev",
                                        protocol="tcps", ssl_server_dn_match=True,
                                        tcp_connect_timeout=8, retry_count=0)
    if args.apps_test:
        verify_apps_target(params, directory)
        user = "APPS"
    else:
        user = input("TEST reporting username: ").strip()
        if user.upper() != "XXBNR_PORTAL_RO":
            raise SystemExit("Use XXBNR_PORTAL_RO for the reporting check.")
    try:
        with warnings.catch_warnings():
            warnings.simplefilter("error", getpass.GetPassWarning)
            password = getpass.getpass(f"TEST {user} password (hidden): ")
        if not password:
            raise SystemExit("Cancelled before login.")
        try:
            connection = oracledb.connect(params=params, user=user, password=password)
        finally:
            del password
        with connection as db:
            db.call_timeout = 30000
            try:
                with db.cursor() as cursor:
                    if refresh is None:
                        check(cursor)
                    else:
                        db.call_timeout = 180000
                        refresh(cursor)
            finally:
                db.rollback()
    except (getpass.GetPassWarning, EOFError):
        raise SystemExit("Cannot prompt securely. Use a private interactive terminal.") from None
    except oracledb.Error as exc:
        code = getattr(exc.args[0], "full_code", "Oracle connection error")
        raise SystemExit(f"STOP: {code}. Check the TEST listener, encryption and reporting grants with the DBA.") from None


if __name__ == "__main__":
    main()
