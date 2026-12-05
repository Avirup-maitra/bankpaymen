# Oracle EBS R12.2 + PL/SQL Bank Reconciliation (BRS) Guide

Built from direct treasury inspection of Bridge & Roof Co. (India) Ltd. ICICI corporate statements (`APRIL 26.xls`, `MAY 26.xlsx`, `JUNE 26.xls` — Account `000651000129`).

## Key Findings Resolved in Workbench & PL/SQL Package

1. **ICICI Portal Pagination Duplicate Postings (`JUNE 26.xls`)**
   - Rows `75–76` (`S8448711`, ₹52.25 Cr `REVERSAL OF SI`) and rows `531 & 533` (`S92617357`, ₹31.63 Cr `REVERSAL OF SI`, split out-of-order around row `532`) are identical bank-portal duplicates that inflate raw debits by **₹83,88,85,998.97** and trigger running-balance breaks.
   - **PHP Workbench**: `BankStatementParser` (`parser_version = 3`) records `in_file_duplicate_rows`, `in_file_duplicate_debit`, `unique_debit_total`, `unique_credit_total`, and isolates `unexplained_balance_break_rows` (omitted-row breaks like `MAY 26.xlsx` rows `214, 216, 220, 592`).
   - **PL/SQL**: `XXBR_BRS_RECON_PKG.FLAG_DUPLICATES_AND_BREAKS` uses `ROW_NUMBER() OVER (PARTITION BY account_number, bank_txn_id, value_date, posted_at_text, dr_cr_flag, amount_inr, running_balance_inr, ...)` and `LAG()` in integer paise (`ROUND(amount_inr * 100)`).

2. **Treasury & GL Classification (`StatementTaxonomy` + `EXTRACT_AND_CLASSIFY`)**
   - Separates **30+ monthly EOD Cash Pool Sweeps (`REVERSAL OF SI`, ~₹1,460–1,695 Cr/mo)** from genuine vendor payment returns such as `NEFT-RETURN-IN42615350153421-...-AC01`.
   - Extracts BG/LC references (`0006NDLG...`, `0006BGR...`, `0006NILC...`) and billing periods (`01-Apr-26 to 31-May-26`) for facility-wise tracking.
   - Identifies **Recoverable Input GST ITC (`SGST`, `CGST`, `IGST` lines tied via shared `Transaction ID`, e.g. `S65879221`)**, netted against `GSTREV:` / `**REV` fee reversals.
   - Groups **Statutory Challans** (`GIB/.../DTAX`, `GST`, `EPFO`, `STAX`, `BIL/ONL/... GRIPS`) and **Prepaid Card Imprest Loads** (`INF/NEFT/.../PREPAID CARD/...`) into dedicated GL buckets.

3. **Multi-Month Continuity Chain Verification**
   - Automatically verifies chronological account continuity in exact paise:
     - `APRIL 26` closing (`1,467,242,850.87`) = `MAY 26` opening (`1,467,242,850.87`) — **₹0.00 diff**
     - `MAY 26` closing (`537,157,956.46`) = `JUNE 26` opening (`537,157,956.46`) — **₹0.00 diff**
   - Flags month-end cutoff spillover rows (e.g., `2026-07-01` postings present in `JUNE 26.xls`).

4. **3-Way ERP Cash Book <-> Bank Response <-> Bank Statement Bridge**
   - Adds Open ERP Unreconciled Ageing (`0–7d`, `8–30d`, `31–90d`, `90+d`), read-only advisory checks showing items already cleared on imported statements while awaiting bank response, and `Export BRS Ageing Pack ↓` CSV.

5. **Direct Oracle EBS Open Interface Exports & PL/SQL Loader**
   - **Oracle CE Interface CSV (`/reconciliation/statements/{id}/export-oracle-ce`)**: Deduplicated lines mapped to `CE_STATEMENT_HEADERS_INT` / `CE_STATEMENT_LINES_INT` columns (`DEBIT`, `CREDIT`, `MSC`, `NSF`, `MISC`).
   - **Oracle GL Charges & GST ITC Pack (`/reconciliation/statements/{id}/export-gl-pack`)**: Balanced `GL_INTERFACE`-ready DR/CR rows for BG/LC commissions, SFMS, SISO fees, Recoverable Input GST ITC, and `GSTREV` reversals.
   - **PL/SQL Package**: Install `deploy/sql/xxbr_brs_recon_pkg.sql` in custom schema `XXBR` with AP/CE/GL grants, register Concurrent Program wrapper, then run Journal Import (`CE`/`Cash Management`) in Oracle GL.
