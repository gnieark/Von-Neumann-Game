from __future__ import annotations

from scripts.others_control.tests import bootstrap  # noqa: F401

import unittest
from unittest.mock import Mock

from others_control.game_api.errors import ApiContractError, ApiRequestError, ConfigurationError
from others_control.manager.worker import WorkerOptions, run_worker
from others_control.strategies.defense_etoile.models import CycleResult


class WorkerTests(unittest.TestCase):
    def setUp(self) -> None:
        self.controller = Mock()
        self.controller.run_cycle.return_value = CycleResult()
        self.controller.run_activity_cycle.return_value = CycleResult()
        self.journal = Mock(next_poll_at=None)
        self.api = Mock()
        self.clock = 0.0
        self.logs = []

    def run_control(self, *, once=False, sleep=None) -> int:
        return run_worker(self.controller, self.api, self.journal,
                          WorkerOptions(once=once), logger=self.logs.append,
                          monotonic=lambda: self.clock, sleep=sleep or Mock())

    def test_retry_does_not_repeat_summary_and_closes_journal_when_sleep_is_interrupted(self) -> None:
        self.controller.run_cycle.side_effect = [ConnectionError('offline'), CycleResult()]
        sleeps = []
        def sleep(delay):
            sleeps.append(delay)
            if len(sleeps) == 2:
                raise KeyboardInterrupt
            self.clock += delay
        self.assertEqual(0, self.run_control(sleep=sleep))
        self.assertEqual([5, 20], sleeps)
        self.controller.log_fleet_summary.assert_called_once()
        self.assertEqual(2, self.controller.run_cycle.call_count)
        self.journal.close.assert_called_once()

    def test_interrupt_during_connection_retry_is_clean(self) -> None:
        self.controller.run_cycle.side_effect = ConnectionError('offline')
        self.assertEqual(0, self.run_control(sleep=Mock(side_effect=KeyboardInterrupt)))
        self.journal.close.assert_called_once()

    def test_once_returns_failure_without_sleep_and_auth_failure_is_not_retried(self) -> None:
        for error, once, expected in (
            (ConnectionError('offline'), True, 1),
            (ApiRequestError(403, 'forbidden', 'denied'), False, 1),
            (ApiContractError('invalid'), False, 2),
        ):
            with self.subTest(error=error):
                self.controller.run_cycle.side_effect = error
                sleep = Mock()
                self.assertEqual(expected, self.run_control(once=once, sleep=sleep))
                sleep.assert_not_called()

    def test_unexpected_error_is_propagated_but_journal_is_closed(self) -> None:
        self.controller.run_cycle.side_effect = RuntimeError('bug')
        with self.assertRaises(RuntimeError):
            self.run_control()
        self.journal.close.assert_called_once()

    def test_worker_options_reject_nonfinite_and_nonpositive_intervals(self) -> None:
        for value in (float('nan'), float('inf'), -1, 0):
            with self.subTest(value=value):
                with self.assertRaises(ConfigurationError):
                    WorkerOptions(activity_refresh_seconds=value)
                with self.assertRaises(ConfigurationError):
                    WorkerOptions(idle_refresh_seconds=value)

    def test_summary_precedes_cycle_and_alert_deadline_does_not_add_scans(self):
        events = []
        self.controller.log_fleet_summary.side_effect = lambda: events.append('summary')
        self.controller.run_cycle.side_effect = lambda: events.append(('general', self.clock)) or CycleResult()
        self.controller.run_activity_cycle.side_effect = lambda: events.append(('activity', self.clock)) or CycleResult()
        self.journal.next_poll_at = 0
        def poll(api):
            if self.clock >= self.journal.next_poll_at:
                events.append(('alerts', self.clock))
                self.journal.next_poll_at = self.clock + 300
        self.journal.poll_alerts.side_effect = poll
        def sleep(delay):
            if self.clock >= 400:
                raise KeyboardInterrupt
            self.clock += delay
        result = run_worker(self.controller, self.api, self.journal, WorkerOptions(False, 600, 200),
                            logger=self.logs.append, monotonic=lambda: self.clock, sleep=sleep)
        self.assertEqual(0, result)
        self.assertEqual(['summary', ('alerts', 0), ('general', 0), ('activity', 200),
                          ('alerts', 300), ('activity', 400)], events)

    def test_activity_runs_at_twenty_seconds(self):
        sleeps = []
        def sleep(delay):
            sleeps.append(delay)
            if len(sleeps) == 2:
                raise KeyboardInterrupt
            self.clock += delay
        self.assertEqual(0, self.run_control(sleep=sleep))
        self.assertEqual([20, 20], sleeps)
        self.controller.run_cycle.assert_called_once()
        self.controller.run_activity_cycle.assert_called_once()
