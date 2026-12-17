"""Orchestration d'un cycle de défense étoile."""

from __future__ import annotations

from datetime import datetime, timezone
from math import isfinite
from pathlib import Path
from typing import Any, Callable

from others_control.strategies.defense_etoile.armament import FleetArmamentCoordinator
from others_control.strategies.defense_etoile.commands import CommandExecutor
from others_control.strategies.defense_etoile.central_defense import CentralDefenseCoordinator
from others_control.game_api.contracts import optional_mapping, require_mapping, require_string
from others_control.strategies.defense_etoile.engagement import EngagementCoordinator
from others_control.game_api.errors import ApiContractError, ConfigurationError
from others_control.strategies.defense_etoile.formation import FormationCoordinator, ship_sector
from others_control.game_api.geometry import format_coordinates, parse_coordinates
from others_control.strategies.defense_etoile.hazards import SectorKnowledge
from others_control.strategies.defense_etoile.logistics import LogisticsPolicy, MothershipLogistics
from others_control.strategies.defense_etoile.models import CycleResult, DefensePolicy
from others_control.strategies.defense_etoile.observation import ScoutObserver
from others_control.game_api.ports import OthersApi
from others_control.strategies.defense_etoile.refueling import FleetRefuelingCoordinator
from others_control.strategies.defense_etoile.repairs import FleetRepairCoordinator
from others_control.strategies.defense_etoile.depot_logistics import DepotLogistics
from others_control.strategies.defense_etoile.depot_guards import DepotGuardCoordinator
from others_control.strategies.defense_etoile.depot_defense import DepotDefenseCoordinator
from others_control.strategies.defense_etoile.relocation import FleetRelocationCoordinator
from others_control.strategies.defense_etoile.installation import FleetInstallation, InstallationState


class DefenseEtoileAttente:
    def __init__(
        self,
        api: OthersApi,
        *,
        mothership_id: str | None = None,
        fleet_id: str | None = None,
        logger: Callable[[str], None] = print,
        now: Callable[[], datetime] | None = None,
        policy: DefensePolicy | None = None,
        logistics_policy: LogisticsPolicy | None = None,
        repair_metals_per_point: float = 0.01,
        logistics_state_dir: Path | None = None,
        logistics_fuel_per_hop: float = 2.0,
    ) -> None:
        if (mothership_id is None) == (fleet_id is None):
            raise ConfigurationError(
                "Renseignez exactement un identifiant : vaisseau mère ou flotte."
            )
        selected_id = mothership_id if mothership_id is not None else fleet_id
        if not isinstance(selected_id, str) or not selected_id.strip():
            raise ConfigurationError("L'identifiant sélectionné doit être une chaîne non vide.")

        self.api = api
        self.mothership_id = mothership_id.strip() if mothership_id is not None else None
        self.fleet_id = fleet_id.strip() if fleet_id is not None else None
        self.log = logger
        self.now = now or (lambda: datetime.now(timezone.utc))
        self.policy = policy or DefensePolicy()
        self.installation: InstallationState | None = None
        self.attack = None

        commands = CommandExecutor(api, logger)
        observer = ScoutObserver(api)
        engagement = EngagementCoordinator(
            observer,
            commands,
            policy=self.policy,
            logger=logger,
            now=self.now,
        )
        self.formation = FormationCoordinator(
            commands,
            engagement,
            SectorKnowledge(api, logger),
            policy=self.policy,
            logger=logger,
        )
        self.guards = DepotGuardCoordinator(
            api, commands, engagement, logger=logger, state_dir=logistics_state_dir,
            fuel_per_hop=logistics_fuel_per_hop,
        )
        self._guard_ships: list[dict[str, Any]] = []
        self.central_defense = CentralDefenseCoordinator(
            api,
            observer,
            commands,
            policy=self.policy,
            logger=logger,
            now=self.now,
        )
        self.armament = FleetArmamentCoordinator(api, logger=logger)
        self.refueling = FleetRefuelingCoordinator(api, logger=logger)
        self.repairs = FleetRepairCoordinator(api, logger=logger, metals_per_point=repair_metals_per_point)
        self.depots = DepotLogistics(api, logger=logger, state_dir=logistics_state_dir,
                                    fuel_per_hop=logistics_fuel_per_hop, policy=logistics_policy)
        self.relocation = FleetRelocationCoordinator(
            api, logger=logger, state_dir=logistics_state_dir, fuel_per_hop=logistics_fuel_per_hop,
        )
        self.depot_defense = DepotDefenseCoordinator(
            self.guards, self.central_defense, self.relocation, now=self.now, logger=logger,
        )
        self.logistics = MothershipLogistics(
            api,
            logger=logger,
            now=self.now,
            policy=logistics_policy,
        )

    @property
    def control_state(self):
        return self.installation

    @property
    def control_phase(self):
        return self.installation.phase if self.installation is not None else 'defending'

    def install_at(self, directive_id: str, target: tuple[int, int, int]) -> None:
        if self.installation is None or self.installation.directive_id != directive_id:
            self.installation = InstallationState(directive_id, target)
        elif self.installation.target != target:
            raise ConfigurationError('La cible persistée ne correspond pas à la directive.')

    @property
    def installing(self) -> bool:
        return self.installation is not None and not self.installation.installed

    def _run_installation(self, mother, ships, actions, result):
        self.installation.current = ship_sector(mother)
        # Abandonner les anciennes intentions de déplacement, jamais les actions acceptées.
        if self.relocation.state is not None:
            self.relocation.cancel()
        self.depot_defense.destination = None
        self.depot_defense.hold_until = None
        reserved = self.depots.reserved_ships(mother['fleetId'])
        guard_ids = self.guards.reconcile(mother, ships, result, excluded=reserved, allow_assignments=False)
        self._guard_ships = [s for s in ships if s['id'] in guard_ids]
        mobile = [s for s in ships if s['id'] not in guard_ids
                  and s.get('location', {}).get('state') not in {'destroyed', 'removed'}]
        if mother.get('movement') is None:
            self.central_defense.configure(mother, ship_sector(mother))
            self.central_defense.excluded_ship_ids = guard_ids | reserved
            if self.central_defense.reconcile(result, ships=ships):
                self.installation.phase = 'defending_during_preparation'
                return result
        else:
            self.central_defense.clear_context()
        before = result.accepted_commands
        depot_busy = self.depots.reconcile(mother, mobile, result, allow_new=False) if reserved else False
        if result.accepted_commands != before:
            self.installation.phase = 'waiting_tasks'
            return result
        return FleetInstallation(self).reconcile(mother, mobile, actions, result, depot_busy=depot_busy)

    def log_fleet_summary(self) -> None:
        """Affiche une photographie de la flotte avant la première réconciliation."""
        if self.mothership_id is not None:
            mothership = self.api.get_ship(self.mothership_id)
            self._validate_mothership(mothership, self.mothership_id)
            fleet_id = require_string(mothership.get("fleetId"), "ship.fleetId")
        else:
            fleet_id = require_string(self.fleet_id, "fleet_id")

        ships, _ = self._load_fleet_state(fleet_id)
        fleet_mothership = self._select_mothership(ships, fleet_id)
        expected_mothership_id = self.mothership_id or require_string(
            fleet_mothership.get("id"), "mothership.id"
        )
        self._validate_mothership(
            fleet_mothership,
            expected_mothership_id,
        )

        ship_label = "vaisseau" if len(ships) == 1 else "vaisseaux"
        lines = [f"État initial de la flotte {fleet_id} : {len(ships)} {ship_label}."]
        for index, ship in enumerate(ships):
            context = f"fleet.ships[{index}]"
            ship_id = require_string(ship.get("id"), f"{context}.id")
            ship_type = require_string(ship.get("type"), f"{context}.type")
            status = require_string(ship.get("status"), f"{context}.status")
            auxiliary_count = self._require_count(
                ship.get("auxiliaryCount"), f"{context}.auxiliaryCount"
            )
            deployed_count = self._require_count(
                ship.get("deployedAuxiliaryCount"),
                f"{context}.deployedAuxiliaryCount",
            )
            if deployed_count > auxiliary_count:
                raise ApiContractError(
                    f"{context}.deployedAuxiliaryCount ne peut pas dépasser "
                    f"{context}.auxiliaryCount."
                )
            inventory = self.api.get_inventory(ship_id)
            missile_count = self._inventory_item_count(inventory, "missile")
            deployed_label = "déployé" if deployed_count == 1 else "déployés"
            lines.append(
                f"- {ship_id} [{ship_type}] — position relative : "
                f"{self._format_position(ship, context)} ; état : {status} ; "
                f"auxiliaires : {auxiliary_count} (dont {deployed_count} {deployed_label}) ; "
                f"missiles : {missile_count} ; mouvement : "
                f"{self._format_movement(ship, context)}."
            )
            lines.append(
                f"  Inventaire — {self._format_inventory(inventory, ship_id)}."
            )

        for line in lines:
            self.log(line)

    def run_cycle(self) -> CycleResult:
        self.formation.clear_activity_watch()
        self.guards.activity_guards.clear()
        result = CycleResult()
        if self.mothership_id is not None:
            mothership = self.api.get_ship(self.mothership_id)
            self._validate_mothership(mothership, self.mothership_id)
            fleet_id = require_string(mothership.get("fleetId"), "ship.fleetId")
            self.relocation.load(fleet_id)
            self.guards.load(fleet_id)
            mothership_movement = optional_mapping(mothership.get("movement"), "ship.movement")
            if (mothership_movement is not None and self.relocation.state is None
                    and not self.installing and not self.guards.assignments and self.depot_defense.destination is None):
                self.central_defense.clear_context()
                result.add_event_date(
                    mothership_movement.get("arrivalAt"),
                    "ship.movement.arrivalAt",
                )
                self.log(
                    "Le vaisseau mère est en mouvement : "
                    "formation suspendue jusqu'à son arrivée."
                )
                return result
        else:
            fleet_id = require_string(self.fleet_id, "fleet_id")
            self.relocation.load(fleet_id)

        ships, active_actions = self._load_fleet_state(fleet_id)
        fleet_ships = ships
        fleet_mothership = self._select_mothership(ships, fleet_id)

        mothership_id = require_string(fleet_mothership.get("id"), "mothership.id")
        self._validate_mothership(fleet_mothership, mothership_id)
        if self.installing:
            return self._run_installation(fleet_mothership, ships, active_actions, result)
        if self.installation is not None:
            self.installation.current = ship_sector(fleet_mothership)
        if self.depot_defense.destination is not None:
            return self._run_depot_defense(fleet_mothership, ships, active_actions, result)
        reserved = self.depots.reserved_ships(fleet_id)
        if self.relocation.state is not None and self.relocation.state["scoutId"] is not None:
            reserved = reserved | {self.relocation.state["scoutId"]}
        guard_ids = self.guards.reconcile(
            fleet_mothership, ships, result, excluded=reserved,
            allow_assignments=fleet_mothership.get("movement") is None and (
                self.relocation.state is None or self.relocation.state["phase"] == "searching"
            ),
        )
        if self.depot_defense.start_if_alerted():
            # Les réactions locales ont pu lancer des actions : reprendre une photographie fraîche.
            ships, active_actions = self._load_fleet_state(fleet_id)
            return self._run_depot_defense(
                self._select_mothership(ships, fleet_id), ships, active_actions, result,
            )
        self._guard_ships = [ship for ship in ships if ship["id"] in guard_ids]
        ships = [ship for ship in ships if ship["id"] not in guard_ids]
        if self.relocation.state is not None:
            if self.relocation.state["phase"] == "searching" and fleet_mothership.get("movement") is None:
                center = self.logistics._mothership_sector(fleet_mothership)
                self.central_defense.configure(fleet_mothership, center)
                self.central_defense.excluded_ship_ids = guard_ids | self.depots.reserved_ships(fleet_id) | {
                    self.relocation.state["scoutId"],
                }
                if self.central_defense.reconcile(result, ships=fleet_ships):
                    return result
            return self._run_relocation(fleet_mothership, ships, active_actions, result)
        movement = optional_mapping(fleet_mothership.get("movement"), "mothership.movement")
        if movement is not None:
            self.central_defense.clear_context()
            result.add_event_date(movement.get("arrivalAt"), "mothership.movement.arrivalAt")
            self.log("Le vaisseau mère vient d'engager un mouvement : cycle reporté.")
            return result

        sector = require_mapping(fleet_mothership.get("sector"), "mothership.sector")
        center = parse_coordinates(sector.get("relative"), "mothership.sector.relative")
        self.central_defense.configure(fleet_mothership, center)
        reserved = self.depots.reserved_ships(fleet_id)
        self.central_defense.excluded_ship_ids = reserved | guard_ids
        defense_ships = [ship for ship in ships if ship['id'] not in reserved]
        local_guards = self._local_guard_ships(center)
        self.repairs.reconcile(fleet_mothership, defense_ships + local_guards, result)
        if self.central_defense.reconcile(result, ships=fleet_ships):
            return result

        if self.relocation.start_if_depleted(fleet_mothership):
            return self._run_relocation(fleet_mothership, ships, active_actions, result)

        storage_busy = self.depots.reconcile(fleet_mothership, ships, result)
        reserved = self.depots.reserved_ships(fleet_id)
        self.central_defense.excluded_ship_ids = reserved | guard_ids
        defense_ships = [ship for ship in ships if ship['id'] not in reserved]
        armament = self.armament.reconcile(fleet_mothership, defense_ships + local_guards, result)
        self.refueling.reconcile(fleet_mothership, defense_ships + local_guards, active_actions, result)
        if not storage_busy:
            # Le stock des gardiens éloignés reste inclus dans l'objectif de flotte.
            remote_missiles = sum(
                self._inventory_item_count(self.api.get_inventory(ship["id"]), "missile")
                for ship in self._guard_ships if ship["id"] not in armament.missile_counts
            )
            self.logistics.reconcile(
                fleet_mothership,
                result,
                fleet_missile_stock=armament.total_missiles + remote_missiles,
                missile_transfers_active=armament.transfers_active,
            )
        return self.formation.reconcile(
            fleet_mothership,
            defense_ships,
            result,
            missile_counts=armament.missile_counts,
            covered_sectors=self.guards.known_sectors,
        )

    def _local_guard_ships(self, center: tuple[int, int, int]) -> list[dict[str, Any]]:
        return [ship for ship in self._guard_ships
                if ship.get("movement") is None and ship_sector(ship) == center
                and self.guards.assignments.get(ship["id"], {}).get("stage") != "outbound"]

    def _run_relocation(
        self, mother: dict[str, Any], ships: list[dict[str, Any]],
        active_actions: list[dict[str, Any]], result: CycleResult,
    ) -> CycleResult:
        fleet_id = require_string(mother.get("fleetId"), "mothership.fleetId")
        reserved = self.depots.reserved_ships(fleet_id)
        depot_busy = bool(reserved)
        if mother.get("movement") is None and self.relocation.state["phase"] != "travelling":
            depot_busy = self.depots.reconcile(mother, ships, result, allow_new=False)
            reserved = self.depots.reserved_ships(fleet_id)
        self.relocation.reconcile(mother, ships, active_actions, reserved, depot_busy, result,
                                  stationary_ships=self._guard_ships)
        if self.relocation.state is not None and self.relocation.state["phase"] == "searching":
            excluded = reserved | {self.relocation.state["scoutId"]}
            self.central_defense.excluded_ship_ids = excluded | self.guards.claimed_ships
            defense_ships = [ship for ship in ships if ship["id"] not in excluded]
            armament = self.armament.reconcile(mother, defense_ships, result)
            return self.formation.reconcile(mother, defense_ships, result,
                                            missile_counts=armament.missile_counts,
                                            covered_sectors=self.guards.known_sectors)
        self.central_defense.clear_context()
        return result

    def run_activity_cycle(self) -> CycleResult:
        """Observe les sentinelles en poste sans relancer la maintenance de flotte."""
        if self.installing:
            return self.run_cycle()
        result = CycleResult()
        if self.depot_defense.destination is not None:
            ships, actions = self._load_fleet_state(require_string(self.guards.fleet_id, "fleet_id"))
            return self._run_depot_defense(
                self._select_mothership(ships, self.guards.fleet_id), ships, actions, result,
                maintenance=False,
            )
        self.guards.reconcile_activity(result)
        if self.depot_defense.start_if_alerted():
            ships, actions = self._load_fleet_state(require_string(self.guards.fleet_id, "fleet_id"))
            return self._run_depot_defense(
                self._select_mothership(ships, self.guards.fleet_id), ships, actions, result,
                maintenance=False,
            )
        if self.central_defense.reconcile(result):
            return result
        return self.formation.reconcile_activity(result)

    def _run_depot_defense(self, mother: dict[str, Any], ships: list[dict[str, Any]],
                          actions: list[dict[str, Any]], result: CycleResult,
                          *, maintenance: bool = True) -> CycleResult:
        self.formation.clear_activity_watch()
        self.depot_defense.reconcile(mother, ships, actions, result)
        if maintenance and self.depot_defense.hold_until is not None:
            self.repairs.reconcile(mother, ships, result)
            armament = self.armament.reconcile(mother, ships, result)
            self.refueling.reconcile(mother, ships, actions, result)
            if not self.central_defense.at_war:
                self.logistics.reconcile(mother, result, fleet_missile_stock=armament.total_missiles,
                                         missile_transfers_active=armament.transfers_active)
        return result

    def _load_fleet_state(
        self, fleet_id: str,
    ) -> tuple[list[dict[str, Any]], list[dict[str, Any]]]:
        fleet = self.api.get_fleet(fleet_id)
        if require_string(fleet.get("id"), "fleet.id") != fleet_id:
            raise ApiContractError(
                "La flotte retournée ne correspond pas à l'identifiant demandé."
            )
        ships_value = fleet.get("ships")
        if not isinstance(ships_value, list):
            raise ApiContractError("fleet.ships doit être une liste.")
        actions_value = fleet.get("activeActions")
        if not isinstance(actions_value, list):
            raise ApiContractError("fleet.activeActions doit être une liste.")
        self.observe_fleet(fleet)
        return [
            require_mapping(ship, f"fleet.ships[{index}]")
            for index, ship in enumerate(ships_value)
        ], [
            require_mapping(action, f"fleet.activeActions[{index}]")
            for index, action in enumerate(actions_value)
        ]

    def observe_fleet(self, fleet):
        """Point d'observation complémentaire pour les stratégies de flotte."""

    @staticmethod
    def _require_count(value: Any, context: str) -> int:
        if isinstance(value, bool) or not isinstance(value, int) or value < 0:
            raise ApiContractError(f"{context} doit être un entier positif ou nul.")
        return value

    @staticmethod
    def _require_non_negative_number(value: Any, context: str) -> float:
        if (
            isinstance(value, bool)
            or not isinstance(value, (int, float))
            or not isfinite(value)
            or value < 0
        ):
            raise ApiContractError(f"{context} doit être un nombre positif ou nul.")
        return float(value)

    @classmethod
    def _inventory_items(cls, inventory: dict[str, Any]) -> list[dict[str, Any]]:
        values = inventory.get("items")
        if not isinstance(values, list):
            raise ApiContractError("inventory.items doit être une liste.")
        return [
            require_mapping(value, f"inventory.items[{index}]")
            for index, value in enumerate(values)
        ]

    @classmethod
    def _inventory_item_count(cls, inventory: dict[str, Any], item_type: str) -> int:
        return sum(
            item.get("type") == item_type
            for item in cls._inventory_items(inventory)
        )

    @classmethod
    def _format_inventory(cls, inventory: dict[str, Any], ship_id: str) -> str:
        capacity = cls._require_non_negative_number(
            inventory.get("capacityEce"), f"inventory {ship_id}.capacityEce"
        )
        used = cls._require_non_negative_number(
            inventory.get("usedEce"), f"inventory {ship_id}.usedEce"
        )
        reserved = cls._require_non_negative_number(
            inventory.get("reservedEce"), f"inventory {ship_id}.reservedEce"
        )

        resources = require_mapping(
            inventory.get("resources"), f"inventory {ship_id}.resources"
        )
        resource_labels = {
            "metals": "métaux",
            "ice": "glace",
            "carbon_compounds": "composés carbonés",
            "deuterium": "deutérium",
        }
        resource_parts = []
        for resource_type, label in resource_labels.items():
            resource = require_mapping(
                resources.get(resource_type),
                f"inventory {ship_id}.resources.{resource_type}",
            )
            amount = cls._require_non_negative_number(
                resource.get("amount"),
                f"inventory {ship_id}.resources.{resource_type}.amount",
            )
            resource_reserved = cls._require_non_negative_number(
                resource.get("reserved"),
                f"inventory {ship_id}.resources.{resource_type}.reserved",
            )
            resource_parts.append(
                f"{label} : {cls._format_number(amount)} ECE "
                f"(dont {cls._format_number(resource_reserved)} réservées)"
            )

        item_totals: dict[str, tuple[int, float]] = {}
        for index, item in enumerate(cls._inventory_items(inventory)):
            item_type = require_string(item.get("type"), f"inventory.items[{index}].type")
            space = cls._require_non_negative_number(
                item.get("containerSpaceEce"),
                f"inventory.items[{index}].containerSpaceEce",
            )
            count, total_space = item_totals.get(item_type, (0, 0.0))
            item_totals[item_type] = (count + 1, total_space + space)

        item_parts = [
            f"{item_type} × {count} ({cls._format_number(total_space)} ECE)"
            for item_type, (count, total_space) in sorted(item_totals.items())
        ]
        items_text = ", ".join(item_parts) if item_parts else "aucun"
        return (
            f"occupation : {cls._format_number(used)} / "
            f"{cls._format_number(capacity)} ECE ; capacité réservée : "
            f"{cls._format_number(reserved)} ECE ; ressources : "
            f"{', '.join(resource_parts)} ; objets : {items_text}"
        )

    @staticmethod
    def _format_number(value: float) -> str:
        return f"{value:.4f}".rstrip("0").rstrip(".")

    @staticmethod
    def _format_position(ship: dict[str, Any], context: str) -> str:
        location = require_mapping(ship.get("location"), f"{context}.location")
        state = require_string(location.get("state"), f"{context}.location.state")
        if state == "in_sector":
            sector = require_mapping(ship.get("sector"), f"{context}.sector")
            return format_coordinates(
                parse_coordinates(sector.get("relative"), f"{context}.sector.relative")
            )
        labels = {
            "transit": "en transit entre deux secteurs",
            "removed": "vaisseau retiré",
            "destroyed": "vaisseau détruit",
        }
        if state not in labels:
            raise ApiContractError(f"{context}.location.state est inconnu : {state}.")
        return labels[state]

    @staticmethod
    def _format_movement(ship: dict[str, Any], context: str) -> str:
        movement = optional_mapping(ship.get("movement"), f"{context}.movement")
        if movement is None:
            return "aucun"
        phase = require_string(movement.get("phase"), f"{context}.movement.phase")
        phase_label = {
            "waiting_to_depart": "en attente du départ",
            "transit": "en transit",
        }.get(phase)
        if phase_label is None:
            raise ApiContractError(
                f"{context}.movement.phase est inconnue : {phase}."
            )
        target = format_coordinates(
            parse_coordinates(movement.get("target"), f"{context}.movement.target")
        )
        arrival_at = require_string(
            movement.get("arrivalAt"), f"{context}.movement.arrivalAt"
        )
        return f"{phase_label} vers {target}, arrivée prévue {arrival_at}"

    def _select_mothership(
        self,
        ships: list[dict[str, Any]],
        fleet_id: str,
    ) -> dict[str, Any]:
        if self.mothership_id is not None:
            mothership = next(
                (ship for ship in ships if ship.get("id") == self.mothership_id),
                None,
            )
            if mothership is None:
                raise ApiContractError("Le vaisseau mère demandé est absent de sa flotte.")
            return mothership

        motherships = [ship for ship in ships if ship.get("type") == "mothership"]
        if not motherships:
            raise ConfigurationError(
                f"La flotte {fleet_id} ne contient aucun vaisseau mère actif."
            )
        if len(motherships) > 1:
            raise ApiContractError("fleet.ships contient plusieurs vaisseaux mères.")
        return motherships[0]

    @staticmethod
    def _validate_mothership(ship: dict[str, Any], expected_id: str) -> None:
        ship_id = require_string(ship.get("id"), "ship.id")
        if ship_id != expected_id:
            raise ApiContractError(
                "Le vaisseau retourné ne correspond pas à l'identifiant demandé."
            )
        if ship.get("type") != "mothership":
            raise ConfigurationError(f"{expected_id} n'est pas un vaisseau mère.")
