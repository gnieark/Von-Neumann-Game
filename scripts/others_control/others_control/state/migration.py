"""Migration explicite des points de reprise tactiques v1/v2 vers v3, hors exécution."""

from contextlib import ExitStack
import json
import os
import sqlite3

from others_control.manager.errors import ManagerError
from others_control.manager.locks import ProcessLock
from others_control.manager.repository import Repository
from others_control.state.secrets import canonical
from .tactical import decode, encode, validate_snapshot
from others_control.strategies.defense_etoile.installation import InstallationState


def migrate(settings, *, apply=False, backup=None):
    repo = Repository(settings)
    with ExitStack() as stack:
        stack.enter_context(ProcessLock(settings.locks, 'supervisor:' + settings.base_url))
        db = stack.enter_context(repo.transaction())
        fleets = db.execute('SELECT DISTINCT fleet_id FROM directives UNION SELECT fleet_id FROM fleet_state').fetchall()
        for fleet in fleets:
            stack.enter_context(ProcessLock(settings.locks, 'fleet:' + settings.base_url + ':' + fleet['fleet_id']))
        if db.execute('SELECT 1 FROM fleet_state WHERE dirty=1').fetchone() or db.execute("SELECT 1 FROM commands WHERE status='pending'").fetchone():
            raise ManagerError('reconcile_before_migration')
        updates = []
        for row in db.execute('SELECT fleet_id,snapshot FROM fleet_state WHERE snapshot IS NOT NULL'):
            try:
                data = decode(json.loads(row['snapshot']))
                if data.get('version') == 3:
                    validate_snapshot(data)
                    continue
                if type(data.get('version')) is not int or data['version'] not in (1, 2):
                    raise ValueError()
                shape = {'version','central','scouts','depot','logistics','hazards'}
                if data['version'] == 2:
                    shape.add('installation')
                if set(data) != shape:
                    raise ValueError()
                if data['version'] == 1:
                    data['installation'] = None
                    active = db.execute("SELECT * FROM directives WHERE fleet_id=? AND status NOT IN ('stopped','failed','succeeded')", (row['fleet_id'],)).fetchone()
                    if active and active['progress_at'] is not None:
                        target = json.loads(active['target'])['relative']
                        data['installation'] = InstallationState(active['id'], tuple(target[k] for k in ('x','y','z')),
                                                                 phase='defending', installed=True)
                data['version'] = 3
                data['attack'] = None
                validate_snapshot(data)
                updates.append((canonical(encode(data)), row['fleet_id']))
            except (ValueError, KeyError, TypeError, AttributeError):
                raise ManagerError('invalid_tactical_state') from None
        blocked = db.execute("SELECT count(*) FROM directives WHERE status='blocked' AND phase='target_installation_not_implemented'").fetchone()[0]
        if apply and (updates or blocked):
            if backup is None:
                raise ManagerError('migration_backup_required')
            fd = os.open(backup, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
            os.close(fd)
            with repo.connect() as source, sqlite3.connect(backup) as destination:
                source.backup(destination)
            db.executemany('UPDATE fleet_state SET snapshot=? WHERE fleet_id=?', updates)
            db.execute("""UPDATE directives SET status='queued',phase='preparing',run_id=NULL,pid=NULL,outcome=NULL,
                          next_retry_at=0 WHERE status='blocked' AND phase='target_installation_not_implemented'""")
        return {'apply': apply, 'snapshots': len(updates), 'unblockedDirectives': blocked}


def main():
    import argparse
    from pathlib import Path
    import sys
    from others_control.manager.settings import load_settings
    parser = argparse.ArgumentParser(description='Migration explicite des états tactiques, hors exécution.')
    parser.add_argument('--config', type=Path, required=True)
    parser.add_argument('--apply', action='store_true')
    parser.add_argument('--backup', type=Path)
    args = parser.parse_args()
    try:
        print(json.dumps(migrate(load_settings(args.config), apply=args.apply, backup=args.backup)))
        return 0
    except ManagerError as error:
        print(error.code, file=sys.stderr)
    except (OSError, sqlite3.Error):
        print('Migration impossible : vérifiez les chemins, droits et sauvegardes.', file=sys.stderr)
    return 1


if __name__ == '__main__':
    raise SystemExit(main())
