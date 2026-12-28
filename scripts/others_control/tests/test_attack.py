from scripts.others_control.tests import bootstrap  # noqa: F401

from collections import Counter
import json
import random
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest import TestCase
from unittest.mock import patch

from others_control.game_api.errors import ApiRequestError
from others_control.game_api.geometry import coordinate_distance
from others_control.manager.errors import ManagerError, StrategyFinished
from others_control.state.tactical import snapshot, restore, Checkpoint
from others_control.state.migration import migrate
from others_control.strategies.attaque_brutale.controller import AttaqueBrutale, MissionAttack
from others_control.strategies.attaque_brutale.targets import offensive_targets, Target
from others_control.strategies.defense_etoile.controller import DefenseEtoileAttente
from others_control.strategies.defense_etoile.models import CycleResult
from scripts.others_control.tests.support import ship, detailed_scan, missile_item, auxiliary, observed_manny
from scripts.others_control.tests.test_installation import InstallationApi
from scripts.others_control.tests.test_manager import ManagerCase


class AttackApi(InstallationApi):
    def __init__(self, ships, **kwargs):
        super().__init__(ships, **kwargs)
        self.transfer_keys = []
        self.retreats = []

    def launch_missile(self, *args):
        action = super().launch_missile(*args)
        action['type'] = 'missile_launch'
        action['shipId'], action['targetId'] = args[0], args[2]
        self.active_actions.append(action)
        return action

    def get_fleet(self, identifier):
        fleet = super().get_fleet(identifier)
        fleet['activeActions'] = [a for a in self.active_actions if a.get('type') != 'missile_launch']
        fleet['missileEngagements'] = [dict(actionId=a['id'],shipId=a['shipId'],targetId=a['targetId'])
                                      for a in self.actions.values() if a.get('type') == 'missile_launch'
                                      and a['status'] in {'queued','running'}]
        return fleet

    def start_inventory_item_transfer(self, *args):
        action = super().start_inventory_item_transfer(*args)
        self.actions[action['id']] = action
        self.active_actions.append(action)
        self.transfer_keys.append(args[-1])
        return action

    def finish(self, identifier, status='succeeded'):
        self.actions[identifier]['status'] = status
        self.active_actions = [a for a in self.active_actions if a['id'] != identifier]

    def retreat_ship(self, item, target):
        self.retreats.append((item['id'], target))
        return self.move_ship(item, target)


class AttackTests(TestCase):
    def make(self, *, probes=None, objects=None, stocks=(12,12,12), position=(0,0,0), target=(0,0,0), **kwargs):
        ships = [ship('mother',position,ship_type='mothership'),ship('escort-a',position),ship('escort-b',position)]
        inventories = {s['id']:[missile_item(s['id']+'-m'+str(i)) for i in range(count)] for s,count in zip(ships,stocks)}
        kwargs.setdefault('auxiliaries', {'mother':[auxiliary('a1'),auxiliary('a2'),auxiliary('a3')]})
        api = AttackApi(ships, inventories=inventories,
                        scans={position:detailed_scan(probes=probes,objects=objects)}, **kwargs)
        controller = AttaqueBrutale(api,fleet_id='fleet_test',logger=lambda _:None,rng=random.Random(23))
        controller.install_at('directive_attack',target)
        return api,controller

    def mission(self, **kwargs):
        api, _ = self.make(**kwargs)
        api.withdrawals = []
        api.withdraw_fleet = lambda fleet, key: api.withdrawals.append((fleet, key))
        controller = MissionAttack(api, fleet_id='fleet_test', logger=lambda _: None)
        controller.install_at('mission', (0,0,0))
        return api, controller

    def test_mission_waits_one_observed_hour_including_mannies_and_restores_state(self):
        api,c = self.mission(stocks=(3,1,1))
        with patch('others_control.strategies.attaque_brutale.controller.time.time') as clock:
            clock.return_value = 100.0
            c.run_cycle()
            clock.return_value = 200.0
            api.autonomous_units['mother'] = [{'kind':'manny'}]
            c.run_cycle()
            self.assertIsNone(c.attack.empty_since)
            api.autonomous_units.clear()
            for now in range(300,3900,300):
                clock.return_value = float(now)
                c.run_cycle()
            state = snapshot(c)
            restore(c,state)
            self.assertEqual(300.0,c.attack.empty_since)
            clock.return_value = 3900.0
            with self.assertRaisesRegex(StrategyFinished,'withdrawing'):
                c.run_cycle()
        self.assertEqual([('fleet_test','mission:withdraw')],api.withdrawals)
        self.assertFalse(api.retreats)

    def test_mission_withdraws_on_all_three_tactical_conditions(self):
        for cause in ('damage','escorts','shortage'):
            with self.subTest(cause=cause):
                api,c = self.mission(probes=[{'id':'p1'}],stocks=(3,0,0))
                if cause == 'damage':
                    api.ships[0]['integrity'] = 15
                if cause == 'escorts':
                    api.ships = api.ships[:1]
                with self.assertRaisesRegex(StrategyFinished,'withdrawing'):
                    c.run_cycle()
                self.assertEqual([('fleet_test','mission:withdraw')],api.withdrawals)
                self.assertFalse(api.retreats)

    def test_shared_quota_priority_fair_distribution_and_no_mother_offense(self):
        api,c = self.make(probes=[{'id':'p1'},{'id':'p2'}], stocks=(12,4,4),
                          autonomous_units={'mother':[observed_manny('m1','p1')]})
        c.run_cycle()
        targets = [t for _,_,t in api.missile_launches]
        self.assertEqual(['p1','p2','p1','p2','p1','p2','m1','m1'],targets)
        self.assertTrue(all(s!='mother' for s,_,_ in api.missile_launches))
        self.assertEqual('attacking',c.attack.stage)

    def test_accepted_queued_and_running_shots_count_until_confirmed_terminal(self):
        api,c = self.make(probes=[{'id':'p1'}])
        c.run_cycle()
        self.assertEqual(3,len(api.missile_launches))
        for action in api.actions.values():
            action['status'] = 'running'
        c.run_activity_cycle()
        self.assertEqual(3,len(api.missile_launches))
        api.finish('missile-action-1')
        c.run_cycle()
        self.assertEqual(4,len(api.missile_launches))
        self.assertEqual(3,len(c.attack.shots))

    def test_missing_action_never_releases_quota_on_observation_absence(self):
        api,c = self.make(probes=[{'id':'p1'}])
        c.run_cycle()
        api.active_actions.clear()
        api.actions.clear()
        with self.assertRaisesRegex(ManagerError,'attack_action_unresolved'):
            c.run_cycle()
        self.assertEqual(3,len(api.missile_launches))

    def test_failed_or_canceled_launch_is_replaced_once(self):
        for status in ('failed', 'canceled'):
            with self.subTest(status=status):
                api,c = self.make(probes=[{'id':'p1'}])
                c.run_cycle()
                api.finish('missile-action-1',status)
                c.run_cycle()
                c.run_cycle()
                self.assertEqual(4,len(api.missile_launches))
                self.assertEqual(3,len(c.attack.shots))

    def test_snapshot_restart_keeps_shots_and_does_not_duplicate_salvo(self):
        api,c = self.make(probes=[{'id':'p1'}])
        c.run_cycle()
        restarted = AttaqueBrutale(api,fleet_id='fleet_test',logger=lambda _:None)
        restore(restarted,snapshot(c))
        restarted.install_at('directive_attack',(0,0,0))
        restarted.run_cycle()
        self.assertEqual(3,len(api.missile_launches))

    def test_departed_targets_are_not_pursued_and_empty_sector_has_no_timeout(self):
        api,c = self.make(probes=[{'id':'p1'}])
        c.run_cycle()
        api.scans[(0,0,0)] = detailed_scan()
        for _ in range(3):
            c.run_cycle()
        self.assertEqual('attack_waiting_targets',c.attack.phase)
        self.assertFalse(api.moves)
        api.scans[(0,0,0)] = detailed_scan(probes=[{'id':'new'}])
        c.run_cycle()
        self.assertEqual(3,Counter(t for _,_,t in api.missile_launches)['new'])

    def test_other_fleet_missiles_do_not_consume_our_quota(self):
        objects=[{'id':'foreign-'+str(i),'type':'missile','status':'moving','targetKind':'probe',
                  'targetId':'p1','launcherKind':'others_ship','launcherId':'other-fleet-ship'} for i in range(3)]
        api,c = self.make(probes=[{'id':'p1'}],objects=objects)
        c.run_cycle()
        self.assertEqual(3,len(api.missile_launches))

    def test_old_strategy_shots_are_adopted_before_completing_the_quota(self):
        api,c = self.make(probes=[{'id':'p1'}],active_actions=[{'id':'old','type':'missile_launch','status':'running',
                                                           'shipId':'escort-a','targetId':'p1'}])
        c.run_cycle()
        self.assertEqual(2,len(api.missile_launches))
        api.finish('old')
        c.run_cycle()
        self.assertEqual(3,len(api.missile_launches))

    def test_destroyed_launcher_shots_still_count(self):
        api,c = self.make(probes=[{'id':'p1'}],active_actions=[{
            'id':'old','type':'missile_launch','status':'running',
            'shipId':'destroyed-escort','targetId':'p1'}])
        c.run_cycle()
        self.assertEqual(2,len(api.missile_launches))
        self.assertIn('old',c.attack.shots)

    def test_carrier_death_action_failure_does_not_release_a_flying_projectile(self):
        api,c = self.make(probes=[{'id':'p1'}],active_actions=[{
            'id':'old','type':'missile_launch','status':'failed',
            'shipId':'destroyed-escort','targetId':'p1'}])
        original = api.get_fleet
        def with_surviving_projectile(identifier):
            fleet = original(identifier)
            fleet['missileEngagements'].append({
                'actionId':'old','shipId':'destroyed-escort','targetId':'p1'})
            return fleet
        with patch.object(api,'get_fleet',side_effect=with_surviving_projectile):
            c.run_cycle()
            c.run_cycle()
            self.assertEqual(2,len(api.missile_launches))
            self.assertIn('old',c.attack.shots)
        c.run_cycle()
        self.assertEqual(3,len(api.missile_launches))

    def test_mannies_deduplicated_and_future_targets_have_an_extension_point(self):
        scan=detailed_scan(objects=[{'type':'manny','id':'manny-m1','mannyUid':'m1'},
                                   {'type':'dyson_component','id':'d1'}])
        self.assertEqual(['m1'],[t.identifier for t in offensive_targets(scan,[observed_manny('m1','p')])])
        with patch('others_control.strategies.attaque_brutale.targets.OFFENSIVE_SELECTORS',
                   (lambda scan,units: [Target('future',2)],)):
            self.assertEqual('future',offensive_targets(scan,[])[0].identifier)

    def test_counterfire_priority_deadline_and_quotas(self):
        objects=[{'type':'missile','id':'escort-threat','status':'moving','targetKind':'others_ship',
                  'targetId':'escort-a','impactAt':'2030-01-01T00:00:00Z'},
                 {'type':'missile','id':'mother-later','status':'moving','targetKind':'others_ship',
                  'targetId':'mother','impactAt':'2030-01-01T01:00:00Z'},
                 {'type':'missile','id':'mother-sooner','status':'moving','targetKind':'others_ship',
                  'targetId':'mother','impactAt':'2030-01-01T00:30:00Z'},
                 {'type':'asteroid','id':'rock','trajectory':{'mode':'system_impact','targetObjectId':'mother'}},
                 {'type':'asteroid','id':'natural'}]
        api,c = self.make(objects=objects,stocks=(10,3,3))
        c.run_cycle()
        self.assertEqual(['mother-sooner','mother-later','rock','rock','rock','escort-threat'],
                         [t for _,_,t in api.missile_launches])
        self.assertTrue(all(s=='mother' for s,_,_ in api.missile_launches))
        c.run_cycle()
        self.assertEqual(6,len(api.missile_launches))

    def test_destroyed_supply_auxiliary_is_replaced_with_a_new_intention(self):
        api,c = self.make(probes=[{'id':'p1'}],stocks=(8,0,0),
                          auxiliaries={'mother':[auxiliary('a1'),auxiliary('a2')]})
        c.run_cycle()
        self.assertEqual(2,len(api.inventory_transfers))
        self.assertEqual('attacking',c.attack.stage)
        first_key = api.transfer_keys[0]
        api.finish('transfer-1','failed')
        api.auxiliaries['mother'] = [api.auxiliaries['mother'][1],auxiliary('a3')]
        c.run_cycle()
        self.assertEqual(3,len(api.inventory_transfers))
        self.assertNotEqual(first_key,api.transfer_keys[-1])
        self.assertEqual(2,len(c.attack.transfers))
        self.assertGreaterEqual(len(api.inventories['mother']),3)

    def test_shortage_ignores_defense_reserve_and_stops_offense(self):
        api,c = self.make(probes=[{'id':'p1'}],stocks=(3,0,0))
        c.run_cycle()
        self.assertEqual('missile_shortage',c.attack.retreat_reason)
        self.assertEqual('mother',api.retreats[0][0])
        self.assertFalse(api.missile_launches)
        self.assertEqual(15,coordinate_distance((0,0,0),c.attack.retreat_target))
        self.assertTrue(all(coordinate_distance((0,0,0),p)<=10 for _,p in api.retreats))

    def test_damage_threshold_is_inclusive_and_recovery_cannot_cancel_retreat(self):
        api,c = self.make()
        api.ships[0]['integrity'] = 15
        c.run_cycle()
        target=c.attack.retreat_target
        api.ships[0]['integrity'] = 100
        restored=AttaqueBrutale(api,fleet_id='fleet_test',logger=lambda _:None)
        restore(restored,snapshot(c))
        restored.install_at('directive_attack',(0,0,0))
        restored.run_cycle()
        self.assertEqual(target,restored.attack.retreat_target)
        self.assertEqual('mothership_damage',restored.attack.retreat_reason)

    def test_no_escort_triggers_retreat_even_with_living_auxiliaries(self):
        api,c = self.make(auxiliaries={'mother':[auxiliary('alive')]})
        api.ships = api.ships[:1]
        c.run_cycle()
        self.assertEqual('escorts_destroyed',c.attack.retreat_reason)

    def test_mother_destruction_is_terminal(self):
        api,c = self.make()
        api.ships = api.ships[1:]
        with self.assertRaisesRegex(StrategyFinished,'mothership_destroyed'):
            c.run_cycle()
        self.assertEqual('failed',c.attack.stage)
        self.assertFalse(api.missile_launches)

    def test_retreat_does_not_wait_for_busy_escort(self):
        api,c = self.make()
        api.ships[0]['integrity']=10
        api.ships[1]['status']='busy'
        c.run_cycle()
        self.assertEqual(['mother','escort-b'],[s for s,_ in api.retreats])

    def test_supply_stock_without_any_surviving_auxiliary_cannot_prevent_retreat(self):
        api,c = self.make(probes=[{'id':'p1'}],stocks=(20,0,0),auxiliaries={})
        c.run_cycle()
        self.assertEqual('missile_shortage',c.attack.retreat_reason)

    def test_retreat_recalls_free_auxiliaries_without_waiting_for_their_return(self):
        api,c = self.make(auxiliaries={'mother':[auxiliary('deployed',location_type='deployed')]})
        api.ships[0]['integrity']=10
        c.run_cycle()
        self.assertEqual([('mother','deployed')],[(s,a) for s,a,_ in api.recalls])
        self.assertEqual('mother',api.retreats[0][0])

    def test_retreat_fuel_shortage_waits_without_teleport_or_new_target(self):
        api,c = self.make()
        api.ships[0]['integrity']=10
        api.ships[0]['deuterium']['amount']=0
        c.run_cycle()
        self.assertFalse(any(s=='mother' for s,_ in api.retreats))
        self.assertEqual('attack_retreat_waiting_fuel',c.attack.phase)
        self.assertIsNotNone(c.attack.retreat_target)

    def test_arrival_after_two_hops_switches_to_defense_without_reattacking(self):
        api,c = self.make()
        api.ships[0]['integrity']=10
        c.run_cycle()
        for s in api.ships:
            api.arrive(s['id'])
        c.run_cycle()
        self.assertEqual('retreating',c.attack.stage)
        for s in api.ships:
            api.arrive(s['id'])
        c.run_cycle()
        self.assertEqual('regenerating',c.attack.stage)
        self.assertEqual('defending_after_attack',c.attack.phase)
        restored=AttaqueBrutale(api,fleet_id='fleet_test',logger=lambda _:None)
        restore(restored,snapshot(c))
        restored.install_at('directive_attack',(0,0,0))
        with patch.object(DefenseEtoileAttente,'run_cycle',return_value=CycleResult()) as defense:
            restored.run_cycle()
            defense.assert_called_once()
        restored.install_at('directive_new',(0,0,0))
        self.assertEqual('deploying',restored.attack.stage)

    def test_black_hole_arrival_selects_neighbor_and_preserves_choice_in_transit(self):
        api,c = self.make()
        api.ships[0]['integrity']=10
        c.run_cycle()
        for s in api.ships:
            api.arrive(s['id'])
        point=tuple(api.ships[0]['sector']['relative'].values())
        api.scans[point]=detailed_scan(objects=[{'type':'black_hole','id':'hole'}])
        c.run_cycle()
        self.assertEqual(1,coordinate_distance(point,c.attack.retreat_target))
        target=c.attack.retreat_target
        c.run_cycle()
        self.assertEqual(target,c.attack.retreat_target)

    def test_deployment_moves_before_attacking_without_harvesting_or_crafting(self):
        api,c = self.make(position=(20,0,0),target=(0,0,0),probes=[{'id':'p1'}])
        c.run_cycle()
        self.assertFalse(api.missile_launches)
        self.assertFalse(api.craft_starts or api.harvest_starts)
        self.assertEqual(['escort-a','escort-b','mother'],[s for s,_ in api.moves])
        for s in api.ships:
            api.arrive(s['id'])
        c.run_cycle()
        for s in api.ships:
            api.arrive(s['id'])
        api.scans[(0,0,0)]=detailed_scan(probes=[{'id':'p2'}])
        c.run_cycle()
        self.assertEqual({'p2'},{t for _,_,t in api.missile_launches})

    def test_attack_cancels_previous_defense_destinations(self):
        api,c = self.make()
        with TemporaryDirectory() as directory:
            c.relocation.state_dir = Path(directory)
            c.relocation.load('fleet_test')
            self.assertTrue(c.relocation.start_if_depleted(api.ships[0]))
            c.depot_defense.destination = (50,0,0)
            c.run_cycle()
            self.assertIsNone(c.depot_defense.destination)
            self.assertIsNone(c.relocation.state)
            self.assertIsNone(json.loads(c.relocation.path.read_text()))

    def test_safe_arrival_resumes_real_repair_coordinator(self):
        api,c = self.make(resources={'mother':{'metals':1}})
        api.ships[0]['integrity'] = 10
        c.run_cycle()
        for _ in range(2):
            for s in api.ships:
                api.arrive(s['id'])
            c.run_cycle()
        self.assertEqual('regenerating',c.attack.stage)
        c.run_cycle()
        self.assertEqual([('mother','a1',90)],api.repair_starts)
        self.assertEqual('defending_after_attack',c.attack.phase)
        self.assertFalse(api.missile_launches)


class AttackMigrationTests(ManagerCase):
    def test_v2_requires_explicit_migration_with_backup_and_preserves_installation(self):
        row,_ = self.claim()
        c=DefenseEtoileAttente(AttackApi([]),fleet_id='fleet_a',logger=lambda _:None)
        c.install_at(row['id'],(2,0,0))
        old=snapshot(c)
        old['version']=2
        del old['attack']
        with self.repo.transaction() as db:
            db.execute('UPDATE fleet_state SET snapshot=?',(json.dumps(old),))
        with self.assertRaisesRegex(ManagerError,'invalid_tactical_state'):
            Checkpoint(self.repo,'fleet_a',c).load()
        self.assertEqual(1,migrate(self.settings)['snapshots'])
        migrate(self.settings,apply=True,backup=self.root/'before.sqlite3')
        Checkpoint(self.repo,'fleet_a',c).load()
        self.assertEqual((2,0,0),c.installation.target)
        self.assertIsNone(c.attack)
        self.assertEqual(0,migrate(self.settings)['snapshots'])
