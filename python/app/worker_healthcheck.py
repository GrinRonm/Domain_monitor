from __future__ import annotations

import os
import sqlite3
import sys
from datetime import datetime, timedelta, timezone


def main() -> int:
    db_path = os.getenv("DB_PATH", "/data/domain_monitor.sqlite")
    try:
        conn = sqlite3.connect(f"file:{db_path}?mode=ro", uri=True, timeout=5)
        try:
            row = conn.execute("SELECT value FROM settings WHERE key = 'worker_heartbeat'").fetchone()
        finally:
            conn.close()
    except sqlite3.Error:
        return 1

    if not row or not row[0]:
        return 1
    try:
        heartbeat = datetime.strptime(str(row[0])[:19], "%Y-%m-%dT%H:%M:%S").replace(tzinfo=timezone.utc)
    except ValueError:
        return 1

    return 0 if datetime.now(timezone.utc) - heartbeat < timedelta(seconds=180) else 1


if __name__ == "__main__":
    sys.exit(main())
