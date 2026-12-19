# ICICI and SBI bulk upload recovery

The web process saves a file and a separate queue worker reads it. Private files use mode 0660. If the worker has no matching owner, group or access control list (ACL) entry, a stored file can fail before parsing. Keep payment data private. Do not grant access to all server users.

## Restore access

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
