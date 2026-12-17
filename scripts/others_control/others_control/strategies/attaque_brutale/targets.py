"""Sélection explicite des cibles ; les futures constructions ajouteront un sélecteur."""

from dataclasses import dataclass
from datetime import datetime

from others_control.game_api.contracts import identifier_string, observed_sector_objects
from others_control.game_api.errors import ApiContractError


@dataclass(frozen=True)
class Target:
    identifier: str
    priority: int
    quota: int = 3
    impact_at: float = float('inf')


def probe_targets(scan, units):
    for probe in scan.get('probes', []):
        # Les sondes en transit ne sont pas des cibles locales admissibles.
        if probe.get('status') not in {'accelerating', 'cruising', 'decelerating', 'dead'}:
            yield Target(identifier_string(probe.get('id'), 'probe.id'), 0)


def manny_targets(scan, units):
    for unit in units:
        if unit.get('kind') == 'manny' and unit.get('carrier', {}).get('kind') == 'probe':
            yield Target(identifier_string(unit.get('id'), 'manny.id'), 1)
    for _, obj in observed_sector_objects(scan.get('objects', [])):
        if obj.get('type') == 'manny':
            yield Target(identifier_string(obj.get('mannyUid'), 'manny.mannyUid'), 1)


# Aucune catégorie future n'est annoncée comme disponible aujourd'hui.
OFFENSIVE_SELECTORS = (probe_targets, manny_targets)


def offensive_targets(scan, units):
    return list({target.identifier: target for selector in OFFENSIVE_SELECTORS
                 for target in selector(scan, units)}.values())


def threats(scan, mother_id, ship_ids):
    targets = []
    for _, obj in observed_sector_objects(scan.get('objects', [])):
        if obj.get('type') == 'missile' and obj.get('status') == 'moving':
            if obj.get('targetKind') != 'others_ship':
                continue
            victim, quota, impact = obj.get('targetId'), 1, obj.get('impactAt')
        elif obj.get('type') == 'asteroid' and isinstance(obj.get('trajectory'), dict):
            trajectory = obj['trajectory']
            if trajectory.get('mode') != 'system_impact' or trajectory.get('status') in {
                    'completed','missed','destroyed','lost','failed','no_effect','captured'}:
                continue
            victim, quota, impact = trajectory.get('targetObjectId'), 3, trajectory.get('estimatedCompletionAt')
        else:
            continue
        if victim not in ship_ids:
            continue
        try:
            deadline = datetime.fromisoformat(impact.replace('Z', '+00:00')).timestamp() if impact else float('inf')
        except (ValueError, AttributeError):
            raise ApiContractError('Échéance de menace invalide.') from None
        targets.append(Target(identifier_string(obj.get('id'), 'threat.id'),
                              0 if victim == mother_id else 1, quota, deadline))
    return sorted(targets, key=lambda t: (t.priority, t.impact_at, t.identifier))
