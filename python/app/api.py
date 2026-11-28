from __future__ import annotations

import asyncio
import logging
import secrets
from contextlib import asynccontextmanager
from typing import Any

from fastapi import Depends, FastAPI, Header, HTTPException
from fastapi.responses import JSONResponse
from pydantic import BaseModel, Field

from . import db
from .checker import check_domain
from .config import get_config
from .domain_utils import DomainValidationError, now_iso

logger = logging.getLogger(__name__)


@asynccontextmanager
async def lifespan(_: FastAPI):
    logging.basicConfig(
        level=getattr(logging, get_config().log_level, logging.INFO),
        format="%(asctime)s %(levelname)s %(name)s: %(message)s",
    )
    try:
        await asyncio.to_thread(db.wait_for_schema, 180.0)
        logger.info("Python API is ready")
    except RuntimeError as exc:
        logger.error("Python API startup failed: %s", exc)
        raise
    yield


app = FastAPI(
    title="Domain Monitor internal API",
    version="1.0.0",
    docs_url=None,
    redoc_url=None,
    openapi_url=None,
    lifespan=lifespan,
)


class CheckRequest(BaseModel):
    domain: str = Field(min_length=1, max_length=2048)
    persist: bool = True


async def require_token(x_internal_token: str | None = Header(default=None)) -> None:
    cfg = get_config()
    if not cfg.internal_token:
        raise HTTPException(status_code=500, detail="INTERNAL_API_TOKEN не настроен.")
    if not x_internal_token or not secrets.compare_digest(x_internal_token, cfg.internal_token):
        raise HTTPException(status_code=401, detail="Неверный внутренний токен.")


def _error(status: int, code: str, message: str, **extra: Any) -> JSONResponse:
    payload: dict[str, Any] = {"ok": False, "error": {"code": code, "message": message}}
    payload["error"].update(extra)
    return JSONResponse(status_code=status, content=payload)


@app.get("/")
async def index() -> dict[str, Any]:
    return {"ok": True, "service": "domain-monitor-python", "version": "1.0.0"}


@app.get("/health")
async def health() -> JSONResponse:
    try:
        conn = db.connect()
        try:
            ready = db.schema_ready(conn)
            settings = db.load_settings(conn) if ready else {}
        finally:
            conn.close()
    except Exception as exc:  # noqa: BLE001
        logger.warning("Health check database error: %s", exc)
        return _error(503, "database_unavailable", "База данных недоступна.")

    heartbeat = settings.get("worker_heartbeat")
    last_run = settings.get("worker_last_run_at")
    return JSONResponse(
        {
            "ok": ready,
            "db": ready,
            "version": settings.get("app_version", "1.0.0"),
            "time": now_iso(),
            "worker": {
                "heartbeat": heartbeat,
                "last_run_at": last_run,
            },
        },
        status_code=200 if ready else 503,
    )


@app.post("/v1/check")
async def check(payload: CheckRequest, _: None = Depends(require_token)) -> JSONResponse:
    try:
        data = await check_domain(payload.domain, persist=payload.persist)
    except DomainValidationError as exc:
        return _error(422, "validation_error", str(exc))
    except Exception as exc:  # noqa: BLE001
        logger.exception("Check failed for %s", payload.domain)
        return _error(500, "check_failed", f"Не удалось выполнить проверку: {exc}")

    return JSONResponse({"ok": True, "data": data})
