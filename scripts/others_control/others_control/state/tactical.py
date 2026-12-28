"""Points de reprise typés ; aucun pickle ni import provenant des données."""

from dataclasses import fields, is_dataclass
from datetime import datetime
import json
import uuid
from typing import Any, Union, get_args, get_origin, get_type_hints
from types import UnionType

from others_control.manager.errors import ManagerError
from others_control.state.secrets import canonical
from others_control.strategies.defense_etoile.models import ScoutState, ScoutObservation, EngagementEvent, EventKind
from others_control.strategies.defense_etoile.central_defense import PendingMissile, LaserAssignment
from others_control.strategies.defense_etoile.installation import InstallationState
from others_control.strategies.attaque_brutale.state import AttackState, MissionAttackState, Shot

TYPES = {cls.__name__: cls for cls in (ScoutState, ScoutObservation, EngagementEvent, PendingMissile, LaserAssignment, InstallationState, AttackState, MissionAttackState, Shot)}
CENTRAL = ('mothership_id', 'fleet_id', 'center', 'at_war', 'pending_missiles', 'visible_missile_ids',
           'interception_target_ids', 'laser_assignments', 'recalled_sentinel_ids', 'excluded_ship_ids')
LOGISTICS = ('_harvest_cycle_started_at', '_harvest_cycle_ends_at', '_harvest_target_id', '_command_sequence')
HAZARDS = ('known_black_holes', 'known_safe_sectors', 'uncertain_sectors')


def encode(value):
    if isinstance(value, EventKind):
        return {'type': 'EventKind', 'value': value.value}
    if isinstance(value, datetime):
        return {'type': 'datetime', 'value': value.isoformat()}
    if is_dataclass(value):
        return {'type': type(value).__name__, 'value': {f.name: encode(getattr(value, f.name)) for f in fields(value)}}
    if isinstance(value, (tuple, set)):
        return {'type': type(value).__name__, 'value': [encode(item) for item in value]}
    if isinstance(value, dict):
        return {key: encode(item) for key, item in value.items()}
    if isinstance(value, list):
        return [encode(item) for item in value]
    if value is None or type(value) in (str, bool, int, float):
        return value
    raise ManagerError('invalid_tactical_type')


def decode(value):
    if isinstance(value, list):
        return [decode(item) for item in value]
    if not isinstance(value, dict):
        return value
    if set(value) == {'type', 'value'}:
        kind, data = value['type'], value['value']
        if kind == 'datetime':
            result = datetime.fromisoformat(data)
            if result.tzinfo is None:
                raise ValueError()
            return result
        if kind == 'EventKind':
            return EventKind(data)
        if kind in {'tuple', 'set'}:
            return (tuple if kind == 'tuple' else set)(decode(item) for item in data)
        if kind in TYPES and set(data) == {f.name for f in fields(TYPES[kind])}:
            return TYPES[kind](**{key: decode(item) for key, item in data.items()})
        raise ValueError()
    return {key: decode(item) for key, item in value.items()}


def snapshot(controller):
    return encode({
        'version': 3,
        'attack': controller.attack,
        'installation': controller.installation,
        'central': {key: getattr(controller.central_defense, key) for key in CENTRAL},
        'scouts': controller.formation.engagement.scout_states,
        'depot': {'destination': controller.depot_defense.destination, 'hold_until': controller.depot_defense.hold_until},
        'logistics': {key: getattr(controller.logistics, key) for key in LOGISTICS},
        'hazards': {key: getattr(controller.formation.hazards, key) for key in HAZARDS},
    })


def valid_type(value, expected):
    if expected is Any:
        return True
    origin, args = get_origin(expected), get_args(expected)
    if origin in (Union, UnionType):
        return any(valid_type(value, choice) for choice in args)
    if origin is dict:
        return type(value) is dict and all(valid_type(k,args[0]) and valid_type(v,args[1]) for k,v in value.items())
    if origin in (list, set):
        return type(value) is origin and all(valid_type(v,args[0]) for v in value)
    if origin is tuple:
        if type(value) is not tuple:
            return False
        if len(args)==2 and args[1] is Ellipsis:
            return all(valid_type(v,args[0]) for v in value)
        return len(value)==len(args) and all(valid_type(v,t) for v,t in zip(value,args))
    if expected in TYPES.values():
        return type(value) is expected and all(valid_type(getattr(value,k),t) for k,t in get_type_hints(expected).items())
    if expected is datetime:
        return isinstance(value,datetime) and value.tzinfo is not None
    return type(value) is expected


def validate_snapshot(data):
    if set(data) != {'version', 'attack', 'installation', 'central', 'scouts', 'depot', 'logistics', 'hazards'} or type(data['version']) is not int or data['version'] != 3:
        raise ValueError()
    if not valid_type(data['attack'], AttackState | MissionAttackState | None):
        raise ValueError()
    attack = data['attack']
    if attack is not None:
        if (not attack.directive_id or attack.stage not in {'deploying','attacking','retreating','regenerating','failed'}
                or not attack.phase or attack.sequence < 0):
            raise ValueError()
        if attack.stage in {'retreating','regenerating'} and attack.retreat_reason not in {
                'mothership_damage','escorts_destroyed','missile_shortage','empty_sector'}:
            raise ValueError()
        for point in (attack.target, attack.current, attack.retreat_origin, attack.retreat_target, *attack.avoided_sectors):
            if point is not None and (sum(point) % 2 or any(abs(v) > 2147483647 for v in point)):
                raise ValueError()
    coordinates = tuple[int,int,int]
    central = {
        'mothership_id': str | None, 'fleet_id': str | None, 'center': coordinates | None,
        'at_war': bool, 'pending_missiles': dict[str,PendingMissile],
        'visible_missile_ids': set[str], 'interception_target_ids': set[str],
        'laser_assignments': dict[str,LaserAssignment], 'recalled_sentinel_ids': set[str],
        'excluded_ship_ids': set[str],
    }
    sections = {
        'central': central,
        'depot': {'destination': coordinates | None, 'hold_until': datetime | None},
        'logistics': {'_harvest_cycle_started_at': datetime | None, '_harvest_cycle_ends_at': datetime | None,
                      '_harvest_target_id': str | None, '_command_sequence': int},
        'hazards': {key: set[coordinates] for key in HAZARDS},
    }
    for name, shape in sections.items():
        if set(data[name]) != set(shape) or not all(valid_type(data[name][key],kind) for key,kind in shape.items()):
            raise ValueError()
    if not valid_type(data['scouts'],dict[str,ScoutState]):
        raise ValueError()
    if not valid_type(data['installation'], InstallationState | None):
        raise ValueError()
    state = data['installation']
    if state is not None:
        if not state.directive_id or state.phase not in {
            'preparing', 'waiting_tasks', 'waiting_fuel', 'waiting_scan', 'regrouping',
            'travelling', 'defending', 'defending_during_preparation',
        } or (state.installed != (state.phase == 'defending')):
            raise ValueError()
        for point in (state.target, state.origin, state.current, state.waypoint):
            if point is not None and sum(point) % 2:
                raise ValueError()


def restore(controller, value):
    try:
        data = decode(value)
        validate_snapshot(data)
        controller.installation = data['installation']
        controller.attack = data['attack']
        for section, keys, target in (
            ('central', CENTRAL, controller.central_defense),
            ('depot', ('destination', 'hold_until'), controller.depot_defense),
            ('logistics', LOGISTICS, controller.logistics),
            ('hazards', HAZARDS, controller.formation.hazards),
        ):
            if set(data[section]) != set(keys):
                raise ValueError()
            for key, item in data[section].items():
                setattr(target, key, item)
        if not isinstance(data['scouts'], dict) or any(not isinstance(s, ScoutState) for s in data['scouts'].values()):
            raise ValueError()
        controller.formation.engagement.scout_states = data['scouts']
    except (ValueError, KeyError, TypeError, AttributeError):
        raise ManagerError('invalid_tactical_state') from None


class Checkpoint:
    def __init__(self, repo, fleet_id, controller):
        self.repo, self.fleet_id, self.controller = repo, fleet_id, controller

    def load(self):
        with self.repo.connect() as db:
            row = db.execute('SELECT * FROM fleet_state WHERE fleet_id=?', (self.fleet_id,)).fetchone()
            if row and row['dirty']:
                raise ManagerError('incomplete_cycle')
            if row and row['snapshot']:
                try:
                    restore(self.controller, json.loads(row['snapshot']))
                except ValueError:
                    raise ManagerError('invalid_tactical_state') from None

    def begin(self):
        with self.repo.transaction() as db:
            db.execute('''INSERT INTO fleet_state(fleet_id,cycle_id,updated_at) VALUES (?,?,?)
                          ON CONFLICT(fleet_id) DO UPDATE SET cycle_id=excluded.cycle_id,updated_at=excluded.updated_at''',
                       (self.fleet_id, uuid.uuid4().hex, self.repo.clock()))

    def save(self):
        value = canonical(snapshot(self.controller))
        with self.repo.transaction() as db:
            if db.execute("SELECT 1 FROM commands WHERE fleet_id=? AND status='pending'", (self.fleet_id,)).fetchone():
                raise ManagerError('uncertain_command')
            db.execute('UPDATE fleet_state SET snapshot=?,dirty=0,updated_at=? WHERE fleet_id=?',
                       (value, self.repo.clock(), self.fleet_id))
