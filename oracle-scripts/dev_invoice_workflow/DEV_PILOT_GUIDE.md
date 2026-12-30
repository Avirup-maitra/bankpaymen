# First invoice from the portal to Oracle DEV

**Start here** • Ask the Payables administrator to verify the import source and the EBS DBA to identify the registered custom schema. These two tasks can proceed together. Keep the current draft in MOCK.

## 1   Identify the pilot

- Target • Oracle EBS R12.2.12 on 19c. Database CDBDEV, container DEV, service dev. Production ERP remains disconnected.
- Workbench • [Open the saved draft](https://epayment.bridgeroof.in/dev-module/invoices/INVREQ-20261230-727E60D070EA37DF). Admin access only. The ledger verified when the draft was reopened. There is no Oracle request or invoice ID.
- Supplier • Steel Authority of India Limited, number 87701, VENDOR_ID 5872354. Site 51282, VENDOR_SITE_ID 352204. SITES-OU 105, EAST_COAST, job 71160.
- Batch • TEST-SAIL-261230-01. Invoice WEB-DEV-PILOT-261230-01. One STANDARD non-PO invoice for INR 100.00, one ITEM line and one distribution. No payment.
- Invoice and GL date • 20 August 2026, explicitly authorized for this synthetic test. Terms 10000, liability 8271514, distribution 8253705.
- Original MOCK reference • INVREQ-20261230-727E60D070EA37DF. Preserve this audit history. A separate authorized test must use its own identifiers.

## 2   Understand the result

TOAD script 31 returned one matching site, two open applications, two valid accounts and zero duplicate or reference hits. The import source, valid package body and staging tables each returned zero. These counts describe the objects visible to that session. The DBA must check other owners and editions before creating anything.

The portal reads DEV snapshots. The write gateway is unconfigured. Installing objects leaves three submission checks disabled. The 53 Forms rules, 84 actions and 71 scopes are inventory only. The AP owner will provide the logic later.

**Success means** one approved DEV request, one reconciled AP invoice, matching distributions and a preserved reference. A successful connection or a MOCK status alone cannot provide this evidence.

---

# Configure the import source

**Owner** • DEV Payables functional administrator. Use the responsibility intended for the import and confirm access to SITES-OU 105. Menu names can differ by responsibility.

## 3   Inspect before saving

1. Sign in to the DEV EBS application. Confirm the environment banner and responsibility. Open the Payables Lookups window, commonly under Setup → Lookups → Payables. If the function is unavailable, ask the functional administrator to locate it.
2. Enter query mode with F11. Query Type SOURCE with Ctrl+F11. In the lookup codes, find WEB_INVOICE_PORTAL. Check disabled, expired and future-dated entries as well.
3. If the code exists, confirm its intended use with the owner. Do not create a second entry or repurpose a source used by another integration.
4. If absent and approved, add one row under SOURCE. Enter the values below. Use the approved DEV activation date and save with Ctrl+S. Do not backdate the setup merely to match the invoice date.

- Code • WEB_INVOICE_PORTAL
- Meaning • Web Invoice Portal
- Description • Invoice entry through B&R web portal
- Enabled • Yes. Leave the end date blank unless a pilot expiry is required.

## 4   Verify the responsibility sees the source

Open Submit a New Request → Single Request. Select Payables Open Interface Import. In Parameters, open the Source list and find Web Invoice Portal. Record the responsibility, OU and source visibility. Cancel the request without submitting.

In TOAD on DEV, open 31_test_ap_pilot.sql. Select the entire statement and execute it with F9. Expect SOURCE_ROWS = 1. A count of one still requires the enabled and effective-date checks above. If the list is empty or the count differs, stop and resolve environment, permissions and setup with the administrator.

**Return** • Source code, visibility result, DEV responsibility name and the counts from script 31. Share no passwords or session details.

[Oracle Payables User’s Guide — invoice import and source selection](https://docs.oracle.com/cd/E26401_01/doc.122/e48760/T295436T366808.htm)

---

# Prepare the disabled installation

**Owner** • Oracle EBS DBA. Treat this as a change request for DEV. The portal administrator can forward the following message with the review ZIP.

## 5   DBA request to copy

> Please review the attached CDBDEV AP interface package for a disabled installation only. Confirm the registered custom owner, deployment edition, required synonyms, direct privileges and DEV recovery plan. Check all owners for collisions. Confirm whether one owner can host the tables, sequences and package. Please return the seven object statuses, compilation diagnostics, script 31 counts and any blockers. Do not submit a request, enable the package or modify production.

## 6   Inspect the supplied files

- TEST_DBA_HANDOFF.md • Review the restrictions and evidence first. Extract the ZIP into a private directory. Keep the component filenames together.
- 01_create_staging_tables.sql • Review three sequences, header and line staging tables, indexes, constraints and uniqueness. Check tablespace, quota and recovery arrangements.
- 02_ebs_lookup_prereqs.sql • Read-only setup queries. The functional administrator creates the source through EBS.
- 03_xxbnr_web_inv_iface_pkg.pks and .pkb • Review the specification and body. Check approved EBS object access, application context, APXIIMPT parameters, ledger and statutory rules. Leave c_test_ready, c_reference_verified and c_form_rules_verified false.
- 32_dev_install_disabled.sql • SQL*Plus wrapper for a fresh single-owner installation only. Never use a seeded owner such as APPS. Do not guess the schema name. Review the owner's direct privileges and resolution of AP, GL, HR, FND and MO dependencies.

**Stop** if objects already exist, the target is uncertain, the schema is unregistered, online patching requirements conflict, or the site uses separate owners. Have the DBA prepare a site-specific deployment. Never grant broad access or run the rollback file as a shortcut.

**Before DDL** • Obtain approval for the installation separately from approval to import an invoice. Capture the edition, object inventory, approved owner and recovery procedure. DDL can commit partial work.

---

# Install and verify in DEV

**Owner** • EBS DBA only. Use a fresh SQL*Plus session in the approved custom schema. Keep the reviewed original files unchanged.

## 7   Run the reviewed deployment copy

1. In a deployment copy of script 32 replace only the NULL in the approved_owner declaration with the actual quoted custom owner. For example, the following line is a placeholder. Never execute it literally.

```
approved_owner constant varchar2(128) := 'DBA_CONFIRMED_OWNER';
```

2. Confirm the three included files exist alongside the wrapper. From that directory, sign in using your approved secure method. Run the identity check first.

```
select sys_context('USERENV','DB_UNIQUE_NAME') db_name,
       sys_context('USERENV','CON_NAME') con_name,
       sys_context('USERENV','SERVICE_NAME') svc,
       sys_context('USERENV','SESSION_USER') usr,
       sys_context('USERENV','CURRENT_SCHEMA') owner_name
from dual;
```

3. Require CDBDEV / DEV / dev and both user columns equal to the approved owner. Only then run the wrapper once in SQL*Plus. Do not also run 01 and 03 separately.

```
@32_dev_install_disabled.sql
```

## 8   Collect evidence before proceeding

Run the three statements of 27_test_ap_after_install.sql separately in TOAD. Expect A to show three valid sequences, two valid tables, a valid package and body in the intended owner. B should show no errors. Review warnings. C should show valid indexes and enabled, validated constraints.

Rerun 31_test_ap_pilot.sql. Expect SOURCE_ROWS 1, PACKAGE_BODIES 1, STAGING_TABLES 2. The business counts should remain 1 / 2 / 2 and both duplicate and both reference counts should remain zero before import.

**On error** • Stop, preserve the SQL*Plus output and collect 27 A–C. Check partially created objects, grants and synonyms. Do not rerun or drop anything automatically. No invoice should exist from installation.

---

# Prove the interface and reconcile

**Future controlled work** • These steps require further engineering and approval. The supplied installer cannot send the saved MOCK draft to Oracle.

## 9   Obtain independent DEV evidence

1. The AP owner must reserve REFERENCE_KEY5 and approve an independent synthetic import through an existing authorized TEST method. Use a fresh number, group and original 32-character reference, source WEB_INVOICE_PORTAL, OU 105, a single line, purge N and skip validation N. Keep payment processing excluded. If no approved method exists, stop and agree one with the DBA.
2. Retain the interface row and report. Run 29_test_ap_reference_proof.sql using numeric org_id 105 and the original web_ref from that test. Require REFERENCE PRESERVED and all four counts equal to one. Check duplicate rejection separately. Evidence from this test covers only the observed header mapping.
3. Review APXINWKB personalizations, CUSTOM.pll and called packages with the AP owner. Map defaults, restrictions, scope and errors to server-side tests for manual and CSV entry. Verify GST, TDS and distribution behavior. Keep unsupported cases blocked.

## 10   Connect the portal after sign-off

Engineering must implement and test the isolated DEV gateway with authenticated EBS context, real approvals, OU restrictions, idempotency and status reconciliation. Keep APPS passwords outside the web application. Preserve the original MOCK history. Use a separate approved DEV test transaction and a controlled release review for the three package checks. No general access or production changes.

Submit exactly once through staging → AP interface → Payables Open Interface Import. Record the new reference, group, interface invoice ID, request ID and AP invoice ID. On timeout, reconcile by reference before any retry. Review the import report and rejections. Confirm site, dates, amount, liability, distribution CCID, taxes, approval, hold and cancellation state. Keep the test excluded from payments.

After a real authorized import, check the new reference from the portal host. Replace the quoted placeholder first.

```
cd /var/www/pay_transaction
bash app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh \
  --org 105 --status 'ORIGINAL_REFERENCE_FROM_NEW_DEV_TEST'
```

**Closeout** • Record evidence and exceptions with the AP owner. Obtain separate acceptance for CSV, split distributions and OUs 103 and 104 before any expansion. Production requires a separate decision.
