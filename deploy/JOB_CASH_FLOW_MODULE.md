# Job cash flow module

Implemented and verified locally on 1 December 2026. This guide supplements PRODUCTION.md and the existing release instructions. No remote deployment has been performed.

## Open and use

Open /cash-flow from the **Job cash flow** menu. Upload the original ERP workbook, select a saved report, and review its source controls before interpreting the charts.

The supplied workbook is already imported in the isolated local database as report 1: http://127.0.0.1:8000/cash-flow/1. Use the existing local login. The imported source remains private. Local bank transaction records were checked before and after import and were unchanged.

Each workbook is an independent snapshot. An identical file uploaded again by the same user opens the existing report. A different file for the same job and period remains a separate report and is identified as another snapshot; figures are never added across overlapping reports automatically.

## Source format and verified example

Reference: BR Cash Flow Report Prior Period 27-11-26 (1).xlsx.

- SHA-256: a6118f64dfc91201078546643267ecf7818b299e010f32f2a6d4648d23f86e5d
- Worksheet: XXBNR_Cash_Flow_Report_271126-7, 460 rows, eight columns (H is empty). No formulas.
- Job: 71136-IOCL Vallur. SBU: GM(SOUTH) / HEAD (SBU-VIII).
- Declared period in the report: 1 April 2022 to 31 March 2023. The filename date is not used as the accounting period.
- Actual cash activity: 28 July 2022 to 26 December 2023. All 71 entries outside the declared period are retained and flagged.

| Section | Required columns | Example source rows | Treatment |
| --- | --- | --- | --- |
| Monthly summary | SBU, JOB CODE, Period, Amount Received from HO, Fund Transfer from HO to Zone, Site Expense | Header 8; details 9-23; totals 24 | Retain the 15 source months and compare each amount to independently grouped details. |
| BNR Corporate Fund Collection | Invoice Number, Invoice Date, Customer Name, Job Code, SBU, Received Amount | Header 27; details 28-32; total 33 | Five collection entries; activity date is invoice date. |
| Fund Transfer from HO to Zone | Invoice Number, Invoice Date, Vendor Name, Job Code, Zone Bank Code, Transfer Amount | Header 36; details 37-42; total 43 | Six transfer entries; activity date is invoice date. |
| Site Expenses against Fund | Invoice Number, Invoice Date, Vendor Name, Invoice Amount, Cheque Number, Cheque Date, Cheque Amount | Header 46; details 47-457; totals 458 | 411 cheque entries belonging to 389 invoice groups; activity date is cheque date. |

The parser discovers headers and section boundaries; these row numbers document this example and are not fixed import offsets. Metadata includes job, SBU, declared dates, opening balance and reported closing balance.

Expense columns A:D may contain vertically merged invoice cells. Continuation cheque rows inherit invoice data only from a verified matching merge anchor. The invoice amount is stored once at that anchor; each cheque amount is stored separately. Source row and invoice anchor row remain available for tracing entries to the workbook. An invoice group is not assumed to be a globally unique invoice ID.

Cheque references remain text, including leading zeroes and source prefixes. The display removes an Excel text-prefix backtick only; the original source text remains stored and is included in CSV exports.

### Exact source reconciliation (INR)

| Control | Amount |
| --- | ---: |
| Opening report balance | 0.00 |
| Corporate collections | 74,300,367.95 |
| HO to zone transfers | 66,373,376.00 |
| Invoice amounts counted once per expense group | 39,337,241.76 |
| Positive cheque amounts (364 entries) | 144,041,245.44 |
| Signed negative cheque amounts (46 entries) | -148,229,268.24 |
| Net signed site expenses (also includes one zero entry) | -4,188,022.80 |
| Reported and calculated closing balance | 12,115,014.75 |

The supplied report balances using:

    opening + corporate collections - HO to zone transfers - signed site expenses = closing

All 53 source checks pass: four detail totals, three summary-column totals, 45 monthly component comparisons, and the closing-balance comparison. The report still needs review because it contains activity outside its declared period.

The resulting figure is a **report balance**, not a verified bank balance, free cash, profit or forecast. Negative amounts retain their source sign and are labelled signed adjustments. Their business meaning is not inferred as a refund or reversal. Invoice totals are not subtracted from cheque totals to manufacture an unpaid-liability figure.

## Management dashboard

Six charts use parsed transaction details:

1. Monthly corporate collections, HO transfers and net site expenses.
2. Calculated report balance over time.
3. Positive site expenses and signed negative adjustments separately.
4. Opening-to-closing balance bridge.
5. Top ten vendor names by positive cheque value; adjustments are excluded from this ranking.
6. Positive expense entries grouped by calendar days between invoice and cheque dates.

The dashboard also provides exact monthly figures, source checks, warnings, report history by job, searchable and sortable entries, pagination, CSV export, and permission-controlled original downloads. It supports light/dark themes and narrow screens.

The chart date window applies to both charts and the entry table. Earlier activity is carried into the selected window opening. Collections/transfers use invoice dates; site expenses use cheque dates. Months with no entries are shown as zero activity **in this workbook**, not evidence that the bank had no activity. When an end date is mid-month, that final monthly point reflects the selected cutoff.

Section, sign, search and sorting filters affect the entry table and its CSV export only. They do not redefine the complete funding/balance charts. Source controls always relate to the full imported workbook. Vendor names are grouped by their parsed source text; similarly named vendors are not silently merged.

Backend monetary calculations use integer paise, with decimal strings persisted and sent to the UI. JavaScript numeric conversion is used only for drawing charts; exact table values remain server-derived.

## Validation, storage and access

- Accepts original XLSX and binary XLS workbooks containing this report structure, one worksheet and one job/SBU per file. The supplied XLSX format has been verified directly.
- Limits: 10 MB upload, 10,000 detail entries, 10,050 worksheet rows, 12 columns, 64 MB expanded XLSX content, and a maximum 30-year report/activity span. Imports run synchronously within these bounds; this is not an unbounded background ingestion service.
- Rejects missing headers/totals/metadata, ambiguous merges, orphan continuation rows, duplicate summary months, inconsistent job/SBU values, formulas, error/boolean cells, malformed amounts/dates and unexpected populated columns.
- Does not recalculate spreadsheet formulas. Export values from ERP if a future template contains formulas.
- Source total discrepancies are saved and flagged for review; they are not silently replaced. Charts continue to use independently parsed details.
- Private source storage, a per-user import lock, owner/file hash uniqueness, transaction-backed database writes, 500-row insert batches and failed-import file cleanup protect ingestion.
- Tables: job_cash_flow_reports (metadata, owner, hash, source controls and warnings), job_cash_flow_lines (individual activity and source references), job_cash_flow_months (reported monthly summary). Existing payment/bank records are not rewritten.
- Existing permissions now include cash-flow.view, cash-flow.import, cash-flow.export and cash-flow.download. The view right is required for actions. Administrators can override each user right.
- Default ADMIN has all rights; UPLOADER has all four cash-flow rights; VIEWER has view/export. Without data.all, users can access only their own reports, including exports and original downloads.
- Import, export and original download actions are audited. CSV cells receive the existing formula-injection protection.

## Release to the hosted server

Use the existing deploy/PRODUCTION.md process and staging first. The change adds database/migrations/2026_11_30_000001_add_job_cash_flow_module.php and three new tables. Do not run its down migration on a populated installation unless removing those reports is intentional.

Include the new module, controller, migration, tests, cash-flow Blade views, resources/js/job-cash-flow.js, public/css/job-cash-flow.css, and the updates to routes, access rights, sidebar, layout style stack and Vite inputs. Deploy a complete matching public/build directory and manifest, including shared chart chunks.

Preserve the hosted .env, APP_KEY, database and persistent storage. Do not deploy the local .local directory, source financial workbooks, credentials, test database, generated application caches or public/hot. Do not replace production with the local SQLite database.

After a verified backup, staging validation and normal release preparation, the server team should install the locked dependencies/build assets, apply reviewed pending migrations with php artisan migrate --force, rebuild application caches and restart workers following the existing production guide. Never use migrate:fresh or development seeders on the hosted system. Review all pending migrations because this working copy also contains earlier bank/reconciliation changes.

Smoke-test login, permissions for a restricted user, import, duplicate re-upload, all six charts, date filters, CSV totals and private original download against the target server configuration. Confirm writable private storage and suitable PHP upload/memory/request limits. Local MariaDB verification does not replace testing the actual hosted database/version/configuration.

For local commands use php dev/artisan.php, not root artisan, to avoid loading the copied server environment. Local web command:

    php -S 127.0.0.1:8000 -t public dev/router.php

## Verification completed

- Full application suite: 121 tests / 627 assertions on isolated SQLite, and separately on disposable MariaDB; zero failures/errors.
- Module coverage includes merged invoice rows, invalid inputs, source mismatches, exact signed amounts, partial-window opening, duplicate files, separate snapshots, permission boundaries, CSV safety and a 603-line import crossing the batch boundary.
- Additional actual-file test: 1 test / 64 assertions, including all monthly source totals and the reported closing balance.
- Independent source inspection: 422 detail entries, 389 expense invoice groups, 15 reported months and 53 passing source controls.
- Vite production build and Blade compilation passed.
- Automated local browser: six rendered chart datasets, date filtering to 71 later entries, CSV and original downloads, no browser errors; layout checks at 320, 390, 768, 1024 and 1440 pixels.
- Light/dark and mobile chart screenshots inspected. Existing bank transaction records unchanged by the local source import.

Future formats, consolidated cross-job reporting, budgets and forecasts require defined input contracts and additional validation. They are not inferred from this historical report.

## Workbook and chart recheck — 1 December 2026

An independent read-only extraction of the original workbook was compared with both a fresh PHP parse and the saved local report. All 422 detail rows (4,642 stored field values), 15 source-summary months and all 53 source controls agree. No numerical correction or data re-import was required.

Independently calculated results agree across 29 date windows: the full report, declared period, later activity, each calendar month, an empty range, a partial range and individual dates with positive, negative and zero entries. Checks include carried openings, exact signed totals, monthly balances, invoice-group counts, vendor rankings, timing buckets and all waterfall contributions.

Corrected a presentation discrepancy: the balance chart previously described every point as month-end, including a selected cutoff before month-end. Monthly data now carries its actual start/end dates. Chart tooltips show those dates, balance tooltips show their as-at date, and partial-month table rows display the covered range. For this workbook, the final month ends on 26 December 2023.

Current verification: 122 application tests / 648 assertions on SQLite, plus 64 assertions against the actual workbook. Browser verification passed 1,272 assertions covering all six charts in all 29 windows (174 chart checks), KPI figures, monthly tables and cutoff labels. The full, negative-expense and later-activity CSVs match 422, 46 and 71 source entries respectively; the downloaded original matches the source SHA-256. The previous MariaDB suite result above remains the earlier 121-test run; this presentation change adds no database migration.
