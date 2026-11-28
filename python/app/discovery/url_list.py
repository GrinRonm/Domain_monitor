from __future__ import annotations

import csv
import io
import logging

from ..http_client import HttpFetchError, safe_http_get
from .base import DiscoveryAdapter, DiscoveryError, DiscoverySource

logger = logging.getLogger(__name__)

MAX_TEXT_BYTES = 64 * 1024 * 1024


class UrlListAdapter(DiscoveryAdapter):
    """Reads plain-text or CSV domain lists from an HTTP(S) URL."""

    def __init__(self, source: DiscoverySource) -> None:
        super().__init__(source)
        config = source.config or {}
        self.format = str(config.get("format") or "plain").strip().lower()
        self.domain_column = int(config.get("domain_column", 0) or 0)
        self.has_header = bool(config.get("has_header", False))
        self.delimiter = str(config.get("delimiter") or ",")

    async def fetch(self, limit: int) -> list[str]:
        url = (self.source.url or "").strip()
        if not url:
            raise DiscoveryError("Для источника списка не задан URL.")

        try:
            response = await safe_http_get(url, retries=2)
        except HttpFetchError as exc:
            raise DiscoveryError(f"Не удалось скачать список доменов: {exc}") from exc
        if response.status != 200:
            raise DiscoveryError(f"Источник списка вернул HTTP {response.status}.")
        if len(response.content) > MAX_TEXT_BYTES:
            raise DiscoveryError("Список доменов превысил допустимый размер.")

        text = response.text
        raw_limit = min(max(limit * 20, limit + 1000), 500_000)
        values: list[str] = []

        if self.format in ("csv", "majestic"):
            reader = csv.reader(io.StringIO(text), delimiter=self.delimiter[:1] or ",")
            if self.has_header:
                next(reader, None)
            for row in reader:
                if not row:
                    continue
                index = self.domain_column if self.domain_column < len(row) else 0
                value = row[index].strip()
                if value:
                    values.append(value)
                if len(values) >= raw_limit:
                    break
        else:
            for line in text.splitlines():
                line = line.strip()
                if not line or line.startswith(("#", "%", "//")):
                    continue
                values.append(line)
                if len(values) >= raw_limit:
                    break

        logger.info("List source %s returned %d raw candidates", self.source.name, len(values))
        return values
