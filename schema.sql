CREATE TABLE IF NOT EXISTS tracker_state (
  id TEXT PRIMARY KEY,
  payload TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS state_versions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  payload TEXT NOT NULL,
  source TEXT NOT NULL DEFAULT 'manual',
  note TEXT DEFAULT '',
  account_count INTEGER DEFAULT 0,
  history_count INTEGER DEFAULT 0,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS agent_tokens (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  label TEXT NOT NULL,
  token_hash TEXT NOT NULL UNIQUE,
  token_prefix TEXT NOT NULL,
  scope TEXT NOT NULL DEFAULT 'write',
  expires_at TEXT,
  last_used_at TEXT,
  created_at TEXT NOT NULL
);
