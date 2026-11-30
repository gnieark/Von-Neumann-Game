from __future__ import annotations

from scripts.others_control.tests import bootstrap  # noqa: F401

import unittest

from others_control.strategies.defense_etoile.controller import DefenseEtoileAttente
from others_control.game_api.errors import (
    ApiContractError,
    ApiRequestError,
    ConfigurationError,
)
from others_control.game_api.geometry import NEIGHBOR_OFFSETS, add_coordinates
from scripts.others_control.tests.support import (
    FakeApi,
    detailed_scan,
    missile_item,
    movement,
    observed_manny,
    ship,
)


class FormationTests(unittest.TestCase):
    def test_damaged_armed_guard_is_relieved_by_intact_armed_home_ship(self) -> None:
        center = (0, 0, 0)
        target = NEIGHBOR_OFFSETS[0]
        api = FakeApi(
            [ship("mother", center, ship_type="mothership"), ship("guard", target, integrity=19), ship("replacement", center)],
            inventories={"guard": [missile_item("g1"), missile_item("g2")], "replacement": [missile_item("r1")]},
        )
        DefenseEtoileAttente(api, mothership_id="mother", logger=lambda _: None).run_cycle()
        self.assertEqual([("replacement", target), ("guard", center)], api.moves)

    def test_damaged_guard_stays_without_an_intact_armed_replacement(self) -> None:
        for integrity, missiles in [(19, [missile_item("r1")]), (20, [])]:
            with self.subTest(integrity=integrity, missiles=missiles):
                api = FakeApi(
                    [ship("mother", (0, 0, 0), ship_type="mothership"), ship("guard", NEIGHBOR_OFFSETS[0], integrity=18),
                     ship("replacement", (0, 0, 0), integrity=integrity)],
                    inventories={"guard": [missile_item("g1")], "replacement": missiles},
                )
                DefenseEtoileAttente(api, mothership_id="mother", logger=lambda _: None).run_cycle()
                self.assertNotIn(("guard", (0, 0, 0)), api.moves)
                self.assertNotIn(("replacement", NEIGHBOR_OFFSETS[0]), api.moves)

    def test_healthy_armed_ship_keeps_post_when_damaged_guard_recall_was_delayed(self) -> None:
        target = NEIGHBOR_OFFSETS[0]
        api = FakeApi(
            [ship("mother", (0, 0, 0), ship_type="mothership"), ship("guard", target, integrity=19), ship("replacement", target)],
            inventories={"guard": [missile_item("g1"), missile_item("g2")], "replacement": [missile_item("r1")]},
        )
        DefenseEtoileAttente(api, mothership_id="mother", logger=lambda _: None).run_cycle()
        self.assertEqual([("guard", (0, 0, 0))], api.moves)

    def test_failed_replacement_departure_keeps_damaged_guard_in_place(self) -> None:
        target = NEIGHBOR_OFFSETS[0]
        api = FakeApi(
            [ship("mother", (0, 0, 0), ship_type="mothership"), ship("guard", target, integrity=19), ship("replacement", (0, 0, 0))],
            inventories={"guard": [missile_item("g1")], "replacement": [missile_item("r1")]},
            move_errors={"replacement": ApiRequestError(422, "insufficient_fuel", "No fuel")},
        )
        DefenseEtoileAttente(api, mothership_id="mother", logger=lambda _: None).run_cycle()
        self.assertEqual([], api.moves)

    def test_inbound_replacement_prevents_a_second_relief_departure(self) -> None:
        target = NEIGHBOR_OFFSETS[0]
        api = FakeApi(
            [ship("mother", (0, 0, 0), ship_type="mothership"), ship("guard", target, integrity=19),
             ship("inbound", None, movement=movement(target)), ship("replacement", (0, 0, 0))],
            inventories={"guard": [missile_item("g1")], "replacement": [missile_item("r1")]},
        )
        DefenseEtoileAttente(api, mothership_id="mother", logger=lambda _: None).run_cycle()
        self.assertNotIn(("replacement", target), api.moves)
        self.assertNotIn(("guard", (0, 0, 0)), api.moves)

    def test_reconciles_occupancy_transit_black_holes_surplus_and_recall(self) -> None:
        center = (0, 0, 0)
        neighbors = [add_coordinates(center, offset) for offset in NEIGHBOR_OFFSETS]
        fleet_ships = [
            ship("mother", center, ship_type="mothership"),
            ship("resident-a", neighbors[0]),
            ship("resident-b-1", neighbors[1]),
            ship("resident-b-2", neighbors[1]),
            ship("inbound", None, status="transit", movement=movement(neighbors[2])),
            ship("home-1", center),
            ship("home-2", center),
            ship("home-3", center),
            ship("stray", (20, 0, 0)),
        ]
        api = FakeApi(
            fleet_ships,
            scans={
                neighbors[3]: {
                    "knowledgeLevel": "detailed",
                    "objects": [{"type": "black_hole"}],
                }
            },
        )

        result = DefenseEtoileAttente(
            api, mothership_id="mother", logger=lambda _: None
        ).run_cycle()

        moves = dict(api.moves)
        self.assertEqual(center, moves["resident-b-2"])
        self.assertEqual((10, 0, 0), moves["stray"])
        self.assertEqual(neighbors[4], moves["home-1"])
        self.assertEqual(neighbors[5], moves["home-2"])
        self.assertEqual(neighbors[6], moves["home-3"])
        self.assertNotIn("resident-a", moves)
        self.assertNotIn("resident-b-1", moves)
        self.assertNotIn("inbound", moves)
        self.assertNotIn(neighbors[3], moves.values())
        self.assertEqual(5, result.accepted_commands)

    def test_uncertain_black_hole_scan_does_not_exclude_a_sector(self) -> None:
        center = (0, 0, 0)
        target = add_coordinates(center, NEIGHBOR_OFFSETS[0])
        api = FakeApi(
            [ship("mother", center, ship_type="mothership"), ship("home", center)],
            scans={
                target: {
                    "knowledgeLevel": "neighbor_scan",
                    "estimatedObjects": {"blackHoleProbability": 1.0},
                }
            },
        )

        DefenseEtoileAttente(api, mothership_id="mother", logger=lambda _: None).run_cycle()

        self.assertEqual([("home", target)], api.moves)

    def test_insufficient_scan_data_does_not_exclude_a_sector(self) -> None:
        center = (0, 0, 0)
        target = add_coordinates(center, NEIGHBOR_OFFSETS[0])
        api = FakeApi(
            [ship("mother", center, ship_type="mothership"), ship("home", center)],
            scans={
                target: ApiRequestError(
                    400,
                    "insufficient_scan_data",
                    "Not enough data",
                    retry_after_seconds=120,
                )
            },
        )

        DefenseEtoileAttente(api, mothership_id="mother", logger=lambda _: None).run_cycle()

        self.assertEqual([("home", target)], api.moves)

    def test_uncertain_empty_neighbors_are_not_scanned_again_without_arrival(self) -> None:
        api = FakeApi([ship("mother", (0, 0, 0), ship_type="mothership")])
        controller = DefenseEtoileAttente(
            api, mothership_id="mother", logger=lambda _: None
        )

        controller.run_cycle()
        controller.run_cycle()

        self.assertEqual(16, len(api.scan_calls))
        self.assertEqual(4, api.scan_calls.count((0, 0, 0)))

    def test_mothership_movement_suspends_the_formation(self) -> None:
        api = FakeApi([
            ship(
                "mother",
                (0, 0, 0),
                ship_type="mothership",
                status="preparing",
                movement=movement((2, 0, 0)),
            )
        ])

        result = DefenseEtoileAttente(
            api, mothership_id="mother", logger=lambda _: None
        ).run_cycle()

        self.assertEqual(0, api.fleet_calls)
        self.assertEqual([], api.moves)
        self.assertEqual(1, len(result.event_dates))

    def test_fleet_id_resolves_mothership_without_ship_request(self) -> None:
        center = (0, 0, 0)
        target = add_coordinates(center, NEIGHBOR_OFFSETS[0])
        api = FakeApi(
            [ship("mother", center, ship_type="mothership"), ship("home", center)]
        )

        DefenseEtoileAttente(api, fleet_id="fleet_test", logger=lambda _: None).run_cycle()

        self.assertEqual(0, api.ship_calls)
        self.assertEqual(1, api.fleet_calls)
        self.assertEqual([("home", target)], api.moves)

    def test_fleet_id_requires_exactly_one_mothership(self) -> None:
        without_mothership = FakeApi([ship("standard", (0, 0, 0))])
        with self.assertRaises(ConfigurationError):
            DefenseEtoileAttente(
                without_mothership, fleet_id="fleet_test", logger=lambda _: None
            ).run_cycle()

        duplicate_motherships = FakeApi([
            ship("mother-a", (0, 0, 0), ship_type="mothership"),
            ship("mother-b", (0, 0, 0), ship_type="mothership"),
        ])
        with self.assertRaises(ApiContractError):
            DefenseEtoileAttente(
                duplicate_motherships, fleet_id="fleet_test", logger=lambda _: None
            ).run_cycle()

    def test_empty_guard_is_replaced_by_an_armed_local_ship(self) -> None:
        center = (0, 0, 0)
        target = add_coordinates(center, NEIGHBOR_OFFSETS[0])
        mother = ship("mother", center, ship_type="mothership")
        guard = ship("guard-empty", target)
        replacement = ship("replacement", center)
        api = FakeApi(
            [mother, guard, replacement],
            inventories={"replacement": [missile_item("missile-a")]},
        )

        result = DefenseEtoileAttente(
            api, mothership_id="mother", logger=lambda _: None
        ).run_cycle()

        self.assertEqual(
            [("replacement", target), ("guard-empty", center)], api.moves
        )
        self.assertEqual(2, result.accepted_commands)

    def test_tactically_committed_empty_guard_is_not_replaced(self) -> None:
        center = (0, 0, 0)
        target = add_coordinates(center, NEIGHBOR_OFFSETS[0])
        mother = ship("mother", center, ship_type="mothership")
        guard = ship("guard-empty", target, deuterium=20.0)
        replacement = ship("replacement", center)
        api = FakeApi(
            [mother, guard, replacement],
            scans={target: detailed_scan(probes=[{"id": 42, "status": "idle"}])},
            autonomous_units={"guard-empty": [observed_manny("manny-a", "42")]},
            inventories={"replacement": [missile_item("missile-a")]},
        )

        DefenseEtoileAttente(
            api, mothership_id="mother", logger=lambda _: None
        ).run_cycle()

        self.assertNotIn(("replacement", target), api.moves)
        self.assertNotIn(("guard-empty", center), api.moves)
        self.assertEqual([("guard-empty", "manny-a")], api.laser_locks)

    def test_failed_replacement_departure_does_not_recall_the_empty_guard(self) -> None:
        center = (0, 0, 0)
        target = add_coordinates(center, NEIGHBOR_OFFSETS[0])
        mother = ship("mother", center, ship_type="mothership")
        guard = ship("guard-empty", target)
        replacement = ship("replacement", center)
        api = FakeApi(
            [mother, guard, replacement],
            inventories={"replacement": [missile_item("missile-a")]},
            move_errors={
                "replacement": ApiRequestError(409, "others_ship_busy", "Busy")
            },
        )

        DefenseEtoileAttente(
            api, mothership_id="mother", logger=lambda _: None
        ).run_cycle()

        self.assertEqual([], api.moves)

    def test_failed_empty_guard_recall_keeps_the_armed_replacement_inbound(self) -> None:
        center = (0, 0, 0)
        target = add_coordinates(center, NEIGHBOR_OFFSETS[0])
        mother = ship("mother", center, ship_type="mothership")
        guard = ship("guard-empty", target)
        replacement = ship("replacement", center)
        api = FakeApi(
            [mother, guard, replacement],
            inventories={"replacement": [missile_item("missile-a")]},
            move_errors={
                "guard-empty": ApiRequestError(409, "others_ship_busy", "Busy")
            },
        )

        DefenseEtoileAttente(
            api, mothership_id="mother", logger=lambda _: None
        ).run_cycle()

        self.assertEqual([("replacement", target)], api.moves)

    def test_armed_ship_keeps_the_guard_role_after_a_partial_replacement(self) -> None:
        center = (0, 0, 0)
        target = add_coordinates(center, NEIGHBOR_OFFSETS[0])
        mother = ship("mother", center, ship_type="mothership")
        empty = ship("empty", target)
        armed = ship("armed", target)
        api = FakeApi(
            [mother, empty, armed],
            inventories={"armed": [missile_item("missile-a")]},
        )

        DefenseEtoileAttente(
            api, mothership_id="mother", logger=lambda _: None
        ).run_cycle()

        self.assertEqual([("empty", center)], api.moves)


if __name__ == "__main__":
    unittest.main()
