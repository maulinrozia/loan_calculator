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
