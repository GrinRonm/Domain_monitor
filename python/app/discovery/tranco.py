from __future__ import annotations

import io
import logging
import zipfile

from ..http_client import HttpFetchError, safe_http_get
from .base import DiscoveryAdapter, DiscoveryError, DiscoverySource

logger = logging.getLogger(__name__)

MAX_UNCOMPRESSED_BYTES = 300 * 1024 * 1024


class TrancoAdapter(DiscoveryAdapter):
    """Reads a Tranco-style ZIP archive containing ``rank,domain`` rows."""

    def __init__(self, source: DiscoverySource) -> None:
        super().__init__(source)
        config = source.config or {}
        self.domain_column = int(config.get("domain_column", 1) or 1)

    async def fetch(self, limit: int) -> list[str]:
        url = (self.source.url or "").strip()
        if not url:
            raise DiscoveryError("Для Tranco-источника не задан URL архива.")

        try:
            response = await safe_http_get(url, retries=2)
        except HttpFetchError as exc:
            raise DiscoveryError(f"Не удалось скачать список Tranco: {exc}") from exc
        if response.status != 200:
            raise DiscoveryError(f"Источник Tranco вернул HTTP {response.status}.")

        try:
            archive = zipfile.ZipFile(io.BytesIO(response.content))
        except zipfile.BadZipFile as exc:
            raise DiscoveryError("Источник Tranco вернул повреждённый ZIP-архив.") from exc

        names = [name for name in archive.namelist() if name.lower().endswith((".csv", ".txt"))]
        if not names:
            raise DiscoveryError("В ZIP-архиве Tranco не найден CSV-файл.")
        name = names[0]

        raw_limit = max(limit * 20, limit + 1000)
        raw_limit = min(raw_limit, 500_000)
        values: list[str] = []
        total_bytes = 0

        try:
            with archive.open(name) as raw:
                stream = io.TextIOWrapper(raw, encoding="utf-8", errors="replace")
                for line in stream:
                    total_bytes += len(line)
                    if total_bytes > MAX_UNCOMPRESSED_BYTES:
                        raise DiscoveryError("Распакованный список Tranco превысил лимит размера.")
                    line = line.strip()
                    if not line:
                        continue
                    parts = line.split(",")
                    if len(parts) <= self.domain_column:
                        continue
                    value = parts[self.domain_column].strip()
                    if not value or value.lower() in ("domain", "domain_name"):
                        continue
                    values.append(value)
                    if len(values) >= raw_limit:
                        break
        except DiscoveryError:
            raise
        except (OSError, EOFError, RuntimeError) as exc:
            raise DiscoveryError(f"Не удалось прочитать ZIP-архив Tranco: {exc}") from exc
        finally:
            archive.close()

        logger.info("Tranco source %s returned %d raw candidates", self.source.name, len(values))
        return values
