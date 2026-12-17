"""Construction des dépendances et commande de défense étoile."""

from __future__ import annotations

import argparse
import sys
import sqlite3
from datetime import datetime
from pathlib import Path
from math import isfinite

from others_control.config import (
    ACTIVITY_REFRESH_SECONDS,
    CONFIG_PATH,
    IDLE_REFRESH_SECONDS,
    TIMEOUT_SECONDS,
    load_config,
)
from others_control.game_api.errors import ConfigurationError
from others_control.manager.worker import WorkerOptions
from others_control.manager.local import run_local_defense
from others_control.manager.settings import MANAGER_CONFIG
from others_control.manager.errors import ManagerError
from others_control.game_api.errors import ApiRequestError, ApiContractError


def timestamped_logger(message: str) -> None:
    now = datetime.now().astimezone().isoformat(timespec="seconds")
    print(f"[{now}] {message}", flush=True)


def build_argument_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        description=(
            "Maintient douze sentinelles et la logistique autour d'un "
            "vaisseau mère Others."
        ),
    )
    identifier = parser.add_mutually_exclusive_group(required=True)
    identifier.add_argument("--mothership-id", help="Identifiant public du vaisseau mère")
    identifier.add_argument("--fleet-id", help="Identifiant public de la flotte")
    parser.add_argument(
        "--config", type=Path, default=CONFIG_PATH,
        help=f"Fichier de configuration TOML (défaut : {CONFIG_PATH})",
    )
    parser.add_argument(
        "--once", action="store_true",
        help="Exécute un seul cycle de réconciliation puis quitte",
    )
    parser.add_argument(
        "--idle-refresh-seconds", type=float, default=IDLE_REFRESH_SECONDS,
        help="Intervalle maximal entre deux contrôles généraux (défaut : 300)",
    )
    parser.add_argument(
        "--activity-refresh-seconds", type=float, default=ACTIVITY_REFRESH_SECONDS,
        help="Intervalle entre deux détections d'activité de sonde (défaut : 20)",
    )
    parser.add_argument(
        "--timeout-seconds", type=float, default=TIMEOUT_SECONDS,
        help="Délai maximal d'une requête HTTP (défaut : 10)",
    )
    parser.add_argument(
        "--repair-metals-per-integrity-point", type=float, default=0.01,
        help="ECE de métaux par point réparé, à aligner sur la configuration Manny du serveur (défaut : 0.01)",
    )
    parser.add_argument(
        "--logistics-state-dir", type=Path,
        default=None,
        help="Répertoire des journaux des navettes, déménagements et gardiens (défaut : configuration TOML)",
    )
    parser.add_argument(
        "--logistics-fuel-per-hop", type=float, default=2.0,
        help="Points de carburant par déplacement, à aligner sur le serveur (défaut : 2)",
    )
    parser.add_argument(
        "--request-interval-seconds", type=float, default=1.0,
        help="Intervalle minimal entre appels HTTP (défaut : 1 seconde)",
    )
    parser.add_argument("--journal-dir", type=Path, help="Répertoire du journal spectateur (défaut : configuration TOML)")
    parser.add_argument("--manager-config", type=Path, default=MANAGER_CONFIG)
    return parser


def main(argv: list[str] | None = None) -> int:
    arguments = build_argument_parser().parse_args(argv)
    try:
        WorkerOptions(arguments.once, arguments.idle_refresh_seconds, arguments.activity_refresh_seconds)
        for name in ("timeout_seconds", "request_interval_seconds"):
            value = getattr(arguments, name)
            if not isfinite(value) or value <= 0:
                raise ConfigurationError(f"{name} doit être fini et strictement positif.")
        if not isfinite(arguments.repair_metals_per_integrity_point) or arguments.repair_metals_per_integrity_point < 0:
            raise ConfigurationError("Le coût de réparation doit être fini et positif ou nul.")
        configuration = load_config(arguments.config)
        if not isfinite(arguments.logistics_fuel_per_hop) or arguments.logistics_fuel_per_hop <= 0:
            raise ConfigurationError("Le coût de carburant doit être fini et strictement positif.")
        return run_local_defense(arguments, configuration)
    except ConfigurationError as error:
        print(f"Erreur de configuration : {error}", file=sys.stderr)
        return 2

    except ManagerError as error:
        print(f"Gestionnaire : {error.code}", file=sys.stderr)
        return 1
    except (ApiRequestError, ApiContractError, ConnectionError, OSError, sqlite3.Error):
        print("Impossible de préparer la directive locale.", file=sys.stderr)
        return 1
