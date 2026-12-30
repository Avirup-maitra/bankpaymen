# Mini ERP setup from the beginning

**Goal** • Connect the admin-only invoice workbench to Oracle EBS R12.2.12 on CDBDEV. Start with one no-payment invoice for SITES-OU 105. Keep production ERP disconnected.

## 1   Separate the three logins

- SYSADMIN in EBS • Use the System Administrator responsibility for EBS user assignments and checking responsibilities, profiles and requests. This does not give database ownership.
- APPS in TOAD • Choose the DEV alias. Use the read-only checks below and compare the results with the EBS screens. Keep database credentials out of the web application, chat, command line and files.
- XXBNR and the Apps DBA • The proposed design keeps custom tables and sequences in XXBNR. An authorized owner session and a reviewed EBS deployment are required. Do not change CURRENT_SCHEMA to impersonate that owner or reset schema passwords.

## 2   Run the first diagnostic

On the portal host, sign in as the normal operator. Run this in your private terminal. Check the displayed DEV endpoint before entering CDBDEV and the TEST APPS password at the hidden prompt.

```
cd /var/www/pay_transaction
bash app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --setup
```

Open [Payables dashboard](https://epayment.bridgeroof.in/dev-module/invoices/integration/dashboard), scroll down and expand DEV integration setup. Check the timestamp. On failure the previous successful result can remain visible. The command only reads Oracle and saves local summary counts.

**TOAD alternative** • Open 39_dev_apps_setup.sql as APPS on DEV and press F9 on the single SELECT. Then run 37_test_split_install_status.sql. These two reports cover the same checks. TOAD alone does not refresh the portal panel. No rows means stop and verify identity.

## 3   Read the counts

Expected source_rows 1, active_source 1, import_program 1, sites_resp 1 and ledger_units 3. The Sites check uses responsibility 50272. Verify the actual name and security scope on page 2. Missing installation objects at this point are a reason to inspect the schema, not to rerun an installer.

---

# Configure access in Oracle EBS

**Use DEV only** • Confirm the application URL, environment banner and responsibility with the EBS administrator. Menu names can differ by customization. No invoice or import request is needed for these checks.

## 4   Check the Sites responsibility

1. Sign in to DEV EBS and choose System Administrator. Open Security → Responsibility → Define. Press F11, query the responsibility name B&R_AP_USER_SITES and press Ctrl+F11. Use the search list if your site renamed it.
2. Verify application Payables, start and end dates, menu and request group. Record its request group and application. Do not edit the shared responsibility. The recorded ID 50272 is a candidate until verified.
3. Open Security → Responsibility → Request. Query the recorded group. Check access to Payables Open Interface Import, short name APXIIMPT. Check effective access in the request window on page 3. Ask the AP owner for a restricted DEV responsibility if access is missing. Avoid widening a shared request group.
4. Open Profile → System. Query the responsibility level. Inspect MO: Security Profile, MO: Operating Unit, MO: Default Operating Unit and the batch controls profile AP_USE_INV_BATCH_CONTROLS. Record effective values and user overrides. Confirm Sites 105 is permitted. A default OU alone does not restrict access. Do not change site-wide profiles.

## 5   Assign an approved named tester

1. From System Administrator open Security → User → Define. Press F11 and query the approved DEV tester with Ctrl+F11. Check effective dates. If a new account is necessary, use your organization's approved account creation procedure.
2. In Direct Responsibilities or Responsibilities add only the approved DEV Payables responsibility if absent and authorized. Select its application and security group from the list. Set pilot start and end dates. Save with Ctrl+S.
3. Sign out and sign back in as the named tester. Choose the Sites responsibility. Confirm the operating unit selection and approved request access. Keep administrator and testing identities separate. No other portal user receives access from these steps.

**Stop** if the assigned responsibility exposes unintended units, lacks the required function or shows production data unexpectedly. Record the responsibility name and the affected function only.

[Oracle EBS user setup example](https://docs.oracle.com/cd/E26401_01/doc.122/e49093.pdf#page=80)

---

# Verify the Payables source and workbench

**First check the existing value** • Previous project notes mention an enabled source. The last script 37 output did not check the source. Avoid adding it twice.

## 6   Verify or register WEB_INVOICE_PORTAL

1. Use an authorized DEV Payables setup responsibility. Open the Payables Lookups window, commonly Setup → Lookups → Payables. If the setup function is missing, send the request to the Payables functional administrator.
2. Query lookup type SOURCE with F11 and Ctrl+F11. Find WEB_INVOICE_PORTAL, including inactive and expired entries. If one exists, have its owner confirm the purpose, enabled status and dates. If source_rows exceeds one, stop for review.
3. Only when absent and approved, add Code WEB_INVOICE_PORTAL, Meaning Web Invoice Portal, Description Invoice entry through B&R web portal. Enable it and use the approved DEV activation date. Save and requery. Never write directly into the lookup tables.
4. Return to the named tester's Sites responsibility. Open View → Requests → Submit a New Request → Single Request. Select Payables Open Interface Import. Confirm the Source list includes Web Invoice Portal and Sites OU 105 is available. Cancel without submitting. Record any missing value.

## 7   Test the working portal features

Run the following only when refreshed DEV data is needed. Each command uses its own interactive login. The first refreshes all three supplier and accounting snapshots. The second captures the standard invoice form inventory.

```
cd /var/www/pay_transaction
bash app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --all
bash app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --forms
```

Check Howrah 103 job 88888, Corporate 104 job 99999 and Sites 105 job 71160. Review supplier eligibility and eight-segment accounts. Open the [saved SAIL test draft](https://epayment.bridgeroof.in/dev-module/invoices/INVREQ-20261230-727E60D070EA37DF) and verify INR 100, site 51282, liability 8271514 and expense 8253705. Preserve this MOCK draft. Its August date was approved for this draft only.

[Oracle Payables import source guidance](https://docs.oracle.com/cd/E26401_01/doc.122/e48760/T295436T366808.htm)

---

# Install only after ownership checks

**Last observed result** • Script 37 showed five NOT VISIBLE objects, five missing mappings and zero visible valid package parts in V_20261229_1141. This cannot distinguish an absent installation from limited visibility.

## 8   Send this request to your Apps DBA

> Please check CDBDEV / DEV / dev using statement A of 38_test_split_owner_inventory.sql. Confirm the registered XXBNR owner, edition, any existing objects, AD_ZD deployment plan, quota and recovery procedure. Review OPTION_A_SPLIT_OWNER_HANDOFF.md. Please deploy only the disabled split-owner components if approved and return 27 A–C, 37 and 31 results. No request submission, invoice creation, payments or production change.

A DBA with existing catalog access can run 38 A. An authorized XXBNR owner can use B for direct grants and base objects. Do not request broad catalog privileges. If objects exist, stop for DBA review of the actual owners and edition. If all 12 names are absent, the DBA still needs to review constraints and deployment prerequisites.

## 9   Fresh installation order for the DBA

1. Review 01 and 33. Only the approved XXBNR owner runs the reviewed 33 deployment copy once through SQL*Plus. It includes 01. Expect three sequences and two tables. Keep 32 out of this deployment.
2. The Apps DBA completes site-specific online patching registration, grants and five local APPS synonyms. Run 37 as APPS. Expect five VALID base objects and five OK mappings. If any are missing, resolve those first.
3. The authorized Apps DBA reviews the 03 specification and body, then runs the reviewed 34 copy once in a dedicated APPS SQL*Plus session. Keep all three package switches false. The wrapper includes both 03 files.
4. Run 27 A–C, 31 and 37. Confirm seven valid objects in the correct owners, no compile errors, valid indexes and constraints, five OK mappings, VALID_PARTS 2 and DISABLED_COUNT 3. Rerun --setup on the portal host.

**If installation fails** • Preserve the output and inspect partial DDL with the DBA. Do not rerun or drop objects. SQL*Plus installers are outside the TOAD read-only workflow.

[Oracle database object inventory across editions](https://docs.oracle.com/en/database/oracle/oracle-database/19/refrn/DBA_OBJECTS_AE.html)

---

# Complete the interface and acceptance test

**The installation stops here** • A valid package with three disabled checks cannot submit invoices. SYSADMIN and APPS alone do not implement the remaining software. The following work requires the EBS team, portal developer and AP owner.

## 10   Build and verify the write path

1. EBS developer • Implement a restricted concurrent program with an authenticated EBS context, a dedicated transaction, single-run protection, request logging and error handling. Register the approved executable and program under the site's custom application. Assign it only to the approved DEV request group. Do not register the raw SQL script as a program.
2. AP owner • Authorize a separate synthetic proof with a new invoice number, group and reference. Reserve REFERENCE_KEY5 and isolate payments and bank transmissions. Script 35 is a review template and must never be run directly in TOAD or SQL*Plus. Use the site-approved proof method. Keep purge and skip validation N.
3. Reconcile • Preserve request output and compare 29 and 36 with the original inputs. Require one fetched, one created, zero rejected, REFERENCE PRESERVED, four counts of one in 29 and eight counts of one in 36 D. Check liability, distributions, dates, holds and taxes. On timeout, reconcile before retrying.
4. Portal developer • Implement the authenticated DEV gateway and real approval verification. Configure approved user and responsibility bindings for OU 105, duplicate protection and reconciliation. Test the mapping of APXINWKB rules, custom code, GST, TDS and attachments. Keep simulated approvals and unsupported splits blocked. Keep the shared portal in MOCK.
5. AP owner • After separate authorization, test one fresh approved invoice end to end. Confirm the AP invoice ID and request ID against EBS. Test duplicate submission, closed periods, wrong OU, altered totals, rejected rows and CSV batches. Confirm one invoice cannot be imported twice.

## 11   Release criteria

Run the same checks separately for 103 and 104 before widening DEV scope. Do not pay test invoices. Keep production disconnected pending a separate rollout decision. Record the remaining issues and who owns each one.

**Return first** • The --setup summary, whether the source is visible in the named tester's request screen, and any DBA errors. Remove credentials and personal details.

[Oracle EBS request submission context](https://docs.oracle.com/cd/E26401_01/doc.122/e22961/T302934T458258.htm)
