"""Adaptateur HTTP de l'API Others."""

from __future__ import annotations

import hashlib
import json
import time
from math import isfinite
from typing import Any, Callable
from urllib.error import HTTPError, URLError
from urllib.parse import quote, urlencode
from urllib.request import Request, urlopen

from others_control.game_api.contracts import parse_json_object, parse_retry_after, require_mapping, require_string
from others_control.game_api.errors import ApiContractError, ApiRequestError, FleetGone
from others_control.game_api.identifiers import command_idempotency_key
from others_control.game_api.models import Coordinates
from others_control.game_api.ports import ApiObserver
from others_control.observability.labels import RESOURCE_LABELS


class HttpOthersApi:
    def __init__(self, base_url: str, api_token: str, timeout_seconds: float,
        *, request_interval_seconds: float = 1.0,
        logger: Callable[[str], None] = print,
        observer: ApiObserver | None = None,
        limiter=None, command_journal=None, wait: Callable[[float], None] | None = None,
    ) -> None:
        if not isfinite(request_interval_seconds) or request_interval_seconds <= 0:
            raise ValueError("L’intervalle HTTP doit être fini et strictement positif.")
        self.log = logger
        self.limiter = limiter
        self.command_journal = command_journal
        self.wait = wait or time.sleep
        self.observer = observer
        self.request_interval_seconds = request_interval_seconds
        self._next_request_at = 0.0
        self.base_url = base_url.rstrip("/")
        self.api_token = api_token
        self.timeout_seconds = timeout_seconds

    def read_json(self, path: str) -> dict[str, Any]:
        """Lecture de diagnostic, avec les mêmes délais et reprises que les stratégies."""
        if not path.startswith("/api/others") or path.split("?", 1)[0].split("/")[2] != "others":
            raise ValueError("La lecture doit cibler une route de l'API Others.")
        return self._request("GET", path)

    def get_ship(self, ship_id: str) -> dict[str, Any]:
        body = self._request("GET", f"/api/others/ships/{quote(ship_id, safe='')}")
        ship = require_mapping(body.get("ship"), "ship")
        if self.observer is not None:
            self.observer.ship(ship)
        return ship

    def withdraw_fleet(self, fleet_id: str, key: str) -> dict[str, Any]:
        result = self._request("DELETE", f"/api/others/fleets/{quote(fleet_id, safe='')}", idempotency_key=key)
        if result.get("fleetId") != fleet_id or result.get("status") != "withdrawing":
            raise ApiContractError("Retrait non confirmé.")
        return result

    def get_fleet(self, fleet_id: str) -> dict[str, Any]:
        try:
            body = self._request("GET", f"/api/others/fleets/{quote(fleet_id, safe='')}")
            fleet = require_mapping(body.get("fleet"), "fleet")
        except ApiRequestError as error:
            if error.status == 404 and error.code == "others_fleet_gone":
                raise FleetGone() from None
            raise
        except ApiContractError as error:
            raise ConnectionError("Lecture de flotte illisible") from error
        if self.observer is not None:
            self.observer.fleet(fleet)
        return fleet

    def get_action(self, action_id: str) -> dict[str, Any]:
        body = self._request("GET", f"/api/others/actions/{quote(action_id, safe='')}")
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.action(action)
        return action

    def get_known_depots(self, fleet_id: str) -> list[dict[str, Any]]:
        body = self._request("GET", f"/api/others/fleets/{quote(fleet_id, safe='')}/known-depots")
        values = body.get("knownDepots")
        if not isinstance(values, list):
            raise ApiContractError("knownDepots doit être une liste.")
        return [require_mapping(value, "knownDepots[]") for value in values]

    def get_depot_inventory(self, depot_id: str) -> dict[str, Any]:
        return self._request("GET", f"/api/others/germination-depots/{quote(depot_id, safe='')}/inventory?limit=1")

    def start_depot_deposit(self, ship_id: str, auxiliary_id: str, depot_id: str,
                            resources: dict[str, float], operation_key: str) -> dict[str, Any]:
        body = self._request(
            "POST", f"/api/others/ships/{quote(ship_id, safe='')}/auxiliaries/{quote(auxiliary_id, safe='')}/depot-deposits",
            payload={"depotId": depot_id, "resources": resources, "itemIds": []},
            idempotency_key=command_idempotency_key("defense-depot-deposit", ship_id, auxiliary_id, operation_key),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "LOGISTIQUE", f"Déchargement engagé de {ship_id} vers le dépôt {depot_id}, auxiliaire {auxiliary_id} : {self._resources(resources)}.")
        return action

    def scan_sector(self, ship_id: str, coordinates: Coordinates) -> dict[str, Any]:
        query = urlencode(
            {"shipId": ship_id, "x": coordinates[0], "y": coordinates[1], "z": coordinates[2]}
        )
        body = self._request("GET", f"/api/others/sector?{query}")
        sector = require_mapping(body.get("sector"), "sector")
        if self.observer is not None:
            self.observer.scan(ship_id, coordinates, sector)
        return sector

    def get_autonomous_units(self, ship_id: str) -> list[dict[str, Any]]:
        units: list[dict[str, Any]] = []
        cursor: str | None = None
        while True:
            query: dict[str, int | str] = {"limit": 500}
            if cursor is not None:
                query["cursor"] = cursor
            body = self._request(
                "GET",
                f"/api/others/ships/{quote(ship_id, safe='')}"
                f"/sector/autonomous-units?{urlencode(query)}",
            )
            page = body.get("autonomousUnits")
            if not isinstance(page, list):
                raise ApiContractError("autonomousUnits doit être une liste.")
            units.extend(require_mapping(unit, "autonomousUnits[]") for unit in page)
            next_cursor = body.get("nextCursor")
            if next_cursor is None:
                return units
            cursor = require_string(next_cursor, "nextCursor")

    def get_inventory(self, ship_id: str) -> dict[str, Any]:
        body = self._request("GET", f"/api/others/ships/{quote(ship_id, safe='')}/inventory")
        return require_mapping(body.get("inventory"), "inventory")

    def get_auxiliaries(self, ship_id: str) -> list[dict[str, Any]]:
        auxiliaries: list[dict[str, Any]] = []
        cursor: str | None = None
        while True:
            query: dict[str, int | str] = {"limit": 500}
            if cursor is not None:
                query["cursor"] = cursor
            body = self._request(
                "GET",
                f"/api/others/ships/{quote(ship_id, safe='')}/auxiliaries?{urlencode(query)}",
            )
            page = body.get("auxiliaries")
            if not isinstance(page, list):
                raise ApiContractError("auxiliaries doit être une liste.")
            auxiliaries.extend(require_mapping(item, "auxiliaries[]") for item in page)
            next_cursor = body.get("nextCursor")
            if next_cursor is None:
                if self.observer is not None:
                    for auxiliary in auxiliaries:
                        if isinstance(auxiliary.get("action"), dict):
                            self.observer.action(auxiliary["action"])
                return auxiliaries
            cursor = require_string(next_cursor, "nextCursor")

    def get_crafting_recipes(self) -> list[dict[str, Any]]:
        body = self._request("GET", "/api/others/crafting/recipes")
        recipes = body.get("recipes")
        if not isinstance(recipes, list):
            raise ApiContractError("recipes doit être une liste.")
        return [require_mapping(recipe, "recipes[]") for recipe in recipes]

    def get_crafts(self, ship_id: str) -> list[dict[str, Any]]:
        body = self._request(
            "GET",
            f"/api/others/ships/{quote(ship_id, safe='')}/crafts",
        )
        crafts = body.get("crafts")
        if not isinstance(crafts, list):
            raise ApiContractError("crafts doit être une liste.")
        values = [require_mapping(craft, "crafts[]") for craft in crafts]
        if self.observer is not None:
            self.observer.crafts(ship_id, values)
        return values

    def start_germination_depot(
        self,
        mothership_id: str,
        auxiliary_id: str,
        operation_key: str,
    ) -> dict[str, Any]:
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(mothership_id, safe='')}"
            f"/auxiliaries/{quote(auxiliary_id, safe='')}/build-germination-depot",
            payload={},
            idempotency_key=command_idempotency_key(
                "build-germination-depot",
                mothership_id,
                auxiliary_id,
                operation_key,
            ),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "DÉPÔT", f"Construction d’un dépôt de germination engagée par {mothership_id}, auxiliaire {auxiliary_id}.")
        return action

    def start_deuterium_transfer(
        self,
        source_ship_id: str,
        target_ship_id: str,
        actor_auxiliary_id: str,
        amount: float,
        operation_key: str,
    ) -> dict[str, Any]:
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(source_ship_id, safe='')}"
            f"/auxiliaries/{quote(actor_auxiliary_id, safe='')}/transfer-deuterium",
            payload={"targetShipId": target_ship_id, "amount": amount},
            idempotency_key=command_idempotency_key(
                "defense-deuterium-transfer", source_ship_id, target_ship_id,
                actor_auxiliary_id, str(amount), operation_key,
            ),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "RAVITAILLEMENT", f"Ravitaillement engagé : {source_ship_id} → {target_ship_id}, {amount:g} points de deutérium, auxiliaire {actor_auxiliary_id}.")
        return action

    def start_repair(
        self, ship_id: str, auxiliary_id: str, integrity_points: int, operation_key: str,
    ) -> dict[str, Any]:
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(ship_id, safe='')}/auxiliaries/{quote(auxiliary_id, safe='')}/repair",
            payload={"integrityPercent": integrity_points},
            idempotency_key=command_idempotency_key(
                "defense-repair", ship_id, auxiliary_id, str(integrity_points), operation_key,
            ),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "RÉPARATION", f"Réparation engagée de {ship_id} : {integrity_points} points, auxiliaire {auxiliary_id}.")
        return action

    def start_inventory_resource_transfer(
        self, source_ship_id: str, target_ship_id: str, actor_auxiliary_id: str,
        resource_type: str, amount: float, operation_key: str,
    ) -> dict[str, Any]:
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(source_ship_id, safe='')}/inventory-transfers",
            payload={"actorAuxiliaryId": actor_auxiliary_id, "targetShipId": target_ship_id,
                     "kind": "resource", "resourceType": resource_type, "amount": amount},
            idempotency_key=command_idempotency_key(
                "defense-resource-transfer", source_ship_id, target_ship_id,
                actor_auxiliary_id, resource_type, str(amount), operation_key,
            ),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "LOGISTIQUE", f"Chargement/transfert engagé : {source_ship_id} → {target_ship_id}, {amount:g} ECE de {RESOURCE_LABELS[resource_type]}, auxiliaire {actor_auxiliary_id}.")
        return action

    def start_inventory_item_transfer(
        self,
        source_ship_id: str,
        target_ship_id: str,
        actor_auxiliary_id: str,
        item_ids: list[str],
        operation_key: str,
    ) -> dict[str, Any]:
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(source_ship_id, safe='')}/inventory-transfers",
            payload={
                "actorAuxiliaryId": actor_auxiliary_id,
                "targetShipId": target_ship_id,
                "kind": "item",
                "itemIds": item_ids,
            },
            idempotency_key=command_idempotency_key(
                "defense-inventory-transfer",
                source_ship_id,
                target_ship_id,
                actor_auxiliary_id,
                *item_ids,
                operation_key,
            ),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "RAVITAILLEMENT", f"Transfert engagé : {source_ship_id} → {target_ship_id}, {len(item_ids)} missile(s) ({', '.join(item_ids)}), auxiliaire {actor_auxiliary_id}.")
        return action

    def start_craft(
        self,
        ship_id: str,
        recipe_id: str,
        assistant_auxiliary_id: str,
        operation_key: str,
    ) -> dict[str, Any]:
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(ship_id, safe='')}/crafts",
            payload={
                "recipeId": recipe_id,
                "assistantAuxiliaryId": assistant_auxiliary_id,
            },
            idempotency_key=command_idempotency_key(
                "defense-craft",
                ship_id,
                recipe_id,
                assistant_auxiliary_id,
                operation_key,
            ),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "PRODUCTION", f"Fabrication de {recipe_id} lancée à bord de {ship_id}, auxiliaire {assistant_auxiliary_id}.")
            self.observer.crafts(ship_id, [body.get("craft")])
        return action

    def recall_auxiliary(self, ship_id: str, auxiliary_id: str, operation_key: str) -> dict[str, Any]:
        body = self._request(
            "POST", f"/api/others/ships/{quote(ship_id, safe='')}/auxiliaries/{quote(auxiliary_id, safe='')}/recall",
            payload={}, idempotency_key=command_idempotency_key("installation-recall", ship_id, auxiliary_id, operation_key),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "LOGISTIQUE", f"Rappel de l'auxiliaire {auxiliary_id} vers {ship_id}.")
        return action

    def cancel_harvest(self, ship_id: str, operation_key: str) -> dict[str, Any]:
        body = self._request(
            "DELETE", f"/api/others/ships/{quote(ship_id, safe='')}/harvest",
            idempotency_key=command_idempotency_key("installation-cancel-harvest", ship_id, operation_key),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "MOISSON", f"Interruption de moisson demandée pour {ship_id} ; rappel en cours.")
        return action

    def start_harvest(
        self,
        ship_id: str,
        target_object_id: str,
        auxiliary_count: int,
        operation_key: str,
    ) -> dict[str, Any]:
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(ship_id, safe='')}/harvest",
            payload={
                "targetObjectId": target_object_id,
                "auxiliaryCount": auxiliary_count,
            },
            idempotency_key=command_idempotency_key(
                "defense-harvest",
                ship_id,
                target_object_id,
                str(auxiliary_count),
                operation_key,
            ),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "MOISSON", f"Moisson lancée par {ship_id} sur {target_object_id} avec {auxiliary_count} auxiliaire(s).")
        return action

    def launch_missile(
        self,
        ship_id: str,
        missile_item_id: str,
        target_id: str,
        event_key: str,
    ) -> dict[str, Any]:
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(ship_id, safe='')}/missiles",
            payload={"missileItemId": missile_item_id, "targetId": target_id},
            idempotency_key=command_idempotency_key(
                "defense-missile", ship_id, missile_item_id, target_id, event_key
            ),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "COMBAT", f"Missile {missile_item_id} lancé par {ship_id} vers {target_id}.")
        return action

    def start_laser(
        self,
        ship_id: str,
        target_id: str,
        event_key: str,
    ) -> dict[str, Any]:
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(ship_id, safe='')}/weapons/laser",
            payload={"targetId": target_id},
            idempotency_key=command_idempotency_key(
                "defense-laser", ship_id, target_id, event_key
            ),
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "COMBAT", f"Engagement laser de {ship_id} sur {target_id}.")
        return action

    def move_ship(self, ship: dict[str, Any], target: Coordinates) -> dict[str, Any]:
        return self._move_ship(ship, target, leave_behind=False)

    def retreat_ship(self, ship: dict[str, Any], target: Coordinates) -> dict[str, Any]:
        return self._move_ship(ship, target, leave_behind=True)

    def _move_ship(self, ship, target, *, leave_behind):
        ship_id = require_string(ship.get("id"), "ship.id")
        updated_at = require_string(ship.get("updatedAt"), f"ship {ship_id}.updatedAt")
        fingerprint = hashlib.sha256(
            f"{ship_id}|{updated_at}|{target[0]}:{target[1]}:{target[2]}".encode()
        ).hexdigest()
        key = f'attack-retreat-{fingerprint}' if leave_behind else f'defense-etoile-{fingerprint}'
        body = self._request(
            "POST",
            f"/api/others/ships/{quote(ship_id, safe='')}/move",
            payload={
                "target": {"x": target[0], "y": target[1], "z": target[2]},
                "leaveAuxiliariesBehind": leave_behind,
            },
            idempotency_key=key,
        )
        action = require_mapping(body.get("action"), "action")
        if self.observer is not None:
            self.observer.accepted(action, "DÉPLACEMENT", f"Départ programmé de {ship_id} vers le secteur relatif {target}.", movement=(ship_id, target))
        return action

    @staticmethod
    def _resources(resources: dict[str, float]) -> str:
        return ", ".join(f"{amount:g} ECE de {RESOURCE_LABELS[name]}" for name, amount in resources.items())

    def get_unread_alerts(self) -> list[dict[str, Any]]:
        body = self._request("GET", "/api/others/alerts?status=unread")
        values = body.get("alerts")
        if not isinstance(values, list):
            raise ApiContractError("alerts doit être une liste.")
        return [require_mapping(value, "alerts[]") for value in values]

    def mark_alerts_read(self, alert_ids: list[str]) -> list[dict[str, Any]]:
        body = self._request("POST", "/api/others/alerts/mark-read", payload={"alertIds": alert_ids})
        values = body.get("alerts")
        if not isinstance(values, list):
            raise ApiContractError("alerts doit être une liste.")
        return [require_mapping(value, "alerts[]") for value in values]

    def _request(
        self,
        method: str,
        path: str,
        *,
        payload: dict[str, Any] | None = None,
        idempotency_key: str | None = None,
    ) -> dict[str, Any]:
        headers = {
            "Accept": "application/json",
            "Authorization": f"Bearer {self.api_token}",
            "User-Agent": "von-neumann-others-control/0.6.0",
        }
        data = None
        if payload is not None:
            headers["Content-Type"] = "application/json"
            data = json.dumps(payload, separators=(",", ":")).encode()
        if idempotency_key is not None:
            headers["Idempotency-Key"] = idempotency_key

        request = Request(f"{self.base_url}{path}", data=data, headers=headers, method=method)
        retry_delay = 5.0
        while True:
            if self.limiter is not None:
                self.limiter.acquire()
            else:
                delay = self._next_request_at - time.monotonic()
                if delay > 0:
                    self.wait(delay)
                self._next_request_at = time.monotonic() + self.request_interval_seconds
            journaled = self.command_journal is not None and method != "GET" and path != "/api/others/alerts/mark-read"
            if journaled:
                cached = self.command_journal.prepare(method, path, payload, idempotency_key)
                if cached is not None:
                    return cached
            try:
                result = self._send_request(request)
                if journaled:
                    self.command_journal.finish(idempotency_key, result)
                return result
            except ApiRequestError as error:
                if journaled and error.status < 500:
                    self.command_journal.finish(idempotency_key, rejected=True)
                if error.status != 429:
                    raise
                delay = error.retry_after_seconds
                if delay is None or not isfinite(delay) or delay <= 0:
                    delay = retry_delay
                self.log(
                    f"Limite API atteinte (HTTP 429). Même requête rejouée "
                    f"dans {delay:.0f} s ; cycle conservé."
                )
                if self.limiter is not None:
                    self.limiter.pause(delay)
                self.wait(delay)
                retry_delay = min(300.0, retry_delay * 2)

    def _send_request(self, request: Request) -> dict[str, Any]:
        try:
            with urlopen(request, timeout=self.timeout_seconds) as response:
                if self.limiter is not None:
                    self.limiter.observe(response.headers)
                raw_body = response.read()
        except HTTPError as error:
            if self.limiter is not None:
                self.limiter.observe(error.headers)
            raw_body = error.read()
            try:
                parsed = parse_json_object(raw_body, allow_empty=True)
            except ApiContractError:
                parsed = {}
            api_error = parsed.get("error") if isinstance(parsed, dict) else None
            error_data = api_error if isinstance(api_error, dict) else {}
            retry_after = parse_retry_after(error.headers.get("Retry-After"))
            details = error_data.get("details")
            if retry_after is None and isinstance(details, dict):
                value = details.get("retryAfterSeconds")
                if isinstance(value, (int, float)) and not isinstance(value, bool):
                    retry_after = max(0.0, float(value))
            raise ApiRequestError(
                error.code,
                str(error_data.get("code", "http_error")),
                str(error_data.get("message", error.reason)),
                details=details if isinstance(details, dict) else None,
                retry_after_seconds=retry_after,
            ) from error
        except (URLError, TimeoutError) as error:
            reason = getattr(error, "reason", error)
            raise ConnectionError(f"Connexion à l'API impossible : {reason}") from error

        return parse_json_object(raw_body)
