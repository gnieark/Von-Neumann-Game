"""Ports du jeu et de ses observations, indépendants des stratégies."""

from __future__ import annotations

from typing import Any, Protocol

from others_control.game_api.models import Coordinates


class ApiObserver(Protocol):
    """Observateur injecté ; aucune dépendance au journal concret."""

    def ship(self, ship: dict[str, Any]) -> None: ...
    def fleet(self, fleet: dict[str, Any]) -> None: ...
    def action(self, action: dict[str, Any]) -> None: ...
    def crafts(self, ship_id: str, crafts: list[dict[str, Any]]) -> None: ...
    def scan(self, ship_id: str, coordinates: Coordinates, sector: dict[str, Any]) -> None: ...
    def accepted(self, action: dict[str, Any], category: str, message: str,
                 *, movement: tuple[str, Coordinates] | None = None) -> None: ...


class OthersApi(Protocol):
    def retreat_ship(self, ship: dict[str, Any], target: Coordinates) -> dict[str, Any]: ...

    def recall_auxiliary(self, ship_id: str, auxiliary_id: str, operation_key: str) -> dict[str, Any]: ...

    def cancel_harvest(self, ship_id: str, operation_key: str) -> dict[str, Any]: ...

    def get_unread_alerts(self) -> list[dict[str, Any]]: ...

    def mark_alerts_read(self, alert_ids: list[str]) -> list[dict[str, Any]]: ...

    def get_ship(self, ship_id: str) -> dict[str, Any]: ...

    def withdraw_fleet(self, fleet_id: str, key: str) -> dict[str, Any]: ...

    def get_fleet(self, fleet_id: str) -> dict[str, Any]: ...

    def get_action(self, action_id: str) -> dict[str, Any]: ...

    def get_known_depots(self, fleet_id: str) -> list[dict[str, Any]]: ...

    def get_depot_inventory(self, depot_id: str) -> dict[str, Any]: ...

    def start_germination_depot(self, mothership_id: str, auxiliary_id: str, operation_key: str) -> dict[str, Any]: ...

    def start_depot_deposit(self, ship_id: str, auxiliary_id: str, depot_id: str,
                            resources: dict[str, float], operation_key: str) -> dict[str, Any]: ...

    def scan_sector(self, ship_id: str, coordinates: Coordinates) -> dict[str, Any]: ...

    def get_autonomous_units(self, ship_id: str) -> list[dict[str, Any]]: ...

    def get_inventory(self, ship_id: str) -> dict[str, Any]: ...

    def get_auxiliaries(self, ship_id: str) -> list[dict[str, Any]]: ...

    def get_crafting_recipes(self) -> list[dict[str, Any]]: ...

    def get_crafts(self, ship_id: str) -> list[dict[str, Any]]: ...

    def start_repair(
        self, ship_id: str, auxiliary_id: str, integrity_points: int, operation_key: str,
    ) -> dict[str, Any]: ...

    def start_inventory_resource_transfer(
        self, source_ship_id: str, target_ship_id: str, actor_auxiliary_id: str,
        resource_type: str, amount: float, operation_key: str,
    ) -> dict[str, Any]: ...

    def start_deuterium_transfer(
        self,
        source_ship_id: str,
        target_ship_id: str,
        actor_auxiliary_id: str,
        amount: float,
        operation_key: str,
    ) -> dict[str, Any]: ...

    def start_inventory_item_transfer(
        self,
        source_ship_id: str,
        target_ship_id: str,
        actor_auxiliary_id: str,
        item_ids: list[str],
        operation_key: str,
    ) -> dict[str, Any]: ...

    def start_craft(
        self,
        ship_id: str,
        recipe_id: str,
        assistant_auxiliary_id: str,
        operation_key: str,
    ) -> dict[str, Any]: ...

    def start_harvest(
        self,
        ship_id: str,
        target_object_id: str,
        auxiliary_count: int,
        operation_key: str,
    ) -> dict[str, Any]: ...

    def launch_missile(
        self,
        ship_id: str,
        missile_item_id: str,
        target_id: str,
        event_key: str,
    ) -> dict[str, Any]: ...

    def start_laser(
        self,
        ship_id: str,
        target_id: str,
        event_key: str,
    ) -> dict[str, Any]: ...

    def move_ship(
        self,
        ship: dict[str, Any],
        target: Coordinates,
    ) -> dict[str, Any]: ...
