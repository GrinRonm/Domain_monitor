from __future__ import annotations

import json
import logging

from . import db, storage
from .discovery import DiscoverySource, build_adapter, filter_candidates
from .domain_utils import now_iso, truncate

logger = logging.getLogger(__name__)


def _setting_int(settings: dict[str, str], key: str, default: int) -> int:
    try:
        return int(float(settings.get(key, default)))
    except (TypeError, ValueError):
        return default


def _due_feed() -> dict | None:
    conn = db.connect()
    try:
        row = conn.execute(
            "SELECT * FROM expiring_feeds WHERE enabled = 1 AND ("
            "last_run_at IS NULL OR datetime(last_run_at) <= "
            "datetime('now', '-' || CAST(interval_minutes AS TEXT) || ' minutes')) "
            "ORDER BY COALESCE(last_run_at, '1970-01-01T00:00:00Z') ASC LIMIT 1"
        ).fetchone()
        return dict(row) if row is not None else None
    except Exception:  # noqa: BLE001 - migration may not be applied yet
        logger.debug("Expiring feeds table is not available yet", exc_info=True)
        return None
    finally:
        conn.close()


def _mark_error(feed_id: int, message: str) -> None:
    now = now_iso()
    conn = db.connect()
    try:
        conn.execute(
            "UPDATE expiring_feeds SET last_run_at = ?, last_error = ?, updated_at = ? WHERE id = ?",
            (now, truncate(message, 1000), now, feed_id),
        )
    finally:
        conn.close()


async def process_due_feed(settings: dict[str, str]) -> bool:
    """Fetch and ingest one due expiring-domain feed. Returns True if a feed ran."""

    if str(settings.get("expiring_auto_enabled", "1")) != "1":
        return False

    feed = _due_feed()
    if feed is None:
        return False

    feed_id = int(feed["id"])
    name = str(feed["name"])
    url = str(feed["url"] or "").strip()
    if not url:
        _mark_error(feed_id, "Для ленты не задан URL.")
        return True

    try:
        config = json.loads(feed.get("config") or "{}")
    except (TypeError, ValueError):
        config = {}
    if not isinstance(config, dict):
        config = {}

    default_limit = _setting_int(settings, "expiring_feed_limit", 2000)
    try:
        limit = int(config.get("limit") or default_limit)
    except (TypeError, ValueError):
        limit = default_limit
    limit = max(1, min(limit, 100_000))
    check_limit = max(0, min(1000, _setting_int(settings, "expiring_feed_check_limit", 50)))

    source = DiscoverySource(
        id=feed_id,
        name=name,
        type="list",
        url=url,
        config=config,
        enabled=True,
    )

    try:
        adapter = build_adapter(source)
        raw = await adapter.fetch(limit)

        conn = db.connect()
        try:
            allowed_tlds = [str(row["tld"]) for row in db.load_tlds(conn, only_enabled=True)]
        finally:
            conn.close()

        candidates = filter_candidates(raw, allowed_tlds, limit)
        now = now_iso()

        conn = db.connect()
        try:
            with db.transaction(conn):
                added = storage.add_feed_domains(conn, candidates, name, now)
                queued = storage.enqueue_domain_checks(
                    conn,
                    added[:check_limit],
                    reason="expiring_feed",
                    now=now,
                    priority=7,
                )
                conn.execute(
                    "UPDATE expiring_feeds SET last_run_at = ?, last_success_at = ?, last_error = NULL, "
                    "last_found = ?, last_added = ?, last_checked = ?, updated_at = ? WHERE id = ?",
                    (now, now, len(candidates), len(added), queued, now, feed_id),
                )
        finally:
            conn.close()

        logger.info(
            "Expiring feed «%s»: found=%d added=%d queued=%d",
            name,
            len(candidates),
            len(added),
            queued,
        )
        return True
    except Exception as exc:  # noqa: BLE001 - a feed failure must not stop the worker
        logger.exception("Expiring feed «%s» failed", name)
        _mark_error(feed_id, str(exc))
        return True
