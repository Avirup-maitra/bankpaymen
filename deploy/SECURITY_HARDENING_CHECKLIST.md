# Server Security Hardening Checklist (Root / Sysadmin)

This complements the application-level P1/P2/P3 changes already applied in the repo.

## 1. Shared-Host OS Permissions (30+ Apache vhosts)

```bash
sudo usermod -aG www-data apppay
sudo chown apppay:www-data /var/www/pay_transaction/.env
sudo chmod 0640 /var/www/pay_transaction/.env
sudo chmod 2770 /var/www/pay_transaction/storage/framework/sessions
sudo chmod 2770 /var/www/pay_transaction/storage/logs
sudo chmod 0660 /var/www/pay_transaction/storage/logs/*.log
sudo find /var/www/pay_transaction/storage/app/private/bank_uploads -type d -exec chmod 2770 {} +
sudo find /var/www/pay_transaction/storage/app/private/bank_uploads -type f -exec chmod 0660 {} +
```

**After `apppay` is confirmed in `www-data` (`id apppay`):** tighten `config/filesystems.php` `disks.local.permissions` from `0664`/`0775` back to `0660`/`0770`. Do **not** tighten before `apppay` joins `www-data` or web uploads become unreadable to the queue worker.

## 2. TLS, Domain Alignment & Banner Hardening

- Install TLS certificate and replace `/etc/apache2/sites-available/bankpayment.conf` using `deploy/apache-bankpayment-tls.conf.example` (redirect `:80` → `:443`).
- In `/etc/apache2/conf-enabled/security.conf`, set `ServerTokens Prod` and `ServerSignature Off`.
- Move `/dr-secure-platform` (`phpmyadmin.conf`) to HTTPS-only (disable global port-80 exposure across the other 29 vhosts).
- Align Apache PHP (`mod_php8.3`) and CLI/cron/queue PHP (`8.2.28`) to a single supported version (`8.3` recommended), and verify `pdo_mysql` and `pdo_sqlite` (for PHPUnit feature tests).

## 3. Production `.env` Changes (After TLS Is Live)

- Remove the duplicate `APP_ENV=local` line (keep `APP_ENV=production`).
- Confirm canonical domain in `APP_URL` (`epayment.bridgeroof.in` vs `.co.in`).
- Set:
  - `APP_DEBUG=false`
  - `LOG_CHANNEL=daily`
  - `LOG_LEVEL=warning`
  - `SESSION_DRIVER=database`
  - `SESSION_ENCRYPT=true`
  - `SESSION_SECURE_COOKIE=true`
  - `SESSION_SAME_SITE=strict`
  - `AUTH_PASSWORD_TIMEOUT=900`
  - `MFA_REQUIRE_PRIVILEGED=true` (only **after** all `ADMIN`/`SUPERUSER` accounts enroll in 2FA!)

Then run `php artisan config:cache && php artisan route:cache && php artisan view:cache`.

## 4. Queue Worker & Log Rotation

- Install `deploy/payment-worker.service.example` as `/etc/systemd/system/payment-worker.service`, enable it, and remove `queue_worker_watchdog.sh` from `apppay`'s crontab.
- Install `deploy/logrotate-pay-transaction.example` as `/etc/logrotate.d/pay-transaction`.
- Review stale Dec 5 jobs in `failed_jobs` and prune once verified (`php artisan queue:prune-failed --hours=168`).

## 5. Inactive Account Auditing

- Preview accounts inactive for 90+ days:
  `php artisan users:lock-inactive --days=90 --dry-run`
- Apply lock only after review:
  `php artisan users:lock-inactive --days=90`
