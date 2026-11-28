from __future__ import annotations

import asyncio
import ipaddress
import socket
from dataclasses import dataclass
from email.utils import parsedate_to_datetime
from urllib.parse import urljoin, urlsplit

import httpx

from .config import get_config


class HttpFetchError(RuntimeError):
    def __init__(self, message: str, *, retryable: bool = True, status: int | None = None):
        super().__init__(message)
        self.retryable = retryable
        self.status = status


class UnsafeUrlError(HttpFetchError):
    def __init__(self, message: str):
        super().__init__(message, retryable=False)


@dataclass
class HttpResponse:
    status: int
    url: str
    headers: dict[str, str]
    content: bytes

    @property
    def text(self) -> str:
        charset = "utf-8"
        content_type = self.headers.get("content-type", "")
        if "charset=" in content_type:
            charset = content_type.split("charset=", 1)[1].split(";", 1)[0].strip() or "utf-8"
        try:
            return self.content.decode(charset, errors="replace")
        except LookupError:
            return self.content.decode("utf-8", errors="replace")


async def _assert_public_url(url: str) -> None:
    parts = urlsplit(url)
    if parts.scheme not in ("http", "https"):
        raise UnsafeUrlError("Разрешены только http/https URL.")
    if not parts.hostname:
        raise UnsafeUrlError("URL без хоста.")
    host = parts.hostname.strip("[]").lower()
    port = parts.port or (443 if parts.scheme == "https" else 80)

    try:
        ip = ipaddress.ip_address(host)
        if not ip.is_global:
            raise UnsafeUrlError("Запрос к частному или служебному IP запрещён.")
        return
    except ValueError:
        pass

    if host in ("localhost", "localhost.localdomain") or host.endswith(".local"):
        raise UnsafeUrlError("Запрос к локальному хосту запрещён.")

    try:
        infos = await asyncio.to_thread(
            socket.getaddrinfo, host, port, socket.AF_UNSPEC, socket.SOCK_STREAM
        )
    except socket.gaierror as exc:
        raise HttpFetchError(f"Не удалось разрешить хост {host}: {exc}", retryable=True) from exc

    if not infos:
        raise HttpFetchError(f"Хост {host} не имеет адресов.", retryable=True)
    for info in infos:
        address = info[4][0]
        try:
            ip = ipaddress.ip_address(address)
        except ValueError:
            continue
        if not ip.is_global:
            raise UnsafeUrlError(f"Хост {host} указывает на непубличный адрес.")


def _retry_after_seconds(value: str | None) -> float:
    if not value:
        return 2.0
    value = value.strip()
    try:
        return max(1.0, min(30.0, float(value)))
    except ValueError:
        pass
    try:
        dt = parsedate_to_datetime(value)
        return max(1.0, min(30.0, (dt.timestamp() - asyncio.get_event_loop().time())))
    except Exception:
        return 2.0


async def safe_http_get(
    url: str,
    *,
    timeout: float | None = None,
    max_bytes: int | None = None,
    headers: dict[str, str] | None = None,
    retries: int = 2,
    follow_redirects: int = 3,
) -> HttpResponse:
    cfg = get_config()
    timeout = timeout or cfg.http_timeout
    max_bytes = max_bytes or cfg.max_http_bytes
    request_headers = {
        "User-Agent": cfg.user_agent,
        "Accept": "application/json, application/rdap+json, text/plain;q=0.9, */*;q=0.5",
    }
    if headers:
        request_headers.update(headers)

    current = url
    attempts = 0
    async with httpx.AsyncClient(timeout=timeout, follow_redirects=False, verify=True) as client:
        while True:
            await _assert_public_url(current)
            try:
                async with client.stream("GET", current, headers=request_headers) as response:
                    if response.status_code in (301, 302, 303, 307, 308):
                        location = response.headers.get("location")
                        if not location:
                            raise HttpFetchError("Редирект без Location.", retryable=False, status=response.status_code)
                        if follow_redirects <= 0:
                            raise HttpFetchError("Слишком много редиректов.", retryable=False, status=response.status_code)
                        current = urljoin(current, location)
                        follow_redirects -= 1
                        continue

                    if response.status_code == 429 or response.status_code >= 500:
                        if attempts < retries:
                            attempts += 1
                            await asyncio.sleep(_retry_after_seconds(response.headers.get("retry-after")))
                            continue
                        raise HttpFetchError(
                            f"Источник вернул HTTP {response.status_code}.",
                            retryable=True,
                            status=response.status_code,
                        )

                    content_length = response.headers.get("content-length")
                    if content_length and int(content_length) > max_bytes:
                        raise HttpFetchError("Ответ источника слишком большой.", retryable=False, status=response.status_code)

                    chunks: list[bytes] = []
                    total = 0
                    async for chunk in response.aiter_bytes():
                        total += len(chunk)
                        if total > max_bytes:
                            raise HttpFetchError("Ответ источника превысил лимит размера.", retryable=False)
                        chunks.append(chunk)

                    return HttpResponse(
                        status=response.status_code,
                        url=str(response.url),
                        headers={k.lower(): v for k, v in response.headers.items()},
                        content=b"".join(chunks),
                    )
            except httpx.TimeoutException as exc:
                if attempts < retries:
                    attempts += 1
                    await asyncio.sleep(1.5 * attempts)
                    continue
                raise HttpFetchError("Таймаут запроса к источнику.", retryable=True) from exc
            except httpx.HTTPError as exc:
                if attempts < retries:
                    attempts += 1
                    await asyncio.sleep(1.5 * attempts)
                    continue
                raise HttpFetchError(f"Ошибка HTTP-запроса: {exc}", retryable=True) from exc
