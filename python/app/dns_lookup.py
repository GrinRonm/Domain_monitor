from __future__ import annotations

import asyncio
import logging
from dataclasses import dataclass, field

import dns.exception
import dns.resolver

from .config import get_config

logger = logging.getLogger(__name__)

RECORD_TYPES = ("A", "AAAA", "CNAME", "MX", "NS", "TXT", "SOA", "CAA")


class DnsLookupError(RuntimeError):
    pass


@dataclass
class DnsResult:
    nameservers: list[str] = field(default_factory=list)
    records: list[dict[str, object]] = field(default_factory=list)


def _strip_dot(value: str) -> str:
    return value.strip().rstrip(".").lower()


def _value_for(record_type: str, rdata: object) -> tuple[str, int | None]:
    if record_type in ("A", "AAAA"):
        return str(rdata), None
    if record_type in ("CNAME", "NS"):
        return _strip_dot(str(rdata)), None
    if record_type == "MX":
        preference = int(getattr(rdata, "preference", 0))
        exchange = _strip_dot(str(getattr(rdata, "exchange", "")))
        return exchange, preference
    if record_type == "TXT":
        strings = getattr(rdata, "strings", None)
        if strings:
            return " ".join(part.decode("utf-8", errors="replace") for part in strings), None
        return str(rdata).strip('"'), None
    if record_type == "SOA":
        mname = _strip_dot(str(getattr(rdata, "mname", "")))
        rname = _strip_dot(str(getattr(rdata, "rname", "")))
        serial = getattr(rdata, "serial", "")
        return f"{mname} {rname} serial={serial}", None
    if record_type == "CAA":
        flags = getattr(rdata, "flags", "")
        tag = getattr(rdata, "tag", b"")
        if isinstance(tag, bytes):
            tag = tag.decode("ascii", errors="replace")
        value = getattr(rdata, "value", b"")
        if isinstance(value, bytes):
            value = value.decode("utf-8", errors="replace")
        return f'{flags} {tag} "{value}"', None
    return str(rdata), None


def _lookup_sync(domain: str, resolvers: tuple[str, ...], timeout: float) -> DnsResult:
    resolver = dns.resolver.Resolver(configure=False)
    if resolvers:
        resolver.nameservers = list(resolvers)
    resolver.timeout = max(1.0, min(float(timeout), 30.0))
    resolver.lifetime = max(1.0, min(float(timeout) * 2, 60.0))
    resolver.retry_servfail = True

    result = DnsResult()
    for record_type in RECORD_TYPES:
        try:
            answer = resolver.resolve(domain, record_type, raise_on_no_answer=False)
        except dns.resolver.NXDOMAIN:
            break
        except (
            dns.resolver.NoAnswer,
            dns.resolver.NoNameservers,
            dns.resolver.LifetimeTimeout,
            dns.exception.Timeout,
            dns.exception.DNSException,
        ) as exc:
            logger.debug("DNS %s lookup for %s failed: %s", record_type, domain, exc)
            continue

        rrset = getattr(answer, "rrset", None)
        if rrset is None:
            continue
        for rdata in rrset:
            try:
                value, priority = _value_for(record_type, rdata)
            except (TypeError, ValueError):
                continue
            if not value:
                continue
            result.records.append(
                {
                    "record_type": record_type,
                    "name": domain,
                    "value": value,
                    "ttl": int(getattr(rrset, "ttl", 0) or 0),
                    "priority": priority,
                }
            )
            if record_type == "NS" and value not in result.nameservers:
                result.nameservers.append(value)

    result.nameservers.sort()
    return result


async def lookup(
    domain: str,
    *,
    resolvers: tuple[str, ...] | None = None,
    timeout: float | None = None,
) -> DnsResult:
    cfg = get_config()
    try:
        return await asyncio.to_thread(
            _lookup_sync,
            domain,
            resolvers or cfg.dns_resolvers,
            timeout or 5.0,
        )
    except Exception as exc:  # noqa: BLE001 - dnspython raises a wide range of errors
        raise DnsLookupError(f"DNS-запрос не выполнен: {exc}") from exc
