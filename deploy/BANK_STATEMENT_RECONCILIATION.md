# Bank statement reconciliation: Finance rules and deployment

Rule version 2 — 20 November 2026.

Open **Reconciliation > Bank statements & invoices**. This workflow connects a bank statement entry to an existing payment-response row and its invoice details. It runs alongside the ERP cash-book/account-master workflow. It does not create payment records, change dashboard payment totals, post journals or certify the bank account as reconciled.

## Operating sequence

1. Process the ICICI/SBI payment-response files for the statement period under the same upload owner.
2. Upload the detailed statement. The account must agree exactly with the response debit account, including leading zeros.
3. Run matching with the appropriate date tolerance: three calendar days by default, configurable from zero to seven.
4. Inspect automatic matches, reference comparisons, unmatched entries and balance warnings.
5. Finance may approve eligible review candidates after checking their supporting evidence and recording a reason.
6. Obtain missing/corrected statement entries and missing payment responses, then rerun. Export the filtered results with the decision and approval evidence.

A statement with status **Completed** has finished processing. Its balance warning remains open until a corrected statement resolves it.

## Input contract

- XLSX/XLS or CSV; one bank account and one worksheet per file.
- Required columns: Value Date, Description, Cr/Dr and Transaction Amount(INR). Optional evidence: No., Transaction ID, Txn Posted Date, Available Balance(INR).
- Accepts the supplied detailed Finance layout, including report headings before the column header. The download on the upload screen provides a sample CSV.
- Account comes from the Transactions List/account header. If absent, enter it explicitly. An entered account cannot replace a contradictory header account.
- Account/reference digits remain text. Values must be INR, directions DR/CR, and amounts valid to two decimal places. Genuine extra decimal places are rejected; Excel binary-number residue is handled at currency precision.
- Limits: five files per upload, 10 MB and 10,000 entries per file. Uploads commit atomically; invalid rows report their source row.
- Statement transaction IDs are retained as evidence, not treated as globally unique references. Repeated internal IDs in the supplied file do not by themselves imply duplicate transactions.
- Both the statement and payment responses must belong to the same owner. The data.all permission allows visibility across owners; it does not enable cross-owner matching.
- Demo and soft-deleted payment rows are excluded. A missing response month produces unmatched entries, not invented invoices.

## Reference extraction and comparison

All extracted references retain their source spelling/digits after case standardisation. Alternative comparison keys never overwrite the original reference or account.

| Statement narration | Extracted type | Matching treatment |
| --- | --- | --- |
| CMS/001234567890/... | CMS | Exact typed comparison first |
| NEFT/IN42612257364821/... or recognised ICICI UTR shape | UTR | Exact comparison with response UTR/reference evidence |
| RTGS/ICICR22026050216047316/... | UTR | Exact comparison |
| INF/INFT/044313965051/... | INFT | Exact typed comparison; an identical bare number is review-only |
| GIB/002064611061/... | GIB | Exact typed comparison; an identical bare number is review-only |
| GIB/.../DTAX/26050700184654ICIC | TAX | Additional typed bank-tax reference; not labelled as a UTR |
| BIL/ONL/001207173098/... | BIL | Exact typed comparison; an identical bare number is review-only |
| NTS/...:SFMS | BANK_SERVICE | Retain service evidence; no automatic invoice allocation |

Payment-side fields searched: payment_ref_no, customer_ref_no, instrument_no, utr_bank_remarks and transaction_id. Labelled references are extracted from these fields, including recognised UTRs followed by bank confirmation text.

**CMS padding is an alternative, never an automatic assumption.** For example, statement CMS/001234567890 and response CMS1234567890 may produce a candidate through a separate zero-padding comparison key. Without another exact typed reference corroborating the same payment, Finance must review it. Bare numeric references without a response channel label also require review.

Leading-zero comparison applies only to CMS candidate lookup. It never applies to bank accounts, UTR, INFT, GIB or BIL identifiers. Vendor names, IFSC codes, unlabelled narration amounts/account numbers and approximate string similarity are not sufficient payment references.

An exact typed reference takes precedence over weaker alternatives. If different resolved references point to different payments, the engine does not pick one by amount or similarity.

## Decision rules

Apply these rules in order:

| Rule | Required evidence or condition | Result |
| --- | --- | --- |
| R01 | Identical source entry already imported in an active statement | Duplicate; no allocation |
| R02 | Return/reversal wording | Return review; no allocation |
| R03 | Credit, explicit charge/tax or NTS/SFMS service entry | Retain in its separate category |
| R04 | No supported payment reference | No supported reference; no amount-only matching |
| R05 | Exact owner, selected bank and complete debit account | Candidates outside this boundary cannot participate |
| R06 | Value Date within ± selected days of liquidation date, falling back to transaction date | Outside-window candidates do not qualify |
| R07 | Resolved references agree on at least one candidate | Conflicting references remain ambiguous |
| R08 | Exactly one individual candidate has the exact amount | Multiple candidates remain ambiguous; differing amounts remain unallocated |
| R09 | Imported payment outcome is successful | Pending/rejected/invalid/unknown outcomes cannot be allocated |
| R10 | No credit/return shares the reference within the date tolerance | A possible reversal holds the debit for review |
| R11 | Exact typed reference evidence and no adjacent balance break | Automatic match, subject to allocation controls |
| R12 | Only CMS padding/untyped reference evidence, or the entry borders a balance break | Review candidate; suggested invoice is not allocated |
| R13 | Payment already claimed or proposed by another entry | Ambiguous; no second allocation |
| R14 | Financial checks pass and an eligible review candidate is approved against current evidence | Match with a recorded Finance approval |

If a qualifying payment lacks invoice_id, the result is **Payment found, invoice missing**. The original combined invoice/date field is retained; the system does not guess how to split it.

No batch summation, partial allocation, automatic fee netting, FX conversion, vendor-name inference or fuzzy reference allocation is performed. Distinct invoices sharing a reference remain separate candidates. More than 200 candidates for a reference require manual investigation.

### Decision flow

~~~mermaid
flowchart TD
    A[Import statement and validate account] --> B[Extract and classify source entries]
    B --> C{Eligible outgoing payment reference?}
    C -- No --> D[Retain credit, charge, service, return or no-reference result]
    C -- Yes --> E[Search same owner, bank and exact account]
    E --> F{Unique reference, amount, date and successful response?}
    F -- No --> G[Unmatched, conflicting or failed-control result]
    F -- Yes --> H{Return or allocation conflict?}
    H -- Yes --> G
    H -- No --> I{Exact typed reference and no adjacent balance gap?}
    I -- Yes --> J[Allocate payment and show invoice details]
    I -- No --> K[Show review candidate with evidence]
    K --> L[Authorised Finance review and reason]
    L --> M{Fresh evidence still agrees and claim is available?}
    M -- Yes --> J
    M -- No --> N[Reject approval and refresh review]
~~~

## Balance and source-completeness controls

Check consecutive running balances in original source order using integer paise:

**Expected balance = previous available balance + credit − debit.**

For each difference, display source row, expected balance, actual balance and difference. Flag that row and the immediately preceding source entry for review. Unaffected entries may match; the statement-level completeness warning remains visible even after individual candidates are approved.

Source No. jumps forward within the same Value Date are recorded as diagnostics. Number resets are allowed. A numbering gap can indicate omitted entries or a bank numbering convention; it does not establish the cause or block matching on its own.

The opening balance is derived from the first entry, not independently certified by the bank. Missing balances prevent the corresponding consecutive checks. Passing available checks alone does not prove a complete statement.

### Findings from MAY 26.xlsx

The actual supplied workbook was checked in isolation, without adding its entries or synthetic invoices to live/local payment totals:

| Measure | Observed result |
| --- | ---: |
| Statement rows | 1,489 |
| Debit entries | 1,214 |
| Credit entries | 275 |
| Gross debits | INR 17,170,721,931.96 |
| Gross credits | INR 16,237,395,207.66 |
| Debit entries eligible for reference matching | 1,128 |
| Explicit charge/tax entries | 49 |
| Return/reversal entries | 33, including 3 credits |
| Other credits | 272 |
| NTS/SFMS service entries requiring investigation | 7 |

The new parser recognises 29 INFT, 90 GIB and 5 BIL entries: 124 additional debit entries with supported references compared with the previous CMS/UTR extraction.

| Source row | Balance difference: actual minus expected |
| --- | ---: |
| 214 | INR −441,164.00 |
| 216 | INR −15,265,411.00 |
| 220 | INR −451,348.00 |
| 592 | INR +19,399,752.89 |

Rows 213–214, 215–216, 219–220 and 591–592 border these differences. Numbering gaps were also observed at rows 214, 216 and 220. These observations do not identify the cause.

**Reference coverage is not an invoice-match rate.** The available actual local payment responses cover November, not May. Real May invoice results require the corresponding May response data. An isolated synthetic May response demonstrated that an unaffected source row can match; that test invoice is not a real invoice.

## Review approvals and audit

- A separate reconciliation.approve right controls approvals. Administrators receive it by default; other users need an explicit grant under Users & rights. Adding a note does not grant approval.
- Select 1–50 eligible review candidates on the current page and provide a nonblank reason, up to 4,000 characters. The form appears only when that page contains eligible candidates.
- Approval recomputes matching under the statement owner's lock and within a database transaction. Queued, running, superseded or unprocessed statements cannot be approved.
- The submitted evidence signature must agree with the newly evaluated candidate. It binds the line/source reference, account, amount, direction, date, candidate, invoice evidence, rule version, date tolerance and relevant balance evidence.
- Any changed evidence, failed financial check or conflicting claim rejects the whole approval batch. No selected entry is partially approved.
- A valid approval records actor, time, reason and signature. It cannot override the account, amount, date, success, return, ambiguity or allocation controls.
- Reruns retain valid approvals. Changed evidence invalidates them, releases their allocation where appropriate, and writes an audit event. Historical approval events remain available.
- Owner locks and unique claim keys prevent reuse across overlapping statements. Version-1 claim identities remain compatible; a changed reference/invoice also cannot evade a claim on the same response row.
- Original private files, source rows, hashes, reference evidence, invoice snapshots and review notes are retained. Imports, runs, changed results, notes, approvals, invalidations and exports are audited.
- CSV export includes source sequence, decision, reference comparisons, approval actor/reason/time and the unresolved statement balance warning. Import account/reference/invoice columns into Excel as Text to preserve zeros.

Review entries under the Review required filter. Amount differences, conflicting references and possible returns need source correction/investigation; they do not offer forced approval.

## Corrected statements and existing imports

Use **Import a corrected copy of this statement** after Finance supplies a corrected file. The replacement must have the same owner, bank, account and full date period and no detected balance breaks. Original files and historical results remain available with status Superseded. Old allocations are released only when the replacement import commits. Superseded statements cannot rerun. An ordinary upload of identical file bytes reuses the original import.

Rerunning an older import re-extracts references from retained narration and applies per-entry balance review. Source numbering diagnostics are captured for newly parsed files; an older import without retained No. values cannot reconstruct them merely from narration.

## Server handoff

1. Back up the production database and private uploads.
2. Deploy the application code and built assets through the existing release process. Preserve the server .env, APP_KEY, database and storage. Exclude .local, local backups, credentials and synthetic test fixtures.
3. Apply migrations before exposing the upgraded interface. The initial statement migration creates bank_statements, bank_statement_lines and statement_payment_claims. The additive 2026_11_20_000001_add_statement_review_approvals migration adds source sequence and approval evidence.
4. Refresh application caches and restart supervised queue workers so they load the new rules.
5. Grant approval rights to the intended Finance reviewers, validate representative statements in staging, then rerun existing imports.

~~~sh
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan queue:restart
~~~

Do not run migrate:fresh or replace the production database with a local copy. Use **dev/artisan.php** for local commands so the copied server environment is never loaded.

Matching uses the existing durable queue and chunks response reads in groups of 1,000. Workers must allow a 3,600-second job timeout; the queue retry/visibility interval must exceed it (current default 3,660 seconds). Shared workers need shared cache locks and private storage. Monitor failed/stale queued work. After a hard crash, verify no worker is active before recovering an abandoned run.

Review approval re-evaluates the statement in a synchronous request. Validate web-request timeouts and realistic statement sizes in staging as well as worker capacity. Local tests do not establish server throughput.

## Verification completed

- SQLite: 107 tests, 525 assertions, passed.
- Disposable MariaDB on port 13306: 107 tests, 525 assertions, passed; test instance stopped afterward.
- Actual Finance workbook: 1,489 rows, original totals, four balance gaps and three sequence gaps checked. Isolated synthetic response test: 12 assertions passed.
- Includes 1,200-payment chunk-boundary coverage, account/owner isolation, padded/typed/untyped references, ambiguous references, returns, stale approval rollback, claim reuse, legacy identity compatibility and approval access rights.
- Production asset build, route caching and Blade compilation passed.
- Browser check passed for candidate review, approval, reason in CSV, filtering, and responsive widths 320, 390, 700, 1024 and 1440 pixels. No browser errors or page/currency overflow. The empty approval form was subsequently hidden when no eligible candidates remain.
- Local database backed up before the additive migration. Local queue worker restarted with the new rules.
- Temporary browser-test statement and response removed; checksum of original payment rows unchanged.
- No remote migration or deployment was performed.
