"""Fixtures de processus importables par multiprocessing.spawn."""
from scripts.others_control.tests import bootstrap  # noqa: F401
from pathlib import Path
import os
import time

from others_control.manager.locks import ProcessLock
from others_control.manager.repository import Repository


def fake_worker(settings, identifier, run_id, event, parent_pid, once=False):
    repo = Repository(settings)
    row = repo.get(identifier)
    with ProcessLock(settings.locks, 'fleet:' + settings.base_url + ':' + row['fleet_id']):
        repo.worker_update(identifier, run_id, status='running', phase='test_running', pid=os.getpid(), progress=True)
        if not once:
            while not event.wait(.02):
                if repo.get(identifier)['stop_requested']:
                    break
        repo.worker_update(identifier, run_id, outcome='stopped')


def uncooperative_worker(settings, identifier, run_id, event, parent_pid, once=False):
    repo = Repository(settings)
    row = repo.get(identifier)
    with ProcessLock(settings.locks, 'fleet:' + settings.base_url + ':' + row['fleet_id']):
        repo.worker_update(identifier, run_id, status='running', phase='test_running', pid=os.getpid())
        while True:
            time.sleep(.05)


def submit_race(settings, payload, key, destination):
    from others_control.manager.errors import ManagerError
    try:
        row, created = Repository(settings).submit(payload, key)
        result = row['id']
    except ManagerError as error:
        result = error.code
    Path(destination).write_text(result)


def lock_holder(directory, identity, ready, finish):
    with ProcessLock(directory, identity):
        ready.set()
        finish.wait(5)


def rate_client(settings, destination):
    from others_control.game_api.rate_limit import SharedRateLimiter
    limiter = SharedRateLimiter(Repository(settings), 'shared-token', interval=.04)
    stamps = []
    for _ in range(3):
        limiter.acquire()
        stamps.append(time.time())
    Path(destination).write_text(__import__('json').dumps(stamps))
