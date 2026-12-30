"""JSON-lines logging to stderr (journald captures it; ``journalctl -u lifedash-* -o cat | jq``)."""
from __future__ import annotations

import json
import logging
import sys
from datetime import datetime, timezone
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

from .config import Config

_RESERVED = set(vars(logging.makeLogRecord({})).keys()) | {"message", "asctime"}


class JsonFormatter(logging.Formatter):
    def format(self, record: logging.LogRecord) -> str:
        payload: dict[str, object] = {
            "ts": datetime.fromtimestamp(record.created, tz=timezone.utc).isoformat(timespec="milliseconds"),
            "level": record.levelname.lower(),
            "logger": record.name,
            "msg": record.getMessage(),
        }
        # Structured extras: log.info("synced", extra={"rows": 12})
        for key, value in record.__dict__.items():
            if key not in _RESERVED and not key.startswith("_"):
                payload[key] = value
        if record.exc_info:
            payload["exc"] = self.formatException(record.exc_info)
        return json.dumps(payload, default=str)


def job_stamp(now: datetime | None = None, config: Config | None = None) -> str:
    """Local time for a line in storage/logs, which SystemHealthService reads in APP_TIMEZONE."""
    try:
        zone = ZoneInfo((config or Config.load()).get("APP_TIMEZONE", "America/Chicago"))
    except (ZoneInfoNotFoundError, ValueError):
        # PHP knows some old zone names that Python does not. The server's own zone is the best guess.
        zone = None
    return (now or datetime.now(timezone.utc)).astimezone(zone).strftime("%Y-%m-%d %H:%M:%S")


def setup(level: str = "INFO", stream=None) -> logging.Logger:
    handler = logging.StreamHandler(stream or sys.stderr)
    handler.setFormatter(JsonFormatter())
    root = logging.getLogger()
    root.handlers[:] = [handler]
    root.setLevel(level.upper())
    return logging.getLogger("lifedash")
