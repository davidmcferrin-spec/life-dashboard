"""Read and write the typed settings registry.

Secrets stay in value_encrypted. Callers that used to read the deprecated
settings tables go through these helpers.
"""

from __future__ import annotations

from typing import Any


def user_value(conn: Any, user_id: int, key: str) -> str | None:
    row = conn.execute(
        """
        SELECT value_type, value_text, value_encrypted
        FROM settings_registry
        WHERE scope = 'user' AND user_id = %s AND setting_key = %s
        """,
        (user_id, key),
    ).fetchone()
    return _plain(row)


def set_user_value(conn: Any, user_id: int, key: str, value: str) -> None:
    conn.execute(
        """
        INSERT INTO settings_registry (setting_key, value_type, scope, tool, user_id, value_text)
        VALUES (%s, 'string', 'user', 'prefs', %s, %s)
        ON CONFLICT (user_id, setting_key) WHERE scope = 'user' DO UPDATE
        SET value_text = EXCLUDED.value_text, value_type = 'string',
            value_encrypted = NULL, updated_at = (now() AT TIME ZONE 'UTC')
        """,
        (key, user_id, value),
    )


def server_secret(conn: Any, key: str) -> str | None:
    row = conn.execute(
        """
        SELECT value_encrypted FROM settings_registry
        WHERE scope = 'server' AND setting_key = %s
        """,
        (key,),
    ).fetchone()
    if row is None or not row[0]:
        return None
    return str(row[0])


def server_text(conn: Any, key: str) -> str | None:
    row = conn.execute(
        """
        SELECT value_type, value_text, value_encrypted
        FROM settings_registry
        WHERE scope = 'server' AND setting_key = %s
        """,
        (key,),
    ).fetchone()
    return _plain(row)


def set_server_text(conn: Any, key: str, value: str, tool: str) -> None:
    conn.execute(
        """
        INSERT INTO settings_registry (setting_key, value_type, scope, tool, value_text)
        VALUES (%s, 'string', 'server', %s, %s)
        ON CONFLICT (setting_key) WHERE scope = 'server' DO UPDATE
        SET value_text = EXCLUDED.value_text, updated_at = (now() AT TIME ZONE 'UTC')
        """,
        (key, tool, value),
    )


def flag(conn: Any, key: str) -> int | None:
    raw = server_text(conn, key)
    if raw is None or raw == "":
        return None
    return 1 if raw in ("1", "true") else 0


def _plain(row: Any) -> str | None:
    if row is None:
        return None
    kind = str(row[0] or "")
    if kind == "secret":
        blob = row[2]
        return None if blob is None or blob == "" else str(blob)
    text = row[1]
    return None if text is None else str(text)
