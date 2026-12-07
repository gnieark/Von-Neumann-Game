#!/usr/bin/env python3
"""Convertir explicitement les états de phase 2 ; simulation par défaut, gestionnaire arrêté."""

import argparse
import json
from pathlib import Path
import sqlite3
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from others_control.manager.errors import ManagerError
from others_control.manager.settings import load_settings
from others_control.state.migration import migrate


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=Path, required=True)
    parser.add_argument('--apply', action='store_true')
    parser.add_argument('--backup', type=Path)
    args = parser.parse_args()
    try:
        print(json.dumps(migrate(load_settings(args.config), apply=args.apply, backup=args.backup)))
        return 0
    except ManagerError as error:
        print(error.code, file=sys.stderr)
    except (OSError, sqlite3.Error):
        print('Migration impossible : vérifiez les chemins, droits et sauvegardes.', file=sys.stderr)
    return 1


if __name__ == '__main__':
    raise SystemExit(main())
