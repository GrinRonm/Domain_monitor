from __future__ import annotations

from dataclasses import dataclass, field
from typing import Any, Iterable
from urllib.parse import urlparse

from ..domain_utils import DomainValidationError, normalize_domain


class DiscoveryError(RuntimeError):
    pass


@dataclass
class DiscoverySource:
    id: int
    name: str
    type: str
    url: str | None
    config: dict[str, Any] = field(default_factory=dict)
    enabled: bool = True


class DiscoveryAdapter:
    def __init__(self, source: DiscoverySource) -> None:
        self.source = source

    async def fetch(self, limit: int) -> list[str]:
        raise NotImplementedError


def clean_candidate(value: object) -> str | None:
    text = str(value or "").strip().strip("\"'").strip()
    if not text or text.startswith(("#", "//")):
        return None
    if "://" in text:
        host = urlparse(text).hostname or ""
        text = host
    else:
        text = text.split("/", 1)[0].split("?", 1)[0].split("#", 1)[0]
    text = text.strip().strip(".").lower()
    return text or None


def filter_candidates(
    values: Iterable[object],
    allowed_tlds: Iterable[str],
    limit: int,
) -> list[tuple[str, str]]:
    """Normalise candidates and keep only supported second-level domains."""

    tlds = tuple(sorted({str(t).lower().lstrip(".") for t in allowed_tlds if t}))
    result: list[tuple[str, str]] = []
    seen: set[str] = set()
    for value in values:
        cleaned = clean_candidate(value)
        if not cleaned or cleaned in seen:
            continue
        try:
            domain, tld = normalize_domain(cleaned, tlds)
        except DomainValidationError:
            continue
        if domain in seen:
            continue
        seen.add(domain)
        result.append((domain, tld))
        if len(result) >= limit:
            break
    return result
