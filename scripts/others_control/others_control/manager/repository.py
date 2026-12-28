"""Registre SQLite local : admission atomique, état et propriété des workers."""

from contextlib import contextmanager
from importlib.resources import files
import json
import os
import re
import sqlite3
import time
import uuid

from others_control.game_api.geometry import parse_coordinates
from others_control.game_api.errors import ApiContractError
from others_control.state.secrets import SecretStore, canonical
from .errors import ManagerError

TERMINAL = {'stopped', 'failed', 'succeeded'}
PUBLIC = ('id', 'fleet_id', 'strategy', 'status', 'phase', 'stop_requested', 'created_at',
          'updated_at', 'next_retry_at', 'attempts', 'heartbeat_at', 'progress_at', 'pid')


class Repository:
    def __init__(self, settings, *, clock=time.time):
        self.settings = settings
        self.clock = clock
        self.secrets = SecretStore(settings.key_file)
        with self.connect() as db:
            if db.execute('PRAGMA user_version').fetchone()[0] != 1:
                raise ManagerError('registry_schema_mismatch')
            metadata = dict(db.execute('SELECT name,value FROM metadata'))
            if metadata != {'instance': settings.base_url, 'key_id': self.secrets.identity}:
                raise ManagerError('registry_identity_mismatch')

    @staticmethod
    def initialize(settings):
        secrets = SecretStore(settings.key_file)
        path = settings.database
        path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
        os.close(fd)
        # Failure leaves an explicit invalid registry to inspect; never silently recreate it.
        db = sqlite3.connect(path)
        try:
            db.execute('PRAGMA journal_mode=WAL')
            db.execute('PRAGMA synchronous=FULL')
            db.executescript('BEGIN IMMEDIATE;\n' + files('others_control.manager').joinpath('schema.sql').read_text())
            db.executemany('INSERT INTO metadata VALUES (?,?)',
                           [('instance', settings.base_url), ('key_id', secrets.identity)])
            db.commit()
        finally:
            db.close()

    @contextmanager
    def connect(self):
        # mode=rw is deliberate: opening a missing registry must not create one.
        db = sqlite3.connect(self.settings.database.resolve().as_uri() + '?mode=rw', uri=True,
                             timeout=5, isolation_level=None)
        db.row_factory = sqlite3.Row
        db.execute('PRAGMA foreign_keys=ON')
        db.execute('PRAGMA synchronous=FULL')
        try:
            yield db
        finally:
            db.close()

    @contextmanager
    def transaction(self):
        with self.connect() as db:
            db.execute('BEGIN IMMEDIATE')
            try:
                yield db
                db.commit()
            except BaseException:
                db.rollback()
                raise

    @staticmethod
    def validate(payload):
        if not isinstance(payload, dict) or set(payload) != {'apiKey', 'fleetId', 'type', 'targetSector'}:
            raise ManagerError('invalid_directive')
        token, fleet = payload['apiKey'], payload['fleetId']
        if not isinstance(token, str) or not token or len(token) > 4096 or any(ord(c) < 33 or ord(c) > 126 for c in token):
            raise ManagerError('invalid_api_key')
        if not isinstance(fleet, str) or re.fullmatch(r'fleet_[A-Za-z0-9_-]{1,100}', fleet) is None:
            raise ManagerError('invalid_fleet_id')
        if payload['type'] not in ('defense_etoile', 'attaque_brutale', 'attaque_brutale_avec_desengagement'):
            raise ManagerError('unknown_strategy')
        target = payload['targetSector']
        if not isinstance(target, dict) or set(target) != {'frame', 'relative'} or target['frame'] != 'owner_home':
            raise ManagerError('invalid_target_frame')
        if not isinstance(target['relative'], dict) or set(target['relative']) != {'x', 'y', 'z'}:
            raise ManagerError('invalid_target')
        try:
            coords = parse_coordinates(target['relative'], 'targetSector.relative')
            if any(abs(c) > 2**31 - 1 for c in coords):
                raise ValueError()
        except (ApiContractError, ValueError):
            raise ManagerError('invalid_target') from None

    def submit(self, payload, key, *, emitter='local'):
        self.validate(payload)
        if not isinstance(key, str) or not 1 <= len(key) <= 128 or any(ord(c) < 33 or ord(c) > 126 for c in key):
            raise ManagerError('invalid_idempotency_key')
        if not isinstance(emitter, str) or not emitter or len(emitter) > 128:
            raise ManagerError('invalid_emitter')
        fingerprint = self.secrets.fingerprint(payload)
        now = self.clock()
        with self.transaction() as db:
            existing = db.execute('SELECT * FROM directives WHERE emitter=? AND idempotency_key=?', (emitter, key)).fetchone()
            if existing:
                if existing['fingerprint'] != fingerprint:
                    raise ManagerError('idempotency_conflict')
                return self.public(existing), False
            active = db.execute("SELECT 1 FROM directives WHERE fleet_id=? AND status NOT IN ('stopped','failed','succeeded')", (payload['fleetId'],)).fetchone()
            if active:
                raise ManagerError('fleet_already_managed')
            if db.execute("SELECT count(*) FROM directives WHERE status='queued'").fetchone()[0] >= self.settings.max_queued:
                raise ManagerError('queue_full')
            identifier = 'directive_' + uuid.uuid4().hex
            secret_id = 'secret_' + uuid.uuid4().hex
            ciphertext = self.secrets.encrypt(payload['apiKey'], self.settings.base_url + ':' + identifier)
            db.execute('INSERT INTO secrets VALUES (?,?)', (secret_id, ciphertext))
            db.execute('''INSERT INTO directives
                (id,emitter,idempotency_key,fingerprint,fleet_id,strategy,target,secret_id,status,phase,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?, 'queued','pending_validation',?,?)''',
                (identifier, emitter, key, fingerprint, payload['fleetId'], payload['type'], canonical(payload['targetSector']), secret_id, now, now))
            row = db.execute('SELECT * FROM directives WHERE id=?', (identifier,)).fetchone()
            return self.public(row), True

    @staticmethod
    def public(row):
        result = {key: row[key] for key in PUBLIC}
        result['targetSector'] = json.loads(row['target'])
        return result

    def get(self, identifier, *, private=False):
        with self.connect() as db:
            row = db.execute('SELECT * FROM directives WHERE id=?', (identifier,)).fetchone()
            if row is None:
                raise ManagerError('directive_not_found')
            if private:
                return dict(row)
            result = self.public(row)
            result['currentSector'] = None
            state = db.execute('SELECT snapshot FROM fleet_state WHERE fleet_id=?', (row['fleet_id'],)).fetchone()
            if state and state['snapshot']:
                from others_control.state.tactical import decode, validate_snapshot
                try:
                    data = decode(json.loads(state['snapshot']))
                    if data.get('version') != 3:
                        raise ManagerError('tactical_migration_required')
                    validate_snapshot(data)
                    installation = data['installation']
                    if data['attack'] is not None and data['attack'].directive_id == identifier:
                        installation = data['attack']
                    if installation is not None and installation.directive_id == identifier and installation.current is not None:
                        result['currentSector'] = {'frame': 'owner_home', 'relative': dict(zip(('x', 'y', 'z'), installation.current))}
                except (ValueError, KeyError, TypeError, AttributeError):
                    raise ManagerError('invalid_tactical_state') from None
            return result

    def current(self, fleet_id):
        with self.connect() as db:
            row = db.execute("""SELECT id FROM directives WHERE fleet_id=?
                AND status NOT IN ('stopped','failed','succeeded')""", (fleet_id,)).fetchone()
        if row is None:
            return None
        directive = self.get(row['id'])
        return None if directive['status'] in TERMINAL else directive

    def list(self, fleet_id=None, *, limit=100, offset=0):
        if type(limit) is not int or not 1 <= limit <= 500 or type(offset) is not int or offset < 0:
            raise ManagerError('invalid_pagination')
        with self.connect() as db:
            rows = db.execute('SELECT * FROM directives WHERE (? IS NULL OR fleet_id=?) ORDER BY created_at,id LIMIT ? OFFSET ?',
                              (fleet_id, fleet_id, limit, offset))
            return [self.public(row) for row in rows]

    def token(self, identifier):
        with self.connect() as db:
            row = db.execute('SELECT ciphertext FROM secrets JOIN directives ON secrets.id=secret_id WHERE directives.id=?', (identifier,)).fetchone()
            if row is None:
                raise ManagerError('directive_not_found')
            return self.secrets.decrypt(row[0], self.settings.base_url + ':' + identifier)

    def request_stop(self, identifier):
        with self.transaction() as db:
            row = db.execute('SELECT * FROM directives WHERE id=?', (identifier,)).fetchone()
            if row is None:
                raise ManagerError('directive_not_found')
            if row['status'] not in TERMINAL:
                db.execute("UPDATE directives SET stop_requested=1,status='stopping',updated_at=? WHERE id=?", (self.clock(), identifier))
        return self.get(identifier)

    def claim(self, identifier, run_id):
        with self.transaction() as db:
            row = db.execute('SELECT * FROM directives WHERE id=?', (identifier,)).fetchone()
            if row is None or row['run_id'] or row['status'] not in {'queued', 'retry_wait'} or row['stop_requested'] or row['next_retry_at'] > self.clock():
                raise ManagerError('directive_not_claimable')
            db.execute("UPDATE directives SET status='starting',phase='reconciling',run_id=?,pid=NULL,outcome=NULL,attempts=attempts+1,updated_at=? WHERE id=?",
                       (run_id, self.clock(), identifier))

    def worker_update(self, identifier, run_id, *, status=None, phase=None, outcome=None, pid=None, progress=False, next_retry_at=None):
        with self.transaction() as db:
            row = db.execute('SELECT * FROM directives WHERE id=? AND run_id=?', (identifier, run_id)).fetchone()
            if row is None:
                raise ManagerError('worker_ownership_lost')
            now = self.clock()
            retry_at = next_retry_at if next_retry_at is not None else (0 if status == 'running' else row['next_retry_at'])
            # A stop requested by the caller must never be overwritten by a heartbeat.
            new_status = 'stopping' if row['stop_requested'] else (status or row['status'])
            db.execute('''UPDATE directives SET status=?,phase=?,outcome=?,pid=?,heartbeat_at=?,updated_at=?,progress_at=?,next_retry_at=? WHERE id=?''',
                       (new_status, phase or row['phase'], outcome or row['outcome'], pid or row['pid'], now, now,
                        now if progress else row['progress_at'], retry_at, identifier))
            return bool(row['stop_requested'])

    def release(self, identifier, *, crashed=False):
        """Only called by the supervisor AFTER join and acquisition of the fleet lock."""
        with self.transaction() as db:
            row = db.execute('SELECT * FROM directives WHERE id=?', (identifier,)).fetchone()
            if row is None or row['status'] in TERMINAL:
                return
            pending = db.execute("SELECT 1 FROM commands WHERE fleet_id=? AND status='pending' LIMIT 1", (row['fleet_id'],)).fetchone()
            state = db.execute('SELECT dirty FROM fleet_state WHERE fleet_id=?', (row['fleet_id'],)).fetchone()
            dirty = state and state[0]
            if row['phase'] == 'fleet_gone' and row['outcome'] == 'failed':
                status, phase = 'failed', 'fleet_gone'
            elif pending or dirty:
                status, phase = 'blocked', 'uncertain_command' if pending else 'incomplete_cycle'
            elif row['stop_requested'] or row['outcome'] == 'stopped':
                status, phase = 'stopped', 'stopped'
            elif row['outcome'] == 'blocked':
                status, phase = 'blocked', row['phase']
            elif row['outcome'] in {'failed', 'succeeded'}:
                status, phase = row['outcome'], row['phase']
            elif row['status'] == 'blocked' and not crashed:
                status, phase = 'blocked', row['phase']
            else:
                status, phase = 'retry_wait', 'worker_exited' if crashed else 'retry_wait'
            retry = self.clock() + min(300, 5 * 2 ** min(row['attempts'], 6)) if status == 'retry_wait' else 0
            db.execute('''UPDATE directives SET status=?,phase=?,run_id=NULL,pid=NULL,outcome=NULL,
                          next_retry_at=?,updated_at=? WHERE id=?''', (status, phase, retry, self.clock(), identifier))

    def candidates(self):
        with self.connect() as db:
            return [dict(row) for row in db.execute("SELECT * FROM directives WHERE status NOT IN ('stopped','failed','succeeded') ORDER BY created_at,id")]
