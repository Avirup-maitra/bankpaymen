# Zero-Touch Auto-BRS Architecture: Finance & DevOps Operating Guide

Eliminates manual Excel matching between ICICI/SBI statements (`APRIL 26.xls`, `MAY 26.xlsx`, `JUNE 26.xls`), H2H payment responses, and ERP Cash/Bank Books.

## 1. End-to-End Automated Data Flow

```mermaid
flowchart LR
    B1[ICICI/SBI Portal SFTP or Bank Email] -->|Attachment Extractor / SFTP Sync| IN1[storage/app/bank_statements/icici|sbi/inbox]
    B2[ICICI/SBI H2H Payment Responses] -->|SFTP Sync| IN2[storage/app/bank_files/auto/icici|sbi/inbox]
    E1[Oracle EBS Cash Book BI Publisher / Cron Export] -->|Shared Volume / SFTP| IN3[storage/app/erp_brs/cashbook/inbox]
    E2[ERP Bank Account Master] -->|Change-Only Update| IN4[storage/app/erp_brs/mapping/inbox]

    IN1 -->|statements:process-inbox every 15m| APP[Auto-BRS Engine + StatementTaxonomy + Parser v3]
    IN2 -->|bank:process-files every 15m| APP
    IN3 -->|reconciliation:process-erp-inbox every 15m| APP
    IN4 -->|reconciliation:process-erp-inbox| APP

    APP -->|brs:auto-run --export daily 06:30 AM| OUT[storage/app/exports/outbox/brs/]
    OUT --> O1[brs-proof-stmt-*.csv -> Finance Manager Sign-off]
    OUT --> O2[Oracle CE_STATEMENT_*_INT + GL_INTERFACE JV -> XXBR_BRS_RECON_PKG]
```

## 2. Watched Directories & Configured Environment Keys (`config/bankfiles.php`)

| Stream | Inbox Folder (`storage/...`) | Env Override | Schedule |
| --- | --- | --- | --- |
| Bank Payment Responses | `app/bank_files/auto/icici/inbox`, `.../sbi/inbox` | `ICICI_AUTO_INBOX_PATH`, `SBI_AUTO_INBOX_PATH` | `bank:process-files` (every 15m) |
| Monthly/Daily Bank Statements | `app/bank_statements/icici/inbox`, `.../sbi/inbox` | `STATEMENTS_ICICI_INBOX_PATH`, `STATEMENTS_SBI_INBOX_PATH` | `statements:process-inbox` (every 15m) |
| ERP Bank Master Mappings | `app/erp_brs/mapping/inbox` | `ERP_BRS_MAPPING_INBOX_PATH` | `reconciliation:process-erp-inbox` (every 15m) |
| ERP Cash Book Exports | `app/erp_brs/cashbook/inbox` | `ERP_BRS_CASHBOOK_INBOX_PATH` | `reconciliation:process-erp-inbox` (every 15m) |
| Auto-Generated BRS Outbox | `app/exports/outbox/brs` | `ERP_BRS_OUTBOX_PATH` | `brs:auto-run --export` (`06:30` daily) |
| Automation Owner Account | — | `CASH_FLOW_OWNER_EMAIL` | Active user with `reconciliation.statements`, `.mapping`, `.import`, `.run` |

Processed files move atomically with timestamp prefixes to `processed/`; invalid files move to `rejected/` with an adjacent `.error.txt` reason file so they never block subsequent batches.

## 3. DevOps Ingestion Bridges (Connecting Bank & Oracle ERP)

1. **Bank Email -> Statement Inbox (`ICICI` / `SBI`)**:
   - Configure a dedicated treasury mailbox rule (Microsoft Graph API / IMAP daemon or Power Automate Gateway) filtering `Transactions List` / corporate statement mails from ICICI/SBI official domains.
   - Save `.xls` / `.xlsx` / `.csv` attachments atomically (write `.tmp` first, then rename to `.xls`/`.xlsx` so `ProcessStatementsInbox` never reads a partial download!).
2. **Oracle EBS R12.2 Cash Book -> ERP BRS Inbox**:
   - Schedule the Oracle EBS BI Publisher `CASH/ BANK BOOK REPORT` (or custom SQLcl query outputting `erp_bank_name, reference, expected_date, amount, beneficiary_name, beneficiary_account_no, job_code`) nightly at `05:30 AM` to drop into `storage/app/erp_brs/cashbook/inbox`.
   - Duplicate check-number/reference rows from overlapping T-7 extracts are skipped cleanly (`skipDuplicateReferences = true`) without aborting new rows.
3. **Production Runtime Topology**:
   - **Queue Worker** (`systemd` / `supervisord` / Windows NSSM): `php artisan queue:work --sleep=3 --tries=3 --timeout=3600` (wait > 3600s queue retry_after!).
   - **Scheduler** (OS cron every minute): `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`.
   - **Alerting**: Alert Treasury Ops + IT if `brs:auto-run --export` exits non-zero (`CRITICAL_BREAK`), any `.error.txt` appears in `rejected/`, or `bounces > 0` (`NEFT-RETURN-...`).

## 4. Finance Manager Maker-Checker Workflow (Reduced From Days to ~10 Minutes)

Instead of manually matching 1,400–4,500 rows/month:
1. Open **Reconciliation -> Bank statements & invoices** at `09:00 AM` (after `brs:auto-run` ran at `06:30 AM`).
2. Check the **System-Calculated BRS Audit Gate**:
   - `CERTIFIED_READY`: Continuity exact (`0.00` diff), 0 bounces, 0 unexplained breaks. Export `BRS Proof CSV`, `Oracle CE Interface`, and `GL Charges & GST ITC`.
   - `EXCEPTION_REVIEW` / `CRITICAL_BREAK`: Review ONLY the isolated exceptions flagged by the engine:
     - **Payment Bounces (`payment_bounce`)**: e.g., `NEFT-RETURN-IN42615350153421-...-AC01` automatically separated from daily `REVERSAL OF SI` treasury sweeps and linked back to the original statement debit.
     - **In-File Portal Duplicates**: e.g., `JUNE 26.xls` `S8448711` / `S92617357` already neutralized from net movement calculations.
     - **Omitted-Row Breaks**: Request replacement copy for specific flagged row gaps only.
     - **3-Way ERP Open Ageing**: Inspect open `90+ days` unpresented cheques vs items marked `Cleared in Statement (Awaiting Bank Response)`.
3. Approve any padded-CMS / balance-adjacent `Review required` candidates in batches of up to 50 with a recorded Finance reason (`reconciliation.approve` permission).
4. Load exported `oracle-gl-charges-itc-*.csv` & `oracle-ce-interface-*.csv` via `deploy/sql/xxbr_brs_recon_pkg.sql` into Oracle EBS `GL_INTERFACE` / `CE_STATEMENT_*_INT`.
