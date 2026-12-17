#!/usr/bin/env python3
"""Conversion explicite JSON vers TOML et fichier secret ; simulation par défaut."""

from __future__ import annotations

import argparse
import json
import os
from pathlib import Path
import sys

from others_control.config import validate_base_url
from others_control.game_api.errors import ConfigurationError


def migrate(source: Path, destination: Path, token_file: Path,
            logistics: Path, journal: Path, *, apply: bool = False) -> None:
    source, destination, token_file = (p.resolve() for p in (source, destination, token_file))
    if len({source, destination, token_file}) != 3:
        raise ValueError('Les trois fichiers doivent être distincts.')
    if destination.exists() or token_file.exists():
        raise ValueError('Une destination existe déjà ; aucun écrasement autorisé.')
    try:
        config = json.loads(source.read_text(encoding='utf-8'))
    except (OSError, UnicodeError, json.JSONDecodeError) as error:
        raise ValueError('Configuration JSON source absente ou illisible.') from error
    if not isinstance(config, dict) or set(config) != {'base_url', 'api_token'}:
        raise ValueError('La source doit contenir exactement base_url et api_token.')
    base_url = validate_base_url(config['base_url'])
    token = config['api_token']
    if not isinstance(token, str) or not token.strip() or any(ord(c) < 33 or ord(c) > 126 for c in token.strip()):
        raise ValueError('Token source invalide.')
    values = {'base_url': base_url, 'api_token_file': str(token_file),
              'logistics_state_dir': str(logistics.resolve()), 'journal_dir': str(journal.resolve())}
    toml = ''.join(f'{key} = {json.dumps(value, ensure_ascii=False)}\n' for key, value in values.items())
    if not apply:
        return
    created: list[Path] = []
    try:
        for path, content in ((token_file, token.strip() + '\n'), (destination, toml)):
            path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
            fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            created.append(path)
            with os.fdopen(fd, 'w', encoding='utf-8') as stream:
                stream.write(content)
                stream.flush()
                os.fsync(stream.fileno())
    except OSError:
        for path in reversed(created):
            path.unlink()
        raise


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', type=Path, required=True)
    parser.add_argument('--destination', type=Path, required=True)
    parser.add_argument('--token-file', type=Path, required=True)
    parser.add_argument('--logistics-state-dir', type=Path, required=True)
    parser.add_argument('--journal-dir', type=Path, required=True)
    parser.add_argument('--apply', action='store_true')
    args = parser.parse_args(argv)
    try:
        migrate(args.source, args.destination, args.token_file,
                args.logistics_state_dir, args.journal_dir, apply=args.apply)
    except (ValueError, ConfigurationError, OSError):
        print('Migration impossible : vérifiez la source, les chemins, les permissions et l’absence des destinations. Aucun secret affiché.', file=sys.stderr)
        return 1
    print('Migration appliquée ; source et états de flotte conservés.' if args.apply else 'Simulation valide ; aucun fichier modifié. Ajoutez --apply pour appliquer.')
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
