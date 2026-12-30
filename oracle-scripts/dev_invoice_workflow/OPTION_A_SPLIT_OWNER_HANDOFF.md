# Option A — Split-Owner EBS R12.2 Disabled Install Review (`XXBNR` + `APPS`)

Review draft for **Oracle EBS R12.2.12 / Oracle 19c** (`CDBDEV` / `DEV` / `dev`), matching the observed `CDBDEV` custom pattern:
- `XXBNR`: `22` tables, `5` sequences, `1` index, `2` editionable views, `2` packages + `2` bodies
- `APPS`: **`17`** `XXBNR%` package/body objects and `4` synonyms to `XXBNR`
- Active edition observed: `V_20261229_1141`
- `WEB_INVOICE_PORTAL` under `SOURCE`: `SOURCE_ROWS = 1`, `ENABLED_FLAG = 'Y'`, `START_DATE_ACTIVE = 12/30/2026` (verified by empty `APXIIMPT` Request `28287458`)
- `AP_USE_INV_BATCH_CONTROLS = Y` (site `10001`)
- `SITES-OU (105)` responsibilities with `APXIIMPT`: `50272` (`B&R_AP_USER_SITES`, preferred least privilege) and `50263` (`B&R-AP (India)SuperUser-SITES`)

> Existing [32_dev_install_disabled.sql](32_dev_install_disabled.sql) (single-owner) and `CDBDEV_AP_DBA_review.zip` remain untouched. Do **not** run `32` for split-owner deployment. Keep `c_test_ready`, `c_reference_verified`, and `c_form_rules_verified` all `false`. Leave `ATTRIBUTE15` untouched. No invoice is submitted during install.

## Check existing work first

If any installation was attempted, run [37_test_split_install_status.sql](37_test_split_install_status.sql) as one read-only TOAD statement in DEV with APPS visibility. Expect five rows, each with VALID base status, OK mapping, two valid package parts and three disabled constants. Check the current edition against the DBA plan. A missing or invalid result requires owner and edition review. Run 27 A–C and 31 as well. A source-only request cannot establish installation or invoice import.

The current package expects an authenticated EBS concurrent execution context for request submission. A standalone gateway call cannot create that context by passing user IDs. Script 35 remains a separate review template. No installer submits an invoice or registers a concurrent program. If already installed, compare the deployed package body to this revision and use the DBA change process for any upgrade. Scripts 33 and 34 are fresh installs only.

### When script 37 reports five missing mappings

In edition V_20261229_1141, the reported result was five NOT VISIBLE base objects, five MISSING mappings, zero valid package parts and zero visible disabled declarations. Zero declarations cannot establish the switch values.

Use [38_test_split_owner_inventory.sql](38_test_split_owner_inventory.sql) before any DDL. A catalog-authorized DEV DBA runs A against [DBA_OBJECTS_AE](https://docs.oracle.com/en/database/oracle/oracle-database/19/refrn/DBA_OBJECTS_AE.html). If catalog access is unavailable, an authorized XXBNR owner can run B to check the five base objects and direct grants. Empty results require an identity check. B alone cannot clear cross-schema or edition collisions.

- All 12 names ABSENT in A: finish DBA prerequisites including constraint names, edition, quota, approval and recovery plan before a fresh 33 installation.
- Five valid XXBNR base objects but missing APPS visibility: skip 33. Review grants, editioning and local synonyms. Confirm mappings in 37 before considering 34.
- Partial objects, other editions, unexpected owners or an existing package: stop. Collect 27 A–C and review with the DBA. Never run a fresh installer over a partial deployment.

## Execution Sequence (DBA Only)

1. **Pre-install `DBA_OBJECTS` & `AD_ZD` check**
   - Verify **zero** objects exist in `DBA_OBJECTS` (any schema/edition) named:
     - `XXBNR_WEB_INV_BATCH_S`, `XXBNR_WEB_INV_HDR_S`, `XXBNR_WEB_INV_LINE_S`
     - `XXBNR_WEB_INV_HDR_STG`, `XXBNR_WEB_INV_LINE_STG`
     - `XXBNR_WEB_INV_IFACE_PKG`
     - `XXBNR_WEB_INV_BATCH_IX`, `XXBNR_WEB_INV_GROUP_IX`, `XXBNR_WEB_INV_SUPPLIER_UK`, `XXBNR_WEB_INV_LINE_UK`
   - Confirm `XXBNR` tablespace/quota and backup/recovery plan.
   - Confirm EBS R12.2 `AD_ZD_TABLE.UPGRADE` compatibility with:
     - `DEFAULT xxbnr_web_inv_hdr_s.nextval` / `DEFAULT xxbnr_web_inv_line_s.nextval` in [01_create_staging_tables.sql](01_create_staging_tables.sql)
     - `CHECK (payload_json IS JSON)` in [01_create_staging_tables.sql](01_create_staging_tables.sql)

2. **Part 1 — Run as `XXBNR` (creates 3 sequences + 2 tables/indexes/constraints)**
   - Keep `33_dev_split_xxbnr_objects_disabled.sql` and `01_create_staging_tables.sql` in the same directory.
   - In a **deployment copy** of `33_dev_split_xxbnr_objects_disabled.sql`, change only:
     ```sql
     dba_approved_install constant varchar2(32) := 'APPROVED_XXBNR_DEV';
     ```
   - Connect via SQL*Plus as **`XXBNR`** in `CDBDEV / DEV / dev` and run once:
     ```sql
     @33_dev_split_xxbnr_objects_disabled.sql
     ```
   - Expected: `Five XXBNR objects VALID.`

3. **DBA bridge — `AD_ZD` editioning views, least-privilege grants & `APPS` synonyms**
   *(Review and execute per B&R's EBS R12.2 standard — never grant `ALL` or `PUBLIC`.)*
   - Run `AD_ZD_TABLE.UPGRADE('XXBNR', 'XXBNR_WEB_INV_HDR_STG')` and `AD_ZD_TABLE.UPGRADE('XXBNR', 'XXBNR_WEB_INV_LINE_STG')` if required by site patching policy.
   - Grant minimum privileges from `XXBNR` to `APPS` (or via `AD_ZD.GRANT_PRIVS` if using EVs):
     - `SELECT, INSERT, UPDATE` on `XXBNR_WEB_INV_HDR_STG` and `XXBNR_WEB_INV_LINE_STG` (gateway inserts; package reads & updates; no `DELETE` required)
     - `SELECT` on `XXBNR_WEB_INV_BATCH_S`, `XXBNR_WEB_INV_HDR_S`, `XXBNR_WEB_INV_LINE_S`
   - Create `APPS` synonyms (or confirm `AD_ZD` synonym creation) for all 5 names pointing to `XXBNR` (or `XXBNR.<TABLE>#` when EVs are created):
     - `APPS.XXBNR_WEB_INV_BATCH_S` → `XXBNR.XXBNR_WEB_INV_BATCH_S`
     - `APPS.XXBNR_WEB_INV_HDR_S` → `XXBNR.XXBNR_WEB_INV_HDR_S`
     - `APPS.XXBNR_WEB_INV_LINE_S` → `XXBNR.XXBNR_WEB_INV_LINE_S`
     - `APPS.XXBNR_WEB_INV_HDR_STG` → `XXBNR.XXBNR_WEB_INV_HDR_STG` (or `#`)
     - `APPS.XXBNR_WEB_INV_LINE_STG` → `XXBNR.XXBNR_WEB_INV_LINE_STG` (or `#`)
   - Note: `03_xxbnr_web_inv_iface_pkg.pkb` also reads `ALL_TAB_COLUMNS` and seeded `AP_*`/`GL_*`/`HR_*`/`FND_*`/`MO_GLOBAL` + AP sequences, which `APPS` already resolves (`25 B`).

4. **Part 2 — Run as `APPS` (compiles disabled package spec & body)**
   - Keep `34_dev_split_apps_package_disabled.sql`, `03_xxbnr_web_inv_iface_pkg.pks`, and `03_xxbnr_web_inv_iface_pkg.pkb` in the same directory.
   - In a **deployment copy** of `34_dev_split_apps_package_disabled.sql`, change only:
     ```sql
     dba_approved_install constant varchar2(32) := 'APPROVED_APPS_DEV';
     ```
   - Connect via SQL*Plus as **`APPS`** in `CDBDEV / DEV / dev` and run once:
     ```sql
     @34_dev_split_apps_package_disabled.sql
     ```
   - Expected: `APPS package spec and body VALID (all 3 switches FALSE).`

5. **Post-install Verification (TOAD, read-only)**
   - Run **Statements A, B, and C** separately in [27_test_ap_after_install.sql](27_test_ap_after_install.sql):
     - **A**: `7` `VALID` objects (`5` owned by `XXBNR`: 3 sequences + 2 tables; `2` owned by `APPS`: `PACKAGE` + `PACKAGE BODY`).
     - **B**: `0` rows (diagnose any error by `owner`, `type`, `line`, `position`, `text`).
     - **C**: `VALID` indexes and `ENABLED`/`VALIDATED` constraints owned by `XXBNR`.
   - Re-run [31_test_ap_pilot.sql](31_test_ap_pilot.sql):
     - Expect `SOURCE_ROWS = 1`, `PACKAGE_BODIES = 1`, `STAGING_TABLES = 2`, business checks unchanged (`1 / 2 / 2`, duplicates/refs `0 / 0 / 0 / 0`).

## Stop & Rollback Rules
- On any DDL or compilation error, **stop**, preserve SQL*Plus output, and collect `27 A–C`. Never rerun `33` or `34` blindly.
- Do **not** run `04_rollback_dev_objects.sql` in split-owner mode without a DBA-reviewed owner-qualified teardown script (`APPS` package/synonyms separate from `XXBNR` tables/sequences).
- Note: `XXBNR_WEB_INV_IFACE_PKG` still has `c_test_ready`, `c_reference_verified`, and `c_form_rules_verified` all `false`, so installation enables **zero** invoice submissions.
