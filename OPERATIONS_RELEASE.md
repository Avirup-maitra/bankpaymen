# Payment operations release — 6 November 2026

Implemented locally. No remote server connection, deployment or production-data import was performed.

## Delivered

- Twelve dashboard charts: daily value, outcomes, daily outcome counts, bank comparison, rejection reasons, beneficiaries, debit-account utilisation, value bands, settlement turnaround, month comparison, rejection trends and processing health. Tables expose exact chart values.
- Sidebar navigation, quick date ranges, saved filter views, print styling, sortable transaction columns, persistent column visibility and transaction detail drawer.
- Exception review with assignment, notes, states and audit entries; processing monitor and controlled failed-file retries.
- Payment response history and optional latest-response reporting. Conservative identity requires complete payment fields; unknown identities remain separate. Latest means ingestion order, not bank event chronology.
- Expected-payment CSV register, exact matching, ambiguous and amount-mismatch outcomes, aging in days and review notes. Response files alone cannot establish what should have been paid; users must supply the register. The reference must be the bank transaction ID. Matching requires bank, both accounts, transaction date and amount.
- Sample-only upload preview for supported ICICI/SBI formats. Preview does not persist records or guarantee full-file validity.
- Atomic imports, rollback on batch failure, explicit parser completion, decimal validation, same-name file version retention, safe retries and queue timeout alignment.
- Active-account enforcement, explicit ADMIN privileges, registration disabled by default, scoped data access and administrator-only global exports. Email address alone no longer confers administrator access.
- Streaming XLSX exports with text identifiers, count validation, atomic publication and failure records. ALL includes all response outcomes; TODAY means yesterday by payment date with transaction-date fallback. These are separate from the filtered dashboard CSV.
- Portable backups, checksums, isolated restore verification, readiness command and SQLite/MySQL CI configuration.

## Local use

Run `php dev/artisan.php` instead of the root artisan entry point to retain isolation from the copied `.env`.

```powershell
php dev/artisan.php migrate
php dev/artisan.php payments:index-history
php dev/artisan.php payments:deployment-check
php -S 127.0.0.1:8000 -t public dev/router.php
```

For queued uploads/exports, run `php dev/artisan.php queue:work --timeout=3600 --tries=3` in another terminal. The local login is in `.local/credentials.txt`; do not commit that file. Optional synthetic dashboard data comes from `php dev/seed-dashboard.php` and is visibly labelled.

## Deployment sequence

1. Test on staging matching the actual server's database version, SQL mode, collation, timezone, PHP extensions and worker configuration. Perform acceptance with sanitized examples of every incoming bank format and realistic file sizes.
2. Confirm an authorized existing account has explicit role `ADMIN` and is active before enabling the new access rules. Existing email-based privileges are intentionally not migrated into roles automatically.
3. Pause uploads and workers for a consistent database-and-storage backup. Run `php artisan backup:create`, then `php artisan backup:verify <manifest-path>`. For MySQL/MariaDB, import the verified SQL into a separate disposable database and check it; the verification command does not import SQL automatically. Preserve the original APP_KEY and environment separately.
4. Deploy reviewed source and locked dependencies, preserving `.env`, APP_KEY and persistent storage. Exclude `.local`, credentials, bank samples, backups, caches and local vendor/node_modules. See LOCAL_DEVELOPMENT.md for full deployment guidance.
5. Apply `php artisan migrate --force`. This release adds history/index fields, file-version linkage, exception cases, saved views and expected payments. Never run migrate:fresh or development seeders on production.
6. Run `php artisan payments:index-history` to index existing responses without deleting history. Budget time for the existing data volume.
7. Set `ALLOW_REGISTRATION=false`, production debug off and queue retry_after greater than 3600 seconds (defaults now 3660). Ensure worker timeout is 3600 or less. Rebuild caches and restart workers; verify cron and watched input paths before resuming.
8. Run `php artisan payments:deployment-check`, then smoke-test roles, imports, exception review, reconciliation, filtered CSV and XLSX row totals. Global export triggers now require POST with CSRF; update any external callers of their old GET routes.
9. Retain the previous release and verified backup. Assess schema compatibility before rollback. Reversing the operations migration drops new operational records; do not blindly roll it back after users have created cases or registers.

## Verification and limits

- 48 PHPUnit tests / 191 assertions pass on isolated SQLite and disposable local MariaDB 10.4.32, including batch rollback, retry, real XLSX fallback, negative amounts, role scoping, reconciliation ambiguity and export failure handling.
- SQLite restore integrity and a separate MariaDB SQL restore drill passed; storage checksums were checked.
- Local dashboard loading verified with all twelve chart sections and new navigation. Final screenshot capture was interrupted; full responsive visual acceptance remains to be completed.
- MySQL 8 CI is configured but not yet executed remotely. Real server load, scheduler/worker supervision, HTTPS and production backup monitoring require staging/server verification.
- Application timezone remains the existing UTC setting; changing historical date interpretation requires a separate reviewed migration plan.


## Production hardening follow-up

See deploy/PRODUCTION.md for the current release procedure. The active layouts now use locked local Vite assets; build and deploy public/build. PHP dependencies were updated within existing constraints to address reported security advisories. Actual-data global exports exclude DEMO records. CSV formula protection, private response headers, and administrator self-lockout protection are included.
