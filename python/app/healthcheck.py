from __future__ import annotations

import json
import os
import sys
import urllib.error
import urllib.request


def main() -> int:
    url = os.getenv("HEALTHCHECK_URL", "http://127.0.0.1:8000/health")
    try:
        with urllib.request.urlopen(url, timeout=5) as response:
            payload = json.loads(response.read().decode("utf-8"))
    except (urllib.error.URLError, ValueError, OSError):
        return 1
    return 0 if payload.get("ok") is True else 1


if __name__ == "__main__":
    sys.exit(main())
