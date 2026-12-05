# Payment response package assessment

Assessment date: 5 November 2026. Based on local source, migrations, copied-file structure inventory and isolated tests. No live server or production database was queried. File counts include copied/archive duplicates and are not counts of unique payments.

## Architecture and data flow

Laravel 12, PHP 8.2+, Blade, Alpine, Tailwind and Chart.js; Laravel Excel/PhpSpreadsheet handles genuine workbooks. MySQL is configured in the copied environment. Queued bulk upload and watched-folder imports feed a shared `BankFileService`, with separate ICICI and SBI parsers. The main dashboard and transactions pages query normalized relational records, not the uploaded files directly.

Manual upload -> extension/size checks -> SHA-256 and filename duplicate check -> private file copy -> `bank_files` record -> `ProcessBulkFiles` job -> bank parser -> transactions/errors -> file summaries -> bulk-session stats and cache -> dashboard/export. Automatic import via `bank:process-files` scans bank-specific inboxes, stores private copies and queues `ProcessBankFile`. Its source archive is marked queued before parsing completes; archive location alone is not proof of successful import.

`routes/console.php` schedules bank import every 15 minutes and TODAY export every three hours. `app/Console/Kernel.php` contains a second legacy schedule definition, but the current Laravel bootstrap uses the modern configuration path. Other older import/export/repair commands exist; consolidate them around the active service rather than assuming their behavior is identical.

## Actual copied formats

Read-only inventory across `storage/app` and `sample files`:

| Structure | Files | Observation |
|---|---:|---|
| ICICI standard report, tab text with `.xls` extension | 7,885 | 26 named columns |
| ICICI packed response, tab text with `.xls` extension | 2,179 | `File_Name`, `DATA_STRING`, `Status`, `Rejection_Reason` |
| SBI tilde-delimited `.txt` | 4,040 | 36,247 physical records; all had 21 split fields |
| Genuine ZIP-based `.xlsx` | 5 | Standard report headers observed in a representative workbook |
| Other `.txt` / `.csv` | 7 / 2 | Not established as supported bank response formats |

All 10,064 copied `.xls` files inspected were tab text, not binary Excel. Code also attempts HTML-table, comma-separated text and OLE XLS inputs, but the inventory did not establish production examples of those variants. Upload UI and watched-folder importer allow ICICI `.xls/.xlsx` and SBI `.txt`; a parser accepting CSV internally does not mean the UI accepts `.csv`.

### ICICI standard report

Observed header order:

1. Transaction type
2. Amount
3. Debit Account no
4. IFSC
5. Beneficiary Account No
6. Beneficiary Name
7. Remarks for Client
8. Remarks for Beneficiary
9. Transaction_id
10. Transaction_Date
11. Invoice_id
12. Invoice_id and Date
13. token_id
14. Email_id
15. Phone
16. Source File Name
17. File Name
18. Payment Ref No
19. Status
20. Liquidation Date
21. Customer Ref No
22. Instrument_No
23. UTR / Bank Remarks
24. Maker ID
25. First Approver
26. Second Approver

`FastIciciBankFileImport` detects the header rather than assuming a fixed row. It normalizes labels, maps values, skips recognized summary rows and inserts batches. Amount > 0, payment reference, parseable transaction date and status Paid are required for `import_status=OK`. Other rows are still stored as rejected transactions plus processing errors. File `total_amount` sums accepted rows only.

Genuine XLSX and intended binary XLS use `BankFileImport`, which assumes heading row 2 and data beginning row 4. This fallback is not equivalent to the fast reader: row-number accounting starts one too high, summary totals are written from a destructor, and packed-response support is absent.

### ICICI packed response

Outer columns: `File_Name | DATA_STRING | Status | Rejection_Reason`. The inner DATA_STRING is pipe-delimited. Current code maps these zero-based positions:

| Position | Current interpretation |
|---|---|
| 0–5 | Transaction type, amount, debit account, IFSC, beneficiary account, beneficiary name |
| 6–7 | Client and beneficiary remarks |
| 9 | Transaction date |
| 10 | Transaction ID, invoice ID and customer reference |
| 11 | Invoice/advice value, instrument number and payment reference; fallback to position 10 only when missing |
| 18 | File name, falling back to outer File_Name |

Outer P becomes Paid and R becomes Rejected. Outer rejection reason is retained. These are implementation mappings, not independently verified bank specifications. Confirm position 11 really is a payment reference/UTR before using it for reconciliation; the code assigns several distinct business meanings to the same positions. Retain a versioned specification and representative sanitized fixtures for each variant.

### SBI response

Tilde (`~`) separators; optional first-row header detected by `Sl. No`. The copied responses include headerless data. Positions below are one-based:

| Position | Field | Stored meaning |
|---|---|---|
| 1–3 | Serial, corporate ID, customer name | Payload; corporate ID also maker_id |
| 4–6 | Transaction type, amount, debit account | Normalized fields |
| 7–9 | IFSC, beneficiary account, beneficiary name | Normalized fields |
| 10–12 | Client remarks, beneficiary remarks, transaction ID | Normalized fields |
| 13–15 | Transaction date, invoice ID, invoice/advice | Normalized fields |
| 16–17 | Email, mobile | email_id, phone |
| 18 | Payment date | liquidation_date |
| 19 | Payment status | bank_status |
| 20 | Payment UTR number | payment_ref_no |
| 21 | Trailing field | Empty in the observed layout; not mapped |

The parser currently accepts at least 19 columns, so missing UTR is allowed. Dates attempt d/m/Y and then Carbon's general parser; observed transaction dates also use forms such as d-MMM-yy. All valid SBI records count as import success regardless of payment status. Invalid records become processing errors only, unlike ICICI, where rejected transaction rows remain queryable. Across copied SBI rows, 34,885 status values were SUCCESS and 1,362 were other values; these are physical-file observations, not deduplicated business totals or a verified status catalogue.

## Storage model

| Entity | Role |
|---|---|
| bank_files | Original name, relative path, SHA-256 unique hash, bank, source, uploader, timestamps, status, counts, amount, bulk session, approval fields |
| bank_transactions | File FK + source row, import status/reason, normalized payment/account/vendor/date/reference fields, decimal(18,2) amount, payload_json, soft deletion, reconciliation timestamp |
| processing_errors | File, optional transaction FK, row, error code and message |
| bulk_upload_sessions | Owner/bank, file IDs, counters, totals, failed files, upload failures and progress status |
| exports_log | Export date/type/name, row counts, success/failure and message |
| users / audit_logs / notifications | Access, event metadata and processing notifications |
| jobs / failed_jobs / job_batches | Queue infrastructure |

Default local disk root is `storage/app/private`; upload keys are `bank_uploads/YYYY/MM/...`. Raw files are retained separately from normalized records and JSON payloads. Copied storage also contains older `storage/app/bank_uploads` paths and backups. Do not flatten these directories or assume every file matches a current DB row. File deletion cascades to its transactions and errors. Transactions have soft deletion; file deletion is not soft deletion.

Money is stored as DECIMAL but parsed/summed using PHP floating point. Payload JSON preserves parsed/mapped values, not necessarily exact original bytes; the retained source file is the definitive input artifact.

## Dashboard and export behavior

Dashboard defaults to yesterday because responses arrive later. Most payment totals use liquidation date, falling back to transaction date. It shows amount, largest/average payments, success rate, status and bank distributions, seven-day/30-day/monthly trends, top debit accounts and beneficiaries, processing counts, management tables and rejected reasons. Non-admin dashboard queries are scoped to files uploaded by that user; automatically imported files with no owner therefore need an explicit visibility policy.

Current charts do not share one definition: daily paid totals accept Paid and SUCCESS; monthly trend accepts only Paid%; some counts omit import_status=OK; bank distribution accepts either transaction date or liquidation date, while other cards use fallback date semantics. Monthly range is anchored to today rather than selected date. These differences can make charts disagree even when SQL executes successfully.

TODAY export actually uses records created yesterday, not necessarily payments settled yesterday, and selects PAID plus import-rejected rows. SBI SUCCESS is not selected by its paid predicate. Case-sensitive SQLite also exposes assumptions hidden by common MySQL case-insensitive collations. ALL export is global. Large exports are chunked into workbooks then merged in memory; this is not true end-to-end streaming.

## Recommended priorities

### Priority 0 — protect correctness and access before expanding charts

- **Export authorization:** `ExportController::exportTransaction` returns a transaction by ID without owner/admin checks. Global export/history endpoints are available to any authenticated user, while ordinary transaction pages apply ownership scope. Add policies consistently and regression-test cross-user access.
- **Identity and disabled accounts:** superadmin permissions depend on an email string; registration is public, User does not implement MustVerifyEmail, and login does not require is_active. Profile email changes and registration must not grant privileged access. Replace email-based privilege with explicit server-managed roles, enforce account status and choose an invitation/verification policy.
- **Silent data loss:** SBI and fallback ICICI batch insertion catch DB errors then discard the failed batch while success counters remain incremented. Propagate failures and derive persisted totals after a successful commit. Distinguish technical failure from bank rejection.
- **Duplicate/retry safety:** file hash uniqueness does not prevent the same payment appearing in different responses or jobs repeating partially committed rows. Add per-file row uniqueness, atomic file claiming and an explicit revision/reconciliation policy; do not blindly deduplicate legitimate status updates by UTR.
- **Replacement deletes history:** BankFileService deletes matching files/DB rows when replacing, including cascaded transactions. If both healthy and broken matches exist, the current broken-match path can enable replacement of all matches. Use immutable versions and transactional metadata changes; filesystem deletion is not rolled back with SQL.
- **Unify payment outcomes:** separate parsing result from payment outcome (paid, pending, rejected, returned, unknown). Preserve SBI invalid-row evidence and reconcile file counts to actual stored records. Apply shared bank-specific status mappings in dashboard, exports and reconciliation.
- **Export completeness:** export code mixes absolute temporary paths with disk-relative Excel storage. Merge failures can fall back to only the first chunk, appearing successful with incomplete data. Fail closed, compare exported counts/totals and test multi-chunk exports and cleanup.

### Priority 1 — parser and operational reliability

- Strictly validate schemas, encoding/BOM, field counts, dates and decimal amounts. SBI strips minus signs before parsing amounts, potentially converting a negative value into a positive one. Avoid binary floats for money; preserve account numbers and long references as text.
- Test standard tab, packed tab, XLSX and every genuinely required format, including malformed inputs, empty/header-only files, footer rows, unknown statuses, invalid dates, retry after partial commit and database failures. The OLE signature check in the fast importer uses non-ASCII source characters rather than explicit binary escapes and needs a genuine binary fixture.
- Replace destructor-based fallback finalization with explicit completion. Make row numbers accurate and stop at end-of-report consistently. Bound error batches even when every SBI row fails validation.
- Align queue retries/timeouts, enforce idempotency and monitor failed/stuck jobs. `ProcessBulkFiles` has a 3600-second timeout but database queue retry_after defaults to 90 seconds unless configured. Current service catches exceptions, so queue infrastructure may regard rejected processing as successful execution.
- Consolidate storage resolution and old commands. Several scripts use different relative/absolute roots; Windows drive-letter paths need explicit handling. Avoid scanning/hashing the entire archive to repair a path during ordinary processing.
- Audit indexes: the 2024 index migration runs before bank tables exist on fresh installs and skips them. Add missing indexes in a new, deliberate migration after reviewing actual MySQL query plans. Preserve deployed migration history.
- Choose a business timezone explicitly; config currently uses UTC. Establish transaction date versus settlement date versus ingestion date semantics before changing reports or backfilling history.
- Approval fields/CLI currently do not gate normal processing or reporting. Reconciliation CLI merely timestamps import-OK rows, including SBI non-success outcomes; it is not matching bank responses against an independent payment instruction/ledger.

### Priority 2 — useful product improvements

- One date-range and bank/account/vendor filter shared by cards, charts, transaction lists and exports, with clickable chart drill-downs that reproduce the exact aggregate.
- Distinct paid amount/count, pending amount/count, rejected/returned amount/count, malformed input count and unknown-status count; show the reporting date basis and last refresh.
- Exception workbench for missing/duplicate references, unknown statuses and rejected records, with source file/row, reason, owner, resolution notes and audited reprocessing.
- Real reconciliation against payment requests/invoices: expected vs received counts/amounts, unmatched payments, partial settlement and aging. Define business keys before implementing.
- Bank-wise success trends, return reasons, settlement turnaround, pending aging, vendor concentration and period comparisons, using consistent outcomes and date semantics.
- Grouped daily SQL queries or summary tables for larger archives; targeted indexes, bounded date ranges, pagination and explicit cache invalidation after imports, deletion and permission changes.
- Move CDN assets into a versioned build, remove redundant documentation/scripts, document active commands, add CI with SQLite plus MySQL, and test backup restoration. Admin configuration currently displays settings but its save action is a placeholder.

## Work completed and limits

Local environment and tests are isolated; schema creation, synthetic ICICI/SBI import, dashboard and monitor checks pass. The login page also returned HTTP 200 through the local PHP server. See LOCAL_DEVELOPMENT.md for commands and deployment precautions.

These are source-backed findings, not a completed remediation of every item above. No production migration, payment-rule change, security-policy change, backup restoration or server deployment was performed. Real-file inventory confirms structures, not end-to-end parser correctness for every record. MySQL staging, full browser interaction, large-file load tests and independent reconciliation totals remain necessary before production release.
