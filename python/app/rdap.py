from __future__ import annotations

import asyncio
import json
import logging
import time
from dataclasses import dataclass, field
from typing import Any
from urllib.parse import urlparse

from .config import get_config
from .domain_utils import normalize_date
from .http_client import HttpFetchError, safe_http_get

logger = logging.getLogger(__name__)

BOOTSTRAP_TTL_SECONDS = 6 * 60 * 60


class RdapError(RuntimeError):
    def __init__(self, message: str, *, retryable: bool = True):
        super().__init__(message)
        self.retryable = retryable


@dataclass
class RdapResult:
    domain: str
    tld: str
    available: bool
    source: str = "rdap"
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
    raw: dict[str, Any] | None = None


class _IntervalLimiter:
    """Serialises outbound registry requests and enforces a minimum interval."""

    def __init__(self, interval: float) -> None:
        self._interval = max(0.0, float(interval))
        self._lock = asyncio.Lock()
        self._last = 0.0

    async def wait(self) -> None:
        async with self._lock:
            if self._interval > 0 and self._last > 0:
                delay = self._interval - (time.monotonic() - self._last)
                if delay > 0:
                    await asyncio.sleep(delay)
            self._last = time.monotonic()


class _HostIntervalLimiters:
    """Serialises outbound requests per RDAP host so different registries run in parallel."""

    def __init__(self, interval: float) -> None:
        self._interval = max(0.0, float(interval))
        self._limiters: dict[str, _IntervalLimiter] = {}

    async def wait(self, url: str) -> None:
        host = urlparse(url).netloc.lower() or "default"
        limiter = self._limiters.get(host)
        if limiter is None:
            limiter = _IntervalLimiter(self._interval)
            self._limiters[host] = limiter
        await limiter.wait()


_rdap_limiter = _HostIntervalLimiters(get_config().rdap_min_interval)
_bootstrap: dict[str, str] | None = None
_bootstrap_at = 0.0
_bootstrap_lock = asyncio.Lock()


async def bootstrap_services() -> dict[str, str]:
    """Return a TLD -> RDAP base URL map from the IANA bootstrap file."""

    global _bootstrap, _bootstrap_at
    now = time.monotonic()
    if _bootstrap is not None and now - _bootstrap_at < BOOTSTRAP_TTL_SECONDS:
        return _bootstrap

    async with _bootstrap_lock:
        now = time.monotonic()
        if _bootstrap is not None and now - _bootstrap_at < BOOTSTRAP_TTL_SECONDS:
            return _bootstrap

        cfg = get_config()
        try:
            response = await safe_http_get(cfg.rdap_bootstrap_url, retries=2)
            if response.status != 200:
                raise RdapError(f"IANA bootstrap вернул HTTP {response.status}.")
            payload = json.loads(response.text)
            services = payload.get("services")
            if not isinstance(services, list):
                raise RdapError("IANA bootstrap содержит некорректный JSON.")
            mapping: dict[str, str] = {}
            for service in services:
                if not isinstance(service, list) or len(service) != 2:
                    continue
                tlds, urls = service
                if not isinstance(tlds, list) or not isinstance(urls, list) or not urls:
                    continue
                base = next(
                    (str(url) for url in urls if str(url).lower().startswith("https://")),
                    str(urls[0]),
                )
                base = base.strip()
                if not base:
                    continue
                for tld in tlds:
                    key = str(tld).strip().lower().lstrip(".")
                    if key:
                        mapping[key] = base
            _bootstrap = mapping
            _bootstrap_at = time.monotonic()
            logger.info("Loaded IANA RDAP bootstrap for %d TLDs", len(mapping))
            return mapping
        except (HttpFetchError, ValueError, RdapError) as exc:
            logger.warning("Unable to load IANA RDAP bootstrap: %s", exc)
            if _bootstrap is not None:
                return _bootstrap
            return {}


async def resolve_base_url(tld: str, override: str | None) -> str | None:
    if override and str(override).strip():
        return str(override).strip()
    services = await bootstrap_services()
    return services.get(tld.lower().lstrip("."))


def _append_domain(base: str, domain: str) -> str:
    base = base.strip().rstrip("/")
    if base.endswith("/domain"):
        return f"{base}/{domain}"
    return f"{base}/domain/{domain}"


def _event_date(events: Any, names: set[str]) -> str | None:
    if not isinstance(events, list):
        return None
    for event in events:
        if not isinstance(event, dict):
            continue
        action = str(event.get("eventAction") or "").strip().lower()
        if action in names:
            value = normalize_date(event.get("eventDate"))
            if value:
                return value
    return None


def _vcard_value(vcard: Any, key: str) -> str | None:
    if not isinstance(vcard, list) or len(vcard) < 2 or not isinstance(vcard[1], list):
        return None
    wanted = key.lower()
    for entry in vcard[1]:
        if not isinstance(entry, list) or len(entry) < 4:
            continue
        if str(entry[0]).lower() != wanted:
            continue
        value = entry[3]
        if isinstance(value, list):
            value = " ".join(str(part) for part in value if part)
        text = str(value).strip()
        if text:
            return text
    return None


def _vcard_country(vcard: Any) -> str | None:
    if not isinstance(vcard, list) or len(vcard) < 2 or not isinstance(vcard[1], list):
        return None
    for entry in vcard[1]:
        if not isinstance(entry, list) or len(entry) < 4 or str(entry[0]).lower() != "adr":
            continue
        value = entry[3]
        if isinstance(value, list):
            parts = [str(part).strip() for part in value if part]
            if parts:
                return parts[-1]
    return None


def _registrar_from_entities(payload: dict[str, Any]) -> dict[str, str | None]:
    result: dict[str, str | None] = {
        "name": None,
        "iana_id": None,
        "country": None,
        "website": None,
    }
    entities = payload.get("entities")
    if not isinstance(entities, list):
        return result
    for entity in entities:
        if not isinstance(entity, dict):
            continue
        roles = [str(role).lower() for role in (entity.get("roles") or [])]
        if "registrar" not in roles:
            continue
        vcard = entity.get("vcardArray")
        result["name"] = _vcard_value(vcard, "fn") or str(entity.get("handle") or "").strip() or None
        result["country"] = _vcard_country(vcard)
        public_ids = entity.get("publicIds")
        if isinstance(public_ids, list):
            for public_id in public_ids:
                if not isinstance(public_id, dict):
                    continue
                if "iana" in str(public_id.get("type") or "").lower():
                    result["iana_id"] = str(public_id.get("identifier") or "").strip() or None
                    break
        links = entity.get("links")
        if isinstance(links, list):
            for link in links:
                if not isinstance(link, dict):
                    continue
                href = str(link.get("href") or "").strip()
                if href.startswith(("http://", "https://")):
                    result["website"] = href
                    break
        break
    return result


def _nameservers(payload: dict[str, Any]) -> list[str]:
    names: list[str] = []
    items = payload.get("nameservers")
    if not isinstance(items, list):
        return names
    for item in items:
        if not isinstance(item, dict):
            continue
        name = item.get("ldhName") or item.get("unicodeName")
        if name:
            names.append(str(name).strip().rstrip(".").lower())
    return sorted(set(name for name in names if name))


def _statuses(payload: dict[str, Any]) -> list[str]:
    raw = payload.get("status")
    if not isinstance(raw, list):
        return []
    values = []
    for item in raw:
        text = str(item).strip().lower()
        if text:
            values.append(text)
    return sorted(set(values))


def _dnssec(payload: dict[str, Any]) -> bool | None:
    secure = payload.get("secureDNS")
    if not isinstance(secure, dict):
        return None
    value = secure.get("delegationSigned")
    if isinstance(value, bool):
        return value
    if isinstance(value, str):
        return value.strip().lower() == "true"
    return None


def parse_rdap(domain: str, tld: str, payload: dict[str, Any], url: str) -> RdapResult:
    registrar = _registrar_from_entities(payload)
    events = payload.get("events")
    expiration = _event_date(events, {"expiration", "registrar expiration"})
    redemption = _event_date(events, {"redemption period", "redemption"})
    return RdapResult(
        domain=domain,
        tld=tld,
        available=False,
        source="rdap",
        rdap_url=url,
        registration_date=_event_date(events, {"registration"}),
        updated_date=_event_date(events, {"last changed", "last update of rdap database", "last update"}),
        expiration_date=expiration,
        deletion_date=_event_date(events, {"deletion", "delete"}),
        redemption_until=redemption,
        registrar_name=registrar["name"],
        registrar_iana_id=registrar["iana_id"],
        registrar_country=registrar["country"],
        registrar_website=registrar["website"],
        dnssec=_dnssec(payload),
        statuses=_statuses(payload),
        nameservers=_nameservers(payload),
        raw=payload,
    )


async def lookup(
    domain: str,
    tld: str,
    *,
    base_url: str | None = None,
    timeout: float | None = None,
) -> RdapResult:
    cfg = get_config()
    base = await resolve_base_url(tld, base_url)
    if not base:
        raise RdapError(
            f"Для зоны .{tld} не настроен RDAP и IANA bootstrap не содержит запись.",
            retryable=False,
        )

    url = _append_domain(base, domain)
    await _rdap_limiter.wait(url)
    try:
        response = await safe_http_get(
            url,
            timeout=timeout or cfg.http_timeout,
            headers={"Accept": "application/rdap+json, application/json"},
            retries=1,
        )
    except HttpFetchError as exc:
        raise RdapError(f"RDAP-запрос не выполнен: {exc}", retryable=exc.retryable) from exc

    if response.status == 404:
        return RdapResult(
            domain=domain,
            tld=tld,
            available=True,
            source="rdap",
            rdap_url=url,
            raw={"http_status": 404, "url": url},
        )

    if response.status == 400:
        # Some registries answer 400 for a syntactically valid but unknown
        # second-level name. Only the RDAP error code can disambiguate it.
        try:
            payload = json.loads(response.text)
        except ValueError:
            payload = None
        if isinstance(payload, dict) and int(payload.get("errorCode") or 0) == 404:
            return RdapResult(
                domain=domain,
                tld=tld,
                available=True,
                source="rdap",
                rdap_url=url,
                raw={"http_status": 400, "errorCode": 404, "url": url},
            )
        raise RdapError(f"RDAP вернул HTTP 400 для {domain}.", retryable=False)

    if response.status >= 400:
        raise RdapError(
            f"RDAP вернул HTTP {response.status} для {domain}.",
            retryable=response.status == 429 or response.status >= 500,
        )

    try:
        payload = json.loads(response.text)
    except ValueError as exc:
        raise RdapError("RDAP вернул некорректный JSON.", retryable=False) from exc

    if not isinstance(payload, dict):
        raise RdapError("RDAP вернул неожиданный формат ответа.", retryable=False)

    error_code = payload.get("errorCode")
    if error_code is not None:
        try:
            code = int(error_code)
        except (TypeError, ValueError):
            code = 0
        if code == 404:
            return RdapResult(
                domain=domain,
                tld=tld,
                available=True,
                source="rdap",
                rdap_url=url,
                raw=payload,
            )
        raise RdapError(
            f"RDAP сообщил об ошибке {code}: {payload.get('title') or payload.get('description') or 'без описания'}.",
            retryable=code == 429 or code >= 500,
        )

    return parse_rdap(domain, tld, payload, url)
