"""Installation initiale : préparation, regroupement et trajet observé, sans téléportation."""

from dataclasses import dataclass

from others_control.game_api.errors import ApiContractError, ApiRequestError
from others_control.game_api.geometry import movement_hop
from others_control.manager.errors import ManagerError
from .commands import deuterium_amount, is_movable
from .formation import ship_sector
from .logistics import ACTIVE_STATUSES, MothershipLogistics


@dataclass
class InstallationState:
    directive_id: str
    target: tuple[int, int, int]
    origin: tuple[int, int, int] | None = None
    current: tuple[int, int, int] | None = None
    waypoint: tuple[int, int, int] | None = None
    phase: str = 'preparing'
    installed: bool = False


class FleetInstallation:
    def __init__(self, controller):
        self.controller = controller
        self.api = controller.api

    def _accepted(self, action, result):
        result.accepted_commands += 1
        result.add_event_date(action.get('endsAt'), 'installation action.endsAt')

    def _prepare(self, ships, actions, result):
        """Rappel libre / DELETE moisson ; les autres tâches restent suivies jusqu'à leur fin."""
        ready = True
        for ship in ships:
            if ship.get('movement') is not None:
                result.add_event_date(ship['movement'].get('arrivalAt'), 'installation movement.arrivalAt')
                ready = False
                continue
            auxiliaries = self.api.get_auxiliaries(ship['id'])
            harvests = MothershipLogistics._active_harvest_actions(auxiliaries)
            # Certains auxiliaires ne sont pas les acteurs de l'action de moisson.
            for action in actions:
                if (action.get('type') == 'planet_harvest' and action.get('status') in ACTIVE_STATUSES
                        and action.get('actor', {}).get('id') == ship['id']):
                    harvests[action['id']] = action
            for action in harvests.values():
                ready = False
                result.add_event_date(action.get('endsAt'), 'installation harvest.endsAt')
                if action.get('status') != 'cancel_requested':
                    try:
                        self._accepted(self.api.cancel_harvest(ship['id'], action['id']), result)
                    except ApiRequestError as error:
                        if error.code not in {'active_harvest_not_found', 'others_ship_busy', 'action_conflict'}:
                            raise
            for auxiliary in auxiliaries:
                action = auxiliary.get('action')
                if action is not None:
                    ready = False
                    result.add_event_date(action.get('endsAt'), 'installation auxiliary.action.endsAt')
                elif auxiliary.get('locationType') == 'deployed':
                    ready = False
                    if auxiliary.get('status') in {'available', 'inactive'}:
                        try:
                            key = self.controller.installation.directive_id
                            self._accepted(self.api.recall_auxiliary(ship['id'], auxiliary['id'], key), result)
                        except ApiRequestError as error:
                            if error.code not in {'others_auxiliary_busy', 'others_ship_busy', 'action_conflict'}:
                                raise
                elif auxiliary not in MothershipLogistics._available_auxiliaries([auxiliary]):
                    ready = False
            if not is_movable(ship):
                ready = False
            inventory = self.api.get_inventory(ship['id'])
            if inventory['reservedEce'] or any(resource['reserved'] for resource in inventory['resources'].values()):
                ready = False
        for action in actions:
            if action.get('status') in ACTIVE_STATUSES:
                result.add_event_date(action.get('endsAt'), 'installation action.endsAt')
        return ready

    def _safe(self, mother, point):
        try:
            scan = self.api.scan_sector(mother['id'], point)
        except ApiRequestError as error:
            if error.code in {'insufficient_scan_data', 'others_scan_source_unavailable'}:
                return False
            if error.code in {'sector_not_found', 'invalid_destination', 'invalid_target'}:
                raise ManagerError('installation_target_inaccessible') from None
            raise
        if scan.get('knowledgeLevel') != 'detailed':
            return False
        objects = scan.get('objects')
        if not isinstance(objects, list):
            raise ApiContractError('Un scan détaillé doit exposer sector.objects.')
        if any(obj.get('type') == 'black_hole' for obj in objects):
            raise ManagerError('installation_danger_confirmed')
        return True

    def _move(self, ship, target, result):
        hop = movement_hop(ship_sector(ship), target)
        if not self._safe(ship, hop):
            self.controller.installation.phase = 'waiting_scan'
            return False
        if deuterium_amount(ship) < self.controller.relocation.fuel_per_hop:
            self.controller.installation.phase = 'waiting_fuel'
            return False
        try:
            self._accepted(self.api.move_ship(ship, hop), result)
        except ApiRequestError as error:
            if error.code == 'insufficient_resources':
                self.controller.installation.phase = 'waiting_fuel'
                return False
            if error.code in {'others_ship_busy', 'action_conflict'}:
                self.controller.installation.phase = 'waiting_tasks'
                return False
            if error.status == 422:
                raise ManagerError('installation_target_inaccessible') from None
            raise
        return True

    def reconcile(self, mother, ships, actions, result, *, depot_busy=False):
        state = self.controller.installation
        state.current = ship_sector(mother)
        if state.origin is None and mother.get('movement') is None:
            state.origin = state.current
        prepared = self._prepare(ships, actions, result)
        if not prepared or depot_busy:
            state.phase = 'travelling' if any(s.get('movement') for s in ships) else 'waiting_tasks'
            return result
        if not self._safe(mother, state.target):
            state.phase = 'waiting_scan'
            return result
        if all(ship_sector(s) == state.target for s in ships):
            state.installed = True
            state.phase = 'defending'
            self.controller.log('Installation initiale terminée : activation de la défense étoile.')
            return result

        if state.waypoint is not None:
            missing = [s for s in ships if ship_sector(s) != state.waypoint]
            if missing:
                state.phase = 'travelling'
                for ship in sorted(missing, key=lambda s: s['id'] == mother['id']):
                    if not self._move(ship, state.waypoint, result):
                        break
                return result
            state.waypoint = None

        # Regrouper toute la flotte mobile avant de quitter son point de rassemblement.
        # Durant le trajet, le vaisseau mère attend les retardataires à chaque étape.
        center = ship_sector(mother)
        dispersed = [s for s in ships if ship_sector(s) != center]
        if dispersed:
            state.phase = 'regrouping'
            for ship in dispersed:
                self._move(ship, center, result)
            return result

        hop = movement_hop(center, state.target)
        if not self._safe(mother, hop):
            state.phase = 'waiting_scan'
            return result
        # Réserver au porteur son prochain saut, sans exiger l'autonomie du trajet entier.
        cost = self.controller.relocation.fuel_per_hop
        lacking = [s for s in ships if deuterium_amount(s) < cost]
        if lacking:
            state.phase = 'waiting_fuel'
            self.controller.refueling.reconcile(mother, lacking, actions, result, reserve_deuterium=cost)
            return result
        state.phase = 'travelling'
        state.waypoint = hop
        # Le porteur part en dernier : un refus partiel conserve un point de regroupement.
        for ship in sorted(ships, key=lambda s: s['id'] == mother['id']):
            if not self._move(ship, state.target, result):
                break
        return result
