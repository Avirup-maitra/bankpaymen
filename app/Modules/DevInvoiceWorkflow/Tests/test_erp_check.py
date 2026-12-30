"""Offline checks. The Oracle login is always mocked."""
import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch

spec = importlib.util.spec_from_file_location("checker", Path(__file__).with_name("check_erp_test.py"))
checker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(checker)


class DiagnosticTests(unittest.TestCase):
    def setUp(self):
        home = tempfile.TemporaryDirectory()
        self.addCleanup(home.cleanup)
        directory = Path(home.name) / ".config" / "epayment-erp-test"
        directory.mkdir(parents=True)
        (directory / "dev-endpoint").write_text("dev.invalid:1536")
        self.params = Mock(host="dev.invalid", port=1536, protocol="tcp", service_name="DEV")
        self.enterContext(patch.object(checker, "read_tns", return_value=self.params))
        self.enterContext(patch("pathlib.Path.home", return_value=Path(home.name)))
        self.enterContext(patch("sys.stdin.isatty", return_value=True))
        self.enterContext(patch("sys.argv", ["checker", "--apps-test"]))
        self.prompt = self.enterContext(patch("builtins.input", return_value="CDBDEV"))
        self.password = self.enterContext(patch("getpass.getpass", return_value="dummy"))
        self.connect = self.enterContext(patch("oracledb.connect", autospec=True))
        self.db = self.connect.return_value.__enter__.return_value
        self.cursor = self.db.cursor.return_value.__enter__.return_value

    def test_read_only_and_rollback(self):
        self.cursor.fetchone.side_effect = [checker.EXPECTED, (1, 10, 3)]
        checker.main()
        self.assertEqual(self.connect.call_args.kwargs["user"], "APPS")
        self.assertEqual([c.args[0] for c in self.cursor.execute.call_args_list],
                         ["SET TRANSACTION READ ONLY", checker.IDENTITY, checker.COUNTS])
        self.assertEqual(self.cursor.execute.call_args.kwargs, {"supplier":"87701","ou":105})
        self.db.rollback.assert_called_once()

    def test_mismatch_stops_before_counts(self):
        self.cursor.fetchone.return_value = ("OTHER", "DEV", "dev")
        with self.assertRaisesRegex(SystemExit, "unexpected database"):
            checker.main()
        self.assertEqual(self.cursor.execute.call_count, 2)
        self.db.rollback.assert_called_once()

    def test_wrong_host(self):
        self.params.host = "other.invalid"
        with self.assertRaisesRegex(SystemExit, "endpoint differs"):
            checker.main()
        self.password.assert_not_called()
        self.connect.assert_not_called()

    def test_cancelled(self):
        self.prompt.return_value = "NO"
        with self.assertRaisesRegex(SystemExit, "Cancelled"):
            checker.main()
        self.password.assert_not_called()
        self.connect.assert_not_called()

    def test_normal_reporting_path_unchanged(self):
        self.prompt.return_value = "APPS"
        with patch("sys.argv", ["checker","--tns"]), self.assertRaisesRegex(SystemExit, "XXBNR_PORTAL_RO"):
            checker.main()
        self.connect.assert_not_called()


if __name__ == "__main__":
    unittest.main()
