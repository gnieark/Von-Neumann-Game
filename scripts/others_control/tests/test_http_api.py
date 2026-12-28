from __future__ import annotations

from scripts.others_control.tests import bootstrap  # noqa: F401

import json
from io import BytesIO
from urllib.error import HTTPError
import unittest
from unittest.mock import Mock, patch

from others_control.game_api.http_api import HttpOthersApi
from others_control.game_api.errors import ApiRequestError


class FakeResponse:
    def __init__(self, body: dict[str, object]) -> None:
        self.body = json.dumps(body).encode()

    def __enter__(self) -> FakeResponse:
        return self

    def __exit__(self, *args: object) -> None:
        return None

    def read(self) -> bytes:
        return self.body


class HttpApiTests(unittest.TestCase):
    @patch("others_control.game_api.http_api.urlopen")
    def test_only_owned_fleet_disappearance_ends_management(self, send):
        from others_control.game_api.errors import FleetGone
        api = HttpOthersApi("http://localhost","token",10)
        for body, expected in [(b"<html>404",ApiRequestError), (b'{"error":{"code":"others_fleet_not_found"}}',ApiRequestError),
                               (b'{"error":{"code":"others_fleet_gone"}}',FleetGone)]:
            send.side_effect = HTTPError("http://localhost",404,"missing",{},BytesIO(body))
            with self.assertRaises(expected):
                api.get_fleet("fleet_a")
        send.side_effect = None
        send.return_value = FakeResponse({"status":"withdrawing","fleetId":"fleet_a"})
        api.withdraw_fleet("fleet_a","withdraw-123")
        req = send.call_args.args[0]
        self.assertEqual("DELETE",req.method)
        self.assertIsNone(req.data)
        self.assertEqual("withdraw-123",req.get_header("Idempotency-key"))

    @patch("others_control.game_api.http_api.urlopen")
    def test_recall_and_harvest_delete_use_canonical_routes_and_stable_keys(self, send: Mock) -> None:
        send.return_value = FakeResponse({'action': {'id': 'action'}})
        api = HttpOthersApi('http://localhost', 'token', 10)
        api.recall_auxiliary('ship/a', 'aux/b', 'directive')
        recall = send.call_args.args[0]
        self.assertEqual('POST', recall.method)
        self.assertTrue(recall.full_url.endswith('/ships/ship%2Fa/auxiliaries/aux%2Fb/recall'))
        self.assertEqual({}, json.loads(recall.data))
        api.recall_auxiliary('ship/a', 'aux/b', 'directive')
        self.assertEqual(recall.get_header('Idempotency-key'), send.call_args.args[0].get_header('Idempotency-key'))
        api.cancel_harvest('ship/a', 'harvest-action')
        cancel = send.call_args.args[0]
        self.assertEqual('DELETE', cancel.method)
        self.assertTrue(cancel.full_url.endswith('/ships/ship%2Fa/harvest'))
        self.assertIsNone(cancel.data)
        api.cancel_harvest('ship/a', 'harvest-action')
        self.assertEqual(cancel.get_header('Idempotency-key'), send.call_args.args[0].get_header('Idempotency-key'))
        api.cancel_harvest('ship/a', 'another-action')
        self.assertNotEqual(cancel.get_header('Idempotency-key'), send.call_args.args[0].get_header('Idempotency-key'))

    @patch("others_control.game_api.http_api.urlopen")
    def test_known_depots_and_inventory_use_canonical_read_routes(self, send: Mock) -> None:
        entries = [{"relativeCoordinates": {"x": 2, "y": 0, "z": 0}}]
        send.side_effect = [FakeResponse({"knownDepots": entries}), FakeResponse({"items": []})]
        api = HttpOthersApi("http://localhost", "token", 10)
        self.assertEqual(entries, api.get_known_depots("fleet/a"))
        self.assertEqual({"items": []}, api.get_depot_inventory("depot/a"))
        self.assertEqual("http://localhost/api/others/fleets/fleet%2Fa/known-depots", send.call_args_list[0].args[0].full_url)
        self.assertEqual("http://localhost/api/others/germination-depots/depot%2Fa/inventory?limit=1", send.call_args_list[1].args[0].full_url)

    @patch("others_control.game_api.http_api.urlopen")
    def test_retreat_uses_normal_movement_with_explicit_leave_behind_and_distinct_key(self, send: Mock) -> None:
        send.return_value = FakeResponse({'action':{'id':'move'}})
        api = HttpOthersApi('http://localhost','token',10)
        ship = {'id':'ship/a','updatedAt':'2026-12-15T00:00:00Z'}
        api.retreat_ship(ship,(10,0,0))
        request = send.call_args.args[0]
        self.assertEqual({'target':{'x':10,'y':0,'z':0},'leaveAuxiliariesBehind':True},json.loads(request.data))
        retreat_key = request.get_header('Idempotency-key')
        api.retreat_ship(ship,(10,0,0))
        self.assertEqual(retreat_key,send.call_args.args[0].get_header('Idempotency-key'))
        api.move_ship(ship,(10,0,0))
        self.assertNotEqual(retreat_key,send.call_args.args[0].get_header('Idempotency-key'))

    @patch("others_control.game_api.http_api.urlopen")
    def test_depot_deposit_preserves_payload_and_key_on_retry(self, send: Mock) -> None:
        send.side_effect = [self.rate_limit("1"), FakeResponse({"action": {"id": "deposit"}})]
        api = HttpOthersApi("http://localhost", "token", 10, logger=lambda _: None)
        self.assertEqual({"id": "deposit"}, api.start_depot_deposit("ship/a", "aux/b", "depot", {"metals": 1.2345, "deuterium": .5}, "job"))
        first, retry = [call.args[0] for call in send.call_args_list]
        self.assertIs(first, retry)
        self.assertEqual("http://localhost/api/others/ships/ship%2Fa/auxiliaries/aux%2Fb/depot-deposits", first.full_url)
        self.assertEqual({"depotId": "depot", "resources": {"metals": 1.2345, "deuterium": .5}, "itemIds": []}, json.loads(first.data))
        self.assertIsNotNone(first.get_header("Idempotency-key"))

    @patch("others_control.game_api.http_api.urlopen")
    def test_repair_uses_canonical_route_payload_and_stable_retry_key(self, send: Mock) -> None:
        send.side_effect = [self.rate_limit(), FakeResponse({"action": {"id": "repair"}})]
        api = HttpOthersApi("http://localhost", "token", 10, logger=lambda _: None)
        self.assertEqual({"id": "repair"}, api.start_repair("ship/a", "aux/b", 3, "cycle"))
        first, retry = [call.args[0] for call in send.call_args_list]
        self.assertIs(first, retry)
        self.assertEqual("http://localhost/api/others/ships/ship%2Fa/auxiliaries/aux%2Fb/repair", first.full_url)
        self.assertEqual({"integrityPercent": 3}, json.loads(first.data))
        self.assertIsNotNone(first.get_header("Idempotency-key"))

    @patch("others_control.game_api.http_api.urlopen")
    def test_resource_transfer_sends_metals_to_the_target_inventory(self, send: Mock) -> None:
        send.return_value = FakeResponse({"action": {"id": "supply"}})
        api = HttpOthersApi("http://localhost", "token", 10)
        action = api.start_inventory_resource_transfer("mother/a", "guard", "aux", "metals", .03, "wave")
        self.assertEqual({"id": "supply"}, action)
        request = send.call_args.args[0]
        self.assertEqual("http://localhost/api/others/ships/mother%2Fa/inventory-transfers", request.full_url)
        self.assertEqual({"actorAuxiliaryId": "aux", "targetShipId": "guard", "kind": "resource",
                          "resourceType": "metals", "amount": .03}, json.loads(request.data))
        first_key = request.get_header("Idempotency-key")
        api.start_inventory_resource_transfer("mother/a", "guard", "aux", "metals", .03, "wave")
        self.assertEqual(first_key, send.call_args.args[0].get_header("Idempotency-key"))
        api.start_inventory_resource_transfer("mother/a", "guard", "aux", "metals", .03, "next-wave")
        self.assertNotEqual(first_key, send.call_args.args[0].get_header("Idempotency-key"))

    def setUp(self) -> None:
        clock = [100.0]
        def advance(delay: float) -> None:
            clock[0] += delay
        self.sleep = self.enterContext(patch(
            "others_control.game_api.http_api.time.sleep",
            side_effect=advance,
        ))
        self.enterContext(patch(
            "others_control.game_api.http_api.time.monotonic",
            side_effect=lambda: clock[0],
        ))

    @staticmethod
    def rate_limit(retry_after: str | None = None) -> HTTPError:
        return HTTPError(
            "http://localhost", 429, "Too many requests",
            {} if retry_after is None else {"Retry-After": retry_after},
            BytesIO(b'{"error":{"code":"rate_limit_exceeded"}}'),
        )

    @patch("others_control.game_api.http_api.urlopen")
    def test_429_resumes_failed_page_without_restarting_collection(self, send: Mock) -> None:
        send.side_effect = [
            FakeResponse({"auxiliaries": [{"id": "a"}], "nextCursor": "next"}),
            self.rate_limit("12"),
            self.rate_limit("2"),
            FakeResponse({"auxiliaries": [{"id": "b"}]}),
        ]
        api = HttpOthersApi("http://localhost", "token", 10, logger=lambda _: None)
        self.assertEqual([{"id": "a"}, {"id": "b"}], api.get_auxiliaries("mother"))
        requests = [c.args[0] for c in send.call_args_list]
        self.assertIs(requests[1], requests[2])
        self.assertIs(requests[2], requests[3])
        self.assertIn("cursor=next", requests[3].full_url)
        self.assertEqual([1.0, 12.0, 2.0], [c.args[0] for c in self.sleep.call_args_list])

    @patch("others_control.game_api.http_api.urlopen")
    def test_429_retries_identical_command_with_backoff(self, send: Mock) -> None:
        send.side_effect = [self.rate_limit(), self.rate_limit(),
                            FakeResponse({"action": {"id": "done"}})]
        api = HttpOthersApi("http://localhost", "token", 10, logger=lambda _: None)
        self.assertEqual({"id": "done"}, api.start_harvest("mother", "planet", 10, "cycle"))
        requests = [c.args[0] for c in send.call_args_list]
        self.assertTrue(all(r is requests[0] for r in requests))
        self.assertIsNotNone(requests[0].get_header("Idempotency-key"))
        self.assertEqual([5.0, 10.0], [c.args[0] for c in self.sleep.call_args_list])

    @patch("others_control.game_api.http_api.urlopen")
    def test_other_http_errors_are_not_replayed(self, send: Mock) -> None:
        send.side_effect = HTTPError("http://localhost", 503, "Unavailable", {}, BytesIO(b""))
        api = HttpOthersApi("http://localhost", "token", 10)
        with self.assertRaises(ApiRequestError):
            api.get_inventory("mother")
        self.assertEqual(1, send.call_count)

    @patch("others_control.game_api.http_api.urlopen")
    def test_auxiliary_collection_follows_opaque_pagination(self, urlopen_mock: Mock) -> None:
        urlopen_mock.side_effect = [
            FakeResponse({"auxiliaries": [{"id": "aux-a"}], "nextCursor": "cursor-a"}),
            FakeResponse({"auxiliaries": [{"id": "aux-b"}]}),
        ]
        api = HttpOthersApi("http://127.0.0.1:8000", "token", 10)

        auxiliaries = api.get_auxiliaries("mother")

        self.assertEqual([{"id": "aux-a"}, {"id": "aux-b"}], auxiliaries)
        second_request = urlopen_mock.call_args_list[1].args[0]
        self.assertIn("cursor=cursor-a", second_request.full_url)

    @patch("others_control.game_api.http_api.urlopen")
    def test_get_action_encodes_its_identifier(self, urlopen_mock: Mock) -> None:
        urlopen_mock.return_value = FakeResponse({"action": {"id": "action/a"}})
        api = HttpOthersApi("http://127.0.0.1:8000", "token", 10)

        action = api.get_action("action/a")

        self.assertEqual({"id": "action/a"}, action)
        self.assertEqual(
            "http://127.0.0.1:8000/api/others/actions/action%2Fa",
            urlopen_mock.call_args.args[0].full_url,
        )

    @patch("others_control.game_api.http_api.urlopen")
    def test_craft_and_harvest_build_canonical_requests(self, urlopen_mock: Mock) -> None:
        urlopen_mock.side_effect = [
            FakeResponse({"action": {"id": "craft-action"}}),
            FakeResponse({"action": {"id": "harvest-action"}}),
        ]
        api = HttpOthersApi("http://127.0.0.1:8000", "token", 10)

        api.start_craft("mother", "others_auxiliary", "aux-a", "craft-cycle")
        api.start_harvest("mother", "planet-a", 10, "harvest-cycle")

        craft_request = urlopen_mock.call_args_list[0].args[0]
        harvest_request = urlopen_mock.call_args_list[1].args[0]
        self.assertEqual(
            {"recipeId": "others_auxiliary", "assistantAuxiliaryId": "aux-a"},
            json.loads(craft_request.data),
        )
        self.assertTrue(
            craft_request.get_header("Idempotency-key").startswith("defense-craft-")
        )
        self.assertEqual(
            {"targetObjectId": "planet-a", "auxiliaryCount": 10},
            json.loads(harvest_request.data),
        )
        self.assertTrue(
            harvest_request.get_header("Idempotency-key").startswith("defense-harvest-")
        )

    @patch("others_control.game_api.http_api.urlopen")
    def test_move_ship_builds_the_canonical_request(self, urlopen_mock: Mock) -> None:
        urlopen_mock.return_value = FakeResponse({"action": {"endsAt": None}})
        api = HttpOthersApi("http://127.0.0.1:8000", "token", 10)

        action = api.move_ship(
            {"id": "ship-a", "updatedAt": "2026-09-01T12:00:00+00:00"},
            (2, 0, 0),
        )

        request = urlopen_mock.call_args.args[0]
        self.assertEqual("POST", request.method)
        self.assertEqual(
            "http://127.0.0.1:8000/api/others/ships/ship-a/move",
            request.full_url,
        )
        self.assertEqual(
            {"target": {"x": 2, "y": 0, "z": 0}, "leaveAuxiliariesBehind": False},
            json.loads(request.data),
        )
        self.assertTrue(request.get_header("Idempotency-key").startswith("defense-etoile-"))
        self.assertEqual({"endsAt": None}, action)

    @patch("others_control.game_api.http_api.urlopen")
    def test_deuterium_transfer_retries_the_canonical_request(self, send: Mock) -> None:
        send.side_effect = [self.rate_limit("2"), FakeResponse({"action": {"id": "fuel-action"}})]
        api = HttpOthersApi("http://localhost", "token", 10, logger=lambda _: None)
        action = api.start_deuterium_transfer("mother/id", "target", "aux/id", 32.5, "wave")
        request = send.call_args_list[0].args[0]
        self.assertEqual("POST", request.method)
        self.assertEqual("http://localhost/api/others/ships/mother%2Fid/auxiliaries/aux%2Fid/transfer-deuterium", request.full_url)
        self.assertEqual({"targetShipId": "target", "amount": 32.5}, json.loads(request.data))
        self.assertTrue(request.get_header("Idempotency-key").startswith("defense-deuterium-transfer-"))
        self.assertIs(request, send.call_args_list[1].args[0])
        self.assertEqual({"id": "fuel-action"}, action)

    @patch("others_control.game_api.http_api.urlopen")
    def test_inventory_transfer_builds_the_canonical_request(
        self, urlopen_mock: Mock
    ) -> None:
        urlopen_mock.return_value = FakeResponse(
            {"transfer": {"id": "transfer-a"}, "action": {"endsAt": None}}
        )
        api = HttpOthersApi("http://127.0.0.1:8000", "token", 10)

        action = api.start_inventory_item_transfer(
            "mother", "ship-a", "aux-a", ["missile-a"], "revision-a"
        )

        request = urlopen_mock.call_args.args[0]
        self.assertEqual(
            "http://127.0.0.1:8000/api/others/ships/mother/inventory-transfers",
            request.full_url,
        )
        self.assertEqual(
            {
                "actorAuxiliaryId": "aux-a",
                "targetShipId": "ship-a",
                "kind": "item",
                "itemIds": ["missile-a"],
            },
            json.loads(request.data),
        )
        self.assertTrue(
            request.get_header("Idempotency-key").startswith(
                "defense-inventory-transfer-"
            )
        )
        self.assertEqual({"endsAt": None}, action)


if __name__ == "__main__":
    unittest.main()
