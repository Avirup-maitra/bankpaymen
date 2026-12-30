# ERP TEST supplier pilot

See [DEV AP dashboard and invoice entry](DEV_AP.md) for all three operating units and the standard workbench review.

Keep production ERP disconnected. Use a read-only ERP TEST session and the isolated CLI runner. Never upload this export to the shared supplier master. No scheduling, gateway settings or .env changes are needed for this file test.

1. Run query A from oracle-scripts/dev_invoice_workflow/15_toad_test_instance.sql. Confirm the database unique name, container and service against the DBA's TEST inventory. Database names or a CSV label alone cannot prove the source. Stop if the TEST service cannot be distinguished from production.
2. Run query B in that same TEST session without binds. Export every result row with the original headers to a private UTF-8 CSV. Zero rows may mean the supplier is absent from the clone. Check the session and TEST data before changing the scope.
3. Run from the repository root in a separate shell. Both the query and the runner expect CDBDEV / DEV / dev from the reported TOAD session. Do not supply credentials.

```bash
(
  source app/Modules/DevInvoiceWorkflow/Tests/runtime.sh || exit 1
  export ERP_PILOT_CSV='/private/path/test_87701.csv'
  php -d opcache.enable_cli=0 vendor/bin/phpunit app/Modules/DevInvoiceWorkflow/Tests/InvoiceTest.php --filter test_erp_test_instance_supplier_pilot
)
```

Require the printed site and payable counts for the actual file. Without ERP_PILOT_CSV the test uses synthetic fixtures only. Compare against the TEST result for supplier 87701, OU 105. Verify both loads, no duplicate rows and empty temporary tables after rollback. This checks the importer, not network connectivity, automated synchronization or Oracle posting.

Next test a TEST-only gateway with read-only permissions, independent source identity checks and separate test storage. Reconcile tax, MSME, bank and supplier-site data, including changed and inactive records. Validate retries and rejected inputs before scheduling. Test outbound operations separately against TEST with explicit authorization. Production configuration remains a separate decision after TEST sign-off.

## Interactive TEST listener check

From the portal server as apppay, run `bash /var/www/pay_transaction/app/Modules/DevInvoiceWorkflow/Tests/check_erp_test.sh`. The private diagnostic environment uses python-oracledb 26.2.0. On a separate authorized Linux test host with Python venv support, recreate it from the module directory with `python3 -m venv Tests/.runtime/oracle-qa/env` followed by `Tests/.runtime/oracle-qa/env/bin/python -m pip install --only-binary=:all: oracledb==26.2.0`.

Use the dedicated TEST reporting login and DBA-confirmed TLS listener. For TCP use the dedicated TEST native client configuration described below.

For the saved DEV alias, run the same shell script with `--check-client` to validate local configuration offline, then `--tns` to prompt for the DBA-provided read-only user. The private Instant Client 23.26.4 loads only for this diagnostic. The private sqlnet.ora requires AES encryption and SHA-2 integrity over TCP. Stop on policy mismatch or failed negotiation. Confirm the approved endpoint and network route with the DBA before logging in. A local check does not verify server identity, reachability or encryption negotiation.

## One-time DEV operator diagnostic

An authorized TEST administrator can run `bash app/Modules/DevInvoiceWorkflow/Tests/check_erp_test.sh --apps-test` from the repository root in a private, trusted terminal. This path uses the saved DEV alias, private dev-endpoint file and mandatory Oracle native encryption and integrity settings. Check the displayed endpoint against the DBA's TEST inventory before confirming CDBDEV. Native encryption and endpoint comparison do not authenticate an Oracle instance like a verified TLS certificate. Database identity is available only after authentication. If the host or route is untrusted, stop.

Only the fixed identity and supplier count queries run inside a read-only transaction, followed by rollback and disconnect. The APPS account retains its underlying privileges. Never put the password in Laravel, scripts, command-line arguments or scheduled jobs. The ordinary --tns path still requires the reporting user. The operator pilot does not enable any portal action or remote posting.

## TEST control centre for all three operating units

Open /dev-module/invoices/integration using the named portal administrator. From an authorized private terminal on the portal host run

```bash
bash /var/www/pay_transaction/app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --all
```

Verify the approved TEST endpoint before typing CDBDEV. The terminal reads the TEST APPS password once without saving it. A successful count diagnostic does not authorize a background login. The refresh is manual and has no scheduled job. Login and listener errors appear in the terminal before snapshot history starts. No production endpoint should be configured here.

After login the runner serializes refreshes with a local lock. The same read-only transaction verifies the session, captures the Oracle date and executes the four fixed queries in 19_test_supplier_snapshot.sql. Review any query changes and update the pinned SHA-256 in Integration/test_snapshot.py after testing. Only the local SQLite snapshot and summary files in storage/app/private/dev_invoice_workflow/erp-test are published. The web viewer needs directory traversal and read access to the published files, with no Oracle credentials. The web form can read these snapshots for local MOCK drafts. Refresh never writes to dev_inv_suppliers, dev_inv_sites, vouchers or AP mirrors.

Use --org 103, --org 104 or --org 105 to limit a run. Without --all the default refresh reads suppliers only. Use --accounting for just the accounting data. Each dataset and OU gets its own verified read-only transaction and atomic publication. A failure stops subsequent reads. Check each timestamp and rerun the affected unit. OU 105 retains the original files. The 103 and 104 subdirectories are independent. Never add supplier or bank counts across OUs as global records can apply to multiple units.

Each supplier has at least one site in the selected OU, including inactive sites. Eligible counts use only active supplier, active site and pay-site flags. A hold or an expired owner still needs review before any payment. Counts of MSME registrations describe presence only. Bank assignments cover the OU and applicable supplier-level payees with masked references and ownership counts. GST rows show primary state prefixes and registration keys only. Oracle site references are not automatically applied to invoices.

Use Reload status after completion. Search by number, vendor ID or name. Click a supplier number to review its details. Results are capped at 25 suppliers per search and 100 records per detail grid. Counts cover the full snapshot. Added, updated, unchanged and absent counts compare the two most recent successful snapshots. No rows are removed from the portal master. A duplicate key or invalid reference rejects the entire new snapshot and preserves the previous one. The last 30 refresh attempts are retained locally. A killed process can leave Running in history, so verify the terminal before restarting.

For unattended scheduling provision a separate approved integration identity with read access to the required reporting objects. Scripts 16–18 cover only the two-object count pilot. No background APPS password or stored secret is used.

## Accounting refresh and invoice preview

Use ERP integration → Accounting & ageing. The command for a separate interactive refresh is

```bash
bash /var/www/pay_transaction/app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --accounting
```

This reads each selected OU’s ledger, the chart definition, period statuses, value set descriptions, aggregated outstanding payment schedules and all CCIDs on chart 101. The full chart may be large. The operator should allow the terminal to finish. Each refresh checks CDBDEV, DEV, dev, ledger 1001, currency INR, chart 101 and the eight expected value sets. Each accounting snapshot uses one read-only transaction. The clock for ageing is Oracle SYSDATE. Totals include signed credits and payment schedule holds. Exclude cancelled invoices and zero balances. Bucket counts, signed decimal totals and held counts reconcile per invoice currency before publication. Failure leaves the previous accounts.sqlite untouched. The SHA-256 in Integration/accounting.py binds the reviewed SQL in 20_test_accounting.sql.

Supplier and accounting snapshots are independent. Compare both timestamps before reviewing an invoice. Search by supplier number and choose a GL date. Use a job or account code to list up to 100 combinations or enter a single CCID. SITES-OU uses SBU job mappings. HOWRAH-OU allows only job 88888 from SBU-III. CORPORATE-OU has no SBU and directly uses job 99999. The CORPORATE label is an internal workflow routing key. A job on the GL chart by itself does not grant an SBU access. The preview requires a unique job mapping, valid eight-segment syntax, posting flags, effective dates, an enabled detail value under the account control and a matching non-adjustment period open in AP and GL. Active pay sites are checked against supplier ownership. Enter positive standard invoice lines in INR and signed split amounts. Values must balance exactly to two decimals. No auto-correction.

A passing preview does not validate a supplier invoice number, purchase order, tax, bank eligibility, Oracle cross-validation rules or posting. It neither stores a voucher nor invokes any ERP write API. The MOCK voucher entry and Oracle interface package remain separate. Review multi-distribution interface support and obtain approval for TEST writes before attempting submission.

## Draft to approval

In Accounting & ageing choose the OU, supplier number and GL date. Choose New TEST draft. For a controlled batch, create it in Batches with the correct unit, currency, count and total, then choose TEST master voucher. The workbench uses the TEST vendor and site IDs, checks holds and defaults terms from the site with supplier fallback. The liability CCID comes from the pay site. Refresh accounting to enable term names, effective dates, project values and additional ageing details. Older OU 105 files provide terms IDs and GL combinations only.

Use a CCID or the eight segments. The picker uses the GL date at page load. Server checks use the actual header and distribution dates. Each line must balance. For a net item with signed deductions avoid a second header deduction. Tax arithmetic uses the supplied base and rate. GSTINs must be entered manually for India VAT since the read-only extract hides identifiers. Check attachments and validate, then save. Submit the whole batch together. Simulations remain local and cannot be released to Oracle.

## Oracle TEST readiness and reconciliation

Run 22_test_ap_readiness.sql as separate SELECTs in TOAD TEST. Use 24_test_ap_argument_check.sql for object counts and masked historical argument checks. Ask the DBA to confirm custom objects, the source lookup, APXIIMPT arguments and ownership and propagation of the proposed REFERENCE_KEY5. Existing AP data uses ATTRIBUTE15. Check 28_test_ap_reference_keys.sql and keep writes disabled until clearance. Review scripts 01–03 with the DBA before installation. The package maps one CCID per line. Confirm a supported approach for multiple distributions, liability, tax flexfields and withholding before enabling writes. No gateway is enabled. Production is outside this pilot.

The voucher details page includes a per-reference terminal command using --org and --status. This uses 23_test_ap_status.sql with binds in a verified read-only session. Check the timestamp after each run. Only a unique AP header with matching reference, vendor, site, invoice number, date, OU, liability CCID, currency and amount can match. A rejection, cancellation, conflicting evidence or pending interface row stays visible. This check leaves the workflow unchanged and does not establish accounting or payment status.
