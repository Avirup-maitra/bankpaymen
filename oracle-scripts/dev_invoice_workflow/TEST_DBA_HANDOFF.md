# Payables TEST installation review

Target only CDBDEV / DEV / dev. The web portal remains in admin-only MOCK mode. No scheduled login, Oracle posting or production deployment is part of this review.

## SAIL pilot and next DBA action

Script 31 on CDBDEV returned one matching pay site, two open applications and two valid accounts for 20 August 2026. Both duplicate and both source reference counts were zero. Source rows, valid package bodies and visible staging tables were also zero. The ₹100 draft WEB-DEV-PILOT-261230-01 remains in portal MOCK. Do not submit it or mark it approved during installation.

1. The Payables functional administrator should complete the SOURCE setup described below in DEV. Verify the displayed source from the intended responsibility before installation.
2. The EBS DBA should check all editions and schemas for collisions, confirm online patching requirements and agree the registered custom owner. Script 32 supports a fresh installation with tables, sequences and package in a single custom owner only. For a split deployment use the site's reviewed EBS deployment procedure instead. Never run as APPS. No generic grants are supplied.
3. Review direct privileges and name resolution from the package owner. It needs the Payables and GL objects referenced in 03, including the AP interface sequences, HR_OPERATING_UNITS, FND_CURRENCIES, FND_GLOBAL, FND_MESSAGE, FND_PROFILE, FND_REQUEST and MO_GLOBAL. Resolve approved synonyms and grants under site policy. Review the two interface inserts and ensure no grants permit edits to base invoice tables. Retain all three false switches.
4. Only after approval, in a deployment copy of 32_dev_install_disabled.sql replace the NULL assigned to approved_owner with the quoted custom schema name. Verify all three included files are beside it. Use a fresh SQL*Plus session as that owner in CDBDEV / DEV / dev. Run @32_dev_install_disabled.sql from that directory. DDL commits independently. On any error stop and inspect partial objects and errors with 27. Never rerun or drop objects blindly.
5. Run 27 and 31 in DEV. Expect seven valid objects in the agreed owner, no compilation errors, and counts 1 / 1 / 2 for source, valid body and tables. Recheck the supplier, periods, accounts and duplicate counts. This does not configure a gateway or establish permission to submit.

## Standard Invoice Workbench release condition

Keep c_form_rules_verified false until the AP owner signs off the APXINWKB inventory, scope mapping and matching acceptance and rejection tests for manual and CSV entry. Include CUSTOM.pll, called packages, responsibility and organization restrictions. A successful Open Interface Import cannot demonstrate Forms equivalence. See [DEV AP checks](../../app/Modules/DevInvoiceWorkflow/Docs/DEV_AP.md).

## Evidence from the TEST session

Script 24 A returned zero visible WEB_INVOICE_PORTAL source rows, zero valid package bodies and zero staging tables. A hidden object, synonym or invalid package may still exist. Both ATTRIBUTE15 columns support 150 bytes. The portal reference is 32 ASCII bytes. AP_BATCHES_ALL.BATCH_NAME supports 50 bytes. Header liability and line distribution CCID columns are visible.

Script 25 confirmed 25 of 25 header columns and 20 of 20 line columns. AP_INTERFACE_GROUPS_S, AP_INVOICES_INTERFACE_S and AP_INVOICE_LINES_INTERFACE_S appeared as valid AP sequences and valid APPS synonyms. The six requested custom names were not visible in the session. This establishes column visibility only. Direct grants, name resolution from the chosen package owner and compilation remain unverified.

### Script 28 results from CDBDEV

| OU | AP invoices | Interface rows | AP ATTRIBUTE15 populated |
| --- | ---: | ---: | ---: |
| 103 Howrah | 170,135 | 453 | 57,635 |
| 104 Corporate | 257,439 | 1,641 | 59,877 |
| 105 Sites | 2,708,440 | 2,208 | 979,016 |
| Total | 3,136,014 | 4,302 | 1,096,528 |

All five REFERENCE_KEY columns were empty in all six groups. The interface had zero ATTRIBUTE15 values. The counts describe the supplied snapshot only. REFERENCE_KEY5 is the proposed pilot field because the current draft already maps it and its 150 bytes fit the portal reference. The counts show no advantage over keys 1–4.

## Before installation

1. Script 26 returned zero assigned and enabled rows, AP usage Y, interface usage N and zero visible source rows. Leave ATTRIBUTE15 untouched. Script 25 originally verified ATTRIBUTE15. The revised projection instead proposes REFERENCE_KEY5, present in both supplied column exports. Script 28 is complete. Confirm the reservation with the Payables functional owner. Check for integrations outside the sampled OUs. Empty fields alone cannot establish availability. Keep c_reference_verified false until an independently authorized TEST import demonstrates exact round-trip preservation, including case and length, and a duplicate reference is rejected. The staging web_invoice_ref_id remains the authoritative portal key. Check the six custom names, including any hidden objects and synonyms, as the proposed owners. Do not create substitutes for seeded Oracle sequences.
2. In the TEST Payables lookup maintenance form inspect lookup type SOURCE for WEB_INVOICE_PORTAL, including disabled or expired entries. If absent and approved, register the code with the display name Web Invoice Portal and enable it for the pilot. Confirm visibility from the Payables Open Interface Import source list under the intended TEST responsibility. Avoid direct lookup table writes.
3. Have the EBS DBA review 01_create_staging_tables.sql and 03_xxbnr_web_inv_iface_pkg.pks followed by .pkb. Agree on the custom owner, online patching registration, synonyms and minimum direct grants before installation. Review existing objects before any CREATE OR REPLACE. Keep c_test_ready false. No direct portal access to APPS or seeded table writes from the web application.
4. After DBA installation, run 27_test_ap_after_install.sql and rerun 24 A. Review all seven object entries, including the package specification and body separately. Check any compiler diagnostics, constraints and indexes. Check for one source row, one valid package body and two staging tables. Confirm owners, package specification and body validity, compilation errors and grants separately. Use 24 C only if the source is visible. Confirm actual enabled status and dates in Payables.

## Before a separate write pilot

The TEST gateway needs a dedicated approved user and responsibility, verified login context and independently verified real approval records. Reject simulated approvals. Validate OU access to 103, 104 and 105. Start with a single controlled batch in one OU. Never change dates merely to pass a closed period check.

Map header.liability_gl to ACCTS_PAY_CODE_COMBINATION_ID. Compare it to the current pay site and check that the account is postable. Preserve each original distribution and tax field in the signed payload. The candidate interface currently supports one CCID per line. Keep split lines and unverified localization fields blocked until their mapping is proven. Do not flatten the four signed distributions into independent lines.

Verify the request parameters with the DBA. The historical sample used empty OU and group arguments and purge Y. The candidate explicitly scopes OU and group and keeps purge N to preserve evidence. Verify the login ID in the real execution context. Confirm AP header, line and distribution totals, liability, tax, approvals, cancellation state and duplicate protection before any wider rollout. A matched header alone cannot confirm posting.


## Prove the reference after an authorized pilot

Keep all three package switches false during the independent DBA test. Use an approved TEST import mechanism with synthetic data, an authorized source, a single non-PO line, one distribution and purge disabled. No simulated portal approval authorizes a write. Retain the original reference and the import report.

Run 29_test_ap_reference_proof.sql after the request completes. Bind org_id as a number and web_ref as the original 32-character VARCHAR2 value. Never derive the expected value from the resulting invoice. The check locates AP by source, OU, vendor and invoice number, compares header fields and checks the reference bytes independently. The only positive result is REFERENCE PRESERVED with all four counts equal to 1. This proves the observed header mapping only. Review any other outcome without retrying the import. Preserve the evidence and verify duplicate rejection independently before changing the reference switch.
