from __future__ import annotations

import asyncio
import ipaddress
import logging
import re
import socket
import time
from dataclasses import dataclass, field
from typing import Any

from .config import get_config
from .domain_utils import normalize_date

logger = logging.getLogger(__name__)

MAX_RESPONSE_BYTES = 512 * 1024

NO_MATCH_PATTERNS = (
    r"no entries found",
    r"no match for",
    r"no match found",
    r"not found in database",
    r"domain not found",
    r"no such domain",
    r"no data found",
    r"nothing found",
    r"no object found",
    r"object does not exist",
    r"object not found",
    r"domain is available",
    r"domain .* is available",
    r"available for registration",
    r"is free for registration",
    r"not registered",
    r"status:\s*free",
    r"status:\s*available",
)

FIELD_ALIASES = {
    "registration_date": (
        "creation date",
        "created",
        "created on",
        "created date",
        "registration date",
        "registration time",
        "registered",
    ),
    "expiration_date": (
        "registry expiry date",
        "registrar registration expiration date",
        "expiration date",
        "expiry date",
        "expire date",
        "expires",
        "paid-till",
        "renewal date",
        "valid until",
    ),
    "updated_date": (
        "updated date",
        "last updated",
        "last update",
        "last modified",
        "changed",
        "modified",
    ),
    "deletion_date": (
        "deletion date",
        "delete date",
        "free-date",
        "free date",
        "release date",
    ),
    "redemption_until": (
        "redemption date",
        "redemption until",
        "redemption period end",
    ),
}

STATUS_KEYS = ("status", "state", "domain status", "registration status")


class WhoisError(RuntimeError):
    def __init__(self, message: str, *, retryable: bool = True):
        super().__init__(message)
        self.retryable = retryable


@dataclass
class WhoisResult:
    domain: str
    tld: str
    available: bool
    source: str = "whois"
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


_whois_limiter = _IntervalLimiter(get_config().whois_min_interval)


async def _assert_public_host(host: str, port: int = 43) -> None:
    try:
        ip = ipaddress.ip_address(host)
    except ValueError:
        ip = None
    if ip is not None:
        if not ip.is_global:
            raise WhoisError("WHOIS-сервер указывает на непубличный адрес.", retryable=False)
        return

    try:
        infos = await asyncio.to_thread(
            socket.getaddrinfo, host, port, socket.AF_UNSPEC, socket.SOCK_STREAM
        )
    except socket.gaierror as exc:
        raise WhoisError(f"Не удалось разрешить WHOIS-сервер {host}: {exc}") from exc

    if not infos:
        raise WhoisError(f"WHOIS-сервер {host} не имеет адресов.")

    for info in infos:
        address = info[4][0]
        try:
            resolved = ipaddress.ip_address(address)
        except ValueError:
            continue
        if not resolved.is_global:
            raise WhoisError("WHOIS-сервер указывает на непубличный адрес.", retryable=False)


async def _query(host: str, domain: str, timeout: float) -> str:
    await _assert_public_host(host)
    try:
        reader, writer = await asyncio.wait_for(
            asyncio.open_connection(host, 43, limit=MAX_RESPONSE_BYTES),
            timeout=timeout,
        )
    except (OSError, asyncio.TimeoutError) as exc:
        raise WhoisError(f"Не удалось подключиться к WHOIS-серверу {host}: {exc}") from exc

    try:
        writer.write((domain + "\r\n").encode("ascii", errors="ignore"))
        await asyncio.wait_for(writer.drain(), timeout=timeout)
        chunks: list[bytes] = []
        total = 0
        while True:
            chunk = await asyncio.wait_for(reader.read(16384), timeout=timeout)
            if not chunk:
                break
            total += len(chunk)
            if total > MAX_RESPONSE_BYTES:
                raise WhoisError("WHOIS-ответ превысил допустимый размер.", retryable=False)
            chunks.append(chunk)
        return b"".join(chunks).decode("utf-8", errors="replace")
    except asyncio.TimeoutError as exc:
        raise WhoisError(f"Таймаут ответа WHOIS-сервера {host}.") from exc
    except OSError as exc:
        raise WhoisError(f"Ошибка чтения WHOIS-ответа: {exc}") from exc
    finally:
        writer.close()
        try:
            await writer.wait_closed()
        except (OSError, asyncio.TimeoutError):
            pass


def _clean(value: str) -> str:
    return re.sub(r"\s+", " ", value).strip().strip(".")


def _parse_fields(text: str) -> dict[str, list[str]]:
    fields: dict[str, list[str]] = {}
    for line in text.splitlines():
        if not line or line.lstrip().startswith(("%", "#", ">")):
            continue
        if ":" not in line:
            continue
        key, value = line.split(":", 1)
        key = key.strip().lower()
        value = value.strip()
        if key and value:
            fields.setdefault(key, []).append(value)
    return fields


def _first(fields: dict[str, list[str]], aliases: tuple[str, ...]) -> str | None:
    for alias in aliases:
        values = fields.get(alias)
        if values:
            for value in values:
                cleaned = _clean(value)
                if cleaned:
                    return cleaned
    return None


def _is_no_match(text: str) -> bool:
    lowered = text.lower()
    for pattern in NO_MATCH_PATTERNS:
        if re.search(pattern, lowered):
            return True
    return False


def _extract_statuses(fields: dict[str, list[str]]) -> list[str]:
    statuses: list[str] = []
    for key in STATUS_KEYS:
        for value in fields.get(key, []):
            for part in re.split(r"[,;/]", value):
                cleaned = part.strip().lower()
                if cleaned and cleaned not in ("ok", "active"):
                    statuses.append(cleaned)
                elif cleaned == "active":
                    statuses.append(cleaned)
    return sorted(set(statuses))


def _extract_nameservers(fields: dict[str, list[str]]) -> list[str]:
    names: list[str] = []
    for key in ("nserver", "name server", "nameserver", "nameservers"):
        for value in fields.get(key, []):
            first = value.split()[0] if value.split() else ""
            first = first.strip().rstrip(".").lower()
            if first and "." in first:
                names.append(first)
    return sorted(set(names))


def parse_whois(domain: str, tld: str, text: str, host: str) -> WhoisResult:
    fields = _parse_fields(text)
    no_match = _is_no_match(text)

    if no_match:
        return WhoisResult(
            domain=domain,
            tld=tld,
            available=True,
            source="whois",
            whois_server=host,
            deletion_date=normalize_date(_first(fields, FIELD_ALIASES["deletion_date"])),
            statuses=_extract_statuses(fields),
            nameservers=_extract_nameservers(fields),
            raw={"provider": "whois", "server": host, "available": True, "response": text[:20000]},
        )

    registrar_name = _first(fields, ("registrar", "registrar name", "sponsoring registrar"))
    registrar_iana = _first(fields, ("registrar iana id", "iana registrar id"))
    registrar_country = _first(fields, ("registrar country", "country"))
    registrar_website = _first(fields, ("registrar url", "registrar website", "referral url"))
    dnssec_value = _first(fields, ("dnssec",))
    dnssec: bool | None = None
    if dnssec_value:
        dnssec = dnssec_value.strip().lower() in ("yes", "signed", "true", "1")

    return WhoisResult(
        domain=domain,
        tld=tld,
        available=False,
        source="whois",
        whois_server=host,
        registration_date=normalize_date(_first(fields, FIELD_ALIASES["registration_date"])),
        updated_date=normalize_date(_first(fields, FIELD_ALIASES["updated_date"])),
        expiration_date=normalize_date(_first(fields, FIELD_ALIASES["expiration_date"])),
        deletion_date=normalize_date(_first(fields, FIELD_ALIASES["deletion_date"])),
        redemption_until=normalize_date(_first(fields, FIELD_ALIASES["redemption_until"])),
        registrar_name=registrar_name,
        registrar_iana_id=registrar_iana,
        registrar_country=registrar_country,
        registrar_website=registrar_website,
        dnssec=dnssec,
        statuses=_extract_statuses(fields),
        nameservers=_extract_nameservers(fields),
        raw={"provider": "whois", "server": host, "response": text[:20000]},
    )


async def lookup(
    domain: str,
    tld: str,
    *,
    whois_server: str | None = None,
    timeout: float | None = None,
) -> WhoisResult:
    cfg = get_config()
    host = (whois_server or "").strip()
    if not host:
        raise WhoisError(f"Для зоны .{tld} не настроен WHOIS-сервер.", retryable=False)

    await _whois_limiter.wait()
    text = await _query(host, domain, timeout or cfg.http_timeout)
    if not text.strip():
        raise WhoisError(f"WHOIS-сервер {host} вернул пустой ответ.")
    if len(text.strip()) < 10:
        raise WhoisError(f"WHOIS-сервер {host} вернул слишком короткий ответ.")

    return parse_whois(domain, tld, text, host)
