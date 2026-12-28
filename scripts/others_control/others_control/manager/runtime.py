"""Exécution d'une directive dans son propre processus."""

import hashlib
import os
import signal
import time

from others_control.game_api.errors import ApiRequestError, ApiContractError, FleetGone
from others_control.game_api.http_api import HttpOthersApi
from others_control.game_api.rate_limit import SharedRateLimiter
from others_control.game_api.geometry import parse_coordinates
from others_control.observability.spectator import SpectatorJournal
from others_control.state.tactical import Checkpoint
from others_control.state.secrets import canonical
from others_control.state.tactical import encode
from others_control.strategies.defense_etoile.controller import DefenseEtoileAttente
from others_control.strategies.attaque_brutale.controller import AttaqueBrutale, MissionAttack
from .commands import CommandJournal
from .errors import ManagerError, StopRequested, StrategyFinished
from .locks import ProcessLock
from .repository import Repository
from .worker import WorkerOptions, run_worker


class Control:
    def __init__(self, repo, identifier, run_id, event, parent_pid):
        self.repo, self.identifier, self.run_id = repo, identifier, run_id
        self.event, self.parent_pid = event, parent_pid
        self.last_heartbeat = 0.0

    def wait(self, delay):
        deadline = time.monotonic() + delay
        while True:
            if self.event.is_set() or os.getppid() != self.parent_pid:
                raise StopRequested()
            row = self.repo.get(self.identifier, private=True)
            if row['run_id'] != self.run_id:
                raise ManagerError('worker_ownership_lost')
            if row['stop_requested']:
                raise StopRequested()
            now = time.monotonic()
            if now - self.last_heartbeat >= 2:
                self.repo.worker_update(self.identifier, self.run_id, pid=os.getpid())
                self.last_heartbeat = now
            remaining = deadline - now
            if remaining <= 0:
                return
            self.event.wait(min(remaining, 0.25))


class ManagedController:
    def __init__(self, controller, checkpoint, repo, identifier, run_id, limiter):
        self.controller, self.checkpoint = controller, checkpoint
        self.repo, self.identifier, self.run_id, self.limiter = repo, identifier, run_id, limiter

    def log_fleet_summary(self):
        return self.controller.log_fleet_summary()

    def _cycle(self, method, priority):
        self.checkpoint.begin()
        self.limiter.priority = priority
        before = canonical(encode(self.controller.control_state))
        try:
            result = method()
        except StrategyFinished as error:
            self.checkpoint.save()
            self.repo.worker_update(self.identifier, self.run_id, phase=error.reason, progress=True)
            raise
        except (ConnectionError, ApiRequestError, ManagerError) as error:
            # Known rejections/read failures may checkpoint the current in-memory decisions.
            # An ambiguous write remains pending, so save() refuses and blocks the fleet.
            self.checkpoint.save()
            if isinstance(error, ApiRequestError) and error.access_denied:
                raise ManagerError('game_access_denied') from None
            raise
        self.checkpoint.save()
        state = self.controller.control_state
        phase = self.controller.control_phase
        progress = before != canonical(encode(state)) or result.accepted_commands > 0
        self.repo.worker_update(self.identifier, self.run_id, status='running', phase=phase, progress=progress)
        return result

    def run_cycle(self):
        return self._cycle(self.controller.run_cycle, 1)

    def run_activity_cycle(self):
        return self._cycle(self.controller.run_activity_cycle, 0)


def run_directive(settings, identifier, run_id, event, parent_pid, once=False):
    """Entrée spawn ; seuls les identifiants passent dans les arguments du processus."""
    signal.signal(signal.SIGTERM, lambda *_: event.set())
    signal.signal(signal.SIGINT, lambda *_: event.set())
    repo = Repository(settings)
    row = repo.get(identifier, private=True)
    with ProcessLock(settings.locks, 'fleet:' + settings.base_url + ':' + row['fleet_id']):
        journal = None
        token = ''
        def log(message):
            # API errors can include remote text: manager status only uses fixed codes.
            clean = str(message).replace(token, '<secret>') if token else str(message)
            print(f'[{identifier}] {clean}', flush=True)
        try:
            control = Control(repo, identifier, run_id, event, parent_pid)
            control.wait(0)
            token = repo.token(identifier)
            limiter = SharedRateLimiter(repo, token, wait=control.wait)
            command_journal = CommandJournal(repo, identifier, run_id)
            server_hash = hashlib.sha256(settings.base_url.encode()).hexdigest()
            journal = SpectatorJournal(log, server=settings.base_url, fleet_id=row['fleet_id'],
                                       directory=settings.journal_dir)
            api = HttpOthersApi(settings.base_url, token, settings.timeout, observer=journal,
                                limiter=limiter, wait=control.wait, command_journal=command_journal,
                                logger=log)
            fleet = api.get_fleet(row['fleet_id'])
            if fleet.get('id') != row['fleet_id'] or not isinstance(fleet.get('ships'), list):
                raise ManagerError('invalid_fleet_response')
            if command_journal.pending():
                raise ManagerError('uncertain_command')
            mother = next((ship for ship in fleet['ships'] if ship.get('type') == 'mothership'), None)
            target = repo.get(identifier)['targetSector']['relative']
            if row['strategy'] == 'attaque_brutale_avec_desengagement':
                if fleet.get('temporary') is not True:
                    raise ManagerError('temporary_fleet_required')
                if fleet.get('status') == 'withdrawing':
                    repo.worker_update(identifier, run_id, outcome='succeeded', phase='withdrawing')
                    return
            if mother is None and row['strategy'] != 'defense_etoile':
                repo.worker_update(identifier, run_id, outcome='failed', phase='mothership_destroyed')
                return
            if mother is None:
                raise ManagerError('mothership_unavailable')
            factory = {'defense_etoile': DefenseEtoileAttente, 'attaque_brutale': AttaqueBrutale,
                       'attaque_brutale_avec_desengagement': MissionAttack}[row['strategy']]
            controller = factory(api, fleet_id=row['fleet_id'],
                                             logistics_state_dir=settings.logistics_dir / server_hash, logger=journal,
                                             repair_metals_per_point=settings.repair_metals_per_point,
                                             logistics_fuel_per_hop=settings.logistics_fuel_per_hop)
            checkpoint = Checkpoint(repo, row['fleet_id'], controller)
            checkpoint.load()
            controller.install_at(identifier, parse_coordinates(target, 'directive.targetSector.relative'))
            managed = ManagedController(controller, checkpoint, repo, identifier, run_id, limiter)
            repo.worker_update(identifier, run_id, status='running', phase=controller.control_phase, pid=os.getpid())
            def on_retry(delay):
                repo.worker_update(identifier, run_id, status='retry_wait', phase='game_temporarily_unavailable', next_retry_at=repo.clock()+delay)
            result = run_worker(managed, api, journal,
                                WorkerOptions(once, settings.idle_refresh, settings.activity_refresh),
                                logger=log, sleep=control.wait, on_retry=on_retry)
            journal = None  # run_worker owns the close
            repo.worker_update(identifier, run_id, outcome='stopped' if result == 0 else 'blocked',
                               phase='cycle_complete' if result == 0 else 'game_or_contract_error')
        except FleetGone:
            repo.worker_update(identifier, run_id, outcome='failed', phase='fleet_gone')
        except StrategyFinished as error:
            outcome = 'succeeded' if error.reason == 'withdrawing' else 'failed'
            repo.worker_update(identifier, run_id, outcome=outcome, phase=error.reason)
        except StopRequested:
            stopped = repo.get(identifier, private=True)['stop_requested']
            repo.worker_update(identifier, run_id, outcome='stopped' if stopped else 'retry', phase='worker_shutdown')
        except ManagerError as error:
            repo.worker_update(identifier, run_id, status='blocked', outcome='blocked', phase=error.code)
        except ApiRequestError as error:
            repo.worker_update(identifier, run_id,
                               outcome='blocked' if error.access_denied else 'retry',
                               phase='game_access_denied' if error.access_denied else 'game_temporarily_unavailable')
        except (ApiContractError, ValueError):
            repo.worker_update(identifier, run_id, outcome='blocked', phase='invalid_game_or_state_contract')
        except ConnectionError:
            repo.worker_update(identifier, run_id, outcome='retry', phase='game_temporarily_unavailable')
        except Exception:
            # Keep persisted intents; the parent will classify a dirty cycle as blocked.
            repo.worker_update(identifier, run_id, outcome='blocked', phase='worker_error')
        finally:
            if journal is not None:
                journal.close()
