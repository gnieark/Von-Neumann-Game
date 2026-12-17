from scripts.others_control.tests import bootstrap  # noqa: F401

import json
import sqlite3
import unittest
from unittest.mock import patch

from others_control.game_api.errors import ApiRequestError
from others_control.game_api.geometry import coordinate_distance
from others_control.manager.errors import ManagerError
from others_control.manager.locks import ProcessLock
from others_control.state.migration import migrate
from others_control.state.tactical import snapshot, restore, Checkpoint
from others_control.strategies.defense_etoile.controller import DefenseEtoileAttente
from others_control.strategies.defense_etoile.installation import FleetInstallation
from others_control.strategies.defense_etoile.models import CycleResult
from scripts.others_control.tests.support import FakeApi, ship, auxiliary, detailed_scan, movement, sector
from scripts.others_control.tests.test_manager import ManagerCase


class InstallationApi(FakeApi):
    def __init__(self, ships, **kwargs):
        super().__init__(ships, **kwargs)
        self.recalls = []
        self.cancellations = []

    def scan_sector(self, identifier, point):
        if point not in self.scans:
            return detailed_scan()
        return super().scan_sector(identifier, point)

    def recall_auxiliary(self, identifier, auxiliary_id, key):
        self.recalls.append((identifier, auxiliary_id, key))
        action = {'id': 'recall-' + auxiliary_id, 'type': 'auxiliary_recall', 'status': 'queued', 'endsAt': None}
        actor = next(a for a in self.auxiliaries[identifier] if a['id'] == auxiliary_id)
        actor['action'] = action
        actor['status'] = 'busy'
        return action

    def cancel_harvest(self, identifier, key):
        self.cancellations.append((identifier, key))
        for actor in self.auxiliaries[identifier]:
            if (actor.get('action') or {}).get('id') == key:
                actor['action']['status'] = 'cancel_requested'
        return {'id': key, 'status': 'cancel_requested', 'endsAt': None}

    def move_ship(self, item, target):
        action = super().move_ship(item, target)
        item['movement'] = movement(target)
        item['status'] = 'busy'
        return action

    def arrive(self, identifier):
        item = self.get_ship(identifier)
        target = item['movement']['target']
        item['sector'] = {'relative': target}
        item['movement'] = None
        item['status'] = 'inactive'
        item['deuterium']['amount'] -= 2


class InstallationTests(unittest.TestCase):
    def make(self, ships=None, **kwargs):
        api = InstallationApi(ships or [ship('mother', (0,0,0), ship_type='mothership'), ship('escort', (0,0,0))], **kwargs)
        controller = DefenseEtoileAttente(api, fleet_id='fleet_test', logger=lambda _: None)
        controller.install_at('directive', (24,0,0))
        return api, controller

    def step(self, api, controller):
        result = CycleResult()
        FleetInstallation(controller).reconcile(api.get_ship('mother'), api.ships, api.active_actions, result)
        return result

    def test_travel_uses_ten_sector_hops_and_waits_for_real_arrival_after_restart(self):
        api, controller = self.make()
        self.step(api, controller)
        self.assertEqual(['escort','mother'], [s for s,_ in api.moves])
        first = api.moves[0][1]
        self.assertLessEqual(coordinate_distance((0,0,0), first), 10)
        self.assertFalse(controller.installation.installed)
        saved = snapshot(controller)
        restarted = DefenseEtoileAttente(api, fleet_id='fleet_test', logger=lambda _: None)
        restore(restarted, saved)
        restarted.install_at('directive', (24,0,0))
        self.step(api, restarted)
        self.assertEqual(2, len(api.moves))
        api.arrive('escort')
        self.step(api, restarted)
        self.assertEqual(2, len(api.moves))
        api.arrive('mother')
        self.step(api, restarted)
        self.assertEqual(4, len(api.moves))
        self.assertLessEqual(coordinate_distance(first, api.moves[2][1]), 10)
        api.arrive('escort')
        api.arrive('mother')
        self.step(api, restarted)
        self.assertEqual(6, len(api.moves))
        api.arrive('escort')
        api.arrive('mother')
        self.step(api, restarted)
        self.assertTrue(restarted.installation.installed)
        api.ships[0]['sector'] = sector((30,0,0))
        saved = snapshot(restarted)
        restore(controller, saved)
        controller.install_at('directive', (24,0,0))
        self.assertFalse(controller.installing)
        controller.install_at('new-directive', (0,0,0))
        self.assertTrue(controller.installing)

    def test_partial_departure_keeps_waypoint_instead_of_recalling_arrived_escort(self):
        api, controller = self.make(move_errors={'mother': ApiRequestError(409,'others_ship_busy','busy')})
        self.step(api, controller)
        point = api.moves[0][1]
        api.arrive('escort')
        api.move_errors.clear()
        self.step(api, controller)
        self.assertEqual([('escort', point), ('mother', point)], api.moves)

    def test_recall_and_cancel_are_followed_without_repeating_or_leaving_auxiliaries(self):
        harvest = {'id':'harvest','type':'planet_harvest','status':'running','endsAt':None}
        api, controller = self.make(auxiliaries={'mother': [auxiliary('a',location_type='deployed'),
                                                            auxiliary('b',status='busy',action=harvest)]})
        self.step(api, controller)
        self.assertEqual([('mother','harvest')], api.cancellations)
        self.assertEqual([('mother','a','directive')], api.recalls)
        self.assertEqual([], api.moves)
        self.step(api, controller)
        self.assertEqual(1, len(api.cancellations))
        self.assertEqual(1, len(api.recalls))
        api.auxiliaries['mother'] = [auxiliary('a'),auxiliary('b')]
        self.step(api, controller)
        self.assertEqual(2, len(api.moves))

    def test_uncancelable_task_is_awaited_without_new_logistics(self):
        task = {'id':'repair','type':'ship_repair','status':'running','endsAt':'2099-01-01T00:00:00+00:00'}
        api, controller = self.make(auxiliaries={'mother':[auxiliary('a',status='busy',action=task)]})
        result = self.step(api, controller)
        self.assertEqual('waiting_tasks', controller.installation.phase)
        self.assertTrue(result.event_dates)
        self.assertEqual([], api.cancellations + api.recalls + api.moves + api.harvest_starts)

    def test_recall_race_waits_but_authentication_failure_is_not_swallowed(self):
        api, controller = self.make(auxiliaries={'mother':[auxiliary('a',location_type='deployed')]})
        with patch.object(api,'recall_auxiliary',side_effect=ApiRequestError(409,'others_auxiliary_busy','busy')):
            self.step(api, controller)
        self.assertEqual('waiting_tasks', controller.installation.phase)
        with patch.object(api,'recall_auxiliary',side_effect=ApiRequestError(403,'forbidden','forbidden')):
            with self.assertRaises(ApiRequestError):
                self.step(api, controller)

    def test_regrouping_includes_dispersed_ships_even_when_mother_already_at_target(self):
        api, controller = self.make([ship('mother',(24,0,0),ship_type='mothership'),ship('escort',(22,0,0))])
        self.step(api, controller)
        self.assertEqual([('escort',(24,0,0))], api.moves)
        self.assertFalse(controller.installation.installed)
        api.arrive('escort')
        self.step(api, controller)
        self.assertTrue(controller.installation.installed)

    def test_insufficient_fuel_waits_and_refuels_without_launching_mother(self):
        api, controller = self.make(auxiliaries={'mother':[auxiliary('fuel')]})
        api.ships[1]['deuterium']['amount'] = 0
        self.step(api, controller)
        self.assertEqual('waiting_fuel', controller.installation.phase)
        self.assertEqual([], api.moves)
        self.assertEqual(1, len(api.deuterium_transfers))

    def test_unknown_scan_is_rechecked_and_danger_blocks_before_departure(self):
        api, controller = self.make(scans={(24,0,0):{'knowledgeLevel':'neighbor_scan'}})
        self.step(api, controller)
        self.assertEqual('waiting_scan', controller.installation.phase)
        api.scans[(24,0,0)] = detailed_scan(objects=[{'type':'black_hole'}])
        with self.assertRaisesRegex(ManagerError,'installation_danger_confirmed'):
            self.step(api, controller)
        self.assertEqual([], api.moves)
        api.scans[(24,0,0)] = detailed_scan()
        self.step(api, controller)
        self.assertTrue(api.moves)

    def test_controller_keeps_guards_and_disables_depot_mobilization_and_autonomous_relocation(self):
        api, controller = self.make()
        api.ships.append(ship('guard',(8,0,0)))
        api.known_depots = [(8,0,0)]
        controller.guards.load('fleet_test')
        controller.guards.assignments = {'guard':{'destination':dict(x=8,y=0,z=0),'stage':'guarding','replaces':None}}
        with patch.object(controller.depot_defense,'start_if_alerted',side_effect=AssertionError('mobilization')):
            controller.run_cycle()
            controller.run_activity_cycle()
        self.assertEqual({'mother','escort'}, {s for s,_ in api.moves})
        self.assertIn('guard', controller.guards.assignments)
        self.assertIsNone(controller.relocation.state)

    def test_local_defense_defers_travel_without_starting_harvest_or_formation(self):
        api, controller = self.make()
        with patch.object(controller.central_defense,'reconcile',return_value=True):
            controller.run_cycle()
        self.assertEqual('defending_during_preparation',controller.installation.phase)
        self.assertEqual([],api.moves + api.harvest_starts)

    def test_completed_installation_still_requires_auxiliaries_and_no_reserved_inventory(self):
        api, controller = self.make([ship('mother',(24,0,0),ship_type='mothership')])
        api.resource_reservations['mother'] = {'metals':1}
        self.step(api, controller)
        self.assertFalse(controller.installation.installed)
        api.resource_reservations.clear()
        self.step(api, controller)
        self.assertTrue(controller.installation.installed)


class MigrationTests(ManagerCase):
    def test_only_old_unsupported_target_is_unblocked_and_backup_is_required(self):
        row = self.submit()
        other = self.submit('fleet_b', key='other')
        with self.repo.transaction() as db:
            db.execute("UPDATE directives SET status='blocked',phase='target_installation_not_implemented' WHERE id=?", (row['id'],))
            db.execute("UPDATE directives SET status='blocked',phase='game_access_denied' WHERE id=?", (other['id'],))
        with self.assertRaisesRegex(ManagerError, 'migration_backup_required'):
            migrate(self.settings, apply=True)
        self.assertEqual('blocked', self.repo.get(row['id'])['status'])
        migrate(self.settings, apply=True, backup=self.root/'before.sqlite3')
        self.assertEqual('queued', self.repo.get(row['id'])['status'])
        self.assertEqual('blocked', self.repo.get(other['id'])['status'])

    def old_state(self):
        row, _ = self.claim()
        value = snapshot(DefenseEtoileAttente(FakeApi([]), fleet_id='fleet_a', logger=lambda _:None))
        value['version'] = 1
        del value['installation']
        del value['attack']
        with self.repo.transaction() as db:
            db.execute('UPDATE fleet_state SET snapshot=?',(json.dumps(value),))
        return row, value

    def test_explicit_migration_backups_preserves_validated_phase2_installation_and_is_idempotent(self):
        row, old = self.old_state()
        self.repo.worker_update(row['id'],'run',progress=True)
        self.assertEqual(1,migrate(self.settings)['snapshots'])
        with self.repo.connect() as db:
            self.assertEqual(old,json.loads(db.execute('SELECT snapshot FROM fleet_state').fetchone()[0]))
        backup = self.root/'before.sqlite3'
        migrate(self.settings,apply=True,backup=backup)
        with sqlite3.connect(backup) as db:
            self.assertEqual(old,json.loads(db.execute('SELECT snapshot FROM fleet_state').fetchone()[0]))
        restored = DefenseEtoileAttente(FakeApi([]), fleet_id='fleet_a', logger=lambda _:None)
        Checkpoint(self.repo,'fleet_a',restored).load()
        self.assertTrue(restored.installation.installed)
        self.assertEqual(row['id'],restored.installation.directive_id)
        self.assertEqual(0,migrate(self.settings,apply=True)['snapshots'])

    def test_migration_refuses_live_workers_and_dirty_cycles(self):
        self.old_state()
        with ProcessLock(self.settings.locks,'fleet:'+self.settings.base_url+':fleet_a'):
            with self.assertRaisesRegex(ManagerError,'execution_locked'):
                migrate(self.settings)
        with self.repo.transaction() as db:
            db.execute('UPDATE fleet_state SET dirty=1')
        with self.assertRaisesRegex(ManagerError,'reconcile_before_migration'):
            migrate(self.settings)

    def test_runtime_requires_migration_instead_of_loading_old_format(self):
        self.old_state()
        controller = DefenseEtoileAttente(FakeApi([]),fleet_id='fleet_a',logger=lambda _:None)
        with self.assertRaisesRegex(ManagerError,'invalid_tactical_state'):
            Checkpoint(self.repo,'fleet_a',controller).load()

    def test_show_exposes_relative_current_sector_only_for_its_directive(self):
        row,_ = self.claim()
        controller = DefenseEtoileAttente(FakeApi([]),fleet_id='fleet_a',logger=lambda _:None)
        controller.install_at(row['id'],(0,0,0))
        controller.installation.current = (2,0,0)
        Checkpoint(self.repo,'fleet_a',controller).save()
        self.assertEqual({'frame':'owner_home','relative':{'x':2,'y':0,'z':0}},self.repo.get(row['id'])['currentSector'])
        controller.install_at('another-directive',(0,0,0))
        Checkpoint(self.repo,'fleet_a',controller).save()
        self.assertIsNone(self.repo.get(row['id'])['currentSector'])
