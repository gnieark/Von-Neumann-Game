"""Configuration canonique partagée, indépendante du répertoire d'installation."""

from __future__ import annotations

from dataclasses import dataclass, field
from pathlib import Path
import tomllib
from urllib.parse import urlsplit

from .game_api.errors import ConfigurationError

CONFIG_PATH = Path('/etc/others-control/config.toml')
TIMEOUT_SECONDS = 10.0
IDLE_REFRESH_SECONDS = 300.0
ACTIVITY_REFRESH_SECONDS = 20.0
LOGISTICS_STATE_DIRECTORY = Path('/var/lib/others-control/logistics')
JOURNAL_DIRECTORY = Path('/var/lib/others-control/spectator')


@dataclass(frozen=True)
class ApiConfiguration:
    base_url: str
    api_token: str = field(repr=False)
    logistics_state_dir: Path = LOGISTICS_STATE_DIRECTORY
    journal_dir: Path = JOURNAL_DIRECTORY


def validate_base_url(value: object) -> str:
    if not isinstance(value, str) or not value.strip():
        raise ConfigurationError('base_url doit être une chaîne non vide.')
    normalized = value.strip().rstrip('/')
    try:
        parsed = urlsplit(normalized)
        port = parsed.port
        valid = (parsed.scheme in {'http', 'https'} and parsed.hostname
                 and parsed.username is None and parsed.password is None
                 and not parsed.query and not parsed.fragment
                 and (port is None or port > 0)
                 and not any(c.isspace() or ord(c) < 32 for c in normalized))
    except ValueError:
        valid = False
    if not valid:
        raise ConfigurationError('base_url doit être une URL HTTP(S) sans identifiants, paramètres ni fragment.')
    return normalized


def load_config(path: Path) -> ApiConfiguration:
    path = path.resolve()
    try:
        config = tomllib.loads(path.read_text(encoding='utf-8'))
    except (OSError, UnicodeError, tomllib.TOMLDecodeError) as error:
        # Le texte du parseur peut contenir une valeur sensible du fichier.
        raise ConfigurationError(f'Configuration TOML absente ou illisible : {path}.') from error
    allowed = {'base_url', 'api_token_file', 'logistics_state_dir', 'journal_dir'}
    if config.keys() - allowed:
        raise ConfigurationError('La configuration contient des propriétés inconnues.')

    def configured_path(key: str, default: Path | None = None) -> Path:
        value = config.get(key, str(default) if default is not None else None)
        if not isinstance(value, str) or not value.strip() or '\0' in value:
            raise ConfigurationError(f'{key} doit être un chemin non vide.')
        result = Path(value)
        return result if result.is_absolute() else path.parent / result

    base_url = validate_base_url(config.get('base_url'))
    token_file = configured_path('api_token_file')
    try:
        token = token_file.read_text(encoding='utf-8').strip()
    except (OSError, UnicodeError) as error:
        raise ConfigurationError('Impossible de lire le fichier du token API.') from error
    if not token or any(ord(c) < 33 or ord(c) > 126 for c in token):
        raise ConfigurationError('Le token API doit être une chaîne ASCII non vide, sans espaces ni contrôles.')
    return ApiConfiguration(
        base_url, token,
        configured_path('logistics_state_dir', LOGISTICS_STATE_DIRECTORY),
        configured_path('journal_dir', JOURNAL_DIRECTORY),
    )
