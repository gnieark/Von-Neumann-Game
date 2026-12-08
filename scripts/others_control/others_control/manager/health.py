"""Heartbeat du superviseur, séparé du progrès métier des flottes."""
import json
import os
import time

from .errors import ManagerError
from .locks import ProcessLock


def publish(settings):
    path = settings.database.parent / 'supervisor.json'
    temporary = path.with_suffix('.tmp')
    with temporary.open('w') as stream:
        json.dump({'instance': settings.base_url, 'pid': os.getpid(), 'at': time.time()}, stream)
    temporary.replace(path)


def recent(settings):
    try:
        data = json.loads((settings.database.parent / 'supervisor.json').read_text())
        if data['instance'] != settings.base_url or not 0 <= time.time() - data['at'] <= 15:
            return False
        try:
            with ProcessLock(settings.locks, 'supervisor:' + settings.base_url):
                return False
        except ManagerError as error:
            return error.code == 'execution_locked'
    except (OSError, ValueError, KeyError, TypeError):
        return False
