"""Assaut borné au secteur, saturation coordonnée et retraite sans nouvel assaut."""

from collections import Counter
import random
import time

from others_control.game_api.contracts import require_string
from others_control.game_api.errors import ApiContractError, ApiRequestError
from others_control.game_api.geometry import NEIGHBOR_OFFSETS, add_coordinates, movement_hop
from others_control.manager.errors import ManagerError, StrategyFinished
from others_control.strategies.defense_etoile.armament import FleetArmamentCoordinator
from others_control.strategies.defense_etoile.commands import CommandExecutor, deuterium_amount, is_movable
from others_control.strategies.defense_etoile.controller import DefenseEtoileAttente
from others_control.strategies.defense_etoile.formation import ship_sector
from others_control.strategies.defense_etoile.installation import FleetInstallation, InstallationState
from others_control.strategies.defense_etoile.models import CycleResult
from .state import AttackState, MissionAttackState, Shot
from .targets import offensive_targets, threats

TERMINAL_ACTIONS = {'succeeded', 'failed', 'canceled'}
ACTIVE_ACTIONS = {'queued', 'running', 'cancel_requested'}


class AttaqueBrutale(DefenseEtoileAttente):
    state_class = AttackState

    def __init__(self, *args, rng=None, **kwargs):
        super().__init__(*args, **kwargs)
        self.rng = rng or random.SystemRandom()
        self.commands = CommandExecutor(self.api, self.log)
        self._observed_engagement_ids = set()

    def install_at(self, directive_id, target):
        if self.attack is None or self.attack.directive_id != directive_id:
            shots = self.attack.shots if self.attack is not None else {}
            transfers = self.attack.transfers if self.attack is not None else {}
            self.attack = self.state_class(directive_id, target, shots=shots, transfers=transfers)
            self.installation = InstallationState(directive_id, target)
        elif self.attack.target != target:
            raise ManagerError('attack_target_mismatch')

    @property
    def control_state(self):
        return self.attack

    @property
    def control_phase(self):
        return self.attack.phase

    def log_fleet_summary(self):
        # Le résumé de défense exige un porteur vivant ; sa disparition est ici
        # un résultat métier terminal, traité dans le cycle et sauvegardé.
        self.log('Directive attaque brutale : observation de la flotte.')

    def observe_fleet(self, fleet):
        engagements = fleet.get('missileEngagements')
        if not isinstance(engagements, list):
            raise ApiContractError('fleet.missileEngagements doit être une liste.')
        self._observed_engagement_ids = set()
        for engagement in engagements:
            if not isinstance(engagement, dict):
                raise ApiContractError('Engagement de missile invalide.')
            identifier = require_string(engagement.get('actionId'), 'missileEngagement.actionId')
            target = require_string(engagement.get('targetId'), 'missileEngagement.targetId')
            launcher = require_string(engagement.get('shipId'), 'missileEngagement.shipId')
            self._observed_engagement_ids.add(identifier)
            existing = self.attack.shots.get(identifier)
            if existing is not None and (existing.target_id != target or existing.ship_id != launcher):
                raise ApiContractError('Engagement de missile incohérent.')
            if existing is None:
                self.attack.shots[identifier] = Shot(target, launcher, '')

    def _key(self, operation):
        self.attack.sequence += 1
        return f'{self.attack.directive_id}:{operation}:{self.attack.sequence}'

    def _action(self, identifier, active):
        action = active.get(identifier)
        if action is None:
            try:
                action = self.api.get_action(identifier)
            except ApiRequestError as error:
                if error.status == 404:
                    self.api.get_fleet(self.fleet_id)
                    if error.code not in {'others_action_not_found', 'not_found'}:
                        raise
                    raise ManagerError('attack_action_unresolved') from None
                raise
        if action.get('status') not in TERMINAL_ACTIONS | ACTIVE_ACTIONS:
            raise ApiContractError('État d’action d’assaut inconnu.')
        return action

    def _reconcile_actions(self, actions, result):
        active = {a['id']: a for a in actions}
        for collection in (self.attack.shots, self.attack.transfers):
            for identifier in list(collection):
                # La mort du tireur peut marquer son action en échec alors que
                # son projectile poursuit sa course. L'engagement actif prime.
                if collection is self.attack.shots and identifier in self._observed_engagement_ids:
                    continue
                action = self._action(identifier, active)
                if action['status'] in TERMINAL_ACTIONS:
                    del collection[identifier]
                else:
                    result.add_event_date(action.get('endsAt'), 'attack action.endsAt')

    def _ammunition(self, ships):
        reserved = {shot.item_id for shot in self.attack.shots.values()}
        return {s['id']: [item for item in self.commands.available_missiles(s['id']) if item not in reserved]
                for s in ships if s.get('location', {}).get('state') == 'in_sector'
                and s.get('status') not in {'transit', 'removed', 'destroyed'}}

    def _fire(self, targets, ammunition, result, *, defensive=False):
        counts = Counter(shot.target_id for shot in self.attack.shots.values())
        # Un refus sur une cible n'empêche pas de traiter les autres.
        refused = set()
        while any(ammunition.values()):
            candidates = [t for t in targets if counts[t.identifier] < t.quota and t.identifier not in refused]
            if not candidates:
                return
            target = min(candidates, key=lambda t: (t.priority, t.impact_at if defensive else counts[t.identifier], t.identifier))
            launcher = min((s for s in ammunition if ammunition[s]), key=lambda s: (-len(ammunition[s]), s))
            item = ammunition[launcher].pop(0)
            action = self.commands.launch_missile(launcher, item, target.identifier,
                                                  self._key('missile'), result)
            if action is None:
                refused.add(target.identifier)
                continue
            identifier = require_string(action.get('id'), 'missile action.id')
            self.attack.shots[identifier] = Shot(target.identifier, launcher, item)
            counts[target.identifier] += 1

    def _scan(self, mother):
        scan = self.api.scan_sector(mother['id'], ship_sector(mother))
        if scan.get('knowledgeLevel') != 'detailed':
            self.attack.phase = 'attack_waiting_scan'
            return None
        if not isinstance(scan.get('objects'), list) or not isinstance(scan.get('probes', []), list):
            raise ApiContractError('Scan local d’assaut incomplet.')
        return scan

    def _supply(self, mother, escorts, ammunition, result):
        incoming = Counter(self.attack.transfers.values())
        auxiliaries = self.api.get_auxiliaries(mother['id'])
        # Les auxiliaires détruits disparaissent ; la résolution des actions ci-dessus
        # libère la livraison manquante, qui recevra une nouvelle clé d'intention.
        available = FleetArmamentCoordinator._available_auxiliaries(auxiliaries)
        missiles = ammunition.get(mother['id'], [])
        recipients = [s for s in escorts if ship_sector(s) == ship_sector(mother) and s.get('movement') is None]
        for auxiliary in available:
            candidates = [s for s in recipients if len(ammunition.get(s['id'], [])) + incoming[s['id']] < 3]
            if len(missiles) <= 3 or not candidates:
                break
            recipient = min(candidates, key=lambda s: (len(ammunition.get(s['id'], [])) + incoming[s['id']], s['id']))
            item = missiles.pop(0)
            try:
                action = self.api.start_inventory_item_transfer(mother['id'], recipient['id'], auxiliary['id'],
                                                               [item], self._key('supply'))
            except ApiRequestError as error:
                if error.status not in {404, 409, 422}:
                    raise
                continue
            self.attack.transfers[require_string(action.get('id'), 'transfer.id')] = recipient['id']
            incoming[recipient['id']] += 1
            result.accepted_commands += 1
            result.add_event_date(action.get('endsAt'), 'attack transfer.endsAt')

    def _retreat(self, reason):
        if self.attack.stage != 'retreating':
            self.attack.stage = 'retreating'
            self.attack.retreat_reason = reason
            self.attack.phase = 'attack_retreating_' + reason
            self.log('Fin de l’assaut : repli (' + reason + ').')

    def _random_destination(self, origin):
        # Tirage uniforme sur la coquille FCC à distance Chebyshev exactement 15.
        while True:
            delta = tuple(self.rng.randint(-15, 15) for _ in range(3))
            if max(map(abs, delta)) == 15 and sum(delta) % 2 == 0:
                point = add_coordinates(origin, delta)
                if all(-2147483647 <= value <= 2147483647 for value in point):
                    return point

    def _move(self, ship, target, result, *, fleeing):
        if ship.get('movement') is not None:
            result.add_event_date(ship['movement'].get('arrivalAt'), 'attack movement.arrivalAt')
            return
        if ship_sector(ship) == target:
            return
        if not is_movable(ship):
            self.attack.phase = 'attack_retreat_waiting_tasks' if fleeing else 'attack_waiting_tasks'
            return
        if deuterium_amount(ship) < self.relocation.fuel_per_hop:
            self.attack.phase = 'attack_retreat_waiting_fuel' if fleeing else 'attack_waiting_fuel'
            return
        point = movement_hop(ship_sector(ship), target)
        if fleeing:
            for auxiliary in self.api.get_auxiliaries(ship['id']):
                if auxiliary.get('locationType') == 'deployed' and auxiliary.get('action') is None:
                    try:
                        recall = self.api.recall_auxiliary(ship['id'], auxiliary['id'], self._key('retreat-recall'))
                    except ApiRequestError as error:
                        if error.status not in {404,409,422}:
                            raise
                    else:
                        result.accepted_commands += 1
                        result.add_event_date(recall.get('endsAt'), 'retreat recall.endsAt')
        try:
            action = self.api.retreat_ship(ship, point) if fleeing else self.api.move_ship(ship, point)
        except ApiRequestError as error:
            if error.status not in {409, 422}:
                raise
            self.attack.phase = ('attack_retreat_' if fleeing else 'attack_') + (
                'waiting_fuel' if error.code == 'insufficient_resources' else 'waiting_movement')
            return
        result.accepted_commands += 1
        result.add_event_date(action.get('endsAt'), 'attack movement.endsAt')

    def _withdraw(self, mother, ships, result, scan):
        state = self.attack
        state.phase = 'attack_retreating_' + state.retreat_reason
        if state.retreat_target is None:
            if mother.get('movement') is not None or state.current is None:
                return result
            state.retreat_origin = state.current
            state.retreat_target = self._random_destination(state.current)
        if mother.get('movement') is None and scan is not None:
            if any(obj.get('type') == 'black_hole' for obj in scan['objects']):
                if state.current not in state.avoided_sectors:
                    neighbors = [add_coordinates(state.current, d) for d in NEIGHBOR_OFFSETS]
                    neighbors = [p for p in neighbors if p not in state.avoided_sectors
                                 and all(abs(v) <= 2147483647 for v in p)]
                    if not neighbors:
                        state.phase = 'attack_retreat_no_neighbor'
                        return result
                    state.avoided_sectors.add(state.current)
                    state.retreat_target = self.rng.choice(neighbors)
            elif state.current == state.retreat_target:
                state.stage = 'regenerating'
                state.phase = 'defending_after_attack'
                self.installation = InstallationState(state.directive_id, state.current,
                                                      current=state.current, installed=True, phase='defending')
                # La défense existante se chargera aussi de rappeler les retardataires.
                self.log('Repli achevé : défense étoile et régénération, sans reprise automatique de l’assaut.')
                return result
        # Le porteur peut partir malgré une livraison ou un escorteur immobilisé.
        # Le moteur suit le départ normal et gère les auxiliaires laissés sur place.
        for ship in sorted(ships, key=lambda s: (s['id'] != mother['id'], s['id'])):
            self._move(ship, state.retreat_target, result, fleeing=True)
        return result

    def run_cycle(self):
        ships, actions = self._load_fleet_state(self.fleet_id)
        ships = [s for s in ships if s.get('location', {}).get('state') not in {'destroyed','removed'}
                 and s.get('status') not in {'destroyed','removed'} and s.get('integrity', 0) > 0]
        mother = next((s for s in ships if s.get('type') == 'mothership'), None)
        if mother is None:
            self.attack.stage, self.attack.phase = 'failed', 'mothership_destroyed'
            raise StrategyFinished('mothership_destroyed')
        self.attack.current = ship_sector(mother)
        result = CycleResult()
        self._reconcile_actions(actions, result)
        if self.attack.stage == 'regenerating':
            result = super().run_cycle()
            self.attack.current = self.installation.current
            self.attack.phase = 'defending_after_attack'
            return result
        # Une ancienne défense peut avoir laissé un déménagement ou une
        # mobilisation de dépôt. Ces intentions ne doivent pas reprendre au repli.
        # Les déplacements déjà acceptés restent observés jusqu'à leur arrivée.
        self.relocation.load(self.fleet_id)
        if self.relocation.state is not None:
            self.relocation.cancel()
        self.depot_defense.destination = None
        self.depot_defense.hold_until = None
        escorts = [s for s in ships if s['id'] != mother['id']]
        if self.attack.stage != 'retreating':
            if mother['integrity'] <= mother['maxIntegrity'] * .15:
                self._retreat('mothership_damage')
            elif not escorts:
                self._retreat('escorts_destroyed')
        if isinstance(self.attack, MissionAttackState) and self.attack.stage == 'retreating':
            return self._withdraw(mother, ships, result, None)
        scan = self._scan(mother) if self.attack.current is not None and mother.get('status') != 'transit' else None
        ammunition = self._ammunition(ships)
        if scan is not None:
            self._fire(threats(scan, mother['id'], {s['id'] for s in ships}),
                       {mother['id']: ammunition.get(mother['id'], [])}, result, defensive=True)
        if self.attack.stage == 'retreating':
            return self._withdraw(mother, ships, result, scan)
        if self.attack.stage == 'deploying':
            self.attack.phase = 'attack_deploying'
            # Préparation seulement : ni récolte, ni construction, ni défense offensive héritée.
            if not FleetInstallation(self)._prepare(ships, actions, result):
                self.attack.phase = 'attack_waiting_tasks'
                return result
            cost = self.relocation.fuel_per_hop
            lacking = [s for s in escorts if deuterium_amount(s) < 3 * cost]
            if mother.get('movement') is None and lacking:
                self.refueling.reconcile(mother, lacking, actions, result, reserve_deuterium=3 * cost)
            if not all(ship_sector(s) == self.attack.target and s.get('movement') is None for s in ships):
                for ship in sorted(ships, key=lambda s: (s['id'] == mother['id'], s['id'])):
                    self._move(ship, self.attack.target, result, fleeing=False)
                return result
            self.attack.stage = 'attacking'
        self.attack.phase = 'attacking'
        if scan is None:
            self.attack.phase = 'attack_waiting_scan'
            return result
        # Une sonde partie n'est jamais poursuivie ; observation fraîche à chaque cycle.
        units = self.api.get_autonomous_units(mother['id'])
        targets = offensive_targets(scan, units)
        if self._empty_sector_timeout(scan, units, targets):
            self._retreat('empty_sector')
            return self._withdraw(mother, ships, result, scan)
        local = [s for s in escorts if ship_sector(s) == self.attack.target and s.get('status') != 'transit']
        self._fire(targets, {s['id']: ammunition.get(s['id'], []) for s in local}, result)
        self._supply(mother, local, ammunition, result)
        # Relecture : un refus de tir/transfert ne consomme pas réellement une munition.
        remaining = self._ammunition(ships)
        surplus = max(0, len(remaining.get(mother['id'], [])) - 3)
        carriers = self.api.get_auxiliaries(mother['id']) if surplus else []
        possible_supply = surplus and any(a.get('status') not in {'destroyed','removed'} for a in carriers)
        if targets and not any(remaining.get(s['id']) for s in escorts) and not possible_supply and not self.attack.transfers:
            self._retreat('missile_shortage')
            return self._withdraw(mother, ships, result, scan)
        if not targets:
            self.attack.phase = 'attack_waiting_targets'
        return result

    def _empty_sector_timeout(self, scan, units, targets):
        return False

    def run_activity_cycle(self):
        if self.attack.stage == 'regenerating':
            # Vérifier la survie du porteur même entre deux cycles de maintenance.
            ships, _ = self._load_fleet_state(self.fleet_id)
            if not any(s.get('type') == 'mothership' and s.get('integrity', 0) > 0
                       and s.get('status') not in {'destroyed','removed'} for s in ships):
                self.attack.stage, self.attack.phase = 'failed', 'mothership_destroyed'
                raise StrategyFinished('mothership_destroyed')
            return super().run_activity_cycle()
        return self.run_cycle()


class MissionAttack(AttaqueBrutale):
    state_class = MissionAttackState

    def _withdraw(self, mother, ships, result, scan):
        self.api.withdraw_fleet(self.fleet_id, f'{self.attack.directive_id}:withdraw')
        self.attack.phase = 'withdrawing'
        raise StrategyFinished('withdrawing')

    def _empty_sector_timeout(self, scan, units, targets):
        now = time.time()
        state = self.attack
        if (state.current != state.target or 'probes' not in scan or scan['probes']
                or targets or any(u.get('kind') == 'manny' for u in units)):
            state.empty_since = state.last_observation = None
            return False
        if state.last_observation is None or not 0 <= now - state.last_observation <= 300:
            state.empty_since = now
        state.last_observation = now
        return now - state.empty_since >= 3600

    def run_cycle(self):
        try:
            return super().run_cycle()
        except (ConnectionError, ApiRequestError, ApiContractError):
            self.attack.empty_since = self.attack.last_observation = None
            raise

    def _scan(self, mother):
        scan = super()._scan(mother)
        if scan is None:
            self.attack.empty_since = self.attack.last_observation = None
        return scan
