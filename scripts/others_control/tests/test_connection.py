from __future__ import annotations

from scripts.others_control.tests import bootstrap  # noqa: F401

from contextlib import redirect_stdout, redirect_stderr
from io import StringIO
import unittest
from unittest.mock import ANY, patch

from others_control.cli.connection import ENDPOINTS, main
from others_control.config import ApiConfiguration
from others_control.game_api.errors import ApiContractError, ConfigurationError


class ConnectionTests(unittest.TestCase):
    def setUp(self):
        self.enterContext(patch('others_control.cli.connection.local_repository'))
        self.enterContext(patch('others_control.cli.connection.SharedRateLimiter'))

    def test_checks_every_read_using_common_transport_even_when_one_fails(self) -> None:
        with patch('others_control.cli.connection.load_config', return_value=ApiConfiguration('https://game.test', 'secret')), \
             patch('others_control.cli.connection.HttpOthersApi') as api_class, \
             redirect_stdout(StringIO()), redirect_stderr(StringIO()):
            api_class.return_value.read_json.side_effect = [{}, ApiContractError('invalid'), {}, {}]
            self.assertEqual(1, main([]))
            api_class.assert_called_once_with('https://game.test', 'secret', 10, limiter=ANY)
            self.assertEqual([path for _, path in ENDPOINTS],
                             [c.args[0] for c in api_class.return_value.read_json.call_args_list])

    def test_bad_configuration_does_not_contact_game(self) -> None:
        with patch('others_control.cli.connection.load_config', side_effect=ConfigurationError('invalid')), \
             patch('others_control.cli.connection.HttpOthersApi') as api_class, redirect_stderr(StringIO()):
            self.assertEqual(2, main([]))
            api_class.assert_not_called()
