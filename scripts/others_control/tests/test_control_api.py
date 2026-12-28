from scripts.others_control.tests import bootstrap  # noqa: F401

from concurrent.futures import ThreadPoolExecutor
import json
from pathlib import Path
import sqlite3
import time
from unittest.mock import patch

from fastapi.testclient import TestClient
import yaml

from others_control.api.app import create_app
from others_control.api.settings import ApiSettings
from others_control.manager.health import publish
from others_control.manager.locks import ProcessLock
from others_control.manager.repository import Repository
from others_control.manager.supervisor import Supervisor
from scripts.others_control.tests.test_manager import ManagerCase, payload
from scripts.others_control.tests.manager_support import fake_worker


class ControlApiTests(ManagerCase):
    def setUp(self):
        super().setUp()
        self.api_settings = ApiSettings(self.root/'api.token')
        self.api_settings.token_file.write_text('incoming-test-secret-' + 'x'*32)
        self.api_settings.token_file.chmod(0o600)
        self.headers = {'Authorization':'Bearer '+self.api_settings.token_file.read_text(), 'Idempotency-Key':'mission-test'}
        self.app = create_app(self.settings, self.api_settings, probe_game=False)
        self.client = self.enterContext(TestClient(self.app, client=('127.0.0.1', 12345)))

    def submit_http(self, **kwargs):
        return self.client.post('/v1/directives',json=payload(**kwargs),headers=self.headers)

    def test_current_fleet_ignores_history_and_includes_queue(self):
        path = '/v1/fleets/fleet_a/directive'
        self.assertEqual(401, self.client.get(path).status_code)
        missing = self.client.get(path, headers=self.headers)
        self.assertEqual((404, 'fleet_not_managed'), (missing.status_code, missing.json()['error']['code']))
        data = payload()
        data['type'] = 'attaque_brutale_avec_desengagement'
        created = self.client.post('/v1/directives',json=data,headers=self.headers)
        self.assertEqual(202,created.status_code)
        current = self.client.get(path, headers=self.headers)
        self.assertEqual(200, current.status_code)
        self.assertEqual('queued',current.json()['status'])
        self.assertEqual(created.json()['directiveId'], current.json()['directiveId'])
        self.assertNotIn(data['apiKey'],current.text)
        self.repo.request_stop(current.json()['directiveId'])
        Supervisor(self.settings).tick()
        self.assertEqual(404,self.client.get(path,headers=self.headers).status_code)

    def test_attack_directive_is_admitted_and_replayed_with_immutable_type(self):
        data = payload()
        data['type'] = 'attaque_brutale'
        first = self.client.post('/v1/directives',json=data,headers=self.headers)
        self.assertEqual(202,first.status_code)
        self.assertEqual('attaque_brutale',first.json()['type'])
        again = self.client.post('/v1/directives',json=data,headers=self.headers)
        self.assertEqual(first.json()['directiveId'],again.json()['directiveId'])
        self.assertEqual(200,again.status_code)
        data['type'] = 'defense_etoile'
        self.assertEqual(409,self.client.post('/v1/directives',json=data,headers=self.headers).status_code)

    def test_admission_is_durable_without_game_calls_and_survives_http_restart(self):
        with patch('others_control.game_api.http_api.HttpOthersApi.get_fleet', side_effect=AssertionError('HTTP must not pilot')):
            response = self.submit_http()
        self.assertEqual(202, response.status_code, response.text)
        identifier = response.json()['directiveId']
        self.assertEqual('/v1/directives/'+identifier,response.headers['location'])
        self.assertEqual('queued',self.repo.get(identifier)['status'])
        self.assertIsNone(self.repo.get(identifier,private=True)['run_id'])
        with TestClient(create_app(self.settings,self.api_settings,probe_game=False)) as restarted:
            replay = restarted.post('/v1/directives',json=payload(),headers=self.headers)
        self.assertEqual(200,replay.status_code)
        self.assertEqual(identifier,replay.json()['directiveId'])
        self.assertNotIn('test-secret',response.text)
        self.assertNotIn('apiKey',response.text)

    def test_authentication_precedes_body_validation_and_keys_are_distinct(self):
        for headers in ({}, {'Authorization':'Bearer test-secret'}):
            response=self.client.post('/v1/directives',content='{'+'x'*70000,headers=headers)
            self.assertEqual(401,response.status_code)
            self.assertEqual('Bearer',response.headers['www-authenticate'])
        response=self.client.post('/v1/directives',content='x'*70000,headers=self.headers)
        self.assertEqual(413,response.status_code)

    def test_strict_validation_does_not_echo_input_secrets(self):
        cases=[]
        for field,value in [('extra','private-input'),('type','private-input'),('fleetId',45),('apiKey',False)]:
            data=payload(token='private-input'); data[field]=value; cases.append(data)
        for coordinates in ({'x':True,'y':0,'z':0},{'x':1,'y':0,'z':0},{'x':'2','y':0,'z':0}):
            data=payload(token='private-input'); data['targetSector']['relative']=coordinates; cases.append(data)
        for data in cases:
            response=self.client.post('/v1/directives',json=data,headers=self.headers)
            self.assertEqual(422,response.status_code,response.text)
            self.assertNotIn('private-input',response.text)
        malformed=self.client.post('/v1/directives',content='{"apiKey":"private-input"',headers={**self.headers,'Content-Type':'application/json'})
        self.assertEqual(422,malformed.status_code)
        self.assertNotIn('private-input',malformed.text)
        missing_key=self.client.post('/v1/directives',json=payload(),headers={'Authorization':self.headers['Authorization']})
        self.assertEqual(422,missing_key.status_code)

    def test_conflicts_and_concurrent_retries(self):
        with ThreadPoolExecutor(max_workers=2) as pool:
            responses=list(pool.map(lambda _: self.submit_http(),range(2)))
        self.assertEqual([200,202],sorted(r.status_code for r in responses))
        changed=self.submit_http(token='another-secret')
        self.assertEqual(409,changed.status_code)
        self.assertEqual('idempotency_conflict',changed.json()['error']['code'])
        headers={**self.headers,'Idempotency-Key':'another-mission'}
        conflict=self.client.post('/v1/directives',json=payload(token='other'),headers=headers)
        self.assertEqual('fleet_already_managed',conflict.json()['error']['code'])

    def test_follow_pagination_and_stop_are_durable_and_idempotent(self):
        identifier=self.submit_http().json()['directiveId']
        listing=self.client.get('/v1/directives?fleetId=fleet_a&limit=1',headers=self.headers)
        self.assertEqual(identifier,listing.json()['directives'][0]['directiveId'])
        self.assertEqual(1,listing.json()['nextOffset'])
        self.assertEqual([],self.client.get('/v1/directives?offset=1',headers=self.headers).json()['directives'])
        for _ in range(2):
            response=self.client.post('/v1/directives/'+identifier+'/stop',headers=self.headers)
            self.assertEqual(202,response.status_code)
            self.assertTrue(response.json()['stopRequested'])
        with ProcessLock(self.settings.locks,'fleet:'+self.settings.base_url+':fleet_a'):
            self.repo.release(identifier)
        self.assertEqual(200,self.client.post('/v1/directives/'+identifier+'/stop',headers=self.headers).status_code)
        replay=self.submit_http()
        self.assertEqual('stopped',replay.json()['status'])

    def test_health_is_local_and_requires_both_recent_heartbeat_and_real_lock(self):
        self.assertEqual(200,self.client.get('/health/live').status_code)
        self.assertEqual(503,self.client.get('/health/ready').status_code)
        publish(self.settings)
        self.assertEqual(503,self.client.get('/health/ready').status_code)
        with ProcessLock(self.settings.locks,'supervisor:'+self.settings.base_url):
            self.app.state.game='unavailable'
            response=self.client.get('/health/ready')
            self.assertEqual(200,response.status_code)
            self.assertEqual('unavailable',response.json()['game'])
            path=self.settings.database.parent/'supervisor.json'
            data=json.loads(path.read_text()); data['at']=time.time()-30; path.write_text(json.dumps(data))
            self.assertEqual(503,self.client.get('/health/ready').status_code)
        with TestClient(self.app,client=('192.0.2.1',123)) as external:
            self.assertEqual(403,external.get('/health/live',headers={'X-Forwarded-For':'127.0.0.1'}).status_code)

    def test_registry_failure_and_internal_errors_are_sanitized(self):
        with patch('others_control.api.app.Repository',side_effect=sqlite3.OperationalError('private-input')):
            response=self.submit_http()
            self.assertEqual(503,response.status_code)
            self.assertNotIn('private-input',response.text)
            self.assertEqual(200,self.client.get('/health/live').status_code)
            self.assertEqual(503,self.client.get('/health/ready').status_code)
        with patch('others_control.api.app.Repository',side_effect=RuntimeError('private-input')):
            response=self.submit_http()
            self.assertEqual(500,response.status_code)
            self.assertNotIn('private-input',response.text)

    def test_api_restart_does_not_stop_a_running_worker(self):
        identifier=self.submit_http().json()['directiveId']
        supervisor=Supervisor(self.settings,worker_target=fake_worker)
        self.addCleanup(self.shutdown,supervisor)
        self.spin(supervisor,lambda:self.repo.get(identifier)['status']=='running')
        pid=self.repo.get(identifier)['pid']
        with TestClient(create_app(self.settings,self.api_settings,probe_game=False)) as restarted:
            response=restarted.get('/v1/directives/'+identifier,headers=self.headers)
            self.assertEqual('running',response.json()['status'])
        self.assertEqual(pid,self.repo.get(identifier)['pid'])
        self.assertTrue(supervisor.children[identifier][0].is_alive())
        self.client.post('/v1/directives/'+identifier+'/stop',headers=self.headers)
        self.spin(supervisor,lambda:not supervisor.children)
        self.assertEqual('stopped',self.repo.get(identifier)['status'])

    def test_exported_openapi_matches_runtime_and_all_versions(self):
        root=Path(__file__).resolve().parents[3]
        contract=yaml.safe_load((root/'docs/openapi-others-control.yaml').read_text())
        self.assertEqual(self.app.openapi(),contract)
        for name in ('openapi.yaml','openapi-others.yaml'):
            self.assertEqual(contract['info']['version'],yaml.safe_load((root/'docs'/name).read_text())['info']['version'])

    def test_queue_capacity_and_invalid_queries(self):
        from dataclasses import replace
        app=create_app(replace(self.settings,max_queued=1),self.api_settings,probe_game=False)
        with TestClient(app) as client:
            self.assertEqual(202,client.post('/v1/directives',json=payload(),headers=self.headers).status_code)
            response=client.post('/v1/directives',json=payload('fleet_b'),headers={**self.headers,'Idempotency-Key':'b'})
            self.assertEqual(503,response.status_code)
            self.assertEqual('queue_full',response.json()['error']['code'])
        self.assertEqual(422,self.client.get('/v1/directives?limit=501',headers=self.headers).status_code)
        self.assertEqual(404,self.client.get('/v1/directives/absent',headers=self.headers).status_code)
