from __future__ import annotations

import logging
import sqlite3
import time
from contextlib import closing, contextmanager
from typing import Iterator

from .config import get_config

logger = logging.getLogger(__name__)


def connect() -> sqlite3.Connection:
    cfg = get_config()
    conn = sqlite3.connect(cfg.db_path, timeout=30.0, isolation_level=None, check_same_thread=False)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode = WAL")
    conn.execute("PRAGMA synchronous = NORMAL")
    conn.execute("PRAGMA foreign_keys = ON")
    conn.execute("PRAGMA busy_timeout = 15000")
    conn.execute("PRAGMA temp_store = MEMORY")
    return conn


def schema_ready(conn: sqlite3.Connection) -> bool:
    try:
        row = conn.execute(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('domains', 'settings', 'tlds')"
        ).fetchall()
        return len(row) >= 3
    except sqlite3.Error:
        return False


def wait_for_schema(timeout: float = 90.0) -> None:
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        try:
            with closing(connect()) as conn:
                if schema_ready(conn):
                    return
        except sqlite3.Error as exc:
            logger.warning("Database not ready yet: %s", exc)
        time.sleep(2)
    raise RuntimeError("Database schema is not ready. Check php migrations.")


def load_settings(conn: sqlite3.Connection) -> dict[str, str]:
    try:
        rows = conn.execute("SELECT key, value FROM settings").fetchall()
    except sqlite3.Error:
        return {}
    return {str(row["key"]): "" if row["value"] is None else str(row["value"]) for row in rows}


def set_setting(conn: sqlite3.Connection, key: str, value: str) -> None:
    from .domain_utils import now_iso

    conn.execute(
        "INSERT INTO settings (key, value, updated_at) VALUES (?, ?, ?) "
        "ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at",
        (key, value, now_iso()),
    )


def load_tlds(conn: sqlite3.Connection, only_enabled: bool = True) -> list[sqlite3.Row]:
    query = "SELECT * FROM tlds"
    if only_enabled:
        query += " WHERE enabled = 1"
    query += " ORDER BY tld"
    return conn.execute(query).fetchall()


def get_tld(conn: sqlite3.Connection, tld: str) -> sqlite3.Row | None:
    return conn.execute("SELECT * FROM tlds WHERE tld = ?", (tld.lower(),)).fetchone()


def tld_config(conn: sqlite3.Connection, tld: str) -> dict[str, str | bool | None]:
    row = get_tld(conn, tld)
    if row is None:
        return {"tld": tld, "rdap_url": None, "whois_server": None, "enabled": False}
    return {
        "tld": str(row["tld"]),
        "rdap_url": row["rdap_url"],
        "whois_server": row["whois_server"],
        "enabled": bool(row["enabled"]),
    }


@contextmanager
def transaction(conn: sqlite3.Connection) -> Iterator[sqlite3.Connection]:
    conn.execute("BEGIN IMMEDIATE")
    try:
        yield conn
        conn.execute("COMMIT")
    except BaseException:
        try:
            conn.execute("ROLLBACK")
        except sqlite3.Error:
            pass
        raise


def retry_locked(func, attempts: int = 5, base_delay: float = 0.4):
    last: Exception | None = None
    for attempt in range(attempts):
        try:
            return func()
        except sqlite3.OperationalError as exc:
            if "locked" not in str(exc).lower() and "busy" not in str(exc).lower():
                raise
            last = exc
            time.sleep(base_delay * (2 ** attempt))
    if last:
        raise last
