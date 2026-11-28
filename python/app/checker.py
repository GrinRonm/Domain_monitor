from __future__ import annotations

import logging
import time
from dataclasses import dataclass, field
from typing import Any

from . import db, dns_lookup, rdap, storage, whois
from .config import get_config
from .domain_utils import (
    DomainValidationError,
    compute_status,
    normalize_domain,
)

logger = logging.getLogger(__name__)


@dataclass
class CheckOutcome:
    domain: str
    tld: str
    status: str
    available: bool | None
    source: str | None = None
    rdap_url: str | None = None
    whois_server: str | None = None
    registration_date: str | None = None
    updated_date: str | None = None
    expiration_date: str | None = None
    deletion_date: str | None = None
    redemption_until: str | None = None
    registrar_name: str | None = None
    registrar_iana_id: str | None = None
    registrar_country: str | None = None
    registrar_website: str | None = None
    dnssec: bool | None = None
    statuses: list[str] = field(default_factory=list)
    nameservers: list[str] = field(default_factory=list)
    dns_records: list[dict[str, Any]] = field(default_factory=list)
    dns_ok: bool = False
    raw: dict[str, Any] | None = None
    error: str | None = None
    duration_ms: int | None = None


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


def _from_provider(domain: str, tld: str, result: Any, status: str) -> CheckOutcome:
    return CheckOutcome(
        domain=domain,
        tld=tld,
        status=status,
        available=bool(result.available),
        source=result.source,
        rdap_url=getattr(result, "rdap_url", None),
        whois_server=getattr(result, "whois_server", None),
        registration_date=getattr(result, "registration_date", None),
        updated_date=getattr(result, "updated_date", None),
        expiration_date=getattr(result, "expiration_date", None),
        deletion_date=getattr(result, "deletion_date", None),
        redemption_until=getattr(result, "redemption_until", None),
        registrar_name=getattr(result, "registrar_name", None),
        registrar_iana_id=getattr(result, "registrar_iana_id", None),
        registrar_country=getattr(result, "registrar_country", None),
        registrar_website=getattr(result, "registrar_website", None),
        dnssec=getattr(result, "dnssec", None),
        statuses=list(getattr(result, "statuses", None) or []),
        nameservers=list(getattr(result, "nameservers", None) or []),
        raw=result.raw,
    )


async def _perform(domain: str, tld: str, tld_cfg: dict[str, Any], settings: dict[str, str]) -> CheckOutcome:
    cfg = get_config()
    rdap_timeout = _setting_float(settings, "rdap_timeout_seconds", cfg.http_timeout)
    whois_timeout = _setting_float(settings, "whois_timeout_seconds", cfg.http_timeout)
    dns_timeout = _setting_float(settings, "dns_timeout_seconds", 5.0)
    warning_days = _setting_int(settings, "expiry_warning_days", 30)

    rdap_base = (tld_cfg.get("rdap_url") or "").strip() or None
    whois_server = (tld_cfg.get("whois_server") or "").strip() or None
    use_rdap = bool(rdap_base)
    use_whois = bool(whois_server)

    if not use_rdap and not use_whois:
        try:
            rdap_base = await rdap.resolve_base_url(tld, None)
        except rdap.RdapError:
            rdap_base = None
        use_rdap = bool(rdap_base)
    elif not use_rdap and use_whois:
        # Explicit WHOIS is authoritative for zones such as .ru.
        use_rdap = False

    result: Any | None = None
    rdap_error: str | None = None
    whois_error: str | None = None

    if use_rdap:
        try:
            result = await rdap.lookup(
                domain,
                tld,
                base_url=rdap_base,
                timeout=rdap_timeout,
            )
        except rdap.RdapError as exc:
            rdap_error = str(exc)
            logger.info("RDAP failed for %s: %s", domain, exc)

    if result is None and use_whois:
        try:
            result = await whois.lookup(
                domain,
                tld,
                whois_server=whois_server,
                timeout=whois_timeout,
            )
        except whois.WhoisError as exc:
            whois_error = str(exc)
            logger.info("WHOIS failed for %s: %s", domain, exc)

    if result is None:
        errors = [message for message in (rdap_error, whois_error) if message]
        if not errors:
            errors.append(f"Для зоны .{tld} не настроен рабочий RDAP/WHOIS-источник.")
        return CheckOutcome(
            domain=domain,
            tld=tld,
            status="error",
            available=None,
            source=None,
            rdap_url=rdap_base,
            whois_server=whois_server,
            error="; ".join(errors)[:1000],
            raw={"rdap_error": rdap_error, "whois_error": whois_error},
        )

    if result.available:
        return _from_provider(domain, tld, result, "available")

    dns_ok = False
    dns_records: list[dict[str, Any]] = []
    nameservers = list(result.nameservers or [])
    try:
        dns_result = await dns_lookup.lookup(domain, timeout=dns_timeout)
        dns_ok = True
        dns_records = dns_result.records
        if dns_result.nameservers:
            nameservers = dns_result.nameservers
    except dns_lookup.DnsLookupError as exc:
        logger.warning("DNS lookup failed for %s: %s", domain, exc)

    nameservers = sorted({str(ns).strip().rstrip(".").lower() for ns in nameservers if ns})
    status = compute_status(False, result.expiration_date, warning_days)
    outcome = _from_provider(domain, tld, result, status)
    outcome.nameservers = nameservers
    outcome.dns_records = dns_records
    outcome.dns_ok = dns_ok
    return outcome


async def check_domain(raw_domain: str, *, persist: bool = True) -> dict[str, Any]:
    started = time.monotonic()
    conn = db.connect()
    try:
        settings = db.load_settings(conn)
        tlds = [str(row["tld"]) for row in db.load_tlds(conn, only_enabled=True)]
    finally:
        conn.close()

    domain, tld = normalize_domain(raw_domain, tlds)

    conn = db.connect()
    try:
        tld_cfg = db.tld_config(conn, tld)
    finally:
        conn.close()

    if not tld_cfg.get("enabled", True):
        raise DomainValidationError(f"Доменная зона .{tld} отключена в настройках.")

    outcome = await _perform(domain, tld, tld_cfg, settings)
    outcome.duration_ms = int((time.monotonic() - started) * 1000)

    if persist:
        return storage.save_outcome(outcome, settings)

    return {
        "domain": outcome.domain,
        "tld": outcome.tld,
        "status": outcome.status,
        "available": outcome.available,
        "source": outcome.source,
        "registration_date": outcome.registration_date,
        "updated_date": outcome.updated_date,
        "expiration_date": outcome.expiration_date,
        "deletion_date": outcome.deletion_date,
        "redemption_until": outcome.redemption_until,
        "registrar_name": outcome.registrar_name,
        "dnssec": outcome.dnssec,
        "statuses": outcome.statuses,
        "nameservers": outcome.nameservers,
        "dns": outcome.dns_records,
        "error": outcome.error,
        "duration_ms": outcome.duration_ms,
    }
