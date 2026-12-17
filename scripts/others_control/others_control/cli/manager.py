"""Administration locale du registre et du superviseur Others."""

import argparse
import json
from pathlib import Path
import sqlite3
import sys

from others_control.manager.errors import ManagerError
from others_control.manager.repository import Repository
from others_control.manager.settings import MANAGER_CONFIG, load_settings
from others_control.manager.supervisor import Supervisor
from others_control.state.secrets import SecretStore


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=Path, default=MANAGER_CONFIG)
    commands = parser.add_subparsers(dest='command', required=True)
    commands.add_parser('keygen', help='Créer la clé locale, sans écrasement')
    commands.add_parser('init', help='Initialiser explicitement un registre neuf')
    commands.add_parser('check-state', help='Vérifier le format canonique des états persistants, sans les modifier')
    submit = commands.add_parser('submit')
    submit.add_argument('--file', type=Path, help='JSON de directive ; entrée standard par défaut')
    submit.add_argument('--idempotency-key', required=True)
    show = commands.add_parser('show')
    show.add_argument('directive_id')
    listing = commands.add_parser('list')
    listing.add_argument('--fleet-id')
    listing.add_argument('--limit', type=int, default=100)
    listing.add_argument('--offset', type=int, default=0)
    stop = commands.add_parser('stop')
    stop.add_argument('directive_id')
    commands.add_parser('supervise')
    once = commands.add_parser('run-once')
    once.add_argument('directive_id')
    args = parser.parse_args(argv)
    try:
        settings = load_settings(args.config)
        if args.command == 'keygen':
            SecretStore.generate(settings.key_file)
            print('Clé créée ; conservez-la séparément du registre et de ses sauvegardes.')
            return 0
        if args.command == 'init':
            Repository.initialize(settings)
            print('Registre initialisé.')
            return 0
        repo = Repository(settings)
        if args.command == 'check-state':
            from others_control.state.tactical import decode, validate_snapshot
            with repo.connect() as db:
                for row in db.execute('SELECT snapshot FROM fleet_state WHERE snapshot IS NOT NULL'):
                    validate_snapshot(decode(json.loads(row['snapshot'])))
            result = {'valid': True}
        elif args.command == 'submit':
            if args.file:
                with args.file.open() as stream:
                    raw = stream.read(65537)
            else:
                raw = sys.stdin.read(65537)
            if len(raw) > 65536:
                raise ManagerError('directive_too_large')
            result, _ = repo.submit(json.loads(raw), args.idempotency_key)
        elif args.command == 'show':
            result = repo.get(args.directive_id)
        elif args.command == 'list':
            result = repo.list(args.fleet_id, limit=args.limit, offset=args.offset)
        elif args.command == 'stop':
            result = repo.request_stop(args.directive_id)
        elif args.command == 'supervise':
            return Supervisor(settings).run() or 0
        elif args.command == 'run-once':
            repo.get(args.directive_id)
            return Supervisor(settings).run(only=args.directive_id, once=True)
        print(json.dumps(result, ensure_ascii=False))
        return 0
    except ManagerError as error:
        print(f'Gestionnaire : {error.code}', file=sys.stderr)
        return 1
    except (OSError, sqlite3.Error, ValueError, KeyError, TypeError, AttributeError):
        print('Configuration, registre ou données invalides ; aucun secret affiché.', file=sys.stderr)
        return 1
