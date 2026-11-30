CREATE TABLE metadata (name TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE secrets (id TEXT PRIMARY KEY, ciphertext BLOB NOT NULL);
CREATE TABLE directives (
 id TEXT PRIMARY KEY, emitter TEXT NOT NULL, idempotency_key TEXT NOT NULL,
 fingerprint TEXT NOT NULL, fleet_id TEXT NOT NULL, strategy TEXT NOT NULL,
 target TEXT NOT NULL, secret_id TEXT NOT NULL REFERENCES secrets(id),
 status TEXT NOT NULL CHECK(status IN ('queued','starting','running','retry_wait','blocked','stopping','stopped','failed','succeeded')),
 phase TEXT NOT NULL, stop_requested INTEGER NOT NULL DEFAULT 0,
 created_at REAL NOT NULL, updated_at REAL NOT NULL, next_retry_at REAL NOT NULL DEFAULT 0,
 attempts INTEGER NOT NULL DEFAULT 0, heartbeat_at REAL, progress_at REAL,
 run_id TEXT, pid INTEGER, outcome TEXT,
 UNIQUE(emitter, idempotency_key)
);
CREATE UNIQUE INDEX one_directive_per_fleet ON directives(fleet_id)
 WHERE status NOT IN ('stopped','failed','succeeded');
CREATE TABLE fleet_state (
 fleet_id TEXT PRIMARY KEY, snapshot TEXT, dirty INTEGER NOT NULL DEFAULT 0,
 cycle_id TEXT, updated_at REAL NOT NULL
);
CREATE TABLE commands (
 id INTEGER PRIMARY KEY AUTOINCREMENT, fleet_id TEXT NOT NULL, directive_id TEXT,
 cycle_id TEXT, request_key TEXT NOT NULL, method TEXT NOT NULL, path TEXT NOT NULL,
 body TEXT NOT NULL, status TEXT NOT NULL CHECK(status IN ('pending','accepted','rejected')),
 response TEXT, action_id TEXT, created_at REAL NOT NULL, updated_at REAL NOT NULL,
 UNIQUE(fleet_id, request_key)
);
CREATE INDEX fleet_pending_commands ON commands(fleet_id,status);
CREATE TABLE rate_budgets (
 identity TEXT PRIMARY KEY, next_at REAL NOT NULL DEFAULT 0, blocked_until REAL NOT NULL DEFAULT 0
);
CREATE TABLE rate_waiters (
 ticket INTEGER PRIMARY KEY AUTOINCREMENT, identity TEXT NOT NULL,
 owner TEXT NOT NULL UNIQUE, priority INTEGER NOT NULL, created_at REAL NOT NULL, expires_at REAL NOT NULL
);
CREATE INDEX rate_queue ON rate_waiters(identity,ticket);
PRAGMA user_version=1;
