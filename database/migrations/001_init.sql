-- Domain Monitor — initial schema
-- SQLite 3.35+, WAL mode is configured by the application.

CREATE TABLE IF NOT EXISTS schema_migrations (
    version     TEXT PRIMARY KEY,
    applied_at  TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS tlds (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    tld          TEXT NOT NULL UNIQUE,
    rdap_url     TEXT,
    whois_server TEXT,
    enabled      INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    created_at   TEXT NOT NULL,
    updated_at   TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS sources (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    name            TEXT NOT NULL UNIQUE,
    type            TEXT NOT NULL CHECK (type IN ('rdap', 'whois', 'dataset', 'list', 'custom')),
    url             TEXT,
    description     TEXT,
    enabled         INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    is_discovery    INTEGER NOT NULL DEFAULT 0 CHECK (is_discovery IN (0, 1)),
    config          TEXT,
    last_run_at     TEXT,
    last_success_at TEXT,
    last_error      TEXT,
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS registrars (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    name       TEXT NOT NULL UNIQUE,
    iana_id    TEXT,
    country    TEXT,
    website    TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS domains (
    id                    INTEGER PRIMARY KEY AUTOINCREMENT,
    domain                TEXT NOT NULL UNIQUE,
    tld                   TEXT NOT NULL REFERENCES tlds(tld) ON UPDATE CASCADE,
    status                TEXT NOT NULL DEFAULT 'unknown'
                          CHECK (status IN ('available', 'registered', 'expiring', 'expired', 'unknown', 'error')),
    available             INTEGER CHECK (available IN (0, 1) OR available IS NULL),
    registration_date     TEXT,
    updated_date          TEXT,
    expiration_date       TEXT,
    deletion_date         TEXT,
    redemption_until      TEXT,
    registrar_id          INTEGER REFERENCES registrars(id) ON DELETE SET NULL,
    dnssec                INTEGER CHECK (dnssec IN (0, 1) OR dnssec IS NULL),
    source                TEXT,
    rdap_url              TEXT,
    whois_server          TEXT,
    last_checked_at       TEXT,
    next_check_at         TEXT,
    last_error            TEXT,
    consecutive_failures  INTEGER NOT NULL DEFAULT 0,
    check_count           INTEGER NOT NULL DEFAULT 0,
    monitored             INTEGER NOT NULL DEFAULT 1 CHECK (monitored IN (0, 1)),
    discovered_source_id  INTEGER REFERENCES sources(id) ON DELETE SET NULL,
    discovered_at         TEXT,
    raw_source            TEXT,
    created_at            TEXT NOT NULL,
    updated_at            TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_domains_tld ON domains(tld);
CREATE INDEX IF NOT EXISTS idx_domains_status ON domains(status);
CREATE INDEX IF NOT EXISTS idx_domains_expiration ON domains(expiration_date);
CREATE INDEX IF NOT EXISTS idx_domains_next_check ON domains(next_check_at);
CREATE INDEX IF NOT EXISTS idx_domains_available ON domains(available);
CREATE INDEX IF NOT EXISTS idx_domains_monitored ON domains(monitored, next_check_at);
CREATE INDEX IF NOT EXISTS idx_domains_last_checked ON domains(last_checked_at);
CREATE INDEX IF NOT EXISTS idx_domains_registrar ON domains(registrar_id);

CREATE TABLE IF NOT EXISTS domain_statuses (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id  INTEGER NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
    status     TEXT NOT NULL,
    source     TEXT,
    created_at TEXT NOT NULL,
    UNIQUE (domain_id, status)
);

CREATE INDEX IF NOT EXISTS idx_domain_statuses_domain ON domain_statuses(domain_id);

CREATE TABLE IF NOT EXISTS domain_checks (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id         INTEGER NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
    checked_at        TEXT NOT NULL,
    status            TEXT NOT NULL,
    available         INTEGER,
    success           INTEGER NOT NULL DEFAULT 1 CHECK (success IN (0, 1)),
    source            TEXT,
    duration_ms       INTEGER,
    error             TEXT,
    registration_date TEXT,
    expiration_date   TEXT,
    updated_date      TEXT,
    raw_snapshot      TEXT
);

CREATE INDEX IF NOT EXISTS idx_checks_domain_date ON domain_checks(domain_id, checked_at DESC);
CREATE INDEX IF NOT EXISTS idx_checks_date ON domain_checks(checked_at DESC);
CREATE INDEX IF NOT EXISTS idx_checks_success ON domain_checks(success);

CREATE TABLE IF NOT EXISTS domain_history (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id   INTEGER NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
    changed_at  TEXT NOT NULL,
    change_type TEXT NOT NULL,
    field_name  TEXT,
    old_value   TEXT,
    new_value   TEXT,
    source      TEXT
);

CREATE INDEX IF NOT EXISTS idx_history_domain_date ON domain_history(domain_id, changed_at DESC);
CREATE INDEX IF NOT EXISTS idx_history_type ON domain_history(change_type);

CREATE TABLE IF NOT EXISTS dns_records (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id  INTEGER NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
    record_type TEXT NOT NULL,
    name       TEXT NOT NULL,
    value      TEXT NOT NULL,
    ttl        INTEGER,
    priority   INTEGER,
    source     TEXT,
    fetched_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_dns_domain_type ON dns_records(domain_id, record_type);

CREATE TABLE IF NOT EXISTS discovery_jobs (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id        INTEGER NOT NULL REFERENCES sources(id) ON DELETE CASCADE,
    status           TEXT NOT NULL DEFAULT 'pending'
                     CHECK (status IN ('pending', 'running', 'completed', 'failed', 'cancelled')),
    params           TEXT,
    domains_found    INTEGER NOT NULL DEFAULT 0,
    domains_added    INTEGER NOT NULL DEFAULT 0,
    domains_checked  INTEGER NOT NULL DEFAULT 0,
    error            TEXT,
    started_at       TEXT,
    finished_at      TEXT,
    created_at       TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_jobs_status ON discovery_jobs(status, created_at);
CREATE INDEX IF NOT EXISTS idx_jobs_source ON discovery_jobs(source_id);

CREATE TABLE IF NOT EXISTS check_queue (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id    INTEGER NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
    reason       TEXT NOT NULL DEFAULT 'manual',
    status       TEXT NOT NULL DEFAULT 'pending'
                 CHECK (status IN ('pending', 'running', 'done', 'failed', 'cancelled')),
    priority     INTEGER NOT NULL DEFAULT 5,
    attempts     INTEGER NOT NULL DEFAULT 0,
    available_at TEXT NOT NULL,
    last_error   TEXT,
    created_at   TEXT NOT NULL,
    updated_at   TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_queue_due ON check_queue(status, available_at, priority);
CREATE INDEX IF NOT EXISTS idx_queue_domain ON check_queue(domain_id);

CREATE TABLE IF NOT EXISTS settings (
    key        TEXT PRIMARY KEY,
    value      TEXT,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS watchlist (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id  INTEGER NOT NULL UNIQUE REFERENCES domains(id) ON DELETE CASCADE,
    note       TEXT,
    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_watchlist_created ON watchlist(created_at DESC);

CREATE TABLE IF NOT EXISTS rate_limits (
    key          TEXT PRIMARY KEY,
    count        INTEGER NOT NULL DEFAULT 0,
    window_start INTEGER NOT NULL,
    blocked_until INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS admin_audit (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    action     TEXT NOT NULL,
    details    TEXT,
    ip         TEXT,
    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_audit_date ON admin_audit(created_at DESC);
