"""Fixtures et doublure API partagées par les tests."""

from __future__ import annotations

from scripts.others_control.tests import bootstrap  # noqa: F401

from typing import Any

from others_control.game_api.errors import ApiRequestError
from others_control.strategies.defense_etoile.models import Coordinates


def sector(coordinates: Coordinates) -> dict[str, Any]:
    return {"relative": {"x": coordinates[0], "y": coordinates[1], "z": coordinates[2]}}


def ship(
    ship_id: str,
    coordinates: Coordinates | None,
    *,
    ship_type: str = "standard",
    status: str = "inactive",
    movement: dict[str, Any] | None = None,
    deuterium: float = 20.0,
    auxiliary_count: int = 0,
    deployed_auxiliary_count: int = 0,
    integrity: int | None = None,
) -> dict[str, Any]:
    return {
        "id": ship_id,
        "fleetId": "fleet_test",
        "type": ship_type,
        "status": status,
        "integrity": integrity if integrity is not None else (100 if ship_type == "mothership" else 20),
        "maxIntegrity": 100 if ship_type == "mothership" else 20,
        "location": {"state": "transit" if coordinates is None else "in_sector"},
        "sector": None if coordinates is None else sector(coordinates),
        "movement": movement,
        "auxiliaryCount": auxiliary_count,
        "deployedAuxiliaryCount": deployed_auxiliary_count,
        "deuterium": {"amount": deuterium, "capacity": 100.0},
        "updatedAt": "2026-08-30T10:00:00+00:00",
    }


def movement(target: Coordinates) -> dict[str, Any]:
    return {
        "phase": "transit",
        "target": {"x": target[0], "y": target[1], "z": target[2]},
        "arrivalAt": "2099-01-01T00:00:00+00:00",
    }


def detailed_scan(
    *,
    probes: list[dict[str, Any]] | None = None,
    objects: list[dict[str, Any]] | None = None,
) -> dict[str, Any]:
    return {
        "knowledgeLevel": "detailed",
        "probes": probes or [],
        "objects": objects or [],
    }


def missile_item(item_id: str) -> dict[str, Any]:
    return {"id": item_id, "type": "missile", "containerSpaceEce": 2.0}


def auxiliary(
    auxiliary_id: str,
    *,
    status: str = "inactive",
    location_type: str = "embarked",
    action: dict[str, Any] | None = None,
) -> dict[str, Any]:
    return {
        "id": auxiliary_id,
        "status": status,
        "locationType": location_type,
        "spatialState": "drifting",
        "capacityEce": 2.0,
        "cargo": {
            "deuterium": 0.0,
            "metals": 0.0,
            "ice": 0.0,
            "carbon_compounds": 0.0,
        },
        "action": action,
    }


def observed_manny(
    manny_id: str,
    carrier_id: str,
    spatial_state: str = "landed_on_sector_object",
) -> dict[str, Any]:
    return {
        "id": manny_id,
        "kind": "manny",
        "carrier": {"id": carrier_id, "kind": "probe"},
        "spatialState": spatial_state,
    }


class FakeApi:
    def __init__(
        self,
        ships: list[dict[str, Any]],
        scans: dict[Coordinates, dict[str, Any] | Exception] | None = None,
        autonomous_units: dict[str, list[dict[str, Any]]] | None = None,
        inventories: dict[str, list[dict[str, Any]]] | None = None,
        auxiliaries: dict[str, list[dict[str, Any]]] | None = None,
        resources: dict[str, dict[str, float]] | None = None,
        crafts: dict[str, list[dict[str, Any]]] | None = None,
        move_errors: dict[str, Exception] | None = None,
        active_actions: list[dict[str, Any]] | None = None,
    ) -> None:
        self.ships = ships
        self.scans = scans or {}
        self.known_depots: list[Coordinates] = []
        self.scan_calls: list[Coordinates] = []
        self.moves: list[tuple[str, Coordinates]] = []
        self.autonomous_units = autonomous_units or {}
        self.inventories = inventories or {}
        self.auxiliaries = auxiliaries or {}
        self.resources = resources or {}
        self.resource_reservations: dict[str, dict[str, float]] = {}
        self.repair_starts: list[tuple[str, str, int]] = []
        self.resource_transfers: list[tuple[str, str, str, str, float]] = []
        self.crafts = crafts or {}
        self.move_errors = move_errors or {}
        self.active_actions = list(active_actions or [])
        self.actions: dict[str, dict[str, Any]] = {
            str(action["id"]): action
            for action in self.active_actions
            if action.get("id") is not None
        }
        self.deuterium_transfers: list[tuple[str, str, str, float]] = []
        self.missile_launches: list[tuple[str, str, str]] = []
        self.laser_locks: list[tuple[str, str]] = []
        self.craft_starts: list[tuple[str, str, str]] = []
        self.harvest_starts: list[tuple[str, str, int]] = []
        self.inventory_transfers: list[tuple[str, str, str, tuple[str, ...]]] = []
        self.ship_calls = 0
        self.fleet_calls = 0
        self.autonomous_unit_calls: list[str] = []
        self.inventory_calls: list[str] = []

    def get_ship(self, ship_id: str) -> dict[str, Any]:
        self.ship_calls += 1
        return next(item for item in self.ships if item["id"] == ship_id)

    def get_fleet(self, fleet_id: str) -> dict[str, Any]:
        self.fleet_calls += 1
        return {"id": fleet_id, "ships": self.ships, "activeActions": self.active_actions, "missileEngagements": []}

    def get_action(self, action_id: str) -> dict[str, Any]:
        action = self.actions.get(action_id)
        if action is None:
            raise ApiRequestError(404, "others_action_not_found", "Action not found")
        return action

    def get_known_depots(self, fleet_id: str) -> list[dict[str, Any]]:
        return [{"relativeCoordinates": dict(zip(("x", "y", "z"), point))}
                for point in self.known_depots]

    def scan_sector(self, ship_id: str, coordinates: Coordinates) -> dict[str, Any]:
        self.scan_calls.append(coordinates)
        response = self.scans.get(
            coordinates,
            {
                "knowledgeLevel": "neighbor_scan",
                "estimatedObjects": {"blackHoleProbability": 0.7},
            },
        )
        if isinstance(response, Exception):
            raise response
        return response

    def get_autonomous_units(self, ship_id: str) -> list[dict[str, Any]]:
        self.autonomous_unit_calls.append(ship_id)
        return self.autonomous_units.get(ship_id, [])

    def get_inventory(self, ship_id: str) -> dict[str, Any]:
        self.inventory_calls.append(ship_id)
        amounts = self.resources.get(ship_id, {})
        resources = {
            resource_type: {
                "amount": float(amounts.get(resource_type, 0.0)),
                "reserved": self.resource_reservations.get(ship_id, {}).get(resource_type, 0.0),
            }
            for resource_type in ("metals", "ice", "carbon_compounds", "deuterium")
        }
        items = self.inventories.get(ship_id, [])
        used = sum(resource["amount"] for resource in resources.values()) + sum(
            float(item.get("containerSpaceEce", 0.0)) for item in items
        )
        return {
            "capacityEce": 100000.0,
            "usedEce": used,
            "reservedEce": 0.0,
            "resources": resources,
            "items": items,
        }

    def get_auxiliaries(self, ship_id: str) -> list[dict[str, Any]]:
        return self.auxiliaries.get(ship_id, [])

    def get_crafting_recipes(self) -> list[dict[str, Any]]:
        return [
            {
                "id": "standard_ship",
                "durationSeconds": 604800,
                "ingredients": {
                    "metals": 6000.0,
                    "ice": 1000.0,
                    "carbon_compounds": 2000.0,
                    "deuterium": 100.0,
                },
                "output": {"kind": "standard_ship", "quantity": 1},
            },
            {
                "id": "others_auxiliary",
                "durationSeconds": 3600,
                "ingredients": {
                    "metals": 5.0,
                    "ice": 0.5,
                    "carbon_compounds": 1.0,
                    "deuterium": 0.05,
                },
                "output": {"kind": "others_auxiliary", "quantity": 1},
            },
            {
                "id": "missile",
                "durationSeconds": 1800,
                "ingredients": {
                    "metals": 20.0,
                    "ice": 2.0,
                    "carbon_compounds": 5.0,
                    "deuterium": 1.0,
                },
                "output": {"kind": "missile", "quantity": 1, "containerSpaceEce": 2.0},
            },
        ]

    def get_crafts(self, ship_id: str) -> list[dict[str, Any]]:
        return self.crafts.get(ship_id, [])

    def start_craft(
        self,
        ship_id: str,
        recipe_id: str,
        assistant_auxiliary_id: str,
        operation_key: str,
    ) -> dict[str, Any]:
        self.craft_starts.append((ship_id, recipe_id, assistant_auxiliary_id))
        return {"endsAt": "2099-01-01T00:00:00+00:00"}

    def start_deuterium_transfer(
        self,
        source_ship_id: str,
        target_ship_id: str,
        actor_auxiliary_id: str,
        amount: float,
        operation_key: str,
    ) -> dict[str, Any]:
        self.deuterium_transfers.append((source_ship_id, target_ship_id, actor_auxiliary_id, amount))
        action = {
            "id": f"deuterium-{len(self.deuterium_transfers)}",
            "type": "deuterium_transfer",
            "status": "queued",
            "endsAt": "2099-01-01T00:00:00+00:00",
        }
        self.active_actions.append(action)
        for item in self.auxiliaries.get(source_ship_id, []):
            if item.get("id") == actor_auxiliary_id:
                item["status"] = "busy"
                item["action"] = action
                break
        return action

    def start_repair(
        self, ship_id: str, auxiliary_id: str, integrity_points: int, operation_key: str,
    ) -> dict[str, Any]:
        self.repair_starts.append((ship_id, auxiliary_id, integrity_points))
        self.resources.setdefault(ship_id, {})["metals"] = round(
            self.resources.get(ship_id, {}).get("metals", 0) - integrity_points * 0.01, 4,
        )
        action = {"id": f"repair-{len(self.repair_starts)}", "type": "auxiliary_repair",
                  "status": "queued", "endsAt": "2099-01-01T00:00:00+00:00"}
        actor = next(aux for aux in self.auxiliaries[ship_id] if aux["id"] == auxiliary_id)
        actor.update(status="busy", action=action)
        self.active_actions.append(action)
        self.actions[action["id"]] = action
        return action

    def start_inventory_resource_transfer(
        self, source_ship_id: str, target_ship_id: str, actor_auxiliary_id: str,
        resource_type: str, amount: float, operation_key: str,
    ) -> dict[str, Any]:
        self.resource_transfers.append((source_ship_id, target_ship_id, actor_auxiliary_id, resource_type, amount))
        reservations = self.resource_reservations.setdefault(source_ship_id, {})
        reservations[resource_type] = reservations.get(resource_type, 0) + amount
        action = {"id": f"resource-{len(self.resource_transfers)}", "type": "inventory_transfer",
                  "status": "queued", "endsAt": "2099-01-01T00:00:00+00:00"}
        actor = next(aux for aux in self.auxiliaries[source_ship_id] if aux["id"] == actor_auxiliary_id)
        actor.update(status="busy", action=action)
        self.active_actions.append(action)
        self.actions[action["id"]] = action
        return action

    def start_inventory_item_transfer(
        self,
        source_ship_id: str,
        target_ship_id: str,
        actor_auxiliary_id: str,
        item_ids: list[str],
        operation_key: str,
    ) -> dict[str, Any]:
        self.inventory_transfers.append(
            (source_ship_id, target_ship_id, actor_auxiliary_id, tuple(item_ids))
        )
        selected = set(item_ids)
        self.inventories[source_ship_id] = [
            item
            for item in self.inventories.get(source_ship_id, [])
            if item.get("id") not in selected
        ]
        action = {
            "id": f"transfer-{len(self.inventory_transfers)}",
            "type": "inventory_transfer",
            "status": "queued",
            "endsAt": "2099-01-01T00:00:00+00:00",
        }
        for item in self.auxiliaries.get(source_ship_id, []):
            if item.get("id") == actor_auxiliary_id:
                item["status"] = "busy"
                item["action"] = action
                break
        return action

    def start_harvest(
        self,
        ship_id: str,
        target_object_id: str,
        auxiliary_count: int,
        operation_key: str,
    ) -> dict[str, Any]:
        self.harvest_starts.append((ship_id, target_object_id, auxiliary_count))
        return {"endsAt": "2099-01-01T00:00:00+00:00"}

    def launch_missile(
        self,
        ship_id: str,
        missile_item_id: str,
        target_id: str,
        event_key: str,
    ) -> dict[str, Any]:
        self.missile_launches.append((ship_id, missile_item_id, target_id))
        self.inventories[ship_id] = [
            item
            for item in self.inventories.get(ship_id, [])
            if item.get("id") != missile_item_id
        ]
        action = {
            "id": f"missile-action-{len(self.missile_launches)}",
            "status": "queued",
            "endsAt": "2099-01-01T00:00:00+00:00",
        }
        self.actions[action["id"]] = action
        return action

    def start_laser(
        self,
        ship_id: str,
        target_id: str,
        event_key: str,
    ) -> dict[str, Any]:
        self.laser_locks.append((ship_id, target_id))
        action = {
            "id": f"laser-action-{len(self.laser_locks)}",
            "status": "queued",
            "endsAt": None,
        }
        self.actions[action["id"]] = action
        return action

    def move_ship(self, item: dict[str, Any], target: Coordinates) -> dict[str, Any]:
        error = self.move_errors.get(item["id"])
        if error is not None:
            raise error
        self.moves.append((item["id"], target))
        return {"endsAt": "2099-01-01T00:00:00+00:00"}
