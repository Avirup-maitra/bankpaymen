# Step 3 — Independent Synthetic `REFERENCE_KEY5` DEV Proof

Review-only package for proving `WEB_INVOICE_PORTAL` + `APXIIMPT` round-trip propagation of **`REFERENCE_KEY5`** in `CDBDEV` / `DEV` / `dev` **while keeping all three switches in `03_xxbnr_web_inv_iface_pkg.pkb` `false`**.

> **Do NOT run without AP owner authorization.** Never reuse the saved portal MOCK draft (`INVREQ-20261230-727E60D070EA37DF`, `WEB-DEV-PILOT-261230-01`, `TEST-SAIL-261230-01`). Leave `ATTRIBUTE15` untouched. Exclude payments and production.

## 1. Prerequisites Before Executing `35`
1. AP owner confirms **`REFERENCE_KEY5`** is reserved exclusively for the web invoice portal (including checking there are no integrations outside OUs `103`/`104`/`105`).
2. AP owner authorizes **one** synthetic INR `100.00` `STANDARD` `NON_PO` invoice in `SITES-OU (105)` for SAIL `87701` (`vendor_id 5872354`, site `51282` / `352204`, GL date `2026-08-20`, terms `10000`, liability `8271514`, distribution `8253705`).
3. Dedicated **non-`0`** DEV FND user (`user_id > 0`, **not** `SYSADMIN`) assigned to responsibility **`50272` (`B&R_AP_USER_SITES`)** (or `50263` if specified by the AP owner).
4. Fresh unique values chosen (never reused from the portal MOCK draft):
   - Example `c_web_ref`: `INVREQ-20261230-9F4C2A7E1B6D3805` (exact 32 ASCII chars)
   - Example `c_invoice_num`: `WEB-DEV-REFPROOF-261230-01`
   - Example `c_batch_name`: `TEST-REFPROOF-261230-01` (`<= 50` UTF-8 bytes)

## 2. Independent EBS submission review

**Do not run script 35 in standalone TOAD or SQL*Plus.** It is a disabled PL/SQL review template. It requires a running EBS concurrent request and a verified, positive login. The application team must integrate the block into an approved EBS concurrent program with a dedicated transaction, error handling, logging and a single-run lock. No such wrapper is installed by scripts 33–34. See [Oracle's request submission documentation](https://docs.oracle.com/cd/E26401_01/doc.122/e22961/T302934T458258.htm).

Confirm the current DEV service and edition used by the concurrent manager. A different service or missing authenticated context must stop the proof. Keep the expected EBS user and responsibility fixed in the approved copy. Never supply invented login IDs. Require the AP owner to verify that this DEV invoice cannot enter any payment run or bank transmission. The payment isolation switch records that review. It cannot enforce a payment hold by itself.

Use fresh uppercase identifiers and site-confirmed batch controls. Record the approved values before the run. The proof submits directly to the Open Interface for the independent reference check only. It does not test gateway delivery or authorize subsequent portal submission.

- Submits `APXIIMPT` with explicit **`OU = 105`**, **`SOURCE = 'WEB_INVOICE_PORTAL'`**, explicit **`GROUP_ID`**, **`BATCH_NAME`**, **`Purge = 'N'`**, **`Skip Validation = 'N'`**, `Trace/Debug/Summary = 'N'`, `Commit = 1000`, non-`0` `user_id`, positive `login_id`.
- Record the concurrent program log values: `REQUEST_ID`, `GROUP_ID`, `INTERFACE_INV`, `INTERFACE_LINE`, `WEB_REF`, `INVOICE_NUM`, `BATCH_NAME`.
- **Stop condition:** If submission fails or outcome is uncertain, **do not rerun `35`** — reconcile by `GROUP_ID` / `REQUEST_ID` / `WEB_REF` first.

## 3. Verify & Reconcile (Read-Only)
1. Save the `APXIIMPT` concurrent request output report (confirm `1` fetched, `1` created, `0` rejected).
2. Run [29_test_ap_reference_proof.sql](29_test_ap_reference_proof.sql) in TOAD binding `:org_id = 105` (NUMBER) and `:web_ref = '<ORIGINAL_32_CHAR_REF>'` (VARCHAR2).
   - **Pass condition:** `REFERENCE_RESULT = 'REFERENCE PRESERVED'` and counts `retained_count = 1`, `interface_uses = 1`, `candidate_count = 1`, `ap_uses = 1`.
   - **Stop condition:** On `REFERENCE DROPPED`, `REFERENCE CHANGED`, `HEADER MISMATCH`, `DUPLICATE REFERENCE`, `AMBIGUOUS AP HEADERS`, or `INTERFACE EVIDENCE MISSING`, **stop** and do not retry.
3. Run Statements **A, B1–B4, C, and D** separately in [36_test_ap_refproof_reconcile.sql](36_test_ap_refproof_reconcile.sql):
   - **A**: `phase_code = 'C'`, `status_code = 'C'`, `org_arg = '105'`, `source_arg = 'WEB_INVOICE_PORTAL'`, `purge_arg = 'N'`, `skip_val_arg = 'N'`.
   - **B1**: `attr15_state = 'EMPTY'`, exact `reference_key5`, `invoice_amount = 100`, `accts_pay_code_combination_id = 8271514`, `payment_status_flag = 'N'`, `cancelled_date` null.
   - **B2 / B3**: 1 `ITEM` line (`100.00`), 1 distribution (`100.00`, CCID `8253705`, `2026-08-20`).
   - **B4**: review any holds (expected none or documented standard hold).
   - **C**: `0` rejection rows.
   - **D** requires all eight counts equal to one. Bind interface_inv and interface_line to the original numeric interface IDs. Bind request_id, group_id, org_id, invoice_num and web_ref from the original evidence across A–D. Missing A, B1, B2 or B3 rows require investigation.
4. Confirm read-only visibility from the portal host (does not alter workflow ledger):
   ```bash
   cd /var/www/pay_transaction
   bash app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh \
     --org 105 --status '<ORIGINAL_32_CHAR_REF>'
   ```

## 4. Duplicate-Rejection Verification (Separate Authorized Test)
Only after the clean proof passes, verify duplicate protection separately with AP owner approval:
- Submit a **second** synthetic interface row using the **same** `org_id = 105`, `vendor_id = 5872354`, and `invoice_num` (distinct `group_id` and `invoice_id`, `Purge = N`, `Skip Validation = N`).
- Confirm `APXIIMPT` **rejects** it with a duplicate invoice rejection in `ap_interface_rejections` (check with `36` **C**) and `36` **D** still shows **`ap_inv_num_count = 1`** and **`ap_ref_count = 1`** (no second AP invoice created!).
- Keep `c_reference_verified = false`, `c_test_ready = false`, and `c_form_rules_verified = false` until the AP owner reviews both reports and `APXINWKB` / `CUSTOM.pll` rules are signed off.
