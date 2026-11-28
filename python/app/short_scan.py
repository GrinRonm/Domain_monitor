from __future__ import annotations

import asyncio
import logging
import time
from typing import Any

import dns.asyncresolver
import dns.exception
import dns.resolver

from . import db, rdap
from .config import get_config
from .domain_utils import now_iso, truncate

logger = logging.getLogger(__name__)

ALPHABET = "abcdefghijklmnopqrstuvwxyz"
BASE = len(ALPHABET)
# 53 is coprime with 26^n, so index -> (53 * index + offset) mod 26^n
# is a bijection: a scan walks the whole label space without repeats.
PERMUTATION_FACTOR = 53
MIN_LENGTH = 3
MAX_LENGTH = 5
VALID_MODES = ("dns", "rdap")


def total_for(length: int) -> int:
    return BASE ** max(1, int(length))


def label_for_index(index: int, length: int) -> str:
    value = int(index) % total_for(length)
    chars: list[str] = []
    for _ in range(length):
        value, remainder = divmod(value, BASE)
        chars.append(ALPHABET[remainder])
    return "".join(reversed(chars))


def _permutation_offset(scan_id: int, total: int) -> int:
    offset = 1 + (abs(int(scan_id)) * 2)
    while offset % 13 == 0:
        offset += 2
    return offset % total


def index_at(position: int, scan_id: int, total: int) -> int:
    offset = _permutation_offset(scan_id, total)
    return (PERMUTATION_FACTOR * int(position) + offset) % total


def _setting_int(settings: dict[str, str], key: str, default: int) -> int:
    try:
        return int(float(settings.get(key, default)))
    except (TypeError, ValueError):
        return default


def _setting_float(settings: dict[str, str], key: str, default: float) -> float:
    try:
        return float(settings.get(key, default))
    except (TypeError, ValueError):
        return default


def _clamp(value: int, minimum: int, maximum: int) -> int:
    return max(minimum, min(maximum, value))


async def _dns_one(
    domain: str,
    resolver: dns.asyncresolver.Resolver,
    semaphore: asyncio.Semaphore,
) -> str:
    async with semaphore:
        for attempt in range(2):
            try:
                # Query A instead of NS: recursive resolvers in some networks strip
                # NS/SOA answers, while A/NXDOMAIN semantics stay reliable. NXDOMAIN
                # means the name is absent from the registry zone (a good availability
                # signal); NOERROR/NODATA means the name exists and is registered.
                await resolver.resolve(domain, "A", raise_on_no_answer=False)
                return "registered"
            except dns.resolver.NXDOMAIN:
                return "available"
            except dns.resolver.NoAnswer:
                return "registered"
            except (dns.resolver.NoNameservers, dns.resolver.LifetimeTimeout, dns.exception.Timeout):
                if attempt == 0:
                    await asyncio.sleep(0.15)
                    continue
                return "error"
            except dns.exception.DNSException:
                return "error"
            except asyncio.CancelledError:
                raise
            except Exception:  # noqa: BLE001 - resolver errors are heterogeneous
                return "error"
        return "error"


async def _rdap_one(domain: str, tld: str) -> str:
    try:
        result = await rdap.lookup(domain, tld)
    except asyncio.CancelledError:
        raise
    except rdap.RdapError as exc:
        logger.debug("RDAP availability check failed for %s: %s", domain, exc)
        return "error"
    except Exception as exc:  # noqa: BLE001
        logger.debug("RDAP availability check crashed for %s: %s", domain, exc)
        return "error"
    return "available" if result.available else "registered"


async def _check_dns(domains: list[str], settings: dict[str, str]) -> list[str]:
    cfg = get_config()
    timeout = _setting_float(settings, "dns_timeout_seconds", 5.0)
    concurrency = _clamp(_setting_int(settings, "short_scan_concurrency", 25), 1, 200)

    resolver = dns.asyncresolver.Resolver(configure=False)
    resolver.nameservers = list(cfg.dns_resolvers) or ["1.1.1.1", "8.8.8.8"]
    resolver.timeout = max(1.0, min(timeout, 10.0))
    resolver.lifetime = max(2.0, min(timeout * 2, 20.0))
    resolver.retry_servfail = True

    semaphore = asyncio.Semaphore(concurrency)
    return list(
        await asyncio.gather(*(_dns_one(domain, resolver, semaphore) for domain in domains))
    )


async def _check_rdap(domains: list[str], tld: str, settings: dict[str, str]) -> list[str]:
    concurrency = _clamp(_setting_int(settings, "short_scan_concurrency", 4), 1, 8)
    semaphore = asyncio.Semaphore(concurrency)

    async def one(domain: str) -> str:
        async with semaphore:
            return await _rdap_one(domain, tld)

    return list(await asyncio.gather(*(one(domain) for domain in domains)))


def _store_batch(
    scan_id: int,
    tld: str,
    length: int,
    labels: list[str],
    statuses: list[str],
    end: int,
    total: int,
    error_increment: int,
) -> None:
    now = now_iso()
    conn = db.connect()
    try:
        with db.transaction(conn):
            for label, status in zip(labels, statuses):
                db_status = status if status in ("available", "registered") else "unknown"
                domain = f"{label}.{tld}"
                conn.execute(
                    "INSERT INTO short_domains "
                    "(scan_id, domain, tld, label, length, status, confidence, checked_at, verified_at, created_at) "
                    "VALUES (?, ?, ?, ?, ?, ?, 'dns', ?, NULL, ?) "
                    "ON CONFLICT(domain) DO UPDATE SET "
                    "label = excluded.label, length = excluded.length, checked_at = excluded.checked_at, "
                    "status = CASE WHEN short_domains.confidence = 'rdap' "
                    "THEN short_domains.status ELSE excluded.status END",
                    (scan_id, domain, tld, label, length, db_status, now, now),
                )

            available = int(
                conn.execute(
                    "SELECT COUNT(*) AS c FROM short_domains WHERE scan_id = ? AND status = 'available'",
                    (scan_id,),
                ).fetchone()["c"]
            )
            registered = int(
                conn.execute(
                    "SELECT COUNT(*) AS c FROM short_domains WHERE scan_id = ? AND status = 'registered'",
                    (scan_id,),
                ).fetchone()["c"]
            )
            unknown_errors = int(
                conn.execute(
                    "SELECT COUNT(*) AS c FROM short_domains WHERE scan_id = ? AND status = 'unknown'",
                    (scan_id,),
                ).fetchone()["c"]
            )
            completed = end >= total
            conn.execute(
                "UPDATE short_scans SET cursor = ?, checked = ?, available = ?, registered = ?, "
                "errors = ?, status = ?, started_at = COALESCE(started_at, ?), "
                "finished_at = ?, updated_at = ? WHERE id = ?",
                (
                    end,
                    end,
                    available,
                    registered,
                    unknown_errors,
                    "completed" if completed else "running",
                    now,
                    now if completed else None,
                    now,
                    scan_id,
                ),
            )
    finally:
        conn.close()


async def process_scan(scan_id: int, settings: dict[str, str]) -> bool:
    """Process one batch of a short-domain scan. Returns True if work was done."""

    conn = db.connect()
    try:
        row = conn.execute("SELECT * FROM short_scans WHERE id = ?", (scan_id,)).fetchone()
    finally:
        conn.close()
    if row is None:
        return False

    status = str(row["status"])
    if status not in ("pending", "running"):
        return False

    tld = str(row["tld"]).lower()
    length = int(row["length"])
    mode = str(row["mode"] or "dns")
    total = max(1, int(row["total"] or total_for(length)))
    cursor = max(0, int(row["cursor"] or 0))
    if cursor >= total:
        conn = db.connect()
        try:
            conn.execute(
                "UPDATE short_scans SET status = 'completed', checked = total, "
                "finished_at = COALESCE(finished_at, ?), updated_at = ? WHERE id = ?",
                (now_iso(), now_iso(), scan_id),
            )
        finally:
            conn.close()
        return False

    if mode == "rdap":
        batch = _clamp(_setting_int(settings, "short_scan_batch_rdap", 20), 1, 200)
    else:
        batch = _clamp(_setting_int(settings, "short_scan_batch_dns", 500), 1, 2000)

    end = min(total, cursor + batch)
    positions = range(cursor, end)
    labels = [label_for_index(index_at(position, scan_id, total), length) for position in positions]
    domains = [f"{label}.{tld}" for label in labels]

    started = time.monotonic()
    if mode == "rdap":
        statuses = await _check_rdap(domains, tld, settings)
    else:
        statuses = await _check_dns(domains, settings)
    errors = sum(1 for item in statuses if item == "error")

    _store_batch(scan_id, tld, length, labels, statuses, end, total, errors)
    logger.info(
        "Short scan #%s .%s/%d: %d/%d checked in %.1fs (available=%d errors=%d)",
        scan_id,
        tld,
        length,
        end,
        total,
        time.monotonic() - started,
        statuses.count("available"),
        errors,
    )
    return True


async def retry_errors(settings: dict[str, str]) -> int:
    """Retry short domains that previously failed with DNS/network errors ('unknown')."""

    conn = db.connect()
    try:
        rows = conn.execute(
            "SELECT sd.id, sd.scan_id, sd.domain, sd.tld, s.mode "
            "FROM short_domains sd "
            "JOIN short_scans s ON s.id = sd.scan_id "
            "WHERE sd.status = 'unknown' AND s.status IN ('pending', 'running', 'completed') "
            "ORDER BY CASE s.status WHEN 'running' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END ASC, "
            "sd.checked_at ASC LIMIT 50"
        ).fetchall()
    finally:
        conn.close()

    if not rows:
        return 0

    dns_rows = [r for r in rows if str(r["mode"] or "dns") != "rdap"]
    rdap_rows = [r for r in rows if str(r["mode"] or "dns") == "rdap"]

    updates: list[tuple[str, str, int, int]] = []
    if dns_rows:
        dns_statuses = await _check_dns([str(r["domain"]) for r in dns_rows], settings)
        for row, st in zip(dns_rows, dns_statuses):
            if st in ("available", "registered"):
                updates.append((st, "dns", int(row["id"]), int(row["scan_id"])))

    if rdap_rows:
        rdap_results = await asyncio.gather(
            *(_rdap_one(str(r["domain"]), str(r["tld"])) for r in rdap_rows)
        )
        for row, st in zip(rdap_rows, rdap_results):
            if st in ("available", "registered"):
                updates.append((st, "rdap", int(row["id"]), int(row["scan_id"])))

    if not updates:
        return 0

    now = now_iso()
    affected_scans = sorted({scan_id for _, _, _, scan_id in updates})
    conn = db.connect()
    try:
        with db.transaction(conn):
            for st, conf, row_id, _ in updates:
                conn.execute(
                    "UPDATE short_domains SET status = ?, confidence = ?, "
                    "verified_at = CASE WHEN ? = 'rdap' THEN ? ELSE verified_at END, "
                    "checked_at = ? WHERE id = ?",
                    (st, conf, conf, now, now, row_id),
                )
            for scan_id in affected_scans:
                avail = int(
                    conn.execute(
                        "SELECT COUNT(*) AS c FROM short_domains WHERE scan_id = ? AND status = 'available'",
                        (scan_id,),
                    ).fetchone()["c"]
                )
                reg = int(
                    conn.execute(
                        "SELECT COUNT(*) AS c FROM short_domains WHERE scan_id = ? AND status = 'registered'",
                        (scan_id,),
                    ).fetchone()["c"]
                )
                err = int(
                    conn.execute(
                        "SELECT COUNT(*) AS c FROM short_domains WHERE scan_id = ? AND status = 'unknown'",
                        (scan_id,),
                    ).fetchone()["c"]
                )
                conn.execute(
                    "UPDATE short_scans SET available = ?, registered = ?, errors = ?, updated_at = ? WHERE id = ?",
                    (avail, reg, err, now, scan_id),
                )
    finally:
        conn.close()

    logger.info("Retried and resolved %d errored short domains", len(updates))
    return len(updates)


async def verify_candidates(settings: dict[str, str]) -> int:
    """Confirm DNS-based availability guesses through the registry RDAP."""

    limit = _clamp(_setting_int(settings, "short_scan_verify_batch", 15), 0, 50)
    if limit <= 0:
        return 0

    conn = db.connect()
    try:
        rows = conn.execute(
            "SELECT sd.id, sd.scan_id, sd.domain, sd.tld "
            "FROM short_domains sd "
            "LEFT JOIN short_scans s ON s.id = sd.scan_id "
            "WHERE sd.status = 'available' AND sd.confidence = 'dns' AND sd.verified_at IS NULL "
            "ORDER BY CASE s.status WHEN 'running' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END ASC, "
            "sd.id DESC LIMIT ?",
            (limit,),
        ).fetchall()
    finally:
        conn.close()

    if not rows:
        return 0

    results = await asyncio.gather(
        *(_rdap_one(str(row["domain"]), str(row["tld"])) for row in rows)
    )

    updates: list[tuple[str, int, int]] = []
    for row, result in zip(rows, results):
        if result == "error":
            continue
        updates.append((result, int(row["id"]), int(row["scan_id"])))

    if updates:
        now = now_iso()
        affected_scans = sorted({scan_id for _, _, scan_id in updates})
        conn = db.connect()
        try:
            with db.transaction(conn):
                for result, row_id, _ in updates:
                    conn.execute(
                        "UPDATE short_domains SET status = ?, confidence = 'rdap', "
                        "verified_at = ?, checked_at = ? WHERE id = ?",
                        (result, now, now, row_id),
                    )
                for scan_id in affected_scans:
                    avail = int(
                        conn.execute(
                            "SELECT COUNT(*) AS c FROM short_domains WHERE scan_id = ? AND status = 'available'",
                            (scan_id,),
                        ).fetchone()["c"]
                    )
                    reg = int(
                        conn.execute(
                            "SELECT COUNT(*) AS c FROM short_domains WHERE scan_id = ? AND status = 'registered'",
                            (scan_id,),
                        ).fetchone()["c"]
                    )
                    conn.execute(
                        "UPDATE short_scans SET available = ?, registered = ?, updated_at = ? WHERE id = ?",
                        (avail, reg, now, scan_id),
                    )
        finally:
            conn.close()

    logger.info("Verified %d short-domain candidates via RDAP", len(updates))
    return len(updates)


def scan_summary(row: Any) -> dict[str, Any]:
    total = max(1, int(row["total"] or 1))
    checked = int(row["checked"] or 0)
    return {
        "id": int(row["id"]),
        "tld": str(row["tld"]),
        "length": int(row["length"]),
        "mode": str(row["mode"]),
        "status": str(row["status"]),
        "checked": checked,
        "total": total,
        "available": int(row["available"] or 0),
        "registered": int(row["registered"] or 0),
        "errors": int(row["errors"] or 0),
        "progress": round(min(100.0, checked / total * 100.0), 2),
        "started_at": row["started_at"],
        "finished_at": row["finished_at"],
        "last_error": truncate(row["last_error"], 1000) if row["last_error"] else None,
    }
