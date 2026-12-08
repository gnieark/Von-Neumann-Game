"""Superviseur unique ; la mort d'un PID ne remplace jamais le verrou de flotte."""

import multiprocessing
import os
import signal
import time
import uuid

from .errors import ManagerError
from .locks import ProcessLock
from .repository import Repository
from .runtime import run_directive
from .health import publish


class Supervisor:
    def __init__(self, settings, *, worker_target=run_directive):
        self.settings = settings
        self.repo = Repository(settings)
        self.ctx = multiprocessing.get_context('spawn')
        self.target = worker_target
        self.children = {}
        self.stopping = False

    def fleet_lock(self, row):
        return ProcessLock(self.settings.locks, 'fleet:' + self.settings.base_url + ':' + row['fleet_id'])

    def reap(self):
        for identifier, (process, event, stop_at) in list(self.children.items()):
            row = self.repo.get(identifier, private=True)
            if (self.stopping or row['stop_requested']) and stop_at is None:
                event.set()
                stop_at = time.monotonic()
                self.children[identifier] = (process, event, stop_at)
            if stop_at is not None and time.monotonic() - stop_at >= self.settings.stop_grace and process.is_alive():
                process.kill()
            if not process.is_alive():
                process.join()
                with self.fleet_lock(row):
                    self.repo.release(identifier, crashed=process.exitcode != 0)
                process.close()
                del self.children[identifier]

    def tick(self, *, only=None, once=False):
        self.reap()
        # First recover dead owners; live orphan locks also consume capacity.
        occupied = len(self.children)
        unavailable = set(self.children)
        for row in self.repo.candidates():
            if row['id'] in self.children or not (row['run_id'] or row['stop_requested']):
                continue
            try:
                with self.fleet_lock(row):
                    self.repo.release(row['id'], crashed=bool(row['run_id']))
            except ManagerError as error:
                if error.code != 'execution_locked':
                    raise
                occupied += 1
                unavailable.add(row['id'])
        for row in self.repo.candidates():
            identifier = row['id']
            if identifier in unavailable or (only is not None and identifier != only):
                continue
            try:
                with self.fleet_lock(row):
                    if row['status'] not in {'queued', 'retry_wait'} or row['next_retry_at'] > self.repo.clock() or self.stopping:
                        continue
                    if occupied >= self.settings.max_active_fleets:
                        if row['status'] == 'queued':
                            with self.repo.transaction() as db:
                                db.execute("UPDATE directives SET phase='capacity_wait' WHERE id=? AND status='queued'", (identifier,))
                        continue
                    run_id = uuid.uuid4().hex
                    self.repo.claim(identifier, run_id)
                    event = self.ctx.Event()
                    process = self.ctx.Process(target=self.target,
                        args=(self.settings, identifier, run_id, event, os.getpid(), once),
                        name='others-' + row['fleet_id'])
                # Parent releases the fleet lock before spawn; DB ownership is already reserved.
                try:
                    process.start()
                except BaseException:
                    with self.fleet_lock(row):
                        self.repo.release(identifier, crashed=True)
                    raise
                self.children[identifier] = (process, event, None)
                occupied += 1
            except ManagerError as error:
                if error.code != 'execution_locked':
                    raise

    def run(self, *, only=None, once=False, install_signals=True):
        previous = {}
        with ProcessLock(self.settings.locks, 'supervisor:' + self.settings.base_url):
            if install_signals:
                for sig in (signal.SIGTERM, signal.SIGINT):
                    previous[sig] = signal.signal(sig, lambda *_: setattr(self, 'stopping', True))
            try:
                heartbeat_at = 0.0
                while not self.stopping:
                    self.tick(only=only, once=once)
                    if time.monotonic() - heartbeat_at >= 2:
                        publish(self.settings)
                        heartbeat_at = time.monotonic()
                    if only is not None and not self.children:
                        row = self.repo.get(only)
                        if row['status'] in {'stopped', 'failed', 'succeeded', 'blocked'}:
                            return 0 if row['status'] in {'stopped', 'succeeded'} else 1
                    time.sleep(0.2)
            finally:
                self.stopping = True
                while self.children:
                    self.reap()
                    time.sleep(0.1)
                for sig, handler in previous.items():
                    signal.signal(sig, handler)
