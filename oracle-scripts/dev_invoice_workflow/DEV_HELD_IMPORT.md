# One held SAIL invoice in Oracle EBS DEV

Stop at import status. The procedure creates a synthetic transaction in the Payables Open Interface. It does not read a portal draft or exercise the portal approval process, custom staging package, Forms personalizations, tax calculations or bulk upload. The earlier ANANTA request fetched zero rows. Do not repeat it.

Use a dedicated APPS@DEV TOAD session in CDBDEV / DEV, service dev, edition V_20261229_1141. Close PROD tabs. Run each file separately with F9, selecting the entire statement through its final semicolon. No rows from a check means stop. Installation and launch are limited to the database day 31 December 2026. If expired, leave the program disabled and refresh the checks before preparing a new reviewed version.

## Before installation

1. Confirm the DEV payment and accounting exclusions remain in place for the test window. Keep bank transmission isolated. The hold definition alone does not prove that the import will apply it. Keep this pilot out of all payment selections and suspend competing imports of WEB_INVOICE_PORTAL during the test. No generic source-wide import should run until verification. Check that the site can use DBMS_LOCK ID 817421053 exclusively for this test. Do not change production settings.
2. Run 81 and expect HOLD CONFIGURED with manual release N. Run 82 and expect NO AP INVOICE. Run 77 and expect MATCH with 223 normalized lines. If the proof already exists in its enabled form, inspect 85 and 87 instead of reinstalling.
3. Run 83. Export the complete PROCEDURE_DDL CLOB privately, compare the character count with DDL_CHARS and retain the grant inventory. Expect zero grants. Stop on unexpected dependencies or grants.
4. Review 84 with the DEV administrator. DDL commits implicitly. Select the entire anonymous block from declare through end; in TOAD. For the single string bind confirm_held_pilot enter DEV_HELD_100_28310104 without quotes once the isolation, lock and authorization checks above are satisfied. Stop on any other prompt. This replaces only APPS.XXBNR_DEV_AP_PROOF. It does not submit anything. If invalid, inspect 47 section B. Do not register an invalid procedure.
5. Run 85. Require MATCH - normalized lines, 234 expected and stored lines and zero differences in the specified edition.

## Register in DEV as System Administrator

1. Concurrent → Program → Executable. Create one executable. Set both names and Execution File Name to XXBNR_DEV_AP_PROOF, Application to XXBNR Custom and Execution Method to PL/SQL Stored Procedure. Save without a file extension.
2. Concurrent → Program → Define. Enter BNR DEV AP Proof, short name XXBNR_DEV_AP_PROOF, application XXBNR Custom and the executable above. Select Use in SRS, Text output and Manual restart. Clear Print. No parameters, no recurring schedule. Save disabled initially.
3. Security → Responsibility → Request. Query the existing Payables group REPORT USER6 used by responsibility 50272. Add just one Program row for BNR DEV AP Proof under XXBNR Custom. Save. This group is shared. Other responsibilities may see the entry. Execution checks the exact user and responsibility. Leave All Reports and the existing CHECK program unchanged.
4. Run 86. Expect GROUP LINKED - DISABLED. Enable the proof program, save, then rerun 86. Require REGISTRATION OK and zero conflicts. If a check fails disable the proof and inspect the mismatch.

## Submit once and stop at import

1. Sign in to DEV as B&R-USER6A (1361), responsibility B&R_AP_USER_SITES (50272). Submit a single immediate request for BNR DEV AP Proof, no parameters. Never use SYSADMIN, Corporate or Copy. Record the proof request ID.
2. The procedure prepares one INR 100 STANDARD invoice WEB-DEV-SAIL-28310104 in OU 105 for supplier 87701, site 51282, dated 20 August 2026. It uses batch TEST-SAIL-28310104, terms 10000, liability 8271514 and one ITEM distribution 8253705. APXIIMPT is requested automatically with a unique group, BNR DEV NO PAY, purge N and skip validation N. Do not run Payables Open Interface Import yourself.
3. When the proof finishes, disable only BNR DEV AP Proof and remove only its new request group entry. Keep the standard importer unchanged. Save the proof log including REQUEST_ID (the separate APXIIMPT request), GROUP_ID, INTERFACE_INV and INTERFACE_LINE. Log IDs are written before commit. Confirm them against 87 and the actual import request. A completed proof alone does not establish import success.
4. Run 87. For PENDING or RUNNING, refresh the request and repeat only 87. For a rejection inspect FIRST_REJECTION and the APXIIMPT output. For missing or inconsistent rows, check both logs and 80. Never resubmit, purge or edit interface rows to clear an error. If an invoice exists without its hold, keep payment selection stopped and alert the DEV Payables owner immediately.
5. Accept only HELD IMPORT VERIFIED with matching IDs, one invoice created in the import output and 82 showing UNPAID WITH ACTIVE HOLD. Retain the result and stop. No hold release, invoice validation run, accounting, payment or bank processing. The administrator can restore the saved disabled procedure in the same edition after review and recheck it with 77. Restoring code does not undo a committed invoice.

[Oracle Payables User Guide, import options](https://docs.oracle.com/cd/E26401_01/doc.122/e48760.pdf#page=248)
