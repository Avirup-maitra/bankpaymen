# Oracle EBS R12.2 Automated Integration Specification

To eliminate running 120+ individual BNR Cash Flow reports daily, Oracle EBS R12.2 can feed this system using **any of the three zero-manual-click patterns below**.

---

## Pattern A: Nightly Consolidated SFTP Feed (Recommended First Step — Zero DB Exposure)

Ask your Oracle EBS R12.2 technical team to schedule a **nightly Concurrent Program** (or BI Publisher Bursting job) at `01:00 AM` that pushes files over SFTP into:

```text
<app_root>/storage/app/cash_flow/inbox/
```

The Laravel scheduler runs `php artisan cash-flow:process-inbox` every 15 minutes (`routes/console.php`). Every incoming file is automatically validated, imported across all 120+ jobs, linked with ICICI/SBI `bank_transactions` and Auto-BRS `bank_statements`, and archived to `storage/app/cash_flow/processed/` (or quarantined with a `.error.txt` log under `storage/app/cash_flow/rejected/`).

### Supported Automated File Drops
1. **1 Consolidated All-Jobs CSV / XLSX** (`cash_flow_consolidated_YYYYMMDD.csv`):
   Exact header row (15 columns):
   ```text
   job_code,job_name,sbu,period_from,period_to,opening_balance,section,invoice_number,invoice_date,party_name,invoice_amount,cheque_number,zone_bank_code,cash_date,amount
   ```
   - `section`: `collection` | `transfer` | `expense`
   - `period_from`, `period_to`, `invoice_date`, `cash_date`: `YYYY-MM-DD`
   - `opening_balance`, `invoice_amount`, `amount`: signed numeric (`0.00`, `-100.00`, `250000.00`) without currency symbols.

2. **1 Master Project Baselines CSV / XLSX** (`job_baselines_YYYYMMDD.csv`):
   Exact header row (10 columns):
   ```text
   job_code,contract_value,budgeted_cost,planned_start_date,planned_end_date,forecast_end_date,actual_end_date,progress_percent,recoverable_claims,notes
   ```

3. **ZIP Archive of Existing BNR Single-Job Reports** (`bnr_jobs_YYYYMMDD.zip`):
   If Oracle BI Publisher bursts individual `.xls`/`.xlsx` files, zip them (or drop individual files) directly into the inbox folder. Up to 200 workbooks per batch are supported with SHA-256 deduplication.

---

## Pattern B: Oracle EBS R12.2 Read-Only Views Template (For DBA / Concurrent SQL)

Below is the read-only structure the Oracle EBS R12.2 DBA team can use to power the nightly CSV extract (or a read-only `APPS.XXBNR_*` view):

### 1. Project Baselines Query (`XXBNR_JOB_BASELINES_V`)
Source tables in Oracle R12.2: `PA_PROJECTS_ALL`, `PA_PROJECT_TYPES_ALL`, `PA_BUDGET_VERSIONS` (`B`), `PA_BUDGET_LINES`, `OKC_K_HEADERS_ALL_B` / `PA_PROJECT_FUNDINGS`.

Expected output columns:
```sql
SELECT
    p.segment1                               AS job_code,
    NVL(rev_budget.total_revenue, 0)         AS contract_value,
    NVL(cost_budget.raw_cost, 0)             AS budgeted_cost,
    TO_CHAR(p.start_date, 'YYYY-MM-DD')      AS planned_start_date,
    TO_CHAR(p.completion_date, 'YYYY-MM-DD') AS planned_end_date,
    TO_CHAR(p.scheduled_finish_date, 'YYYY-MM-DD') AS forecast_end_date,
    TO_CHAR(p.closed_date, 'YYYY-MM-DD')     AS actual_end_date,
    NVL(prog.completed_percentage, 0)        AS progress_percent,
    NVL(claims.unbilled_retention, 0)        AS recoverable_claims,
    SUBSTR(p.description, 1, 500)            AS notes
FROM apps.pa_projects_all p
-- Join your site's approved Revenue/Cost budget versions & PA percent complete here
WHERE p.template_flag = 'N'
  AND p.project_status_code IN ('APPROVED', 'ACTIVE', 'CLOSED');
```

### 2. All-Jobs Cash Flow Detail Query (`XXBNR_JOB_CASH_FLOW_V`)
Union your existing **BNR Cash Flow Report** queries across **AR Receipts (`collection`)**, **CM/GL HO-to-Zone Bank Transfers (`transfer`)**, and **AP Invoice & Check Disbursements (`expense`)** without filtering to a single `p_job_code`:
- `section = 'collection'`: AR Customer receipts (`RA_CUSTOMER_TRX_ALL`, `AR_CASH_RECEIPTS_ALL`, `AR_RECEIVABLE_APPLICATIONS_ALL`) joined to `PA_PROJECTS_ALL.segment1`.
- `section = 'transfer'`: Cash Management / GL inter-office transfers to Zone bank accounts (`zone_bank_code`).
- `section = 'expense'`: AP Invoices (`AP_INVOICES_ALL`) + Payments/Cheques (`AP_INVOICE_PAYMENTS_ALL`, `AP_CHECKS_ALL`) with project distribution (`AP_INVOICE_DISTRIBUTIONS_ALL.project_id`) so `cheque_number` matches ICICI/SBI `instrument_no` and Auto-BRS statements automatically.

---

## Pattern C: Optional Scheduler Environment Settings (`.env`)

Set the designated uploader account that owns automated inbox files:
```env
CASH_FLOW_INBOX_PATH=app/cash_flow/inbox
CASH_FLOW_PROCESSED_PATH=app/cash_flow/processed
CASH_FLOW_REJECTED_PATH=app/cash_flow/rejected
CASH_FLOW_OWNER_EMAIL=finance.uploader@bridgeroof.co.in
```

Test manually at any time with:
```bash
php artisan cash-flow:process-inbox --dry-run
php artisan cash-flow:process-inbox
```

---

## Pattern D: Incremental Delta Auto-Sync (Recommended for 500+ Jobs)

Rather than re-exporting full historical workbooks for 524+ jobs every day, configure **Incremental Sync** (`LAST_UPDATE_DATE >= SYSDATE - 3`) combined with Priority Tiers (`high`, `normal`, `dormant`).

### 1. Incremental Delta CSV Columns
Drop CSV/XLSX files containing only modified/new lines into `CASH_FLOW_INBOX_PATH` or upload via **Job cash flow → Incremental Sync ↗**:
- **Required**: `job_code`, `section` (`collection` | `transfer` | `expense`), `invoice_number`, `invoice_date`, `party_name`, `invoice_amount`, `cheque_number`, `zone_bank_code`, `cash_date`, `amount`
- **Recommended for strict idempotency**: `erp_line_id` (Oracle unique distribution/payment ID), `job_name`, `sbu`, `opening_balance`, `watermark_cursor`

Re-running an overlapping 3-day window will automatically skip existing `erp_line_id` rows or matching line fingerprint multisets and recalculate exact monthly & closing balances.

### 2. Oracle REST API Pull Bridge (`.env`)
To let the system pull deltas nightly (`01:30` via Laravel scheduler) directly from an ORDS / Integration Gateway endpoint:
```env
ORACLE_CASH_FLOW_ENDPOINT=https://ebs.bridgeroof.co.in/ords/cashflow/deltas
ORACLE_CASH_FLOW_TOKEN=your_bearer_token_here
ORACLE_SYNC_LOOKBACK_DAYS=3
```

Trigger on demand or verify the pipeline anytime:
```bash
php artisan cash-flow:sync-incremental
php artisan cash-flow:sync-incremental --skip-inbox
```

Query parameters sent automatically to `ORACLE_CASH_FLOW_ENDPOINT`:
- `since=YYYY-MM-DD` (watermark date or lookback fallback)
- `tiers=high,normal` (priority tiers)
- `job_codes=...` (comma-separated list of up to 200 high-priority job codes, or exportable from `/cash-flow/incremental/priority-jobs?tier=high`)

---

## Pattern E: Full Single-User Zero-Manual Pipeline (Cash Flow + Bank Payouts + Auto-BRS)

To run the entire workspace on **one designated service user** (`CASH_FLOW_OWNER_EMAIL`):

1. Configure `.env`:
   ```env
   CASH_FLOW_OWNER_EMAIL=finance.sync@bridgeroof.co.in
   ICICI_AUTO_INBOX_PATH=app/bank_files/auto/icici/inbox
   SBI_AUTO_INBOX_PATH=app/bank_files/auto/sbi/inbox
   STATEMENTS_ICICI_INBOX_PATH=app/bank_statements/icici/inbox
   STATEMENTS_SBI_INBOX_PATH=app/bank_statements/sbi/inbox
   STATEMENTS_PROCESSED_PATH=app/bank_statements/processed
   STATEMENTS_REJECTED_PATH=app/bank_statements/rejected
   STATEMENTS_AUTO_DATE_TOLERANCE=3
   ```
2. Keep one queue worker (`php artisan queue:work --sleep=3 --tries=3 --timeout=3600`) and the OS cron (`* * * * * php /path/to/artisan schedule:run`) running.
3. Scheduled jobs (`routes/console.php`) execute automatically:
   - `bank:process-files` (every 15m): Ingests dropped ICICI/SBI payout files under `CASH_FLOW_OWNER_EMAIL`, links cheques across Cash Flow & BRS, and promotes active jobs to `high` priority.
   - `statements:process-inbox` (every 15m): Ingests dropped ICICI/SBI bank statements, submits Auto-BRS matching (`--sync` supported for CLI runs), and propagates cleared status to Cash Flow & Management Dashboard.
   - `cash-flow:process-inbox` (every 15m): Auto-detects incremental deltas, SBU mappings, job baselines, consolidated feeds, and `.zip` BNR batches.
   - `cash-flow:sync-incremental --skip-inbox` (daily at `01:30`): Pulls Oracle REST deltas and recomputes job refresh priority tiers.


