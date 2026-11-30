"""Vérifie les accès en lecture avec le client API commun."""

from __future__ import annotations

import argparse
from pathlib import Path
import sys
import sqlite3

from others_control.config import CONFIG_PATH, TIMEOUT_SECONDS, load_config
from others_control.game_api.errors import ApiContractError, ApiRequestError, ConfigurationError
from others_control.game_api.http_api import HttpOthersApi
from others_control.game_api.rate_limit import SharedRateLimiter
from others_control.manager.local import local_repository
from others_control.manager.settings import MANAGER_CONFIG
from others_control.manager.errors import ManagerError

ENDPOINTS = (
    ('Vue d’ensemble', '/api/others'),
    ('Flottes', '/api/others/fleets'),
    ('Alertes', '/api/others/alerts'),
    ('Recettes d’atelier', '/api/others/crafting/recipes'),
)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=Path, default=CONFIG_PATH)
    parser.add_argument("--manager-config", type=Path, default=MANAGER_CONFIG)
    args = parser.parse_args(argv)
    try:
        config = load_config(args.config)
        repo = local_repository(config, args.manager_config)
    except (ConfigurationError, ManagerError, OSError, sqlite3.Error) as error:
        print(f'Erreur de configuration : {error}', file=sys.stderr)
        return 2
    api = HttpOthersApi(config.base_url, config.api_token, TIMEOUT_SECONDS, limiter=SharedRateLimiter(repo, config.api_token))
    success = True
    print(f'Test de l’API Others sur {config.base_url}')
    try:
        for label, path in ENDPOINTS:
            try:
                api.read_json(path)
                print(f'[OK] {label} ({path})')
            except (ApiRequestError, ApiContractError, ConnectionError) as error:
                print(f'[ÉCHEC] {label} : {error}', file=sys.stderr)
                success = False
    except KeyboardInterrupt:
        return 130
    return 0 if success else 1
