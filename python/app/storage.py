from __future__ import annotations

import json
import logging
import sqlite3
from typing import Any

from . import db
from .domain_utils import days_until, next_check_iso, now_iso, truncate

logger = logging.getLogger(__name__)

HISTORY_FIELDS = (
    ("expiration_date", "expiration", "expiration_date"),
    ("registration_date", "registration", "registration_date"),
    ("updated_date", "updated", "updated_date"),
    ("deletion_date", "deletion", "deletion_date"),
    ("redemption_until", "redemption", "redemption_until"),
)


def _text(value: object) -> str | None:
    if value is None:
        return None
    text = str(value).strip()
    return text or None


def _upsert_registrar(conn: sqlite3.Connection, outcome: Any, now: str) -> int | None:
    name = _text(getattr(outcome, "registrar_name", None))
    if not name:
        return None
    row = conn.execute("SELECT id FROM registrars WHERE name = ?", (name,)).fetchone()
    iana = _text(getattr(outcome, "registrar_iana_id", None))
    country = _text(getattr(outcome, "registrar_country", None))
    website = _text(getattr(outcome, "registrar_website", None))
    if row is None:
        cursor = conn.execute(
            "INSERT INTO registrars (name, iana_id, country, website, created_at, updated_at) "
            "VALUES (?, ?, ?, ?, ?, ?)",
            (name, iana, country, website, now, now),
        )
        return int(cursor.lastrowid)
    registrar_id = int(row["id"])
    conn.execute(
        "UPDATE registrars SET iana_id = COALESCE(?, iana_id), country = COALESCE(?, country), "
        "website = COALESCE(?, website), updated_at = ? WHERE id = ?",
        (iana, country, website, now, registrar_id),
    )
    return registrar_id


def _add_history(
    conn: sqlite3.Connection,
    domain_id: int,
    now: str,
    change_type: str,
    field_name: str | None,
    old_value: object,
    new_value: object,
    source: str | None,
) -> None:
    conn.execute(
        "INSERT INTO domain_history (domain_id, changed_at, change_type, field_name, old_value, new_value, source) "
        "VALUES (?, ?, ?, ?, ?, ?, ?)",
        (
            domain_id,
            now,
            change_type,
            field_name,
            None if old_value is None else str(old_value),
            None if new_value is None else str(new_value),
            source,
        ),
    )


def _save_success(
    conn: sqlite3.Connection,
    domain_id: int,
    previous: sqlite3.Row | None,
    outcome: Any,
    settings: dict[str, str],
    now: str,
) -> None:
    available = bool(getattr(outcome, "available", False))
    status = str(getattr(outcome, "status", "unknown"))
    source = _text(getattr(outcome, "source", None))
    registrar_id = _upsert_registrar(conn, outcome, now)

    if available:
        registration_date = None
        updated_date = None
        expiration_date = None
        deletion_date = _text(getattr(outcome, "deletion_date", None))
        redemption_until = None
        dnssec = None
    else:
        registration_date = _text(getattr(outcome, "registration_date", None)) or (
            previous["registration_date"] if previous is not None else None
        )
        updated_date = _text(getattr(outcome, "updated_date", None)) or (
            previous["updated_date"] if previous is not None else None
        )
        expiration_date = _text(getattr(outcome, "expiration_date", None)) or (
            previous["expiration_date"] if previous is not None else None
        )
        deletion_date = _text(getattr(outcome, "deletion_date", None)) or (
            previous["deletion_date"] if previous is not None else None
        )
        redemption_until = _text(getattr(outcome, "redemption_until", None)) or (
            previous["redemption_until"] if previous is not None else None
        )
        dnssec = getattr(outcome, "dnssec", None)
        if dnssec is None and previous is not None:
            dnssec = previous["dnssec"]

    next_check = next_check_iso(settings, status, expiration_date, 0)
    conn.execute(
        "UPDATE domains SET status = ?, available = ?, registration_date = ?, updated_date = ?, "
        "expiration_date = ?, deletion_date = ?, redemption_until = ?, registrar_id = ?, dnssec = ?, "
        "source = ?, rdap_url = COALESCE(?, rdap_url), whois_server = COALESCE(?, whois_server), "
        "last_checked_at = ?, next_check_at = ?, last_error = NULL, consecutive_failures = 0, "
        "check_count = check_count + 1, monitored = 1, updated_at = ? WHERE id = ?",
        (
            status,
            1 if available else 0,
            registration_date,
            updated_date,
            expiration_date,
            deletion_date,
            redemption_until,
            registrar_id,
            None if dnssec is None else int(bool(dnssec)),
            source,
            _text(getattr(outcome, "rdap_url", None)),
            _text(getattr(outcome, "whois_server", None)),
            now,
            next_check,
            now,
            domain_id,
        ),
    )

    if previous is None:
        _add_history(conn, domain_id, now, "created", None, None, status, source)
    else:
        old_available = previous["available"]
        new_available = 1 if available else 0
        if old_available is None or int(old_available) != new_available:
            _add_history(conn, domain_id, now, "availability", "available", old_available, new_available, source)
        if str(previous["status"] or "") != status:
            _add_history(conn, domain_id, now, "status", "status", previous["status"], status, source)
        for field, change_type, field_name in HISTORY_FIELDS:
            old_value = previous[field]
            new_value = {
                "expiration_date": expiration_date,
                "registration_date": registration_date,
                "updated_date": updated_date,
                "deletion_date": deletion_date,
                "redemption_until": redemption_until,
            }[field]
            if (old_value or None) != (new_value or None):
                _add_history(conn, domain_id, now, change_type, field_name, old_value, new_value, source)

        old_registrar = previous["registrar_name"] if "registrar_name" in previous.keys() else None
        if registrar_id is not None and old_registrar != _text(getattr(outcome, "registrar_name", None)):
            _add_history(
                conn,
                domain_id,
                now,
                "registrar",
                "registrar",
                old_registrar,
                _text(getattr(outcome, "registrar_name", None)),
                source,
            )

    # Registry statuses
    conn.execute("DELETE FROM domain_statuses WHERE domain_id = ?", (domain_id,))
    statuses = getattr(outcome, "statuses", None) or []
    for item in sorted({str(s).strip().lower() for s in statuses if str(s).strip()}):
        conn.execute(
            "INSERT OR IGNORE INTO domain_statuses (domain_id, status, source, created_at) VALUES (?, ?, ?, ?)",
            (domain_id, item, source, now),
        )

    _save_dns(conn, domain_id, previous, outcome, available, source, now)


def _save_dns(
    conn: sqlite3.Connection,
    domain_id: int,
    previous: sqlite3.Row | None,
    outcome: Any,
    available: bool,
    source: str | None,
    now: str,
) -> None:
    if available:
        conn.execute("DELETE FROM dns_records WHERE domain_id = ?", (domain_id,))
        return

    dns_ok = bool(getattr(outcome, "dns_ok", False))
    if not dns_ok:
        return

    records: list[dict[str, object]] = list(getattr(outcome, "dns_records", None) or [])
    nameservers = [str(ns).strip().rstrip(".").lower() for ns in (getattr(outcome, "nameservers", None) or []) if ns]
    existing_ns = {
        str(record.get("value")).strip().rstrip(".").lower()
        for record in records
        if str(record.get("record_type")) == "NS"
    }
    for nameserver in sorted(set(nameservers) - existing_ns):
        records.append(
            {
                "record_type": "NS",
                "name": getattr(outcome, "domain", ""),
                "value": nameserver,
                "ttl": None,
                "priority": None,
            }
        )

    old_nameservers: list[str] = []
    if previous is not None:
        rows = conn.execute(
            "SELECT value FROM dns_records WHERE domain_id = ? AND record_type = 'NS' ORDER BY value",
            (domain_id,),
        ).fetchall()
        old_nameservers = [str(row["value"]) for row in rows]

    new_nameservers = sorted(
        {str(record["value"]) for record in records if str(record.get("record_type")) == "NS"}
    )
    if previous is not None and old_nameservers != new_nameservers:
        _add_history(
            conn,
            domain_id,
            now,
            "dns",
            "nameservers",
            ", ".join(old_nameservers) or None,
            ", ".join(new_nameservers) or None,
            source,
        )

    conn.execute("DELETE FROM dns_records WHERE domain_id = ?", (domain_id,))
    for record in records:
        conn.execute(
            "INSERT INTO dns_records (domain_id, record_type, name, value, ttl, priority, source, fetched_at) "
            "VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            (
                domain_id,
                str(record.get("record_type") or ""),
                str(record.get("name") or getattr(outcome, "domain", "")),
                str(record.get("value") or ""),
                record.get("ttl"),
                record.get("priority"),
                source,
                now,
            ),
        )


def _save_error(
    conn: sqlite3.Connection,
    domain_id: int,
    previous: sqlite3.Row | None,
    outcome: Any,
    settings: dict[str, str],
    now: str,
) -> None:
    failures = int(previous["consecutive_failures"] or 0) + 1 if previous is not None else 1
    expiration = previous["expiration_date"] if previous is not None else None
    next_check = next_check_iso(settings, "error", expiration, failures)
    error = truncate(getattr(outcome, "error", None) or "Неизвестная ошибка проверки.", 1000)

    conn.execute(
        "UPDATE domains SET last_error = ?, last_checked_at = ?, next_check_at = ?, "
        "consecutive_failures = ?, check_count = check_count + 1, monitored = 1, updated_at = ? WHERE id = ?",
        (error, now, next_check, failures, now, domain_id),
    )


def _save_check_row(
    conn: sqlite3.Connection,
    domain_id: int,
    outcome: Any,
    now: str,
) -> None:
    status = str(getattr(outcome, "status", "unknown"))
    available = getattr(outcome, "available", None)
    available_int = None if available is None else int(bool(available))
    success = 0 if status == "error" else 1
    raw = getattr(outcome, "raw", None)
    try:
        raw_snapshot = json.dumps(raw, ensure_ascii=False, default=str)
    except (TypeError, ValueError):
        raw_snapshot = None
    if raw_snapshot is not None:
        raw_snapshot = truncate(raw_snapshot, 30000)

    conn.execute(
        "INSERT INTO domain_checks (domain_id, checked_at, status, available, success, source, duration_ms, "
        "error, registration_date, expiration_date, updated_date, raw_snapshot) "
        "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        (
            domain_id,
            now,
            status,
            available_int,
            success,
            _text(getattr(outcome, "source", None)),
            getattr(outcome, "duration_ms", None),
            truncate(getattr(outcome, "error", None), 1000),
            _text(getattr(outcome, "registration_date", None)),
            _text(getattr(outcome, "expiration_date", None)),
            _text(getattr(outcome, "updated_date", None)),
            raw_snapshot,
        ),
    )


def _save_tx(conn: sqlite3.Connection, outcome: Any, settings: dict[str, str]) -> dict[str, Any]:
    now = now_iso()
    domain = str(getattr(outcome, "domain", "")).lower()
    tld = str(getattr(outcome, "tld", "")).lower()
    previous = conn.execute(
        "SELECT d.*, r.name AS registrar_name FROM domains d "
        "LEFT JOIN registrars r ON r.id = d.registrar_id WHERE d.domain = ?",
        (domain,),
    ).fetchone()

    if previous is None:
        initial_status = "error" if str(getattr(outcome, "status", "")) == "error" else "unknown"
        cursor = conn.execute(
            "INSERT INTO domains (domain, tld, status, available, monitored, created_at, updated_at) "
            "VALUES (?, ?, ?, NULL, 1, ?, ?)",
            (domain, tld, initial_status, now, now),
        )
        domain_id = int(cursor.lastrowid)
    else:
        domain_id = int(previous["id"])

    if str(getattr(outcome, "status", "")) == "error":
        _save_error(conn, domain_id, previous, outcome, settings, now)
    else:
        _save_success(conn, domain_id, previous, outcome, settings, now)

    _save_check_row(conn, domain_id, outcome, now)
    return _read_domain(conn, domain) or {}


def save_outcome(outcome: Any, settings: dict[str, str]) -> dict[str, Any]:
    conn = db.connect()
    try:
        def run() -> dict[str, Any]:
            with db.transaction(conn):
                return _save_tx(conn, outcome, settings)

        return db.retry_locked(run)
    finally:
        conn.close()


def _read_domain(conn: sqlite3.Connection, domain: str) -> dict[str, Any] | None:
    row = conn.execute(
        "SELECT d.*, r.name AS registrar_name, r.iana_id AS registrar_iana_id, "
        "r.country AS registrar_country, r.website AS registrar_website, "
        "w.note AS watchlist_note, w.created_at AS watchlisted_at "
        "FROM domains d LEFT JOIN registrars r ON r.id = d.registrar_id "
        "LEFT JOIN watchlist w ON w.domain_id = d.id WHERE d.domain = ?",
        (domain,),
    ).fetchone()
    if row is None:
        return None

    statuses = [
        str(item["status"])
        for item in conn.execute(
            "SELECT status FROM domain_statuses WHERE domain_id = ? ORDER BY status", (row["id"],)
        ).fetchall()
    ]
    dns_rows = conn.execute(
        "SELECT record_type, name, value, ttl, priority, source, fetched_at "
        "FROM dns_records WHERE domain_id = ? ORDER BY record_type, name, value",
        (row["id"],),
    ).fetchall()
    dns = [dict(item) for item in dns_rows]
    nameservers = sorted(
        {
            str(item["value"]).rstrip(".").lower()
            for item in dns_rows
            if str(item["record_type"]) == "NS"
        }
    )

    return {
        "id": int(row["id"]),
        "domain": str(row["domain"]),
        "tld": str(row["tld"]),
        "status": str(row["status"]),
        "available": None if row["available"] is None else bool(int(row["available"])),
        "registration_date": row["registration_date"],
        "updated_date": row["updated_date"],
        "expiration_date": row["expiration_date"],
        "deletion_date": row["deletion_date"],
        "redemption_until": row["redemption_until"],
        "registrar_name": row["registrar_name"],
        "registrar_iana_id": row["registrar_iana_id"],
        "registrar_country": row["registrar_country"],
        "registrar_website": row["registrar_website"],
        "dnssec": None if row["dnssec"] is None else bool(int(row["dnssec"])),
        "source": row["source"],
        "rdap_url": row["rdap_url"],
        "whois_server": row["whois_server"],
        "last_checked_at": row["last_checked_at"],
        "next_check_at": row["next_check_at"],
        "last_error": row["last_error"],
        "consecutive_failures": int(row["consecutive_failures"] or 0),
        "check_count": int(row["check_count"] or 0),
        "monitored": bool(int(row["monitored"] or 0)),
        "discovered_source_id": row["discovered_source_id"],
        "discovered_at": row["discovered_at"],
        "created_at": row["created_at"],
        "updated_at": row["updated_at"],
        "watchlisted": row["watchlisted_at"] is not None,
        "watchlist_note": row["watchlist_note"],
        "days_until_expiry": days_until(row["expiration_date"]),
        "statuses": statuses,
        "nameservers": nameservers,
        "dns": dns,
    }


def read_domain(domain: str) -> dict[str, Any] | None:
    conn = db.connect()
    try:
        return _read_domain(conn, domain.lower())
    finally:
        conn.close()


def domain_id_for(conn: sqlite3.Connection, domain: str) -> int | None:
    row = conn.execute("SELECT id FROM domains WHERE domain = ?", (domain.lower(),)).fetchone()
    return None if row is None else int(row["id"])


def add_discovered_domains(
    conn: sqlite3.Connection,
    source_id: int,
    domains: list[tuple[str, str]],
    now: str,
) -> int:
    added = 0
    for domain, tld in domains:
        cursor = conn.execute(
            "INSERT OR IGNORE INTO domains (domain, tld, status, available, monitored, "
            "discovered_source_id, discovered_at, next_check_at, created_at, updated_at) "
            "VALUES (?, ?, 'unknown', NULL, 1, ?, ?, ?, ?, ?)",
            (domain, tld, source_id, now, now, now, now),
        )
        if cursor.rowcount:
            added += 1
    return added


def add_feed_domains(
    conn: sqlite3.Connection,
    domains: list[tuple[str, str]],
    feed_name: str,
    now: str,
) -> list[tuple[int, str]]:
    """Insert feed candidates and return (domain_id, domain) for newly added rows."""

    added: list[tuple[int, str]] = []
    for domain, tld in domains:
        cursor = conn.execute(
            "INSERT OR IGNORE INTO domains (domain, tld, status, available, monitored, raw_source, "
            "next_check_at, created_at, updated_at) "
            "VALUES (?, ?, 'unknown', NULL, 1, ?, ?, ?, ?)",
            (domain, tld, feed_name, now, now, now),
        )
        if not cursor.rowcount:
            continue
        row = conn.execute("SELECT id FROM domains WHERE domain = ?", (domain,)).fetchone()
        if row is not None:
            added.append((int(row["id"]), domain))
    return added


def enqueue_domain_checks(
    conn: sqlite3.Connection,
    domains: list[tuple[int, str]],
    *,
    reason: str,
    now: str,
    priority: int = 5,
) -> int:
    """Queue a limited number of domains for immediate background checks."""

    queued = 0
    for domain_id, _domain in domains:
        existing = conn.execute(
            "SELECT id FROM check_queue WHERE domain_id = ? AND status IN ('pending', 'running') LIMIT 1",
            (domain_id,),
        ).fetchone()
        if existing is not None:
            continue
        conn.execute(
            "INSERT INTO check_queue (domain_id, reason, status, priority, attempts, available_at, "
            "created_at, updated_at) VALUES (?, ?, 'pending', ?, 0, ?, ?, ?)",
            (domain_id, reason, priority, now, now, now),
        )
        queued += 1
    return queued


def mark_source_run(source_id: int, *, success: bool, error: str | None = None) -> None:
    conn = db.connect()
    now = now_iso()
    try:
        if success:
            conn.execute(
                "UPDATE sources SET last_run_at = ?, last_success_at = ?, last_error = NULL, updated_at = ? WHERE id = ?",
                (now, now, now, source_id),
            )
        else:
            conn.execute(
                "UPDATE sources SET last_run_at = ?, last_error = ?, updated_at = ? WHERE id = ?",
                (now, truncate(error, 1000), now, source_id),
            )
    finally:
        conn.close()
