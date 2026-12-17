"""Journal des intentions sortantes : aucune répétition d'une issue inconnue."""

import json
from others_control.state.secrets import canonical
from .errors import ManagerError, StopRequested


class CommandJournal:
    def __init__(self, repository, directive_id, run_id):
        self.repo = repository
        self.directive_id = directive_id
        self.run_id = run_id
        self.fleet_id = repository.get(directive_id)['fleet_id']

    def prepare(self, method, path, body, key):
        if not key:
            raise ManagerError('command_idempotency_required')
        with self.repo.transaction() as db:
            owner = db.execute('SELECT run_id,stop_requested FROM directives WHERE id=?', (self.directive_id,)).fetchone()
            if owner is None or owner['run_id'] != self.run_id:
                raise ManagerError('worker_ownership_lost')
            if owner['stop_requested']:
                raise StopRequested()
            existing = db.execute('SELECT * FROM commands WHERE fleet_id=? AND request_key=?', (self.fleet_id, key)).fetchone()
            body_json = canonical(body)
            if existing:
                if (existing['method'], existing['path'], existing['body']) != (method, path, body_json):
                    raise ManagerError('command_key_conflict')
                if existing['status'] == 'pending':
                    raise ManagerError('uncertain_command')
                if existing['status'] == 'accepted':
                    return json.loads(existing['response'])
            state = db.execute('SELECT cycle_id FROM fleet_state WHERE fleet_id=?', (self.fleet_id,)).fetchone()
            if state is None:
                raise ManagerError('cycle_not_started')
            now = self.repo.clock()
            db.execute('''INSERT INTO commands
                (fleet_id,directive_id,cycle_id,request_key,method,path,body,status,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,'pending',?,?)
                ON CONFLICT(fleet_id,request_key) DO UPDATE SET status='pending',response=NULL,action_id=NULL,
                cycle_id=excluded.cycle_id,directive_id=excluded.directive_id,updated_at=excluded.updated_at''',
                (self.fleet_id, self.directive_id, state['cycle_id'], key, method, path, body_json, now, now))
            db.execute('UPDATE fleet_state SET dirty=1,updated_at=? WHERE fleet_id=?', (now, self.fleet_id))
        return None

    def finish(self, key, response=None, *, rejected=False):
        with self.repo.transaction() as db:
            action = response.get('action') if isinstance(response, dict) else None
            action_id = action.get('id') if isinstance(action, dict) else None
            db.execute('''UPDATE commands SET status=?,response=?,action_id=?,updated_at=?
                          WHERE fleet_id=? AND request_key=? AND status='pending' ''',
                       ('rejected' if rejected else 'accepted', canonical(response) if response is not None else None,
                        action_id, self.repo.clock(), self.fleet_id, key))

    def pending(self):
        with self.repo.connect() as db:
            return [dict(row) for row in db.execute("SELECT * FROM commands WHERE fleet_id=? AND status='pending'", (self.fleet_id,))]
