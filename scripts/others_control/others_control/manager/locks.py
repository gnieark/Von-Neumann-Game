"""Verrous Linux conservés jusqu'à la fermeture ; les fichiers ne sont jamais supprimés."""

import fcntl
import hashlib
import os
from pathlib import Path
from .errors import ManagerError


class ProcessLock:
    def __init__(self, directory: Path, identity: str):
        directory.mkdir(parents=True, exist_ok=True, mode=0o700)
        self.path = directory / (hashlib.sha256(identity.encode()).hexdigest() + '.lock')
        self.fd = None

    def __enter__(self):
        fd = os.open(self.path, os.O_RDWR | os.O_CREAT | os.O_CLOEXEC, 0o600)
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            os.close(fd)
            raise ManagerError('execution_locked') from None
        self.fd = fd
        return self

    def __exit__(self, *args):
        if self.fd is not None:
            os.close(self.fd)
            self.fd = None
