"""Read DEV application and installation metadata. Never enables a write path."""
from pathlib import Path
import hashlib

ROOT = Path(__file__).resolve().parents[4]/'oracle-scripts/dev_invoice_workflow'
SETUP = ROOT/'39_dev_apps_setup.sql'
INSTALL = ROOT/'37_test_split_install_status.sql'
SETUP_HASH = 'e1d3168f2c577f170c1ca3fda9e2db5b2fc146d30788c51df54d92523a4f93cd'
INSTALL_HASH = 'c6231cfcdee2ad307095d9270aa4796c1a448140407ddf8c457ceb01aff0f784'
FIELDS = ('edition', 'source_rows', 'active_source', 'import_program', 'sites_resp', 'ledger_units')
NAMES = {'XXBNR_WEB_INV_'+suffix for suffix in ('HDR_STG','LINE_STG','HDR_S','LINE_S','BATCH_S')}


def check(cursor, source):
    failed = source['Failed']
    sql = source['queries'](SETUP, SETUP_HASH, ['setup'])['setup']
    raw = INSTALL.read_bytes()
    if hashlib.sha256(raw).hexdigest() != INSTALL_HASH:
        raise failed('Review installation query before use')
    cursor.execute('SET TRANSACTION READ ONLY')
    cursor.execute(sql)
    row = cursor.fetchone()
    if not row or not row[0]:
        raise failed('Expected APPS on CDBDEV / DEV / dev with a current edition')
    result = dict(zip(FIELDS, row, strict=True))
    cursor.execute(raw.decode().strip().removesuffix(';'))
    rows = list(cursor)
    if (len(rows) != 5 or {r[1] for r in rows} != NAMES
            or any(r[0] != row[0] for r in rows)
            or len({r[6:] for r in rows}) != 1):
        raise failed('Ambiguous installation evidence. Review script 37 with the DBA.')
    result.update(base_valid=sum(r[2]=='VALID' for r in rows),
                  mapped=sum(r[5]=='OK' for r in rows),
                  apps_collisions=sum(r[5]=='APPS COLLISION' for r in rows),
                  valid_parts=rows[0][6], disabled=rows[0][7], captured=source['now']())
    source['publish'](source['STORE']/'setup-summary.json',result)
    print('DEV setup snapshot only. No writes to EBS.',result)
