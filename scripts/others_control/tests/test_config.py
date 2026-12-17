from __future__ import annotations

from scripts.others_control.tests import bootstrap  # noqa: F401

from contextlib import redirect_stdout, redirect_stderr
from io import StringIO
import json
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import patch

from others_control.config import load_config
from others_control.game_api.errors import ConfigurationError


class ConfigTests(unittest.TestCase):
    def setUp(self) -> None:
        self.directory = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.config = self.directory / 'config.toml'
        self.token = self.directory / 'token'
        self.token.write_text('secret-value\n')
        self.config.write_text('base_url = "https://game.example/"\napi_token_file = "token"\n'
                               'logistics_state_dir = "states"\njournal_dir = "journals"\n')

    def test_paths_resolve_from_configuration_directory_and_secret_is_not_repr(self) -> None:
        config = load_config(self.config)
        self.assertEqual('https://game.example', config.base_url)
        self.assertEqual('secret-value', config.api_token)
        self.assertEqual(self.directory / 'states', config.logistics_state_dir)
        self.assertEqual(self.directory / 'journals', config.journal_dir)
        self.assertNotIn('secret-value', repr(config))

    def test_invalid_or_inline_secrets_are_rejected_without_leaking_contents(self) -> None:
        for content in ('{"api_token": "secret-value"}', 'base_url = "secret-value',
                        'base_url = "http://secret-value@example.com"\napi_token_file = "token"',
                        'api_token = "secret-value"', 'api_token_file = []'):
            with self.subTest(content=content):
                self.config.write_text(content)
                with self.assertRaises(ConfigurationError) as error:
                    load_config(self.config)
                self.assertNotIn('secret-value', str(error.exception))

    def test_missing_and_multiline_token_are_rejected(self) -> None:
        for token in ('', 'secret-value\nInjected: header', 'é'):
            self.token.write_text(token)
            with self.assertRaises(ConfigurationError):
                load_config(self.config)
        self.token.unlink()
        with self.assertRaises(ConfigurationError):
            load_config(self.config)


class ConfigMigrationTests(unittest.TestCase):
    def setUp(self) -> None:
        self.directory = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.source = self.directory / 'config.json'
        self.original = json.dumps({'base_url': 'https://game.example', 'api_token': 'secret-value'})
        self.source.write_text(self.original)
        self.destination = self.directory / 'new.toml'
        self.token = self.directory / 'token'
        self.logistics = self.directory / 'existing-logistics'
        self.journal = self.directory / 'existing-journal'
        self.logistics.mkdir()
        self.state = self.logistics / 'fleet.json'
        self.state.write_text('{"state": "preserved"}')
        script = Path(__file__).resolve().parents[1] / 'migrations/migrate-config.py'
        self.migration = runpy.run_path(str(script))

    def migrate(self, apply: bool = False) -> None:
        self.migration['migrate'](self.source, self.destination, self.token,
                                  self.logistics, self.journal, apply=apply)

    def test_dry_run_then_apply_keeps_source_states_and_restricts_secret_permissions(self) -> None:
        self.migrate()
        self.assertFalse(self.destination.exists())
        self.assertFalse(self.token.exists())
        self.migrate(apply=True)
        config = load_config(self.destination)
        self.assertEqual('secret-value', config.api_token)
        self.assertEqual(self.logistics, config.logistics_state_dir)
        self.assertEqual(self.journal, config.journal_dir)
        self.assertEqual(0o600, self.token.stat().st_mode & 0o777)
        self.assertEqual(self.original, self.source.read_text())
        self.assertEqual('{"state": "preserved"}', self.state.read_text())
        self.assertNotIn('secret-value', self.destination.read_text())
        with self.assertRaises(ValueError):
            self.migrate(apply=True)

    def test_partial_write_failure_cleans_only_new_files(self) -> None:
        real_open = __import__('os').open
        def fail_second(path, *args):
            if path == self.destination:
                raise PermissionError('denied')
            return real_open(path, *args)
        with patch('os.open', side_effect=fail_second), self.assertRaises(PermissionError):
            self.migrate(apply=True)
        self.assertFalse(self.token.exists())
        self.assertFalse(self.destination.exists())
        self.assertEqual(self.original, self.source.read_text())

    def test_cli_errors_do_not_echo_secret_source(self) -> None:
        self.source.write_text('secret-value invalid JSON')
        output = StringIO()
        with redirect_stdout(output), redirect_stderr(output):
            code = self.migration['main']([
                '--source', str(self.source), '--destination', str(self.destination),
                '--token-file', str(self.token), '--logistics-state-dir', str(self.logistics),
                '--journal-dir', str(self.journal), '--apply',
            ])
        self.assertEqual(1, code)
        self.assertNotIn('secret-value', output.getvalue())
        self.assertFalse(self.token.exists())
