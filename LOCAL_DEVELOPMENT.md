# Local development and server deployment

This is a copied Laravel 12 / PHP 8.2+ application, not a complete portable server image. Keep the server's database, environment, uploaded bank files, application key, and scheduler separate from development.

## Ready on this machine

PHP 8.2.12, Composer, Node 24 and npm are available. PHP has SQLite, MySQL, ZIP, XML, GD and mbstring support. The copied vendor directory currently works. A new SQLite database has been migrated under `.local/`; no copied database backup was restored.

Run these commands from the package directory:

```powershell
php dev/setup.php
php -S 127.0.0.1:8000 -t public dev/router.php
```

Open http://127.0.0.1:8000. Read `.local/credentials.txt` for the generated local login. The admin email matches the application's existing hardcoded upload permission; its random password exists only in the local database. Setup preserves an existing local user's password. Synthetic upload files are in `.local/demo-files`; select ICICI for the XLS and SBI for the TXT.

In another terminal, process uploaded files:

```powershell
php dev/artisan.php queue:work --tries=1 --timeout=3600
```

Windows PHP does not provide the same process timeout enforcement as a Linux worker. Use modest files locally; validate long-running workers on Linux staging. A local retry interval of 3660 seconds exceeds the bulk job's 3600-second timeout.

Other commands:

```powershell
php dev/artisan.php migrate
php dev/artisan.php route:list
php vendor/phpunit/phpunit/phpunit
php dev/inspect-formats.php
```

Use `dev/artisan.php` for local Laravel commands. The original `artisan`, Composer `setup`/`dev` scripts, root debug/repair scripts and server cron commands can read the copied `.env`. Do not use them for this isolated workflow. The updated backup command supports SQLite: use `php dev/artisan.php backup:create` for this sandbox.

## Isolation

`dev/environment.php` forces the database, filesystem, cache, sessions, queues, mail and import/export paths to local values. Local entry points load environment files from `dev/`, not the project root. The copied `.env` is unchanged. All app storage is under `.local/storage`; application caches and the local application key also stay under `.local`. Mail is logged locally. No scheduler was started and no copied bank responses were imported.

Tests force an in-memory SQLite database and isolated storage. `.local/` and SQLite databases are Git-ignored. `sample files/1.xlsx` was already tracked before this work; an ignore rule does not untrack it. Review and sanitize that file before pushing to any new repository.

The development server binds to loopback. Do not deploy `dev/router.php` as a production entry point. The real web server must point to `public/`.

## What changed

- Added isolated local CLI/web entry points, setup/login generation, synthetic upload examples and read-only format inspection.
- Replaced MySQL-only `FIELD(status, ...)` ordering in the upload monitor with equivalent SQL `CASE`, allowing SQLite development.
- Isolated PHPUnit from the copied server environment and corrected its outdated assertion that `/` returns 200 (the app redirects to login).
- Added a synthetic ICICI/SBI import, dashboard and bulk-monitor smoke test.
- Preserved the pre-existing changes in upload controller/service/jobs/views and the untracked backup command.

## Release back to the server

1. Review `git diff` and untracked files. Distinguish the existing changes from this local setup. Create a feature branch and commit only reviewed source, tests, documentation and dependency lockfiles.
2. Before changing production, test on a separate MySQL staging database matching the server version, SQL mode, collation, timezone and PHP extensions. SQLite checks do not establish MySQL compatibility or production performance.
3. Capture a consistent database backup and uploaded-file backup, and verify restoration in staging. Record the current release commit, database migration status, worker configuration and cron entries.
4. Deploy source through Git or a release archive. Exclude `.env`, `.local`, database files, bank response samples, backups, `storage` contents, `bootstrap/cache` artifacts, `node_modules` and the Windows `vendor` copy. Preserve the server's `APP_KEY`, configuration and persistent storage.
5. On staging/production install locked PHP dependencies (`composer install --no-dev --prefer-dist --optimize-autoloader`). The main layouts now require the local Vite build: run `npm ci --ignore-scripts` and `npm run build`, then deploy public/build with its manifest. Do not deploy public/hot.
6. Apply only reviewed migrations using `php artisan migrate --force`; never use `migrate:fresh`, reset, refresh, or local seeders on production. The operations release adds `2026_11_06_000001_add_payment_operations.php`; see OPERATIONS_RELEASE.md before deployment.
7. Rebuild Laravel config/routes/views caches as appropriate and restart queue workers. Confirm queue `retry_after` exceeds the longest job timeout. Confirm the actual Laravel 12 schedule with `php artisan schedule:list`; it is defined in `routes/console.php` here.
8. Smoke-test login, restricted-user permissions, one synthetic import for each supported bank format, rejection downloads, export row totals and dashboard totals. Ensure watched folders point to the intended server paths before enabling processing.
9. Keep the previous release available. If rollback is needed, restore code first; assess schema compatibility before reversing migrations. Restore data only from a verified backup with a plan for payments received after that backup.

The server was not contacted or changed. A source-code push alone is not a deployment procedure for workers, migrations, caches and persistent files.

## Dashboard release — 5 November 2026

The Overview now uses shared date-range, date-basis, bank, debit-account and beneficiary filters. Default: 30 days ending yesterday. Legacy `?date=YYYY-MM-DD` links still select a single day. Date ranges are limited to 366 days.

Six charts show paid value by day, outcome distribution, daily outcome counts, bank paid-value comparison, leading rejection reasons and top beneficiaries. KPI links, chart drill-downs and the **Export this view** CSV use `PaymentReport` predicates. The CSV includes payment-date fallback, import date, reported outcome and original import status. Global ALL/TODAY Excel exports are separate administrator operations; the operations release replaces their writer and includes all outcomes. TODAY retains the existing name but selects yesterday by payment date with transaction-date fallback.

Reporting outcomes: Paid/SUCCESS plus import OK is successful; explicit REJECTED/REJECT/FAILED/FAILURE/RETURNED/RETURN is rejected/returned; PENDING/PROCESSING/IN PROCESS is pending; remaining import-rejected rows are import issues; other values are unknown. Case and surrounding ordinary spaces are normalized for reporting only. Source data remains unchanged. Pending means a response status, not a reconciled outstanding balance. Duplicate responses remain separate records. The current application timezone (UTC) is displayed rather than silently changing historical date interpretation.

For an optional synthetic preview, run `php dev/seed-dashboard.php`. This idempotently adds two DEMO files and 180 synthetic records across 60 days in `.local` only. A visible banner identifies demo records. The seeder does not import or alter copied real responses. It has been run for the local preview. Do not deploy or execute development helpers on production.

Validation: 31 PHPUnit tests / 108 assertions; JavaScript syntax check; desktop light/dark browser rendering, populated chart canvases, bank filtering and successful-payment drill-down checked. A narrow initial browser view was inspected; an additional 390px full-page capture timed out in browser automation, so that capture was not completed. The temporary viewport override was reset. No browser console errors were reported during the completed desktop checks. MySQL staging/load validation remains outstanding. That initial dashboard release required no schema change; the subsequent operations release does require the new migration.


## Operations release — 6 November 2026

See [OPERATIONS_RELEASE.md](OPERATIONS_RELEASE.md) for implemented capabilities, deployment steps and final verification. The latest suite passes 48 tests / 191 assertions on both isolated SQLite and disposable MariaDB 10.4.32. MySQL 8 CI is configured but has not run remotely.

## Job cash flow module — 1 December 2026

Open **Job cash flow** in the sidebar, or http://127.0.0.1:8000/cash-flow. The supplied report for job 71136-IOCL Vallur is imported as report 1 in the isolated local database. Original sources stay private under local storage.

See [the module guide](deploy/JOB_CASH_FLOW_MODULE.md) for the source structure, accounting rules, management charts, user rights, validation results and server release requirements. The new additive migration must be included in a hosted release; the local SQLite database must not be deployed.

Initial verification: 121 tests / 627 assertions on both SQLite and disposable MariaDB. The subsequent workbook/chart recheck passed 122 tests / 648 assertions on SQLite, actual-workbook checks, and all six chart datasets across 29 date windows. Partial-month labels now show the exact cutoff. See the module guide for the full verification record. The remote server has not been changed.
