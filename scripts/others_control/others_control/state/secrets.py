"""Chiffrement authentifié des clés Others et empreintes d'admission."""

import hashlib
import hmac
import json
import os
from pathlib import Path
from cryptography.fernet import Fernet, InvalidToken

from others_control.manager.errors import ManagerError


def canonical(value) -> str:
    return json.dumps(value, sort_keys=True, separators=(',', ':'), ensure_ascii=False, allow_nan=False)


class SecretStore:
    def __init__(self, path: Path):
        if path.stat().st_mode & 0o077:
            raise ManagerError('secret_key_permissions')
        self._key = path.read_bytes().strip()
        try:
            self._fernet = Fernet(self._key)
        except ValueError:
            raise ManagerError('invalid_secret_key') from None
        self.identity = hashlib.sha256(self._key).hexdigest()

    @staticmethod
    def generate(path: Path) -> None:
        path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(fd, 'wb') as stream:
            stream.write(Fernet.generate_key() + b'\n')
            stream.flush()
            os.fsync(stream.fileno())

    def fingerprint(self, value) -> str:
        return hmac.new(self._key, canonical(value).encode(), hashlib.sha256).hexdigest()

    def encrypt(self, secret: str, context: str) -> bytes:
        return self._fernet.encrypt(canonical({'context': context, 'secret': secret}).encode())

    def decrypt(self, ciphertext: bytes, context: str) -> str:
        try:
            value = json.loads(self._fernet.decrypt(ciphertext))
            if value['context'] != context or not isinstance(value['secret'], str):
                raise ValueError()
            return value['secret']
        except (InvalidToken, ValueError, KeyError, TypeError):
            raise ManagerError('secret_unreadable') from None
