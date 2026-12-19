#!/usr/bin/env bash
# Run with sudo. Supply the actual PHP queue worker login.
# Adds worker access to private bank uploads. Does not run PHP, change groups or retry jobs.
set -euo pipefail
export LC_ALL=C
worker=${1:-}
period=${2:-$(date +%Y/%m)}
if [[ ! $worker =~ ^[a-zA-Z_][a-zA-Z0-9_.-]*$ || ! $period =~ ^[0-9]{4}/(0[1-9]|1[0-2])$ ]]; then
    echo "Usage: sudo bash deploy/repair-bank-upload-access.sh WORKER_USER YYYY/MM" >&2
    exit 2
fi
uid=$(id -u "$worker")
if [[ $uid == 0 || $EUID != 0 ]]; then
    echo "Run with sudo and specify a non-root worker." >&2
    exit 2
fi
for bin in setfacl runuser find; do
    command -v "$bin" >/dev/null || { echo "Missing $bin. Install the Linux acl and util-linux packages." >&2; exit 1; }
done
cd "$(dirname "$0")/.."
[[ -f artisan && -d storage/app/private ]] || { echo "Laravel private storage not found." >&2; exit 1; }
root="$PWD/storage/app/private/bank_uploads"
year="$root/${period%/*}"
month="$root/$period"
login=(-u "$worker")
if [[ -n ${3:-} ]]; then login+=(-g "$3"); fi
as_worker() { runuser "${login[@]}" -- "$@"; }
targets=()
for dir in "$root" "$year" "$month"; do
    if [[ ! -e $dir && ! -L $dir && $dir != "$root" && ${4:-} == --allow-missing ]]; then
        # Never create a root-owned directory on the uploader's behalf.
        echo "Missing $dir. Repairing inheritance on existing parents only."
        break
    fi
    [[ -d $dir && ! -L $dir ]] || { echo "Expected a real upload directory at $dir" >&2; exit 1; }
    targets+=("$dir")
done
if ! as_worker test -x "$PWD/storage/app/private"; then
    echo "Worker lacks traversal to storage/app/private. Check parent ACLs before continuing." >&2
    exit 1
fi
# The default ACL survives date rollover and permits the named worker to read
# new files even if the web and worker accounts have no group in common.
for dir in "${targets[@]}"; do
    # A named user ACL takes precedence over existing group grants. Preserve
    # directory write access for shared worker / importer logins.
    rights=r-x
    if as_worker test -w "$dir"; then rights=rwx; fi
    setfacl -P -m "u:$uid:$rights,d:u:$uid:$rights,d:o::---" -- "$dir"
    as_worker test -x "$dir" || { echo "Worker cannot traverse $dir." >&2; exit 1; }
done
# Only the requested month, regular files, no symlinks or hard links.
if [[ ${#targets[@]} == 3 ]]; then
    find "$month" -maxdepth 1 -type f -links 1 -exec setfacl -P -m "u:$uid:r--" -- {} +
    blocked=$(as_worker find "$month" -maxdepth 1 -type f ! -readable -printf 'x')
    [[ -z $blocked ]] || { echo "Worker still cannot read ${#blocked} file(s). Check ACL masks, mounts and SELinux." >&2; exit 1; }
fi
# Simulate rollover inside a fresh root-owned directory. Never write to
# existing uploads. Only the worker needs traversal through this probe.
probe_dir=$(mktemp -d "${targets[-1]}/.worker-read-test.XXXXXXXX")
probe="$probe_dir/sample.txt"
trap 'rm -f -- "$probe" && rmdir -- "$probe_dir"' EXIT
chmod 0710 "$probe_dir"
printf 'worker-read-test\n' > "$probe"
chmod 0660 "$probe"
as_worker grep -qx worker-read-test "$probe" || { echo "New uploads are still inaccessible." >&2; exit 1; }
echo "Worker $worker passed the access probe in ${targets[-1]}. No payment records changed."
