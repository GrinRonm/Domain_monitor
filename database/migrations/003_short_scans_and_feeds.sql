-- Short-domain availability scans and automatic expiring-domain feeds.

CREATE TABLE IF NOT EXISTS short_scans (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    tld         TEXT NOT NULL,
    length      INTEGER NOT NULL CHECK (length BETWEEN 1 AND 8),
    mode        TEXT NOT NULL DEFAULT 'dns' CHECK (mode IN ('dns', 'rdap')),
    status      TEXT NOT NULL DEFAULT 'pending'
                CHECK (status IN ('pending', 'running', 'paused', 'completed', 'failed')),
    cursor      INTEGER NOT NULL DEFAULT 0,
    total       INTEGER NOT NULL,
    checked     INTEGER NOT NULL DEFAULT 0,
    available   INTEGER NOT NULL DEFAULT 0,
    registered  INTEGER NOT NULL DEFAULT 0,
    errors      INTEGER NOT NULL DEFAULT 0,
    started_at  TEXT,
    finished_at TEXT,
    last_error  TEXT,
    created_at  TEXT NOT NULL,
    updated_at  TEXT NOT NULL,
    UNIQUE (tld, length)
);

CREATE INDEX IF NOT EXISTS idx_short_scans_status ON short_scans(status, updated_at);

CREATE TABLE IF NOT EXISTS short_domains (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    scan_id     INTEGER NOT NULL REFERENCES short_scans(id) ON DELETE CASCADE,
    domain      TEXT NOT NULL UNIQUE,
    tld         TEXT NOT NULL,
    label       TEXT NOT NULL,
    length      INTEGER NOT NULL,
    status      TEXT NOT NULL CHECK (status IN ('available', 'registered', 'unknown')),
    confidence  TEXT NOT NULL DEFAULT 'dns' CHECK (confidence IN ('dns', 'rdap')),
    checked_at  TEXT NOT NULL,
    verified_at TEXT,
    created_at  TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_short_domains_lookup
    ON short_domains(tld, length, status, confidence);
CREATE INDEX IF NOT EXISTS idx_short_domains_scan
    ON short_domains(scan_id, status);
CREATE INDEX IF NOT EXISTS idx_short_domains_verify
    ON short_domains(status, confidence, verified_at);

CREATE TABLE IF NOT EXISTS expiring_feeds (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    name             TEXT NOT NULL UNIQUE,
    url              TEXT NOT NULL,
    config           TEXT,
    enabled          INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    interval_minutes INTEGER NOT NULL DEFAULT 360,
    last_run_at      TEXT,
    last_success_at  TEXT,
    last_error       TEXT,
    last_found       INTEGER NOT NULL DEFAULT 0,
    last_added       INTEGER NOT NULL DEFAULT 0,
    last_checked     INTEGER NOT NULL DEFAULT 0,
    created_at       TEXT NOT NULL,
    updated_at       TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_expiring_feeds_due
    ON expiring_feeds(enabled, last_run_at);

INSERT OR IGNORE INTO expiring_feeds (name, url, config, enabled, interval_minutes, created_at, updated_at) VALUES
    ('WhoisFreaks: expired domains',
     'https://raw.githubusercontent.com/WhoisFreaks/daily-expired-and-dropped-domains/main/0-latest-free-expired-domains.csv',
     '{"format":"plain","limit":2000}', 1, 360,
     strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('WhoisFreaks: dropped domains',
     'https://raw.githubusercontent.com/WhoisFreaks/daily-expired-and-dropped-domains/main/0-latest-free-dropped-domains.csv',
     '{"format":"plain","limit":2000}', 0, 360,
     strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now'));

INSERT OR IGNORE INTO settings (key, value, updated_at) VALUES
    ('expiring_auto_enabled', '1', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('expiring_feed_interval_minutes', '360', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('expiring_feed_limit', '2000', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('expiring_feed_check_limit', '50', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('short_scan_enabled', '1', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('short_scan_mode', 'dns', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('short_scan_batch_dns', '200', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('short_scan_batch_rdap', '20', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('short_scan_concurrency', '40', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('short_scan_verify_batch', '5', strftime('%Y-%m-%dT%H:%M:%SZ','now'));
