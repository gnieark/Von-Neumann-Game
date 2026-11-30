"""Budget HTTP et file équitable partagés par les processus d'un même token."""

from math import isfinite
import uuid


class SharedRateLimiter:
    def __init__(self, repository, token, *, interval=None, wait=None, priority=1):
        self.repo = repository
        self.identity = repository.secrets.fingerprint({'server': repository.settings.base_url, 'token': token})
        self.interval = interval if interval is not None else repository.settings.request_interval
        if not isfinite(self.interval) or self.interval <= 0:
            raise ValueError('invalid_request_interval')
        self.wait = wait or __import__('time').sleep
        self.priority = priority

    def acquire(self):
        owner = uuid.uuid4().hex
        now = self.repo.clock()
        with self.repo.transaction() as db:
            db.execute('INSERT OR IGNORE INTO rate_budgets(identity) VALUES (?)', (self.identity,))
            db.execute('INSERT INTO rate_waiters(identity,owner,priority,created_at,expires_at) VALUES (?,?,?,?,?)',
                       (self.identity, owner, self.priority, now, now + 30))
        try:
            while True:
                self.wait(0)  # interruption / parent perdu avant toute admission
                with self.repo.transaction() as db:
                    now = self.repo.clock()
                    db.execute('DELETE FROM rate_waiters WHERE expires_at<?', (now,))
                    db.execute('INSERT OR IGNORE INTO rate_waiters(identity,owner,priority,created_at,expires_at) VALUES (?,?,?,?,?)',
                               (self.identity, owner, self.priority, now, now + 30))
                    db.execute('UPDATE rate_waiters SET expires_at=? WHERE owner=?', (now + 30, owner))
                    head = db.execute('''SELECT owner FROM rate_waiters WHERE identity=?
                        ORDER BY CASE WHEN created_at<=? THEN 0 ELSE priority END,ticket LIMIT 1''', (self.identity, now - 5)).fetchone()
                    budget = db.execute('SELECT next_at,blocked_until FROM rate_budgets WHERE identity=?', (self.identity,)).fetchone()
                    if head and head[0] == owner and now >= max(budget):
                        db.execute('UPDATE rate_budgets SET next_at=? WHERE identity=?', (now + self.interval, self.identity))
                        db.execute('DELETE FROM rate_waiters WHERE owner=?', (owner,))
                        return
                self.wait(0.2)
        finally:
            with self.repo.transaction() as db:
                db.execute('DELETE FROM rate_waiters WHERE owner=?', (owner,))

    def pause(self, seconds):
        if not isfinite(seconds) or seconds <= 0:
            return
        with self.repo.transaction() as db:
            db.execute('''INSERT INTO rate_budgets(identity,blocked_until) VALUES (?,?)
                          ON CONFLICT(identity) DO UPDATE SET blocked_until=max(blocked_until,excluded.blocked_until)''',
                       (self.identity, self.repo.clock() + seconds))

    def observe(self, headers):
        if headers is None:
            return
        try:
            remaining = float(headers.get('X-RateLimit-Remaining'))
            reset = float(headers.get('X-RateLimit-Reset'))
            if isfinite(remaining) and isfinite(reset) and remaining <= 0:
                self.pause(max(0, reset - self.repo.clock()))
        except (ValueError, TypeError):
            pass
