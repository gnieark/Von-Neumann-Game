from dataclasses import dataclass
from pathlib import Path
import tomllib

from others_control.manager.errors import ManagerError


@dataclass(frozen=True)
class ApiSettings:
    token_file: Path
    port: int = 8801
    emitter: str = 'game'

    def __post_init__(self):
        if type(self.port) is not int or not 1024 <= self.port <= 65535:
            raise ManagerError('invalid_api_port')
        if not isinstance(self.emitter, str) or not 1 <= len(self.emitter) <= 128 or self.emitter == 'local':
            raise ManagerError('invalid_emitter')


def load_api_settings(path):
    try:
        values = tomllib.loads(path.read_text())
        values['token_file'] = (path.resolve().parent / values['token_file']).resolve()
        return ApiSettings(**values)
    except (OSError, ValueError, TypeError, KeyError):
        raise ManagerError('invalid_api_configuration') from None


def read_token(path):
    if path.stat().st_mode & 0o077:
        raise ManagerError('api_token_permissions')
    value = path.read_bytes().strip()
    if not 32 <= len(value) <= 4096 or any(c < 33 or c > 126 for c in value):
        raise ManagerError('invalid_api_token')
    return value
