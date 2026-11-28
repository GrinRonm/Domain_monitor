from __future__ import annotations

from .base import DiscoveryAdapter, DiscoveryError, DiscoverySource
from .tranco import TrancoAdapter
from .url_list import UrlListAdapter


def build_adapter(source: DiscoverySource) -> DiscoveryAdapter:
    config = source.config or {}
    fmt = str(config.get("format") or "").strip().lower()
    url = (source.url or "").strip().lower()

    if fmt in ("tranco", "tranco_zip", "tranco-zip", "zip"):
        return TrancoAdapter(source)
    if fmt in ("plain", "text", "list", "csv", "majestic"):
        return UrlListAdapter(source)
    if url.endswith(".zip"):
        return TrancoAdapter(source)
    if source.type in ("dataset", "list", "custom") and source.url:
        return UrlListAdapter(source)
    raise DiscoveryError(f"Для источника «{source.name}» не настроен адаптер или URL.")
