"""Portable worker discovery and recovery tests, no root, live ACLs or database required."""
import importlib.util
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch


path = Path(__file__).resolve().parents[1] / "deploy" / "recover-bank-uploads.py"
spec = importlib.util.spec_from_file_location("recovery", path)
recovery = importlib.util.module_from_spec(spec)
spec.loader.exec_module(recovery)


class WorkerTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name).resolve()
        self.proc = self.root / "proc"
        self.php = self.root / "php8.2"
        self.php.touch()
        self.app = self.proc / "100" / "cwd"
        self.app.mkdir(parents=True)
        (self.app / "artisan").touch()
        # Avoid needing Windows symlink privileges to simulate /proc/PID/exe.
        resolve = Path.resolve
        def resolve_exe(path, strict=False):
            return self.php if path.name == "exe" else resolve(path, strict=strict)
        change = patch.object(Path, "resolve", resolve_exe)
        change.start()
        self.addCleanup(change.stop)

    def worker(self, pid, artisan, uid=33, gid=34, command="queue:work"):
        folder = self.proc / str(pid)
        folder.mkdir(exist_ok=True)
        (folder / "cmdline").write_bytes("\0".join(
            ["php", "-d", "memory_limit=512M", str(artisan), command, "--timeout=3600", ""]
        ).encode())
        (folder / "status").write_text(f"Uid:\t33\t{uid}\t33\t33\nGid:\t34\t{gid}\t34\t34\n")

    def test_ignores_other_sites_and_accepts_same_identity_pool(self):
        (self.root / "artisan").touch()
        self.worker(98, self.root / "artisan", uid=45)
        self.worker(99, self.app / "artisan", uid=0, command="queue:restart")
        self.worker(100, "artisan")
        self.worker(101, self.app / "artisan", command="queue:listen")
        self.assertEqual((33, 34, str(self.php)), recovery.detect_worker(self.app, self.proc))

    def test_refuses_no_worker_root_and_different_accounts(self):
        with self.assertRaises(RuntimeError):
            recovery.detect_worker(self.app, self.proc)
        self.worker(100, "artisan", uid=0)
        with self.assertRaises(RuntimeError):
            recovery.detect_worker(self.app, self.proc)
        self.worker(100, "artisan")
        self.worker(101, self.app / "artisan", uid=85)
        with self.assertRaises(RuntimeError):
            recovery.detect_worker(self.app, self.proc)

    @patch.object(subprocess, "check_output", return_value=b'["2026/12","../bad"]')
    @patch.object(subprocess, "run")
    def test_no_permissions_or_retries_on_bad_manifest(self, run, output):
        with self.assertRaises(RuntimeError):
            recovery.recover("apppay", "www-data", str(self.php))
        self.assertEqual(1, run.call_count)
        self.assertIn("test", run.call_args.args[0])

    @patch.object(subprocess, "check_output", return_value=b'["2026/12"]')
    @patch.object(subprocess, "run", side_effect=[None, subprocess.CalledProcessError(1, "bash")])
    def test_no_retry_after_probe_failure(self, run, output):
        with self.assertRaises(subprocess.CalledProcessError):
            recovery.recover("apppay", "www-data", str(self.php))
        self.assertEqual(2, run.call_count)

    @patch.object(subprocess, "check_output", side_effect=[b'["2026/12","2025/03"]', b'0'])
    @patch.object(subprocess, "run", return_value=subprocess.CompletedProcess([], 0))
    def test_repair_every_month_then_apply_and_check_under_worker(self, run, output):
        recovery.recover("apppay", "www-data", str(self.php))
        commands = [item.args[0] for item in run.call_args_list]
        self.assertEqual(["2025/03", "2026/12"], [cmd[3] for cmd in commands if cmd[0] == "bash"])
        self.assertEqual(["runuser", "-u", "apppay", "-g", "www-data", "--", str(self.php)], commands[-1][:7])
        self.assertIn("--all-failed", commands[-1])
        self.assertIn("--apply", commands[-1])
        self.assertIn("--count-failed", output.call_args.args[0])

    @patch.object(subprocess, "check_output", side_effect=[b'["2026/12"]', b'0'])
    @patch.object(subprocess, "run", return_value=subprocess.CompletedProcess([], 1))
    def test_held_result_remains_a_failure_even_with_zero_failed(self, run, output):
        with self.assertRaises(RuntimeError):
            recovery.recover("apppay", "www-data", str(self.php))


if __name__ == "__main__":
    unittest.main()
