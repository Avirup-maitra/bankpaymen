# ERP cash-book reconciliation release — 7 November 2026

## Automatic ICICI workflow — 5 December 2026

New ICICI two-book/three-way runs use engine v5 by default (`ICICI_AUTOMATIC_BRS=true`). This supersedes the v4 confirmation workflow below for new ICICI runs. Qualifying allocations are finalized immediately; the workspace and CSV distinguish **Auto-Reconciled** from **Non-Reconciled (Manual Action Required)**. There is no Ready to Confirm queue for these runs. Historical sessions retain their snapshots and link to newer runs of the same files. SBI and the older response-only workflow are unchanged.

`IciciReconciliationRules` implements complete/legal/truncated party identities, constrained employee payroll abbreviations, paid H2H check-to-UTR links and differing internal CMS sequences, purpose-specific statutory/card/agency references, 4–15-day delayed clearing, net payroll batches, unique bank splits, equal-count groups, SISO fees with separate CGST/SGST, NTS LC principal/fee families and same-day transfer groups. Candidates are proposed before allocation; competing ERP, bank or H2H claims cannot be consumed by iteration order. Primary date-window evidence takes precedence over delayed fallback. Candidate and subset limits fail closed.

Every allocation requires exact account scope, exact signed paise and eligible dates. Group evidence retains every member; it does not invent invoice-to-tranche links. Rejected H2H responses, conflicting typed references, source-break-adjacent candidates, unsupported phonetic similarities, amount differences and ambiguous splits remain exceptions. Resolve source coverage or identity problems and rerun; annotations do not silently promote exceptions. Sweep facilities, duplicate source rows and period exclusions remain separately visible. Zero adjusted allocation proof does not clear opening differences or source-file running-balance breaks.

No new schema change is required beyond the v4 reference-index migration below. Deploy all matching services together, rebuild route/view caches and restart workers. The automatic rule flag can be disabled for controlled historical regression testing; it does not alter stored sessions. Local fixture tests exercise the full import-to-reconciliation path and exact-paise/group conservation for the new rules and counterexamples.

## Safety audit update — 5 December 2026

Direct BRS engine v4 implements separate maker/checker approval. The maker is the user who ran the reconciliation, not necessarily the source owner. Even an administrator cannot approve their own run. A checker needs reconciliation.approve and access to the owner's data. Historical runs remain readable, but must be re-run before confirmation.

Approval binds the displayed candidate set, exact source rows, account master, response history, accounting totals and matching-code version. New/revised H2H responses, altered sources, stale page tokens or changed allocations reject the whole approval. The checker must enter their own verification note. Group confirmation is atomic; K:K groups retain all bank and ERP members without inventing invoice-level allocations. Approvals update the selected session snapshots and audit records, not another session's mutable compatibility results. Source errors are not cleared by approving payments.

Before matching, treasury sweeps and pool facilities are removed from operational candidates and retained in their own proof bucket. All unresolved ERP/bank rows remain in the proof. The exact identity is:

    raw proof = bank closing - unresolved ERP DR + unresolved ERP CR
                + unresolved operational bank DR - unresolved operational bank CR
                + excluded sweep DR - excluded sweep CR - ERP closing
    adjusted proof = raw proof - opening difference - statement running-balance breaks

A zero adjusted proof checks conservation of the allocation; it does not certify a reconciled account. Opening differences, statement balance breaks, amount variances and outstanding rows must still be resolved.

Check/name, phonetic, truncated-name, padded-reference, split-tranche, netted salary/TA and delayed-clearing rules remain suggestions. H2H automatic matching additionally requires an exact invoice link and typed bank reference. Conflicting rejected responses prevent automatic confirmation. Every member of a date group must satisfy the date window. Delayed clearing means a later bank date, not an earlier bank date. Same-day equal-count groups require confirmation together. Bank fees differing by even one paise remain amount mismatches.

Full debit account strings are compared exactly for both ICICI and SBI. Shortened or zero-padded SBI aliases are not inferred. Scientific-notation account strings are retained as invalid source evidence, never reconstructed. Existing malformed historical rows are not rewritten.

Apply the December 4 indexes and 2026_12_05_000001_index_brs_response_references.php after the normal backup/staging procedure. Then run:

    php artisan brs:index-responses
    php artisan route:cache
    php artisan view:cache
    php artisan queue:restart

The new command backfills normalized exact reference keys in bounded chunks; imports maintain them and direct BRS indexes any pending rows for its exact account. UTR lookup uses the indexed account/reference table rather than TEXT LIKE predicates. Direct SQL writers outside these import paths must invalidate brs_references_indexed_at when changing reference fields and run the indexing command before reconciliation. Restart supervised workers using the release procedure. Keep .local, all audit workbooks, credentials and SQLite backups out of deployment.

### Confirmed local audit scope and results

Session 7, ICICI 000651000129, 1 April–30 June 2026. Sources: BANK RECON STATEMENT ICICI.xlsx and B_AND_R___Corporate_Cash_Bank__041226.xls. Both source hashes match their imported versions. All 1,023 scoped H2H invoice references were verified at their stored source rows in 73 original files. No queued or failed jobs remained; partial/rejected files represent reported cancellations/rejections, not unfinished uploads.

Independent source arithmetic confirms ERP rollforward difference 0.00; two exact bank duplicates (including a non-consecutive repeat); two July spillover rows; and nine statement balance breaks totalling 658430356.41. The ERP contains one blank-amount salary line, correctly excluded from the 3,876 financial rows. Opening difference 515826534.50 plus source breaks equals raw proof 1174256890.91. Adjusted proof is 0.00. The 866 excluded facility movements have CR-minus-DR net -915252220.91. These source exceptions prevent financial certification.

Rolled-back comparison: unpresented ERP 177 → 164; operational unbooked bank rows 289 → 284; Ready to Confirm ERP 3,546 → 3,598; automatic matches 108 → 70. The 38 removed automatic matches were weak H2H bridges and now require confirmation. Six amount mismatches total 0.08 in absolute paise differences; none were rounded into matches. The final local comparison took 7.884 seconds versus 70.799 seconds before, with 94 MiB process peak including audit snapshots. This is a local sample measurement, not a production concurrency SLA.

Session 7 and its persisted financial rows were preserved; the comparison transaction was rolled back and row hashes verified. Re-run the existing source pair in the application to create a current review session. No finance approvals were executed on real data. Full suite: 198 tests / 1,356 assertions passed on both SQLite and MariaDB 10.4.32. Laravel route/view caches and authenticated desktop/mobile/CSV checks passed. Validate the hosting team's actual MySQL version and production concurrency on staging; MariaDB testing is not a claim of MySQL 8 execution.

## Two-book BRS upgrade — 3 December 2026

The Finance workflow is available at /reconciliation/brs: compare the actual ERP cash/bank book with the actual bank statement. The older response-only workflow below remains available separately. Payment responses support invoice/check-to-CMS/UTR links; they do not replace either source book.

1. Import the account master for the owner of the cash book. Bank type and the complete account number, including leading zeros, must match the statement. Selecting a statement never creates an implied ERP account mapping.
2. Upload both books or pair existing imports. Oracle BI Publisher HTML .xls, binary XLS and XLSX inputs are supported. The supplied Oracle sub-rupee notation .04 is accepted as exactly four paise; extra decimal precision is rejected.
3. Select the reconciliation dates. The default ends at the last statement date in its first calendar month. For the supplied June export this means June 30, with two July 1 entries retained as outside-period rows. ERP opening/cutoff balances include all earlier movements within the source book. Invoice Date is the ERP date used for matching.
4. Inspect source validation before interpreting match totals. Both sides of every unresolved review/discrepancy remain in the accounting proof. The opening difference is shown separately. TALLIED requires a known zero proof, valid source controls and no unresolved financial rows.
5. Import historical payment responses for the period when ERP check numbers differ from CMS/UTR numbers. The bridge requires the same owner, bank, account, exact invoice/check link, exact amount, acceptable date and successful latest response. A newer rejection cannot be bypassed. Exact typed references can auto-match; numeric/untyped or padded references produce review suggestions.
6. Review outstanding entries and download the CSV pack. Review notes are audited annotations and do not change match status or certify a BRS.

All one-to-one and many-to-one proposals are evaluated before allocation. Competing ERP, bank or payment candidates remain ambiguous. A batch requires the exact sum and an acceptable date for every member. Amount/date/party similarity only suggests a match. Broad reference groups are capped at 50 candidates and marked ambiguous, without slicing them into a false unique match. Party suggestions skip amount pools above 200 candidates. No arbitrary subset-sum, split-payment or fuzzy invoice allocation is attempted.

Each new session stores its own ERP result rows in direct_brs_erp_states, alongside the existing bank result states. Re-running a book or adding a review note to another run cannot overwrite its report. Older sessions without snapshots are explicitly labelled; overwritten historical ERP matches cannot safely be reconstructed. Cross-file repeats remain part of a standalone selected statement; exact repeats within that source statement are counted once and running balances are checked again.

### Validation and operational limits

The five supplied Finance files were checked in an isolated database against independent Decimal totals: bank statements have 1,489 April, 1,489 May and 1,457 June source rows; ERP books have 8,351 and 2,567 nonzero rows. Source totals, monthly ERP balances and bank cutoff balances agree with the independent calculation. The supplied bank statements contain unexplained balance breaks, June has two exact repeated entries and out-of-order value dates, and opening differences require prior-period BRS evidence. These conditions deliberately block a clean/tallied result. Prior-period outstanding items are not invented or automatically carried forward from an unverified earlier run.

The larger ERP import reduced from approximately 9.6 seconds / 23,541 queries to 1.2 seconds / 55 queries. Monthly BRS runs took approximately 0.7–1.0 seconds / 38–69 queries in the isolated local SQLite test, without historical response coverage. These are local measurements, not a production SLA. The combined five-file audit peaked near 148 MiB, including the independent oracle data. Configure adequate PHP memory and request timeouts and validate concurrency and populated response-history performance on staging. Direct BRS currently runs synchronously within the existing 10 MB / 10,000-row ERP limits; the older response-matching queue behaviour below is unchanged.

Validation: 175 application tests / 1,204 assertions on SQLite; 66 reconciliation tests / 358 assertions on MariaDB 10.4; a separate original-file audit with 43 assertions; authenticated desktop/mobile pages and the full June CSV export checked. Test reports and original-file benchmark data remain private under .local/.

### Deploying this upgrade

Back up the server database and persistent files. Apply both December 3 migrations in order, including 2026_12_03_000002_preserve_direct_brs_erp_results.php, which adds session snapshots and payment-account lookup indexes. Rebuild Blade/application caches and restart supervised workers following PRODUCTION.md. Re-run older BRS pairs to obtain session snapshots; do not bulk-certify old results.

Only code and normal release assets should go to the hosting team. Preserve the server .env, APP_KEY, database and uploaded files. Do not transfer .local, its test users, source-file audit data, database backup or development credentials. The confirmed Finance account mapping and sample runs were installed only in the local development database.

## Workflow

1. Open Reconciliation and download the account-master sample (Excel or CSV). Replace the illustrative row with your ERP bank name, bank type (`ICICI` or `SBI`) and debit account number. Format account-number cells as **Text**, including leading zeros.
2. Import the master. ERP names are compared after trimming, collapsing spaces and uppercasing. Punctuation remains significant. A conflicting existing mapping aborts the upload; mappings are not silently overwritten.
3. Download the cash-book sample or upload an XLSX report with the header structure shown in the supplied screenshot. The report must have `BANK NAME:` before its table and columns `Invoice Num`, `Invoice Date`, `Vendor Name`, `Check Number`, `Debit`, `Credit`. Choose the outgoing-payment amount column explicitly; Debit is the default for the supplied report. Invoice Date becomes the ERP expected date. Opening/closing balance and total rows are not payment instructions.
4. Upload bank response files through the existing multiple-file bank upload and wait for processing to finish.
5. Run reconciliation with a 0–7-calendar-day tolerance. Inspect each result's account, rule, explanation, source file/row and linked bank response. Review notes do not override matching status.

The flat cash-book template columns are `erp_bank_name,reference,expected_date,amount,beneficiary_name,beneficiary_account_no`. Beneficiary account can be empty when absent from the ERP report. Use the cheque/instrument/reference/UTR number as reference, not the invoice number. Dates should be YYYY-MM-DD; Excel date cells and report dates such as 5-Nov-26 are supported.

## Matching guarantees

- Cash-book entries require a mapping belonging to their owner. Missing mappings remain visible as `missing_mapping`; upload the master and rerun.
- The mapped account must equal the bank response's debit account before any rule runs. No substring, suffix-only or fuzzy account matching is used. A reference found on another debit account in the date window is flagged `account_mismatch`.
- Bank type and owner scope also apply; administrator execution does not match one owner's ERP instruction to another owner's bank files. DEMO files are excluded.
- Automatic matching requires exact amount, a reference match and a transaction date within the selected tolerance. References can match transaction ID, payment/customer reference, instrument number or UTR. ICICI's structured `UTR-Credited on ...` suffix is recognized.
- Beneficiary account, when supplied, must also match. Multiple unindexed candidate rows remain ambiguous. Indexed response history is collapsed to its newest ingested response.
- A response already allocated to another instruction cannot be allocated again, including another row of the same indexed payment history. A shared reconciliation lock serializes matching runs.
- Without a reference match, exact account/amount/date plus beneficiary account or at least 90% normalized name similarity produces a **review suggestion only**, never an automatic reconciliation. Pending/rejected bank responses retain their own outcomes.
- Amount mismatches and ambiguous candidates never become matched. This is one-to-one instruction matching; split payments, fees/netting and many-to-one allocations require a separately reviewed workflow.

## Limits and operation

Master and cash-book uploads accept up to five CSV/XLSX/XLS files together, 10 MB and 10,000 data rows per file, one worksheet per XLSX file. The entire upload commits atomically. Native XLS workbooks and Oracle BI Publisher HTML reports saved as .xls are supported by content detection. HTML is parsed as text tables with external network loading disabled; scripts and styles are discarded. PDFs and screenshots must first be converted to a supported structure. Numeric Excel account cells are rejected because lost leading zeros cannot be reconstructed safely.

Reconciliation uses indexed account/date predicates, chunks of 200 instructions and at most 201 candidate rows per instruction. Runs above 200 instructions use the queue. Keep a supervised worker running. Very broad windows with more than 200 candidates are flagged ambiguous rather than truncated into an automatic match. The UI displays the last run/queued/failure event and per-row results. Refresh to see queued completion.

For multiple workers/hosts use shared cache locks and a durable queue, as described in PRODUCTION.md. Do not run direct custom matching scripts that bypass the service lock. Real production-volume performance still needs staging measurement; row limits are safeguards, not a throughput guarantee.

## Deployment and validation

Apply `2026_11_07_000001_add_erp_account_reconciliation.php` after backup/staging validation. Run `npm ci --ignore-scripts && npm run build`, deploy the generated assets, rebuild Laravel caches and restart workers. The migration was applied only to the local sandbox here. It adds account mappings, match explanations/source fields and reconciliation indexes; it does not reprocess or alter existing bank-response rows.

Tests cover the screenshot-shaped XLSX report, mapping import and rerun, exact account mismatch, date boundaries, owner isolation, duplicate response allocation, atomic multi-file rollback, template downloads, access control, UTR suffixes, amount mismatch and queued runs. Final SQLite suite: 61 tests / 245 assertions. MariaDB full pass before the final two additions: 59 tests / 241 assertions. Desktop and narrow mobile layouts were inspected, with contained table scrolling and no browser console errors. The subsequently supplied Oracle BI Publisher .xls export passed an isolated upload test: seven rows, total 655809.00, ERP bank name and date verified. Account mapping is still required before reconciliation.
