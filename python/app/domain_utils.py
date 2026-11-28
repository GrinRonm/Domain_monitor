from __future__ import annotations

import ipaddress
import re
from datetime import datetime, timedelta, timezone
from email.utils import parsedate_to_datetime
from typing import Iterable

DOMAIN_LABEL_RE = re.compile(r"^(?!-)[a-z0-9-]{1,63}(?<!-)$")
DATE_RE = re.compile(r"(\d{4})-(\d{2})-(\d{2})")
WHOIS_DATE_FORMATS = (
    "%Y-%m-%dT%H:%M:%S%z",
    "%Y-%m-%dT%H:%M:%SZ",
    "%Y-%m-%dT%H:%M:%S",
    "%Y-%m-%d %H:%M:%S",
    "%Y-%m-%d",
    "%d.%m.%Y",
    "%d-%b-%Y",
    "%Y.%m.%d",
)


class DomainValidationError(ValueError):
    pass


def utc_now() -> datetime:
    return datetime.now(timezone.utc)


def now_iso() -> str:
    return utc_now().strftime("%Y-%m-%dT%H:%M:%SZ")


def iso_in(seconds: float) -> str:
    return (utc_now() + timedelta(seconds=seconds)).strftime("%Y-%m-%dT%H:%M:%SZ")


def normalize_domain(raw: str, allowed_tlds: Iterable[str]) -> tuple[str, str]:
    value = (raw or "").strip()
    if not value:
        raise DomainValidationError("Введите доменное имя.")

    if "://" in value:
        from urllib.parse import urlparse

        parsed = urlparse(value)
        value = parsed.hostname or ""
    else:
        value = re.split(r"[/?#]", value, maxsplit=1)[0]

    value = value.strip().strip(".").lower()
    if not value:
        raise DomainValidationError("Некорректное доменное имя.")

    try:
        if any(ord(ch) > 127 for ch in value):
            value = value.encode("idna").decode("ascii")
    except UnicodeError as exc:
        raise DomainValidationError("Некорректное IDN-имя.") from exc

    try:
        ipaddress.ip_address(value)
    except ValueError:
        pass
    else:
        raise DomainValidationError("IP-адреса не поддерживаются.")

    if len(value) > 253:
        raise DomainValidationError("Доменное имя слишком длинное.")

    tld_list = sorted({str(t).lower().lstrip(".") for t in allowed_tlds if t}, key=len, reverse=True)
    matched = None
    for tld in tld_list:
        if value.endswith("." + tld):
            matched = tld
            break
    if matched is None:
        zones = ", ".join("." + t for t in tld_list)
        raise DomainValidationError(f"Доменная зона не поддерживается. Доступные зоны: {zones}.")

    prefix = value[: -(len(matched) + 1)]
    if not prefix or "." in prefix:
        raise DomainValidationError("Укажите домен второго уровня без поддомена, например example.com.")
    if not DOMAIN_LABEL_RE.match(prefix):
        raise DomainValidationError("Недопустимые символы в доменном имени.")
    if not all(DOMAIN_LABEL_RE.match(label) for label in matched.split(".")):
        raise DomainValidationError("Некорректная доменная зона.")

    return value, matched


def normalize_date(value: object) -> str | None:
    if value is None:
        return None
    text = str(value).strip()
    if not text:
        return None

    match = DATE_RE.search(text)
    if match:
        year, month, day = (int(part) for part in match.groups())
        try:
            return datetime(year, month, day, tzinfo=timezone.utc).strftime("%Y-%m-%d")
        except ValueError:
            pass

    try:
        parsed = parsedate_to_datetime(text)
        if parsed:
            return parsed.astimezone(timezone.utc).strftime("%Y-%m-%d")
    except (TypeError, ValueError, OverflowError):
        pass

    for fmt in WHOIS_DATE_FORMATS:
        try:
            parsed = datetime.strptime(text, fmt)
            if parsed.tzinfo is None:
                parsed = parsed.replace(tzinfo=timezone.utc)
            return parsed.astimezone(timezone.utc).strftime("%Y-%m-%d")
        except ValueError:
            continue

    try:
        parsed = datetime.fromisoformat(text.replace("Z", "+00:00"))
        if parsed.tzinfo is None:
            parsed = parsed.replace(tzinfo=timezone.utc)
        return parsed.astimezone(timezone.utc).strftime("%Y-%m-%d")
    except ValueError:
        return None


def parse_date(value: str | None) -> datetime | None:
    if not value:
        return None
    try:
        return datetime.strptime(value[:10], "%Y-%m-%d").replace(tzinfo=timezone.utc)
    except ValueError:
        return None


def days_until(value: str | None) -> int | None:
    parsed = parse_date(value)
    if parsed is None:
        return None
    today = utc_now().replace(hour=0, minute=0, second=0, microsecond=0)
    return (parsed.date() - today.date()).days


def compute_status(available: bool | None, expiration_date: str | None, warning_days: int) -> str:
    if available is True:
        return "available"
    if available is None:
        return "unknown"
    if not expiration_date:
        return "registered"
    days = days_until(expiration_date)
    if days is None:
        return "registered"
    if days < 0:
        return "expired"
    if days <= warning_days:
        return "expiring"
    return "registered"


def next_check_iso(settings: dict[str, str], status: str, expiration_date: str | None, failures: int = 0) -> str:
    def setting_float(key: str, default: float) -> float:
        try:
            return float(settings.get(key, default))
        except (TypeError, ValueError):
            return default

    if status == "error":
        base = setting_float("check_retry_base_minutes", 15.0) * 60
        max_attempts = int(setting_float("check_retry_max_attempts", 5))
        exponent = max(0, min(failures - 1, max_attempts))
        return iso_in(min(base * (2 ** exponent), 24 * 3600))

    if status == "available":
        return iso_in(setting_float("monitor_interval_available_days", 7.0) * 86400)
    if status == "unknown":
        return iso_in(setting_float("monitor_interval_unknown_hours", 12.0) * 3600)
    if status == "expired":
        return iso_in(setting_float("monitor_interval_expired_days", 2.0) * 86400)

    days = days_until(expiration_date)
    if days is None:
        return iso_in(setting_float("monitor_interval_unknown_hours", 12.0) * 3600)
    if days > 90:
        interval = setting_float("monitor_interval_gt90_days", 7.0)
    elif days >= 30:
        interval = setting_float("monitor_interval_30_90_days", 2.0)
    elif days >= 7:
        interval = setting_float("monitor_interval_7_30_days", 1.0)
    else:
        interval = setting_float("monitor_interval_lt7_days", 0.25)
    return iso_in(interval * 86400)


def parse_settings(raw: dict[str, str]) -> dict[str, str]:
    return {str(k): "" if v is None else str(v) for k, v in raw.items()}


def truncate(value: object, limit: int = 1000) -> str | None:
    if value is None:
        return None
    text = str(value)
    return text if len(text) <= limit else text[: limit - 1] + "…"
