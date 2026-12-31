# Build the Oracle DEV invoice interface

**Start here** • Fresh split-owner installation for CDBDEV / DEV / dev only. The approved custom owner is assumed to be XXBNR. The application schema is APPS. This kit does not provision users, rotate passwords, change production or enable the portal gateway.

## 1   Prepare a reviewed deployment copy

Extract the ZIP to a private directory on the DBA workstation. Keep all files together. Work on a copy. Follow this guide in order, not numeric filename order. Never run the directory as a batch. Do not use scripts 32 or 35. DDL commits. Agree the edition, backup and recovery procedure before changes.

Use TOAD F9 on each individual read-only SELECT. Use a fresh SQL*Plus session for each installer, connected as the stated owner. Start in the extracted directory. Supply credentials only through your approved login process. Use @filename.sql for the whole file. Never highlight and run a DDL fragment past its guard.

## 2   Confirm the target and users

1. APPS • Run 41_dev_preflight.sql A and B. Expect CDBDEV / DEV / dev, login APPS and owner_count 1. Confirm the deployment edition independently with the Apps DBA. The local AD_ZD_TABLE.UPGRADE must support the two positional inputs used in 43. If the owner is missing or the API differs, stop for the EBS DBA. Do not create an unregistered schema.
2. SYSADMIN • Under System Administrator → Security → User → Define, query the approved named DEV tester. Verify Sites Payables responsibility 50272 and active dates. Use Security → Responsibility → Define to check its request group. Confirm OU 105 and APXIIMPT access as that tester. Never use SYSADMIN as the invoice tester.
3. APPS • Run 41 C with the tester username as a text bind. Keep the returned numeric user ID private for 45. Verify the responsibility. A missing direct assignment needs EBS review. Run 40_dev_apps_next_step.sql to check the source and program. Your last setup showed an active source. Do not recreate it.
4. DBA • Run 38 A across editions. Require all 12 names absent for this fresh install. Check the two procedure names XXBNR_DEV_AP_CHECK and XXBNR_DEV_AP_PROOF for collisions too. Confirm quota, registration, edition, direct privileges, absence of conflicting constraints and site change approval.

**Stop on any error** • Save the exact ORA, PLS or SP2 message and file name. Inspect partial objects with 27, 37 and 38 before deciding recovery. Never repeat an installer to repair an uncertain state.

---

# Create the staging tables and APPS package

**DBA only** • Scripts 33 and 34 require their explicit markers. For 42–46, replace the NULL assigned to approved_edition in each authorized deployment copy with the exact quoted edition confirmed for that session. Do not change identity checks. Configure each file only when its step is approved.

## 3   Connect as XXBNR

Set dba_approved_install in the copy of 33 to 'APPROVED_XXBNR_DEV'. Confirm the edition and run the following file. It includes 01 automatically. Never run 01 again.

```
@33_dev_split_xxbnr_objects_disabled.sql
```

Expect five valid objects. Inspect 38 B as XXBNR. Review 42 with the Apps DBA. It grants APPS select, insert and update on two custom tables and select on three sequences. If your site requires a different EBS grant mechanism, have the DBA use the approved equivalent. No grants to PUBLIC.

```
@42_dev_owner_grants.sql
```

## 4   Connect as APPS for the approved deployment

Run 43 once. It invokes the EBS table upgrade API for both tables and requires local APPS synonyms to valid XXBNR editioning views ending in #. It then creates the three private sequence synonyms. Have the DBA resolve any local naming difference or missing EV privileges. Do not point around an editioning view.

```
@43_dev_apps_editioning.sql
```

Run 37 in TOAD. Expect five VALID bases and five OK mappings. At this point package counts can be zero. Set dba_approved_install in 34 to 'APPROVED_APPS_DEV'. Verify the supplied 03 specification and body are unchanged. Both are included automatically.

```
@34_dev_split_apps_package_disabled.sql
```

Run 27 A–C, then 37 and 31. Expect three sequences, two tables and both package parts valid. Check compiler messages and indexes. Script 37 must report VALID_PARTS 2 and DISABLED_COUNT 3. Script 31 should show source 1, body 1, tables 2. Keep all three release switches false.

---

# Test staging and the actual EBS login

**Test 1 • APPS** • Inspect staging permissions and verify that no custom trigger can initiate external work. Use an empty dedicated session and the reviewed edition value in 44.

```
@44_dev_stage_rollback.sql
```

Expect PASS with zero retained test rows. This creates and updates one sandbox header and one line, verifies them, rolls them back and checks that both are gone. Oracle sequence numbers advance. The test never calls the AP import.

## 5   Compile the read-only EBS test

In 45 set approved_edition and replace the NULL for c_ebs_user_id with the verified numeric ID from 41 C. Keep responsibility 50272. As the APPS deployment operator run the file once. Inspect 47 B for compiler errors.

```
@45_xxbnr_dev_ap_check.sql
```

## 6   Register the test as SYSADMIN

1. System Administrator → Concurrent → Program → Executable. Choose New. Use XXBNR_DEV_AP_CHECK for Executable and Short Name. Select the site's registered custom application. Execution Method is PL/SQL Stored Procedure. Execution File Name is XXBNR_DEV_AP_CHECK without parentheses. Save.
2. Concurrent → Program → Define. Enter program name BNR DEV AP Check, short name XXBNR_DEV_AP_CHECK, same application, and the executable above. Enable it for Standard Request Submission. No user parameters. Save. Use the site's concurrent-manager refresh procedure if needed.
3. Security → Responsibility → Request. Query the approved restricted DEV request group and application from 41 C. Add Type Program and BNR DEV AP Check. Save. Never add all programs or widen a shared group without approval.
4. Verify 47 A shows VALID, enabled Y and MATCH. Sign out and sign in as the named tester. Select the Sites responsibility. View → Requests → Submit a New Request → Single Request → BNR DEV AP Check. Submit once. Record the parent request ID.
5. Use 47 C with that ID. Expect phase C, status C and a PASS message in View Log. The check verifies DEV, the actual FND context, OU, ledger, supplier, date, accounts, batch profile and import program. It sends no invoice.

**Stop here for the first test.** A service or login mismatch needs investigation in the concurrent manager environment. Never fabricate a login ID or remove a guard.

---

# Optional separate AP import proof

**This step creates a real DEV AP invoice if successful.** It is independent of the portal's simulated approvals. It tests reference propagation and Payables import only. No production data or payments are authorized. Do not run without a separate AP owner decision.

## 7   Prepare a controlled proof

For pilot 28310104 follow DEV_PILOT_28310104.md. The disabled proof already exists in DEV. Skip the fresh-install steps below for that pilot. Script 46 requires the dedicated BNR DEV NO PAY hold.

1. Obtain written approval for one fresh synthetic INR 100 STANDARD invoice in OU 105. Confirm SAIL vendor 5872354, site 352204, liability 8271514, terms 10000, one ITEM distribution 8253705 and the specific 20 August 2026 accounting date. The prior MOCK approval did not authorize this separate invoice. Recheck 31. Do not silently change dates.
2. Verify isolation from all payment runs and bank transmissions. Confirm REFERENCE_KEY5 is reserved. Confirm the site allows DBMS_LOCK and reserves user lock ID 817421053 for this proof. Resolve any mismatch through the DBA. No broad privilege grants.
3. In a separate approved copy of 46 set approved_edition, c_ebs_user_id, approved_day to the authorized Oracle server day as a DATE literal, ap_owner_approved to 'APPROVED_REFPROOF_DEV' and payments_isolated to true only after actual isolation. Use fresh uppercase invoice and batch names, within 50 bytes, and a unique 32-character reference in the form INVREQ-YYYYMMDD- followed by 16 uppercase hexadecimal characters. Never reuse any MOCK identity.
4. The APPS DBA runs @46_xxbnr_dev_ap_proof.sql once to compile. This does not submit anything. Inspect 47 B. Repeat step 6 with XXBNR_DEV_AP_PROOF throughout and display name BNR DEV AP Proof. Restrict it to the approved tester. Submit once from that tester's EBS request window. Immediately prevent further submissions under the change plan.

## 8   Verify the result

Run 47 C with the parent ID. In its log capture the separate APXIIMPT request ID, group ID, interface invoice and line IDs and original reference. A log entry before commit cannot confirm success. Review the actual APXIIMPT report. Expect one fetched, one created and zero rejected. If an outcome is uncertain, reconcile first and never resubmit as a diagnostic.

---

# Reconcile and stop before rollout

## 9   Use the original evidence in TOAD

- 29_test_ap_reference_proof.sql • Bind org_id as number 105 and web_ref as the original 32-character text. Require REFERENCE PRESERVED and four counts of one.
- 36 A • Bind request_id to the APXIIMPT import request, not the parent program. Use the numeric group_id from the log. Expect C / C, source WEB_INVOICE_PORTAL, OU 105, purge N and skip validation N.
- 36 B1–B4 • Use org_id 105, the original invoice_num and web_ref. Expect exactly one uncancelled unpaid invoice, one INR 100 ITEM and one INR 100 distribution. Check date, supplier, site, liability, account, holds, taxes and untouched ATTRIBUTE15. Resolve any unexplained row.
- 36 C and D • Check the same group for rejections. Use the logged interface_inv and interface_line numeric IDs. Expect no rejections and all eight D counts equal to one. Verify the AP invoice in the DEV workbench. Do not pay, validate for payment or transmit it.

## 10   Refresh the admin dashboard

```
cd /var/www/pay_transaction
bash app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --setup
```

Expect five visible base objects, five mappings, two valid package parts and three disabled switches in [Payables dashboard](https://epayment.bridgeroof.in/dev-module/invoices/integration/dashboard). The setup snapshot covers installation only.

**Remaining work** • The kit tests Oracle independently. A portal-originated transfer still needs an authenticated gateway, an EBS-side approved batch runner, genuine approval evidence, and signed-off personalization, tax, attachment and distribution mapping. Keep the portal admin-only in MOCK. Do not enable production, bulk posting or the three package switches from this test.

## References for the DBA

[Oracle concurrent program registration and procedure interface](https://docs.oracle.com/cd/E26401_01/doc.122/e22961/T302934T458254.htm)

[Oracle request submission and transaction handling](https://docs.oracle.com/cd/E26401_01/doc.122/e22961/T302934T458258.htm)

[Editioning API example to compare with the local DBA procedure](https://akoracle.blogspot.com/2024/09/adzdtable-commands-for-custom-tables.html)
