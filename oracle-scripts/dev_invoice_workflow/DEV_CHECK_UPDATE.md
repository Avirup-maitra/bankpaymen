# DEV only — update the existing AP check

Use this path only after script 59 reports PRIOR MATCH with 112 expected, 112 stored, zero differences, one valid procedure and no registration. Script 56 identified seven responsibilities sharing REPORT USER6. Leave the group unchanged. Do not run the files in numeric order.

Choose one route for the update. If a previous attempt might have completed, run 58 first. If it matches, skip the update. Otherwise require the prior match in 59 before continuing.

**TOAD route** — Complete steps 1 and 2 below. In place of steps 3 and 4 open 62_dev_check_toad.sql in a fresh APPS@DEV editor. Execute the whole block once with F9. Only after backup and approval, enter APPROVED_DEV_CHECK_1361 for the single String bind CONFIRM_UPDATE. Cancel on any other variable. On error stop and inspect 47 B for compilation errors. On success continue at step 5. Never run 60 as well.

**SQL*Plus route** — Follow steps 1–5 below. Script 60 takes no bind values.

1. In TOAD as APPS on CDBDEV / DEV / dev, edition V_20261229_1141, run the single SELECT in 61 with F9. Open PROCEDURE_DDL in the CLOB viewer and save the complete text privately. Check DDL_CHARS against the text length before any newline conversion. Verify the CREATE statement and final procedure END are present. Save the grant inventory separately. GRANT_ROWS = 0 means there are no grants shown. Stop on a missing row, unexpected grants, error or incomplete backup. Keep backups outside the repository.
2. Have the DEV DBA review the old DDL, replacement, grants, dependencies and recovery plan. DDL commits implicitly. If recovery becomes necessary, the DBA should check the same target and edition, restore the saved definition under change control, compare grants and rerun 59 before registration.
3. After approval, make a private working copy of 60 named run_check_update.sql. Change only the approved_change constant from null to 'APPROVED_DEV_CHECK_1361'. Keep the distributed file disabled.
4. In a fresh dedicated SQL*Plus session connected as APPS to DEV, run the entire working copy with @run_check_update.sql from its directory. Use a hidden password prompt. Never run selected fragments. On error stop, save the output and inspect compilation errors using section B of 47. Do not retry or run the fresh installer.
5. After the procedure reports VALID, run 58 in TOAD with F9. Require MATCH - normalized lines, 116 expected and stored, zero differences and the same edition. Run 53 to confirm the tester and registration state. Stop before SYSADMIN registration for scope review. Do not submit an invoice or change package readiness flags.
