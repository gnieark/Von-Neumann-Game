"""Commandes locales utilisant les mêmes verrous et budgets que le superviseur."""

from dataclasses import replace
import uuid

from others_control.game_api.http_api import HttpOthersApi
from others_control.game_api.rate_limit import SharedRateLimiter
from .errors import ManagerError
from .repository import Repository
from .settings import load_settings
from .supervisor import Supervisor


def local_repository(config, manager_config):
    settings = load_settings(manager_config)
    if config.base_url != settings.base_url:
        raise ManagerError('game_instance_mismatch')
    if config.logistics_state_dir.resolve() != settings.logistics_dir.resolve() or config.journal_dir.resolve() != settings.journal_dir.resolve():
        raise ManagerError('state_directory_mismatch')
    return Repository(settings)


def run_local_defense(arguments, config):
    repo = local_repository(config, arguments.manager_config)
    settings = replace(repo.settings,
                       idle_refresh=arguments.idle_refresh_seconds,
                       activity_refresh=arguments.activity_refresh_seconds,
                       timeout=arguments.timeout_seconds,
                       request_interval=max(repo.settings.request_interval, arguments.request_interval_seconds),
                       repair_metals_per_point=arguments.repair_metals_per_integrity_point,
                       logistics_fuel_per_hop=arguments.logistics_fuel_per_hop)
    # State directories are shared with the supervisor, never a second independent history.
    if arguments.logistics_state_dir and arguments.logistics_state_dir.resolve() != settings.logistics_dir.resolve():
        raise ManagerError('state_directory_mismatch')
    if arguments.journal_dir and arguments.journal_dir.resolve() != settings.journal_dir.resolve():
        raise ManagerError('state_directory_mismatch')
    api = HttpOthersApi(settings.base_url, config.api_token, settings.timeout,
                        limiter=SharedRateLimiter(repo, config.api_token))
    fleet_id = arguments.fleet_id
    if fleet_id is None:
        fleet_id = api.get_ship(arguments.mothership_id).get('fleetId')
    fleet = api.get_fleet(fleet_id)
    mother = next((s for s in fleet.get('ships', []) if s.get('type') == 'mothership'), None)
    if mother is None or mother.get('movement') or not mother.get('sector'):
        raise ManagerError('mothership_unavailable')
    if arguments.mothership_id and mother['id'] != arguments.mothership_id:
        raise ManagerError('mothership_mismatch')
    payload = {'apiKey': config.api_token, 'fleetId': fleet_id, 'type': 'defense_etoile',
               'targetSector': {'frame': 'owner_home', 'relative': mother['sector']['relative']}}
    directive, _ = repo.submit(payload, 'local-' + uuid.uuid4().hex)
    print('Directive : ' + directive['id'], flush=True)
    return Supervisor(settings).run(only=directive['id'], once=arguments.once)


from contextlib import contextmanager
from .locks import ProcessLock
from .commands import CommandJournal


@contextmanager
def manual_fleet(repo, token, ship):
    """Une commande ponctuelle réserve la flotte comme un worker normal."""
    fleet_id = ship['fleetId']
    with ProcessLock(repo.settings.locks, 'supervisor:' + repo.settings.base_url), \
         ProcessLock(repo.settings.locks, 'fleet:' + repo.settings.base_url + ':' + fleet_id):
        payload = {'apiKey': token, 'fleetId': fleet_id, 'type': 'defense_etoile',
                   'targetSector': {'frame': 'owner_home', 'relative': ship['sector']['relative']}}
        row, _ = repo.submit(payload, 'manual-' + uuid.uuid4().hex)
        run_id = uuid.uuid4().hex
        repo.claim(row['id'], run_id)
        journal = CommandJournal(repo, row['id'], run_id)
        try:
            with repo.transaction() as db:
                state = db.execute('SELECT dirty FROM fleet_state WHERE fleet_id=?', (fleet_id,)).fetchone()
                if state and state[0]:
                    raise ManagerError('incomplete_cycle')
                db.execute('''INSERT INTO fleet_state(fleet_id,cycle_id,updated_at) VALUES (?,?,?)
                    ON CONFLICT(fleet_id) DO UPDATE SET cycle_id=excluded.cycle_id''',
                    (fleet_id, uuid.uuid4().hex, repo.clock()))
            yield journal
            if journal.pending():
                raise ManagerError('uncertain_command')
            # This operation has no hidden tactical decisions; its result is journaled.
            with repo.transaction() as db:
                db.execute('UPDATE fleet_state SET dirty=0 WHERE fleet_id=?', (fleet_id,))
            repo.worker_update(row['id'], run_id, outcome='stopped')
        except BaseException:
            repo.worker_update(row['id'], run_id, outcome='blocked', phase='manual_command_interrupted')
            raise
        finally:
            repo.release(row['id'])
