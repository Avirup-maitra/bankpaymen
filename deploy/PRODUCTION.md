# Production deployment and acceptance

The local application is a development sandbox, not the production host. Do not copy `.local`, the local database, its key, credentials or development entry points into production. Preserve the server's original `.env`, APP_KEY and persistent storage. Never expose the repository root through the web server: serve `public/` only.

## Build a release

Use the committed dependency locks. On a trusted build machine:

```sh
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
npm ci --ignore-scripts
npm run build
composer audit --locked --no-dev
npm audit --audit-level=high
```

The application now uses Vite-built local Tailwind, Alpine and Chart.js assets. Deploy `public/build` including its manifest; it is generated and Git-ignored. Do not deploy `public/hot`. A source push without the compiled assets is incomplete. Node is needed to build, not to serve the application. Fonts use the system fallback without an external font request. Frontend source is `resources/js/payment-dashboard.js`; the former public script is no longer loaded.

CI installs both locked dependency sets, builds the frontend and runs the test suite against SQLite and MySQL 8. Review the actual CI result before release.

## Required server settings

- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-host`.
- `SESSION_SECURE_COOKIE=true`; terminate valid HTTPS at your web server/proxy and configure trusted proxies for the actual deployment.
- `ALLOW_REGISTRATION=false`; verify at least one active, explicit ADMIN role.
- Use a durable queue such as database or Redis. Queue visibility/retry interval must exceed the 3600-second import timeout; current default is 3660 seconds.
- Use persistent private upload storage, database and shared cache across releases. Multi-host workers require shared locks/cache and storage. Do not enable multiple workers on SQLite for production loads.
- Grant PHP write access only to necessary storage/cache paths. Keep database credentials and backups outside public access.

## Worker and scheduler

Adapt `deploy/queue-worker.conf.example` for Linux Supervisor. It restarts the worker after failures and graceful restarts. Configure equivalent service management on Windows if that is your actual production host. A terminal left open is not supervision.

Schedule `php /var/www/pay_transaction/artisan schedule:run` once per minute with the application's service account. Inspect `php artisan schedule:list` before enabling it; existing watched-folder and export schedules must match your intended production paths. Do not point a staging scheduler at production folders.

Alert on stopped workers, growing/old pending jobs, failed jobs, insufficient disk space and failed backups. The `/up` endpoint is application liveness only, not proof that imports are being processed.

## Release procedure

1. Validate on server-matched staging with sanitized ICICI/SBI files, including each actual file format and realistic large files. Check payment totals against source files, chart/CSV/XLSX consistency, access scoping, duplicate uploads and failure/retry behaviour.
2. Pause incoming uploads and processing; take and restore-test a consistent database plus uploaded-file backup. Preserve the original APP_KEY separately.
3. Install the release, apply reviewed migrations with `php artisan migrate --force`, and run `php artisan payments:index-history` when introducing history indexing. Never use fresh/reset migrations or demo seeders on production.
4. Run `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache`, then `php artisan payments:deployment-check`. Ensure all database migrations (operations, bank statements, and `job_cash_flow_reports` / `job_cash_flow_profiles`) are applied and no sample/data files exist in `public/`.
5. Run `php artisan queue:restart`; verify the supervisor starts fresh workers with the new code. Resume uploads and confirm a small accepted import reaches its final state.
6. Verify authenticated pages and downloads are not cached by a reverse proxy/CDN. Confirm error pages hide stack traces. Confirm backups, alerts and scheduler behaviour on the real host.

Keep the previous release and verified backup. Do not roll back migrations blindly: new exception cases and reconciliation registers are persistent data. Assess compatibility and recovery for transactions received since the backup.

## Reporting rules

Actual uploads and synthetic demo records are separate. The default dashboard, transaction filters and global exports use actual uploads. Explicit demo selection is available for preview charts. Successful imports are not necessarily successful payments: reporting still uses both bank outcome and import validity. Date filters use the selected date basis; original source values remain intact. Amount totals and source row counts must be reconciled in staging before acceptance.

Local checks do not establish production capacity, server security or bank-format acceptance. Record staging results and the actual server configuration before calling the deployment production-ready.

## Verification recorded in this local pass

- 52 tests / 211 assertions passed on SQLite and disposable MariaDB 10.4.32 after the dependency updates.
- Production Vite build, Laravel route/view caching and applicable local readiness checks passed.
- Composer production dependency audit: no advisories or abandoned packages reported. npm audit: zero vulnerabilities reported at the time of this check.
- Desktop dashboard checked in-browser with real uploaded totals; charts rendered and no browser warnings/errors were reported. Full mobile acceptance and production-scale load testing remain outstanding.
- The local queue worker was restarted on the updated code. The disposable database service was stopped. No remote deployment was performed.
