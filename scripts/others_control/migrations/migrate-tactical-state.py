#!/usr/bin/env python3
"""Convertir les états tactiques v1/v2 en v3 ; simulation par défaut, gestionnaire arrêté."""

from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from others_control.state.migration import main


if __name__ == '__main__':
    raise SystemExit(main())
