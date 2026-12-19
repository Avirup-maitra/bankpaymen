# ICICI and SBI bulk upload recovery

The web process saves a file and a separate queue worker reads it. Private files use mode 0660. If the worker has no matching owner, group or access control list (ACL) entry, a stored file can fail before parsing. Keep payment data private. Do not grant access to all server users.

## Automatic recovery after git pull

From the trusted application checkout on the Linux queue host, run this command once.

~~~bash
sudo python3 -I deploy/recover-bank-uploads.py
~~~

The command requires Python 3.8+, Bash, util-linux, the Linux acl package and a filesystem with POSIX ACL support. It expects the normal private local disk, a worker that can read the normal .env or bootstrap/cache/config.php file, and a running PHP `artisan queue:work` or `queue:listen` process. No database migration is required.

1. The script identifies this checkout by the resolved artisan path. Multiple workers may share one non-root account, group and PHP binary. It stops on missing or conflicting configurations and requires a root-owned PHP binary without group or public write access.
2. It asks Laravel for all failed ICICI and SBI upload months and includes the current month. The existing ACL helper repairs access for the worker and tests inheritance. Missing months are never created as root.
3. It invokes Laravel as that worker to synchronously retry **all eligible FAILED ICICI and SBI files**, including scheduled imports and failures unrelated to permissions. The original path and SHA-256 must verify. It holds files with existing rows, processing errors, missing sources or links. It leaves PROCESSED, PARTIAL, REJECTED, RECEIVED and PROCESSING files alone.
4. It checks the database again. Success requires zero remaining FAILED files and no held or unsuccessful imports. A nonzero exit requires checking the printed IDs and processing history. Fix those causes before rerunning. Completed imports will be skipped.

The script does not install packages, restart services, replay the failed job queue or require another upload. ACL changes take effect immediately. Use the normal deployment process to reload long-lived workers when PHP code changes. On Debian or Ubuntu, if the host reports missing setfacl, the administrator can install it with `sudo apt-get install -y acl`.

## Manual alternative for a single month of unreadable bulk failures

Deploy the patch to the application. Keep the existing environment, database and storage. No migration is needed. On the Linux host, identify the queue process for this application. Confirm its working directory if the host runs multiple Laravel sites.

~~~bash
cd /var/www/pay_transaction
ps -eo pid,user:32,group:32,args | grep '[a]rtisan queue:work'
# Replace PID with the numeric PID of the relevant process.
sudo readlink -f /proc/PID/cwd
read -r -p 'Confirmed queue worker Linux username: ' worker
id "$worker"
~~~

Use the month from the failed storage path. Run the following in the same shell. The script requires the Linux acl and util-linux packages and a filesystem that supports POSIX ACLs. Run the reviewed script from a trusted deployment directory.

~~~bash
sudo bash deploy/repair-bank-upload-access.sh "$worker" 2026/12
~~~

The script grants named worker access on the upload directories, sets inherited permissions for new years and months, and grants read access to existing regular files in the selected month. It verifies the worker can read a synthetic file in a new directory. It does not modify payment records. Repeat for another affected month only if necessary.

If any check fails, stop. Check parent directory traversal, shared storage mounts, service account, ACL masks and any SELinux or service sandbox denials. Do not make the storage tree public. If the web and worker hosts differ, confirm they use the same private volume.

## Process stored files

Gracefully restart this application's managed workers after deploying PHP changes. Use the service manager already in use. If the managed workers automatically respawn, Laravel's graceful restart is available via the following command.

~~~bash
sudo -u "$worker" php artisan queue:restart
~~~

Wait for active automatic retries to finish. Verify the worker is running. Preview the remaining failures, then apply after checking the IDs. Use the same PHP binary and environment as the worker. If using an authoritative Composer class map, rebuild the deployment autoloader before running the new command.

~~~bash
sudo -u "$worker" php artisan bank-files:retry-unreadable 2026/12
sudo -u "$worker" php artisan bank-files:retry-unreadable 2026/12 --apply
sudo -u "$worker" php artisan bank-files:retry-unreadable 2026/12
~~~

Add one or more `--id=123` options to limit recovery to specific file IDs. The command imports synchronously. It checks the original SHA-256, ignores unrelated failures, and holds missing or changed files and any with existing rows or errors. A final preview should show zero eligible failures. Check both banks in Files & queue for transaction counts, totals and any parser errors. Do not upload duplicate files or replay the entire failed job queue.
