"""Run with sudo python3 -I deploy/recover-bank-uploads.py from a trusted Linux deployment."""
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys


APP = Path(__file__).resolve().parents[1]
PERIOD = re.compile(r"[0-9]{4}/(?:0[1-9]|1[0-2])")


def detect_worker(app, proc=Path("/proc")):
    workers = set()
    artisan = (app / "artisan").resolve(strict=True)
    for pid in proc.glob("[0-9]*"):
        try:
            argv = os.fsdecode((pid / "cmdline").read_bytes()).rstrip("\0").split("\0")
            if "queue:work" not in argv and "queue:listen" not in argv:
                continue
            php = (pid / "exe").resolve(strict=True)
            if not re.fullmatch(r"php(?:[0-9]+(?:\.[0-9]+)?)?", php.name):
                continue
            for index, (script, command) in enumerate(zip(argv[1:], argv[2:]), start=1):
                if command not in ("queue:work", "queue:listen") or Path(script).name != "artisan":
                    continue
                if (pid / "cwd" / script).resolve(strict=True) != artisan:
                    continue
                if any(arg in ("-r", "-R", "-B", "-E", "-a", "-S", "--") for arg in argv[1:index]):
                    continue
                # Second numeric column is the effective ID, including systemd Group=.
                ids = {line.split()[0]: int(line.split()[2])
                       for line in (pid / "status").read_text(errors="replace").splitlines()
                       if line.startswith(("Uid:", "Gid:"))}
                workers.add((ids["Uid:"], ids["Gid:"], str(php)))
        except (FileNotFoundError, ProcessLookupError, PermissionError):
            continue  # Short-lived workers may terminate during the scan.
    if len(workers) != 1:
        raise RuntimeError(f"Found {len(workers)} distinct worker configurations for {artisan}. "
                           "Start this app's queue worker or resolve conflicting users, groups or PHP binaries.")
    uid, gid, php = workers.pop()
    if uid == 0 or gid == 0:
        raise RuntimeError("Refusing a root worker. Configure a dedicated service account.")
    return uid, gid, php


def recover(user, group, php):
    login = ["runuser", "-u", user, "-g", group, "--"]
    command = login + [php, "artisan", "bank-files:retry-unreadable", "all",
                       "--all-failed", "--no-ansi", "--no-interaction"]
    # A process name alone is not authority to receive a private file ACL.
    # Require access to this site's config and a successful database read first.
    config = "bootstrap/cache/config.php" if Path("bootstrap/cache/config.php").is_file() else ".env"
    subprocess.run(login + ["test", "-r", config], check=True)
    output = subprocess.check_output(command + ["--list-months"])
    months = json.loads(output)
    if not isinstance(months, list) or not months or not all(
            isinstance(m, str) and PERIOD.fullmatch(m) for m in months):
        raise RuntimeError("Unexpected month list from Laravel. No permissions changed.")
    for month in sorted(set(months)):
        print(f"Checking private uploads for {month}", flush=True)
        subprocess.run(["bash", "deploy/repair-bank-upload-access.sh", user, month,
                        group, "--allow-missing"], check=True)

    print("Verifying and processing FAILED ICICI and SBI files as the worker.", flush=True)
    # A held file must keep the run nonzero even if its status changed to PARTIAL.
    result = subprocess.run(command + ["--apply"])
    remaining = json.loads(subprocess.check_output(command + ["--count-failed"]))
    print(f"Remaining FAILED ICICI/SBI files: {remaining}", flush=True)
    if result.returncode or remaining != 0:
        raise RuntimeError("Recovery incomplete. Check held IDs and import results above before retrying.")
    print("Recovery completed successfully.")


def main():
    if sys.platform != "linux" or os.geteuid() != 0 or len(sys.argv) != 1:
        raise RuntimeError("Usage on Linux: sudo python3 -I deploy/recover-bank-uploads.py")
    import fcntl
    import grp
    import pwd

    os.environ["PATH"] = "/usr/sbin:/usr/bin:/sbin:/bin"
    os.environ.pop("BASH_ENV", None)
    os.chdir(APP)
    for tool in ("bash", "runuser", "setfacl", "find"):
        if not shutil.which(tool):
            raise RuntimeError(f"Missing {tool}. Install acl and util-linux on the host and rerun.")
    with (APP / "artisan").open("rb") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise RuntimeError("Another bank upload recovery is already running.")
        uid, gid, php = detect_worker(APP)
        binary = os.stat(php)
        if (binary.st_uid != 0 or binary.st_mode & (stat.S_IWGRP | stat.S_IWOTH)
                or not stat.S_ISREG(binary.st_mode)):
            raise RuntimeError("Expected a root-owned PHP executable without group or public write access.")
        user, group = pwd.getpwuid(uid).pw_name, grp.getgrgid(gid).gr_name
        print(f"Worker for {APP}: {user}:{group} using {php}", flush=True)
        recover(user, group, php)


if __name__ == "__main__":
    try:
        main()
    except (RuntimeError, OSError, ValueError, KeyError, subprocess.CalledProcessError) as exc:
        sys.exit(f"Bank upload recovery stopped. {exc}")
