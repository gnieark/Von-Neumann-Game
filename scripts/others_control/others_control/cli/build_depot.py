#!/usr/bin/env python3
"""Lance la construction d'un dépôt de germination Others."""

from __future__ import annotations

import argparse
import sys
import sqlite3
import uuid
from math import isfinite
from pathlib import Path
from typing import Any
from others_control.config import CONFIG_PATH, TIMEOUT_SECONDS, load_config

from others_control.game_api.contracts import require_string
from others_control.game_api.errors import ApiContractError, ApiRequestError, ConfigurationError
from others_control.game_api.http_api import HttpOthersApi
from others_control.game_api.rate_limit import SharedRateLimiter
from others_control.manager.local import local_repository, manual_fleet
from others_control.manager.settings import MANAGER_CONFIG
from others_control.manager.errors import ManagerError


def build_argument_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        description=(
            "Construit un dépôt Others dans le secteur courant d'un vaisseau mère "
            "avec son premier auxiliaire embarqué libre."
        ),
    )
    parser.add_argument("--config", type=Path, default=CONFIG_PATH, help="Configuration TOML commune")
    parser.add_argument(
        "--mothership-id", required=True,
        help="Identifiant public du vaisseau mère",
    )
    parser.add_argument(
        "--timeout-seconds", type=float, default=TIMEOUT_SECONDS,
        help="Délai maximal d'une requête HTTP (défaut : 10)",
    )
    parser.add_argument("--manager-config", type=Path, default=MANAGER_CONFIG)
    return parser


def first_available_auxiliary(auxiliaries: list[dict[str, Any]]) -> dict[str, Any] | None:
    eligible = [
        auxiliary
        for auxiliary in auxiliaries
        if auxiliary.get("locationType") == "embarked"
        and auxiliary.get("status") in {"inactive", "available"}
        and auxiliary.get("action") is None
        and isinstance(auxiliary.get("id"), str)
        and bool(auxiliary["id"])
    ]
    return min(eligible, key=lambda auxiliary: auxiliary["id"], default=None)


def main(argv: list[str] | None = None) -> int:
    arguments = build_argument_parser().parse_args(argv)
    mothership_id = arguments.mothership_id.strip()
    if not mothership_id:
        print("Erreur : --mothership-id doit être non vide.", file=sys.stderr)
        return 2
    if not isfinite(arguments.timeout_seconds) or arguments.timeout_seconds <= 0:
        print("Erreur : --timeout-seconds doit être fini et strictement positif.", file=sys.stderr)
        return 2

    try:
        config = load_config(arguments.config)
        repo = local_repository(config, arguments.manager_config)
    except (ConfigurationError, ManagerError, OSError, sqlite3.Error) as error:
        print(f"Erreur de configuration : {error}", file=sys.stderr)
        return 2
    api = HttpOthersApi(config.base_url, config.api_token, arguments.timeout_seconds, limiter=SharedRateLimiter(repo, config.api_token))
    try:
        ship = api.get_ship(mothership_id)
        if ship.get("type") != "mothership":
            print(
                f"Erreur : {mothership_id} n'est pas un vaisseau mère Others.",
                file=sys.stderr,
            )
            return 1
        with manual_fleet(repo, config.api_token, ship) as command_journal:
            api.command_journal = command_journal
            auxiliary = first_available_auxiliary(api.get_auxiliaries(mothership_id))
            if auxiliary is None:
                print(
                    f"Erreur : aucun auxiliaire embarqué libre sur {mothership_id}.",
                    file=sys.stderr,
                )
                return 1
            auxiliary_id = require_string(auxiliary.get("id"), "auxiliary.id")
            action = api.start_germination_depot(
                mothership_id, auxiliary_id, uuid.uuid4().hex,
            )
            action_id = require_string(action.get("id"), "action.id")
    except KeyboardInterrupt:
        return 130
    except (ApiRequestError, ApiContractError, ConnectionError, ManagerError) as error:
        print(f"Erreur : {error}", file=sys.stderr)
        return 1

    print(f"Construction du dépôt acceptée avec l'auxiliaire {auxiliary_id}.")
    print(f"Action : {action_id}")
    if isinstance(action.get("endsAt"), str) and action["endsAt"]:
        print(f"Fin prévue : {action['endsAt']}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
