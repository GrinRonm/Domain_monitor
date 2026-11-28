from __future__ import annotations

import os
from dataclasses import dataclass
from functools import lru_cache


def _env(name: str, default: str) -> str:
    value = os.getenv(name)
    return value if value not in (None, "") else default


def _env_int(name: str, default: int) -> int:
    try:
        return int(_env(name, str(default)))
    except ValueError:
        return default


def _env_float(name: str, default: float) -> float:
    try:
        return float(_env(name, str(default)))
    except ValueError:
        return default


@dataclass(frozen=True)
class Config:
    db_path: str
    internal_token: str
    supported_tlds: tuple[str, ...]
    rdap_bootstrap_url: str
    http_timeout: float
    rdap_min_interval: float
    whois_min_interval: float
    dns_resolvers: tuple[str, ...]
    user_agent: str
    max_http_bytes: int
    worker_poll_seconds: int
    worker_batch_size: int
    log_level: str
    discovery_default_limit: int
    discovery_check_limit: int
    api_host: str
    api_port: int


@lru_cache(maxsize=1)
def get_config() -> Config:
    tlds = tuple(
        t.strip().lower().lstrip(".")
        for t in _env("SUPPORTED_TLDS", "com,net,org,ru,dev").split(",")
        if t.strip()
    )
    resolvers = tuple(
        r.strip() for r in _env("DNS_RESOLVERS", "1.1.1.1,8.8.8.8").split(",") if r.strip()
    )
    return Config(
        db_path=_env("DB_PATH", "/data/domain_monitor.sqlite"),
        internal_token=_env("INTERNAL_API_TOKEN", ""),
        supported_tlds=tlds,
        rdap_bootstrap_url=_env("RDAP_BOOTSTRAP_URL", "https://data.iana.org/rdap/dns.json"),
        http_timeout=_env_float("HTTP_TIMEOUT_SECONDS", 15.0),
        rdap_min_interval=_env_float("RDAP_MIN_INTERVAL_SECONDS", 1.0),
        whois_min_interval=_env_float("WHOIS_MIN_INTERVAL_SECONDS", 2.0),
        dns_resolvers=resolvers,
        user_agent=_env("HTTP_USER_AGENT", "DomainMonitor/1.0 (+self-hosted domain monitoring)"),
        max_http_bytes=_env_int("MAX_HTTP_BYTES", 64 * 1024 * 1024),
        worker_poll_seconds=_env_int("WORKER_POLL_SECONDS", 20),
        worker_batch_size=_env_int("WORKER_BATCH_SIZE", 3),
        log_level=_env("LOG_LEVEL", "INFO").upper(),
        discovery_default_limit=_env_int("DISCOVERY_DEFAULT_LIMIT", 1000),
        discovery_check_limit=_env_int("DISCOVERY_CHECK_LIMIT", 20),
        api_host=_env("API_HOST", "0.0.0.0"),
        api_port=_env_int("API_PORT", 8000),
    )
