from __future__ import annotations

import asyncio
import json
import logging
import time
from typing import Any

from . import checker, db, feeds, short_scan, storage
from .config import get_config
from .discovery import DiscoveryError, DiscoverySource, build_adapter, filter_candidates
from .domain_utils import now_iso, truncate

logger = logging.getLogger(__name__)


def _setting_float(settings: dict[str, str], key: str, default: float) -> float:
    try:
        return float(settings.get(key, default))
    except (TypeError, ValueError):
        return default


def _setting_int(settings: dict[str, str], key: str, default: int) -> int:
    try:
        return int(float(settings.get(key, default)))
    except (TypeError, ValueError):
        return default


def _iso_after(seconds: float) -> str:
    from datetime import datetime, timedelta, timezone

    moment = datetime.now(timezone.utc) + timedelta(seconds=max(0.0, seconds))
    return moment.strftime("%Y-%m-%dT%H:%M:%SZ")


class Worker:
    def __init__(self) -> None:
        self.cfg = get_config()
        self._stopping = False

    async def run(self) -> None:
        await asyncio.to_thread(db.wait_for_schema, 180.0)
        logger.info("Worker started (parallel monitor + short-scan loops)")
        await asyncio.gather(
            self._run_monitor_loop(),
            self._run_short_scan_loop(),
        )

    async def _run_monitor_loop(self) -> None:
        while not self._stopping:
            started = time.monotonic()
            settings: dict[str, str] = {}
            did_work = False
            try:
                settings = self._load_settings()
                self._heartbeat(settings)
                steps = (
                    self._process_feeds,
                    self._process_discovery,
                    self._process_queue,
                    self._process_monitor,
                )
                for step in steps:
                    try:
                        if await step(settings):
                            did_work = True
                    except asyncio.CancelledError:
                        raise
                    except Exception:  # noqa: BLE001
                        logger.exception("Monitor loop step %s failed", step.__name__)
            except asyncio.CancelledError:
                raise
            except Exception:  # noqa: BLE001
                logger.exception("Monitor loop cycle failed")

            if did_work:
                await asyncio.sleep(0.5)
            else:
                poll = max(5, _setting_int(settings, "worker_poll_seconds", self.cfg.worker_poll_seconds))
                elapsed = time.monotonic() - started
                await asyncio.sleep(max(1.0, poll - elapsed))

    async def _run_short_scan_loop(self) -> None:
        while not self._stopping:
            started = time.monotonic()
            settings: dict[str, str] = {}
            did_work = False
            try:
                settings = self._load_settings()
                if await self._process_short_scans(settings):
                    did_work = True
            except asyncio.CancelledError:
                raise
            except Exception:  # noqa: BLE001
                logger.exception("Short-scan loop cycle failed")

            if did_work:
                await asyncio.sleep(0.5)
            else:
                poll = max(5, _setting_int(settings, "worker_poll_seconds", self.cfg.worker_poll_seconds))
                elapsed = time.monotonic() - started
                await asyncio.sleep(max(1.0, poll - elapsed))

    # ---------------------------------------------------------------- settings

    def _load_settings(self) -> dict[str, str]:
        conn = db.connect()
        try:
            return db.load_settings(conn)
        finally:
            conn.close()

    def _heartbeat(self, settings: dict[str, str]) -> None:
        now = now_iso()
        conn = db.connect()
        try:
            with db.transaction(conn):
                db.set_setting(conn, "worker_heartbeat", now)
                db.set_setting(conn, "worker_last_run_at", now)
        except Exception as exc:  # noqa: BLE001
            logger.warning("Unable to write worker heartbeat: %s", exc)
        finally:
            conn.close()

    # ------------------------------------------------------------------ checks

    async def _check_many(self, domains: list[str], concurrency: int = 2) -> list[dict[str, Any] | None]:
        semaphore = asyncio.Semaphore(max(1, concurrency))

        async def run_one(domain: str) -> dict[str, Any] | None:
            async with semaphore:
                try:
                    return await checker.check_domain(domain, persist=True)
                except Exception as exc:  # noqa: BLE001
                    logger.warning("Check failed for %s: %s", domain, exc)
                    return None

        return list(await asyncio.gather(*(run_one(domain) for domain in domains)))

    # ----------------------------------------------------------------- monitor

    async def _process_monitor(self, settings: dict[str, str]) -> bool:
        if str(settings.get("monitor_enabled", "1")) != "1":
            return False
        if str(settings.get("monitor_paused", "0")) == "1":
            return False

        batch = max(1, min(50, _setting_int(settings, "worker_batch_size", self.cfg.worker_batch_size)))
        now = now_iso()
        conn = db.connect()
        try:
            rows = conn.execute(
                "SELECT domain FROM domains WHERE monitored = 1 "
                "AND (next_check_at IS NULL OR next_check_at <= ?) "
                "ORDER BY COALESCE(next_check_at, created_at) ASC LIMIT ?",
                (now, batch),
            ).fetchall()
        finally:
            conn.close()

        if not rows:
            return False

        domains = [str(row["domain"]) for row in rows]
        logger.info("Monitor batch (%d): %s", len(domains), ", ".join(domains[:5]) + ("..." if len(domains) > 5 else ""))
        await self._check_many(domains, concurrency=6)
        return True

    # ------------------------------------------------------------ expiring feeds

    async def _process_feeds(self, settings: dict[str, str]) -> bool:
        if str(settings.get("expiring_auto_enabled", "1")) != "1":
            return False
        return bool(await feeds.process_due_feed(settings))

    # ------------------------------------------------------------- short scans

    async def _process_short_scans(self, settings: dict[str, str]) -> bool:
        if str(settings.get("short_scan_enabled", "1")) != "1":
            return False

        conn = db.connect()
        try:
            scan = conn.execute(
                "SELECT id FROM short_scans WHERE status IN ('pending', 'running') "
                "ORDER BY updated_at ASC LIMIT 1"
            ).fetchone()
        finally:
            conn.close()

        worked = False
        if scan is not None:
            if await short_scan.process_scan(int(scan["id"]), settings):
                worked = True

        if await short_scan.retry_errors(settings) > 0:
            worked = True

        if await short_scan.verify_candidates(settings) > 0:
            worked = True
        return worked

    # ------------------------------------------------------------------- queue

    async def _process_queue(self, settings: dict[str, str]) -> bool:
        batch = max(1, min(50, _setting_int(settings, "worker_batch_size", self.cfg.worker_batch_size)))
        now = now_iso()
        conn = db.connect()
        try:
            rows = conn.execute(
                "SELECT q.id, q.attempts, d.domain FROM check_queue q "
                "JOIN domains d ON d.id = q.domain_id "
                "WHERE q.status = 'pending' AND q.available_at <= ? "
                "ORDER BY q.priority ASC, q.available_at ASC, q.id ASC LIMIT ?",
                (now, batch),
            ).fetchall()
            if not rows:
                return False
            with db.transaction(conn):
                for row in rows:
                    conn.execute(
                        "UPDATE check_queue SET status = 'running', attempts = attempts + 1, "
                        "updated_at = ? WHERE id = ?",
                        (now, row["id"]),
                    )
        finally:
            conn.close()

        domains = [str(row["domain"]) for row in rows]
        results = await self._check_many(domains, concurrency=6)

        max_attempts = max(1, _setting_int(settings, "check_retry_max_attempts", 5))
        base_minutes = max(1.0, _setting_float(settings, "check_retry_base_minutes", 15.0))

        conn = db.connect()
        try:
            for row, result in zip(rows, results):
                attempts = int(row["attempts"] or 0) + 1
                queue_id = int(row["id"])
                if result is None:
                    error = "Проверка завершилась внутренней ошибкой."
                    failed = True
                elif result.get("status") == "error":
                    error = str(result.get("last_error") or result.get("error") or "Ошибка проверки.")
                    failed = True
                else:
                    error = None
                    failed = False

                if failed and attempts < max_attempts:
                    delay = min(base_minutes * 60 * (2 ** max(0, attempts - 1)), 24 * 3600)
                    conn.execute(
                        "UPDATE check_queue SET status = 'pending', available_at = ?, last_error = ?, "
                        "updated_at = ? WHERE id = ?",
                        (_iso_after(delay), truncate(error, 1000), now_iso(), queue_id),
                    )
                elif failed:
                    conn.execute(
                        "UPDATE check_queue SET status = 'failed', last_error = ?, updated_at = ? WHERE id = ?",
                        (truncate(error, 1000), now_iso(), queue_id),
                    )
                else:
                    conn.execute(
                        "UPDATE check_queue SET status = 'done', last_error = NULL, updated_at = ? WHERE id = ?",
                        (now_iso(), queue_id),
                    )
        finally:
            conn.close()
        return True

    # --------------------------------------------------------------- discovery

    def _job_cancelled(self, job_id: int) -> bool:
        conn = db.connect()
        try:
            row = conn.execute("SELECT status FROM discovery_jobs WHERE id = ?", (job_id,)).fetchone()
            return row is None or str(row["status"]) == "cancelled"
        finally:
            conn.close()

    async def _process_discovery(self, settings: dict[str, str]) -> bool:
        conn = db.connect()
        try:
            job = conn.execute(
                "SELECT j.*, s.name AS source_name, s.type AS source_type, s.url AS source_url, "
                "s.config AS source_config, s.enabled AS source_enabled "
                "FROM discovery_jobs j JOIN sources s ON s.id = j.source_id "
                "WHERE j.status = 'pending' ORDER BY j.created_at ASC LIMIT 1"
            ).fetchone()
            if job is None:
                return False
            job_id = int(job["id"])
            source_id = int(job["source_id"])
            with db.transaction(conn):
                cursor = conn.execute(
                    "UPDATE discovery_jobs SET status = 'running', started_at = ? WHERE id = ? AND status = 'pending'",
                    (now_iso(), job_id),
                )
                if not cursor.rowcount:
                    return
        finally:
            conn.close()

        logger.info("Discovery job #%s started", job_id)
        try:
            params = json.loads(job["params"] or "{}")
        except (TypeError, ValueError):
            params = {}
        try:
            source_config = json.loads(job["source_config"] or "{}")
        except (TypeError, ValueError):
            source_config = {}

        default_limit = _setting_int(settings, "discovery_default_limit", self.cfg.discovery_default_limit)
        default_check_limit = _setting_int(
            settings, "discovery_check_limit", self.cfg.discovery_check_limit
        )
        limit = int(params.get("limit") or source_config.get("limit") or default_limit)
        limit = max(1, min(limit, 100000))
        check_limit = int(
            params.get("check_limit")
            if params.get("check_limit") is not None
            else source_config.get("check_limit", default_check_limit)
        )
        check_limit = max(0, min(check_limit, 1000))

        source = DiscoverySource(
            id=source_id,
            name=str(job["source_name"] or "source"),
            type=str(job["source_type"] or ""),
            url=job["source_url"],
            config=source_config,
            enabled=bool(int(job["source_enabled"] or 0)),
        )

        try:
            if not source.enabled:
                raise DiscoveryError("Источник отключён.")
            adapter = build_adapter(source)
            raw = await adapter.fetch(limit)
            if self._job_cancelled(job_id):
                self._finish_cancelled(job_id)
                return

            conn = db.connect()
            try:
                allowed_tlds = [str(row["tld"]) for row in db.load_tlds(conn, only_enabled=True)]
            finally:
                conn.close()

            candidates = filter_candidates(raw, allowed_tlds, limit)
            found = len(candidates)

            conn = db.connect()
            try:
                with db.transaction(conn):
                    added = storage.add_discovered_domains(conn, source_id, candidates, now_iso())
                    conn.execute(
                        "UPDATE discovery_jobs SET domains_found = ?, domains_added = ? WHERE id = ?",
                        (found, added, job_id),
                    )
            finally:
                conn.close()

            checked = 0
            for domain, _tld in candidates[:check_limit]:
                if self._job_cancelled(job_id):
                    self._finish_cancelled(job_id)
                    return
                try:
                    await checker.check_domain(domain, persist=True)
                except Exception as exc:  # noqa: BLE001
                    logger.warning("Discovery check failed for %s: %s", domain, exc)
                checked += 1
                conn = db.connect()
                try:
                    conn.execute(
                        "UPDATE discovery_jobs SET domains_checked = ? WHERE id = ?",
                        (checked, job_id),
                    )
                finally:
                    conn.close()

            finished = now_iso()
            conn = db.connect()
            try:
                with db.transaction(conn):
                    conn.execute(
                        "UPDATE discovery_jobs SET status = 'completed', domains_found = ?, "
                        "domains_added = ?, domains_checked = ?, finished_at = ?, error = NULL "
                        "WHERE id = ? AND status = 'running'",
                        (found, added, checked, finished, job_id),
                    )
                    db.set_setting(conn, "last_discovery_at", finished)
            finally:
                conn.close()

            storage.mark_source_run(source_id, success=True)
            logger.info(
                "Discovery job #%s completed: found=%d added=%d checked=%d",
                job_id,
                found,
                added,
                checked,
            )
            return True
        except asyncio.CancelledError:
            raise
        except Exception as exc:  # noqa: BLE001
            logger.exception("Discovery job #%s failed", job_id)
            error = truncate(str(exc), 1000)
            conn = db.connect()
            try:
                with db.transaction(conn):
                    conn.execute(
                        "UPDATE discovery_jobs SET status = 'failed', error = ?, finished_at = ? "
                        "WHERE id = ? AND status = 'running'",
                        (error, now_iso(), job_id),
                    )
                    db.set_setting(conn, "last_discovery_at", now_iso())
            finally:
                conn.close()
            storage.mark_source_run(source_id, success=False, error=error)

    def _finish_cancelled(self, job_id: int) -> None:
        conn = db.connect()
        try:
            conn.execute(
                "UPDATE discovery_jobs SET finished_at = COALESCE(finished_at, ?) WHERE id = ?",
                (now_iso(), job_id),
            )
        finally:
            conn.close()
        logger.info("Discovery job #%s was cancelled", job_id)


async def main() -> None:
    logging.basicConfig(
        level=getattr(logging, get_config().log_level, logging.INFO),
        format="%(asctime)s %(levelname)s %(name)s: %(message)s",
    )
    worker = Worker()
    await worker.run()


if __name__ == "__main__":
    try:
        asyncio.run(main())
    except KeyboardInterrupt:
        pass
