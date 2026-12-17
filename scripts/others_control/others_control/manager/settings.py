"""Configuration de l'instance unique du gestionnaire sur la VM."""

from dataclasses import dataclass
from pathlib import Path
from math import isfinite
import tomllib

from others_control.config import validate_base_url
from .errors import ManagerError

MANAGER_CONFIG = Path('/etc/others-control/manager.toml')


@dataclass(frozen=True)
class ManagerSettings:
    base_url: str
    database: Path
    key_file: Path
    logistics_dir: Path
    journal_dir: Path
    max_active_fleets: int = 4
    max_queued: int = 100
    request_interval: float = 1.0
    timeout: float = 10.0
    stop_grace: float = 15.0
    idle_refresh: float = 300.0
    activity_refresh: float = 20.0
    repair_metals_per_point: float = 0.01
    logistics_fuel_per_hop: float = 2.0

    def __post_init__(self):
        if self.base_url != validate_base_url(self.base_url):
            raise ManagerError('noncanonical_game_url')
        for name in ('max_active_fleets', 'max_queued'):
            value = getattr(self, name)
            if type(value) is not int or value < 1:
                raise ManagerError('invalid_capacity')
        for name in ('request_interval', 'timeout', 'stop_grace', 'idle_refresh', 'activity_refresh', 'logistics_fuel_per_hop'):
            value = getattr(self, name)
            if isinstance(value, bool) or not isinstance(value, (int, float)) or not isfinite(value) or value <= 0:
                raise ManagerError('invalid_interval')
        if not isinstance(self.repair_metals_per_point, (int,float)) or not isfinite(self.repair_metals_per_point) or self.repair_metals_per_point < 0:
            raise ManagerError('invalid_repair_cost')
        if self.idle_refresh < 30:
            raise ManagerError('invalid_idle_interval')
        if self.database.resolve() == self.key_file.resolve():
            raise ManagerError('key_database_collision')

    @property
    def locks(self):
        return self.database.parent / 'locks'


def load_settings(path: Path) -> ManagerSettings:
    try:
        values = tomllib.loads(path.read_text())
        allowed = set(ManagerSettings.__dataclass_fields__)
        if set(values) - allowed:
            raise ValueError()
        for name in ('database', 'key_file', 'logistics_dir', 'journal_dir'):
            value = values[name]
            if not isinstance(value, str) or not value.strip():
                raise ValueError()
            candidate = Path(value)
            values[name] = (path.resolve().parent / candidate).resolve()
        return ManagerSettings(**values)
    except (OSError, ValueError, TypeError, KeyError):
        raise ManagerError('invalid_manager_configuration') from None
