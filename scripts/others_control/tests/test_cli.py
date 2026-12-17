from __future__ import annotations

from scripts.others_control.tests import bootstrap  # noqa: F401

import unittest
from contextlib import redirect_stderr
from io import StringIO
from unittest.mock import Mock, PropertyMock, call, patch

from others_control.cli.defense import build_argument_parser, main, timestamped_logger
from others_control.config import ApiConfiguration
from others_control.strategies.defense_etoile.models import CycleResult


class CliTests(unittest.TestCase):
    def test_repair_cost_option_rejects_negative_and_non_finite_values(self) -> None:
        for value in ("-1", "nan", "inf"):
            with self.subTest(value=value), redirect_stderr(StringIO()):
                self.assertEqual(2, main(["--fleet-id", "fleet_test", "--repair-metals-per-integrity-point", value]))

    def test_cli_accepts_exactly_one_identifier_kind(self) -> None:
        parser = build_argument_parser()

        mothership_arguments = parser.parse_args(["--mothership-id", "mother"])
        fleet_arguments = parser.parse_args(["--fleet-id", "fleet_test"])

        self.assertEqual("mother", mothership_arguments.mothership_id)
        self.assertIsNone(mothership_arguments.fleet_id)
        self.assertEqual("fleet_test", fleet_arguments.fleet_id)
        self.assertIsNone(fleet_arguments.mothership_id)
        self.assertEqual(20.0, fleet_arguments.activity_refresh_seconds)
        self.assertEqual(300.0, fleet_arguments.idle_refresh_seconds)
        with redirect_stderr(StringIO()):
            with self.assertRaises(SystemExit):
                parser.parse_args([])
            with self.assertRaises(SystemExit):
                parser.parse_args(["--mothership-id", "mother", "--fleet-id", "fleet_test"])

    def test_cli_delegates_to_registered_execution(self):
        config = ApiConfiguration("http://localhost", "token")
        with patch("others_control.cli.defense.load_config", return_value=config), \
             patch("others_control.cli.defense.run_local_defense", return_value=0) as run:
            self.assertEqual(0, main(["--fleet-id", "fleet_test", "--once"]))
            self.assertEqual(config, run.call_args.args[1])
            self.assertTrue(run.call_args.args[0].once)


if __name__ == "__main__":
    unittest.main()
