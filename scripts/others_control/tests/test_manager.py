from __future__ import annotations
from scripts.others_control.tests import bootstrap  # noqa: F401

from dataclasses import replace
from datetime import datetime, timezone, timedelta
from io import BytesIO
import json
import multiprocessing
import os
from pathlib import Path
import tempfile
import threading
import time
import unittest
from unittest.mock import patch
from urllib.error import HTTPError

from others_control.manager.commands import CommandJournal
from others_control.manager.errors import ManagerError, StopRequested
from others_control.manager.locks import ProcessLock
from others_control.manager.repository import Repository
from others_control.manager.settings import ManagerSettings
from others_control.manager.supervisor import Supervisor
from others_control.manager.runtime import Control, ManagedController
from others_control.state.secrets import SecretStore
from others_control.state.tactical import Checkpoint, snapshot, restore
from others_control.game_api.http_api import HttpOthersApi
from others_control.game_api.rate_limit import SharedRateLimiter
from others_control.strategies.defense_etoile.controller import DefenseEtoileAttente
from others_control.strategies.defense_etoile.models import ScoutState, CycleResult
from others_control.strategies.defense_etoile.central_defense import PendingMissile, LaserAssignment
from scripts.others_control.tests.manager_support import fake_worker, uncooperative_worker, submit_race, lock_holder, rate_client
from scripts.others_control.tests.support import FakeApi


def payload(fleet='fleet_a', token='test-secret'):
    return {'apiKey': token, 'fleetId': fleet, 'type': 'defense_etoile',
            'targetSector': {'frame': 'owner_home', 'relative': {'x': 0, 'y': 0, 'z': 0}}}


class ManagerCase(unittest.TestCase):
    def setUp(self):
        self.root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.settings = ManagerSettings('http://game.test', self.root/'registry.sqlite3', self.root/'key',
                                        self.root/'logistics', self.root/'journal', stop_grace=.15)
        SecretStore.generate(self.settings.key_file)
        Repository.initialize(self.settings)
        self.repo = Repository(self.settings)

    def submit(self, fleet='fleet_a', token='test-secret', key='key'):
        return self.repo.submit(payload(fleet, token), key)[0]

    def claim(self):
        row = self.submit()
        self.repo.claim(row['id'], 'run')
        with self.repo.transaction() as db:
            db.execute('INSERT INTO fleet_state(fleet_id,cycle_id,updated_at) VALUES (?,?,?)', ('fleet_a','cycle',time.time()))
        return row, CommandJournal(self.repo, row['id'], 'run')

    def spin(self, supervisor, predicate, timeout=4):
        deadline = time.monotonic() + timeout
        while time.monotonic() < deadline:
            supervisor.tick()
            if predicate():
                return
            time.sleep(.02)
        self.fail('supervisor timeout')

    def shutdown(self, supervisor):
        supervisor.stopping = True
        deadline = time.monotonic() + 4
        while supervisor.children and time.monotonic() < deadline:
            supervisor.reap()
            time.sleep(.02)
        self.assertFalse(supervisor.children)


class RegistryTests(ManagerCase):
    def test_admission_is_idempotent_encrypted_and_conflicting_tokens_still_reserve_fleet(self):
        first = self.submit()
        second, created = self.repo.submit(payload(), 'key')
        self.assertFalse(created)
        self.assertEqual(first['id'], second['id'])
        self.assertEqual('test-secret', self.repo.token(first['id']))
        self.assertNotIn('secret', json.dumps(first))
        with self.assertRaisesRegex(ManagerError, 'idempotency_conflict'):
            self.repo.submit(payload(token='other'), 'key')
        with self.assertRaisesRegex(ManagerError, 'fleet_already_managed'):
            self.repo.submit(payload(token='other'), 'new')
        with self.repo.connect() as db:
            dump = '\n'.join(db.iterdump())
        self.assertNotIn('test-secret', dump)
        self.repo.request_stop(first['id'])
        with ProcessLock(self.settings.locks, 'fleet:' + self.settings.base_url + ':fleet_a'):
            self.repo.release(first['id'])
        replay, created = self.repo.submit(payload(), 'key')
        self.assertEqual('stopped', replay['status'])
        self.assertFalse(created)
        self.assertEqual(first['id'], replay['id'])

    def test_capacity_rejection_does_not_store_secret_and_duplicate_still_succeeds_when_full(self):
        repo = Repository(replace(self.settings, max_queued=1))
        row, _ = repo.submit(payload(), 'a')
        with self.assertRaisesRegex(ManagerError, 'queue_full'):
            repo.submit(payload('fleet_b'), 'b')
        self.assertEqual(row['id'], repo.submit(payload(), 'a')[0]['id'])
        with repo.connect() as db:
            self.assertEqual(1, db.execute('SELECT count(*) FROM secrets').fetchone()[0])

    def test_invalid_contracts_and_wrong_registry_identity_fail_closed(self):
        for update in ({'type': 'attack'}, {'fleetId': 'ship_a'}, {'apiKey':'token\nsecret'},
                       {'targetSector': {'frame':'absolute','relative':{'x':0,'y':0,'z':0}}}):
            with self.subTest(update=update), self.assertRaises(ManagerError):
                self.repo.submit(payload() | update, 'key')
        with self.assertRaisesRegex(ManagerError, 'registry_identity_mismatch'):
            Repository(replace(self.settings, base_url='http://other.test'))
        another = self.root/'other-key'
        SecretStore.generate(another)
        with self.assertRaisesRegex(ManagerError, 'registry_identity_mismatch'):
            Repository(replace(self.settings, key_file=another))

    def test_corrupt_encrypted_secret_never_returns_plaintext(self):
        row = self.submit()
        with self.repo.transaction() as db:
            db.execute("UPDATE secrets SET ciphertext=X'0000'")
        with self.assertRaisesRegex(ManagerError, 'secret_unreadable'):
            self.repo.token(row['id'])

    def test_stop_survives_heartbeat_and_worker_cannot_write_after_ownership_loss(self):
        row, _ = self.claim()
        self.repo.request_stop(row['id'])
        self.repo.worker_update(row['id'], 'run', status='running', phase='working')
        self.assertEqual('stopping', self.repo.get(row['id'])['status'])
        with self.assertRaisesRegex(ManagerError, 'worker_ownership_lost'):
            self.repo.worker_update(row['id'], 'other', status='running')

    def test_parallel_admissions_accept_only_one_fleet_even_with_distinct_keys(self):
        ctx = multiprocessing.get_context('spawn')
        paths = [self.root/str(i) for i in range(4)]
        processes = [ctx.Process(target=submit_race, args=(self.settings,payload(token=f'token-{i}'),str(i),str(paths[i]))) for i in range(4)]
        for process in processes:
            process.start()
        for process in processes:
            process.join(5)
            self.assertEqual(0, process.exitcode)
            process.close()
        results = [path.read_text() for path in paths]
        self.assertEqual(3, results.count('fleet_already_managed'))
        self.assertEqual(1, len(self.repo.list()))

    def test_parallel_retransmissions_return_the_same_directive(self):
        ctx=multiprocessing.get_context('spawn')
        paths=[self.root/str(i) for i in range(3)]
        processes=[ctx.Process(target=submit_race,args=(self.settings,payload(),'same',str(path))) for path in paths]
        for process in processes:
            process.start()
        for process in processes:
            process.join(5)
            self.assertEqual(0,process.exitcode)
            process.close()
        self.assertEqual(1,len({path.read_text() for path in paths}))
        self.assertEqual(1,len(self.repo.list()))


class RecoveryTests(ManagerCase):
    def test_pending_command_blocks_retry_stop_and_new_directive_after_restart(self):
        row, journal = self.claim()
        journal.prepare('POST','/api/others/ships/ship_a/missiles',{'targetId':'probe'},'shot')
        with self.assertRaisesRegex(ManagerError, 'uncertain_command'):
            journal.prepare('POST','/api/others/ships/ship_a/missiles',{'targetId':'probe'},'shot')
        self.repo.request_stop(row['id'])
        self.repo.release(row['id'], crashed=True)
        self.assertEqual('blocked', self.repo.get(row['id'])['status'])
        self.assertEqual('uncertain_command', self.repo.get(row['id'])['phase'])
        with self.assertRaisesRegex(ManagerError, 'fleet_already_managed'):
            self.repo.submit(payload(), 'new')

    def test_http_records_intent_before_send_and_caches_accepted_response(self):
        row, journal = self.claim()
        response = {'action': {'id': 'action_a'}}
        api = HttpOthersApi('http://game.test','test-secret',1, command_journal=journal, wait=lambda _:None)
        def send(request):
            self.assertEqual(1,len(journal.pending()))
            return response
        with patch.object(api,'_send_request',side_effect=send) as sender:
            self.assertEqual(response,api._request('POST','/api/others/ships/a/missiles',payload={'targetId':'p'},idempotency_key='shot'))
            self.assertEqual(response,api._request('POST','/api/others/ships/a/missiles',payload={'targetId':'p'},idempotency_key='shot'))
            sender.assert_called_once()
        # An accepted response alone does not checkpoint the tactical decision after that response.
        self.repo.release(row['id'],crashed=True)
        self.assertEqual('incomplete_cycle',self.repo.get(row['id'])['phase'])

    def test_lost_http_response_is_never_replayed_by_next_cycle(self):
        row,journal=self.claim()
        api=HttpOthersApi('http://game.test','test-secret',1,command_journal=journal,wait=lambda _:None)
        with patch.object(api,'_send_request',side_effect=ConnectionError('lost')) as sender:
            with self.assertRaises(ConnectionError):
                api._request('POST','/api/others/ships/a/missiles',payload={},idempotency_key='shot')
            with self.assertRaisesRegex(ManagerError,'uncertain_command'):
                api._request('POST','/api/others/ships/a/missiles',payload={},idempotency_key='shot')
            sender.assert_called_once()

    def test_tactical_checkpoint_restores_interceptions_lasers_retreats_and_depot_hold(self):
        row,journal=self.claim()
        controller=DefenseEtoileAttente(FakeApi([]),fleet_id='fleet_a',logger=lambda _:None)
        due=datetime.now(timezone.utc)+timedelta(hours=2)
        controller.depot_defense.destination=(2,0,0)
        controller.depot_defense.hold_until=due
        controller.central_defense.interception_target_ids={'missile_a'}
        controller.central_defense.pending_missiles={'missile_b':PendingMissile('probe_a',due)}
        controller.central_defense.laser_assignments={'manny_a':LaserAssignment('ship_a','action_a')}
        controller.formation.engagement.scout_states={'ship_a':ScoutState(
            observation=controller.formation.engagement.observer.observe('ship_a',(2,0,0)),
            return_required=True,laser_return_due=due)}
        checkpoint=Checkpoint(self.repo,'fleet_a',controller)
        checkpoint.save()
        restored=DefenseEtoileAttente(FakeApi([]),fleet_id='fleet_a',logger=lambda _:None)
        Checkpoint(self.repo,'fleet_a',restored).load()
        self.assertEqual(due,restored.depot_defense.hold_until)
        self.assertEqual((2,0,0),restored.depot_defense.destination)
        self.assertEqual({'missile_a'},restored.central_defense.interception_target_ids)
        self.assertTrue(restored.formation.engagement.scout_states['ship_a'].return_required)
        self.assertEqual('action_a',restored.central_defense.laser_assignments['manny_a'].action_id)
        with self.repo.transaction() as db:
            db.execute("UPDATE fleet_state SET snapshot='{}'")
        with self.assertRaisesRegex(ManagerError,'invalid_tactical_state'):
            Checkpoint(self.repo,'fleet_a',restored).load()

    def test_rejected_command_then_checkpoint_can_resume_cleanly(self):
        row,journal=self.claim()
        journal.prepare('POST','/api/others/ships/a/missiles',{},'shot')
        journal.finish('shot',rejected=True)
        controller=DefenseEtoileAttente(FakeApi([]),fleet_id='fleet_a',logger=lambda _:None)
        Checkpoint(self.repo,'fleet_a',controller).save()
        self.repo.release(row['id'],crashed=True)
        self.assertEqual('retry_wait',self.repo.get(row['id'])['status'])


class RateLimitTests(ManagerCase):
    def test_budget_and_retry_after_are_shared_and_waits_are_outside_transactions(self):
        clock=[100.0]
        repo=Repository(self.settings,clock=lambda:clock[0])
        def wait(delay):
            with repo.transaction() as db:
                db.execute('SELECT 1')
            clock[0]+=delay
        first=SharedRateLimiter(repo,'same',wait=wait)
        second=SharedRateLimiter(repo,'same',wait=wait)
        first.acquire()
        second.acquire()
        self.assertGreaterEqual(clock[0],101)
        first.pause(4)
        second.acquire()
        self.assertGreaterEqual(clock[0],105)
        second.observe({'X-RateLimit-Remaining':'0','X-RateLimit-Reset':'110'})
        first.acquire()
        self.assertGreaterEqual(clock[0],110)
        other=SharedRateLimiter(repo,'different',wait=wait)
        before=clock[0]
        other.acquire()
        self.assertEqual(before,clock[0])

    def test_interruption_removes_waiter(self):
        limiter=SharedRateLimiter(self.repo,'same',wait=lambda _:(_ for _ in ()).throw(StopRequested()))
        with self.assertRaises(StopRequested):
            limiter.acquire()
        with self.repo.connect() as db:
            self.assertEqual(0,db.execute('SELECT count(*) FROM rate_waiters').fetchone()[0])

    def test_two_processes_share_actual_dispatch_spacing(self):
        ctx=multiprocessing.get_context('spawn')
        paths=[self.root/str(i) for i in range(2)]
        processes=[ctx.Process(target=rate_client,args=(self.settings,str(path))) for path in paths]
        for process in processes:
            process.start()
        for process in processes:
            process.join(5)
            self.assertEqual(0,process.exitcode)
            process.close()
        stamps=sorted(t for path in paths for t in json.loads(path.read_text()))
        self.assertEqual(6,len(stamps))
        self.assertTrue(all(b-a>=.035 for a,b in zip(stamps,stamps[1:])),stamps)


class SupervisorTests(ManagerCase):
    def test_parallel_fleets_capacity_and_stop_join_before_release(self):
        settings=replace(self.settings,max_active_fleets=2)
        rows=[self.submit('fleet_'+str(i),key=str(i)) for i in range(3)]
        supervisor=Supervisor(settings,worker_target=fake_worker)
        self.addCleanup(self.shutdown,supervisor)
        self.spin(supervisor,lambda:all(self.repo.get(r['id'])['status']=='running' for r in rows[:2]))
        self.assertEqual(2,len(supervisor.children))
        self.assertEqual('capacity_wait',self.repo.get(rows[2]['id'])['phase'])
        self.repo.request_stop(rows[0]['id'])
        self.spin(supervisor,lambda:self.repo.get(rows[0]['id'])['status']=='stopped' and self.repo.get(rows[2]['id'])['status']=='running')
        self.assertEqual(2,len(supervisor.children))

    def test_expired_heartbeat_does_not_override_real_lock(self):
        row=self.submit()
        self.repo.claim(row['id'],'orphan')
        waiting=self.submit('fleet_b',key='waiting')
        ctx=multiprocessing.get_context('spawn')
        ready,finish=ctx.Event(),ctx.Event()
        process=ctx.Process(target=lock_holder,args=(self.settings.locks,'fleet:'+self.settings.base_url+':fleet_a',ready,finish))
        process.start()
        try:
            self.assertTrue(ready.wait(3))
            supervisor=Supervisor(replace(self.settings,max_active_fleets=1),worker_target=fake_worker)
            self.addCleanup(self.shutdown,supervisor)
            supervisor.tick()
            self.assertFalse(supervisor.children)
            self.assertEqual('queued',self.repo.get(waiting['id'])['status'])
            self.assertEqual('orphan',self.repo.get(row['id'],private=True)['run_id'])
        finally:
            finish.set()
            process.join(5)
            process.close()
        supervisor.tick()
        self.assertEqual('retry_wait',self.repo.get(row['id'])['status'])

    def test_forced_stop_waits_for_exit_and_retains_uncertain_fleet(self):
        row=self.submit()
        supervisor=Supervisor(self.settings,worker_target=uncooperative_worker)
        self.addCleanup(self.shutdown,supervisor)
        self.spin(supervisor,lambda:self.repo.get(row['id'])['status']=='running')
        private=self.repo.get(row['id'],private=True)
        with self.repo.transaction() as db:
            db.execute('INSERT INTO fleet_state(fleet_id,cycle_id,dirty,updated_at) VALUES (?,?,1,?)',('fleet_a','cycle',time.time()))
        self.repo.request_stop(row['id'])
        self.spin(supervisor,lambda:not supervisor.children)
        self.assertEqual('blocked',self.repo.get(row['id'])['status'])
        self.assertEqual('incomplete_cycle',self.repo.get(row['id'])['phase'])


class ManagedRuntimeTests(ManagerCase):
    def test_worker_retries_transport_errors_and_releases_only_confirmed_missing_fleet(self):
        from others_control.game_api.errors import ApiRequestError
        for index, (failure, expected) in enumerate((
            (ConnectionError('timeout'), 'retry_wait'),
            (ApiRequestError(404,'http_error','missing'), 'retry_wait'),
            (ApiRequestError(404,'others_fleet_not_found','denied'), 'blocked'),
            (ApiRequestError(404,'others_fleet_gone','gone'), 'failed'),
        )):
            fleet = f'fleet_test_{index}'
            row,_ = self.repo.submit(payload(fleet), f'case_{index}')
            fake = FakeApi([])
            with patch.object(fake, 'get_fleet', side_effect=failure):
                self.run_managed(row['id'],fake)
            self.assertEqual(expected,self.repo.get(row['id'])['status'])
            self.assertEqual(expected == 'failed',self.repo.current(fleet) is None)

    def test_attack_factory_runs_and_saves_canonical_attack_state(self):
        from scripts.others_control.tests.support import ship, detailed_scan
        data = payload('fleet_test')
        data['type'] = 'attaque_brutale'
        row,_ = self.repo.submit(data,'attack')
        fake = FakeApi([ship('mother',(0,0,0),ship_type='mothership'),ship('escort',(0,0,0))],
                       scans={(0,0,0):detailed_scan()})
        self.run_managed(row['id'],fake)
        self.assertEqual('stopped',self.repo.get(row['id'])['status'])
        with self.repo.connect() as db:
            state=json.loads(db.execute('SELECT snapshot FROM fleet_state').fetchone()[0])
        self.assertEqual('attacking',state['attack']['value']['stage'])
        self.assertEqual(3,state['version'])

    def test_attack_missing_mothership_fails_and_releases_fleet(self):
        from scripts.others_control.tests.support import ship
        data=payload('fleet_test')
        data['type']='attaque_brutale'
        row,_=self.repo.submit(data,'attack')
        self.run_managed(row['id'],FakeApi([ship('escort',(0,0,0))]))
        row=self.repo.get(row['id'])
        self.assertEqual(('failed','mothership_destroyed'),(row['status'],row['phase']))

    def run_managed(self, identifier, fake, once=True):
        import signal
        from urllib.parse import urlsplit, parse_qs
        from others_control.manager.runtime import run_directive
        previous = {sig: signal.getsignal(sig) for sig in (signal.SIGTERM,signal.SIGINT)}
        self.repo.claim(identifier,'run')
        requests=[]
        def send(client, request):
            requests.append((request.method,request.full_url))
            parsed=urlsplit(request.full_url)
            path=parsed.path
            if path.endswith('/known-depots'):
                return {'knownDepots':[]}
            if '/fleets/' in path:
                return {'fleet':fake.get_fleet('fleet_test')}
            if path.endswith('/inventory'):
                return {'inventory':fake.get_inventory('mother')}
            if path.endswith('/auxiliaries'):
                return {'auxiliaries':fake.get_auxiliaries('mother'),'nextCursor':None}
            if path.endswith('/crafts'):
                return {'crafts':fake.get_crafts('mother')}
            if path.endswith('/crafting/recipes'):
                return {'recipes':fake.get_crafting_recipes()}
            if path.endswith('/autonomous-units'):
                return {'autonomousUnits':[],'nextCursor':None}
            if path.endswith('/sector'):
                query=parse_qs(parsed.query)
                coordinates=tuple(int(query[k][0]) for k in ('x','y','z'))
                return {'sector':fake.scan_sector('mother',coordinates)}
            if path.endswith('/alerts'):
                return {'alerts':[]}
            raise AssertionError('unexpected request '+path)
        try:
            with patch.object(HttpOthersApi,'_send_request',send):
                run_directive(replace(self.settings,request_interval=.00001),identifier,'run',threading.Event(),os.getppid(),once)
        finally:
            for sig, handler in previous.items():
                signal.signal(sig,handler)
        self.repo.release(identifier)
        return requests

    def test_real_worker_one_cycle_checkpoints_and_releases(self):
        from scripts.others_control.tests.support import ship
        row=self.submit('fleet_test')
        fake=FakeApi([ship('mother',(0,0,0),ship_type='mothership')])
        requests=self.run_managed(row['id'],fake)
        self.assertEqual('stopped',self.repo.get(row['id'])['status'],self.repo.get(row['id']))
        self.assertTrue(requests)
        with self.repo.connect() as db:
            state=db.execute("SELECT snapshot,dirty FROM fleet_state WHERE fleet_id='fleet_test'").fetchone()
        self.assertIsNotNone(state['snapshot'])
        self.assertEqual(0,state['dirty'])

    def test_target_with_confirmed_danger_is_blocked_without_command(self):
        from scripts.others_control.tests.support import ship, detailed_scan
        row=self.submit('fleet_test')
        fake=FakeApi([ship('mother',(2,0,0),ship_type='mothership')],
                     scans={(0,0,0): detailed_scan(objects=[{'type':'black_hole'}])})
        requests=self.run_managed(row['id'],fake)
        self.assertEqual('blocked',self.repo.get(row['id'])['status'])
        self.assertEqual('installation_danger_confirmed',self.repo.get(row['id'])['phase'])
        self.assertTrue(all(method=='GET' for method,_ in requests))

    def test_parent_loss_interrupts_wait_without_releasing_fleet_early(self):
        row,_=self.claim()
        control=Control(self.repo,row['id'],'run',threading.Event(),os.getppid())
        with patch('others_control.manager.runtime.os.getppid',return_value=0),self.assertRaises(StopRequested):
            control.wait(10)
        self.assertEqual('run',self.repo.get(row['id'],private=True)['run_id'])
