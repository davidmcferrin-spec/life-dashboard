"""MCP tools for shortcut routing, provider fallback, and assist settings."""

from __future__ import annotations

import re
from typing import Any

_IDS = ("ollama", "grok", "openai")
_CHANNELS = ("command", "voice")

ASSIST_TOOLS: list[dict[str, Any]] = [
    {
        "name": "palette_search",
        "description": (
            "Command palette results: matching pages, settings sections, stored search hits, and quick actions. "
            "ask true also returns an assistant answer. Actions reuse create_todo, write_page, update_todo, and list_todos."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "q": {"type": "string"},
                "ask": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "tool_settings_get",
        "description": "Read the per-tool settings drawer fields for one tool. The same stored values appear on the Settings hub. "
        "For homelab, part names one app, such as sonarr, and adds its sign-in fields. Saved keys are never returned.",
        "inputSchema": {
            "type": "object",
            "properties": {"tool": {"type": "string"}, "part": {"type": "string"}},
            "required": ["tool"],
            "additionalProperties": False,
        },
    },
    {
        "name": "palette_act",
        "description": (
            "Run a command-palette action. id is add_todo, save_note, move_overdue_friday, or open_todos. "
            "add_todo uses the same store as create_todo. save_note uses write_page. "
            "move_overdue_friday uses list_todos and update_todo. Needs Allow MCP updates for writes."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "id": {"type": "string"},
                "q": {"type": "string"},
                "title": {"type": "string"},
            },
            "required": ["id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "tool_settings_save",
        "description": "Save per-tool settings drawer fields. Writes the same stored values as the Settings hub. Needs Allow MCP updates.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "tool": {"type": "string"},
                "part": {"type": "string"},
                "values": {"type": "object"},
            },
            "required": ["tool", "values"],
            "additionalProperties": False,
        },
    },
    {
        "name": "command_route",
        "description": (
            "Answer a routine dashboard question with no model. "
            "Covers what is playing, host status, Unraid, open or overdue todos, a vault lookup, and a dashboard snapshot. "
            "matched is false when the question is not one of those."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "text": {"type": "string"},
                "channel": {"type": "string", "enum": list(_CHANNELS)},
            },
            "required": ["text"],
            "additionalProperties": False,
        },
    },
    {
        "name": "assist_ask",
        "description": (
            "Try command_route first. When that does not match, call the enabled providers in order. "
            "A rate limit, error, offline provider, or a full local slot is skipped. "
            "provider is the one that answered. fallback_reason names the skips."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "text": {"type": "string"},
                "channel": {"type": "string", "enum": list(_CHANNELS)},
            },
            "required": ["text"],
            "additionalProperties": False,
        },
    },
    {
        "name": "assist_settings",
        "description": "Masked Assist settings: provider order, concurrency, and whether speech URLs are set. Tokens are not returned.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "assist_turns",
        "description": "Recent assist turns: route, shortcut, provider, and fallback_reason. The question text is not included.",
        "inputSchema": {
            "type": "object",
            "properties": {"limit": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "assist_configure",
        "description": (
            "Change Assist settings. local_concurrency is 1 to 4. "
            "order lists ollama, grok, and openai once each. "
            "enabled lists the providers that may run. "
            "Speech and OpenAI-compatible URLs are optional. A blank token keeps the saved one, "
            "unless that URL changed, which clears it. "
            "A token needs Allow MCP updates before it can save these settings. "
            "Tokens are stored encrypted and are not returned."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "local_concurrency": {"type": "integer"},
                "order": {"type": "array", "items": {"type": "string", "enum": list(_IDS)}},
                "enabled": {"type": "array", "items": {"type": "string", "enum": list(_IDS)}},
                "grok_model": {"type": "string"},
                "openai_url": {"type": "string"},
                "openai_model": {"type": "string"},
                "openai_token": {"type": "string"},
                "stt_url": {"type": "string"},
                "stt_token": {"type": "string"},
                "tts_url": {"type": "string"},
                "tts_token": {"type": "string"},
                "stt_prefer": {"type": "string", "enum": ["browser", "server"]},
            },
            "additionalProperties": False,
        },
    },
]


def resolve_assist(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name == "palette_search":
        unknown = set(args) - {"q", "ask"}
        if unknown:
            raise ValueError("palette_search accepts only q and ask.")
        q = args.get("q", "")
        if not isinstance(q, str):
            raise ValueError("q must be text.")
        ask = args.get("ask", False)
        if not isinstance(ask, bool):
            raise ValueError("ask must be true or false.")
        from urllib.parse import urlencode
        query = {"q": q}
        if ask:
            query["ask"] = "1"
        return "GET", "/api/v1/search/palette?" + urlencode(query), None
    if name == "palette_act":
        unknown = set(args) - {"id", "q", "title"}
        if unknown:
            raise ValueError("palette_act accepts only id, q, and title.")
        action = args.get("id")
        if action not in ("add_todo", "save_note", "move_overdue_friday", "open_todos"):
            raise ValueError("id must be add_todo, save_note, move_overdue_friday, or open_todos.")
        body = {"id": action}
        if "q" in args:
            if not isinstance(args["q"], str):
                raise ValueError("q must be text.")
            body["q"] = args["q"]
        if "title" in args:
            if not isinstance(args["title"], str):
                raise ValueError("title must be text.")
            body["title"] = args["title"]
        return "POST", "/api/v1/search/palette", body
    if name == "tool_settings_get":
        tool = args.get("tool")
        if not isinstance(tool, str) or tool.strip() == "":
            raise ValueError("tool is required.")
        if set(args) - {"tool", "part"}:
            raise ValueError("tool_settings_get accepts only tool and part.")
        return "GET", "/api/v1/settings/tool/" + tool.strip() + _part(args), None
    if name == "tool_settings_save":
        tool = args.get("tool")
        values = args.get("values")
        if not isinstance(tool, str) or tool.strip() == "":
            raise ValueError("tool is required.")
        if not isinstance(values, dict):
            raise ValueError("values must be an object.")
        if set(args) - {"tool", "part", "values"}:
            raise ValueError("tool_settings_save accepts only tool, part, and values.")
        return "POST", "/api/v1/settings/tool/" + tool.strip() + _part(args), values
    if name == "command_route":
        return "POST", "/api/v1/assist/commands", _text(name, args)
    if name == "assist_ask":
        return "POST", "/api/v1/assist/ask", _text(name, args)
    if name == "assist_settings":
        if args:
            raise ValueError("assist_settings takes no arguments.")
        return "GET", "/api/v1/assist/settings", None
    if name == "assist_turns":
        unknown = set(args) - {"limit"}
        if unknown:
            raise ValueError("assist_turns accepts only limit.")
        limit = args.get("limit", 20)
        if isinstance(limit, bool) or not isinstance(limit, int) or limit < 1 or limit > 20:
            raise ValueError("limit must be from 1 to 20.")
        return "GET", f"/api/v1/assist/turns?limit={limit}", None
    if name == "assist_configure":
        return "POST", "/api/v1/assist/settings", _config(args)
    if name.startswith(("assist_", "palette_", "tool_settings_")) or name == "command_route":
        raise ValueError(f"Unknown tool {name}")
    return None


def _part(args: dict) -> str:
    part = args.get("part", "")
    if not isinstance(part, str) or (part.strip() and not part.strip().isalnum()):
        raise ValueError("part must be one app name, such as sonarr.")
    return "?part=" + part.strip().lower() if part.strip() else ""


def _text(name: str, args: dict[str, Any]) -> dict[str, Any]:
    unknown = set(args) - {"text", "channel"}
    if unknown:
        raise ValueError(f"{name} accepts only text and channel.")
    text = args.get("text")
    if not isinstance(text, str) or text.strip() == "":
        raise ValueError("text is required.")
    if len(text) > 2000:
        raise ValueError("text must be 2000 characters or less.")
    body: dict[str, Any] = {"text": text}
    if "channel" in args:
        channel = args["channel"]
        if channel not in _CHANNELS:
            raise ValueError("channel is command or voice.")
        body["channel"] = channel
    return body


def _config(args: dict[str, Any]) -> dict[str, Any]:
    if not args:
        raise ValueError("assist_configure needs at least one setting.")
    body: dict[str, Any] = {}
    if "local_concurrency" in args:
        cap = args["local_concurrency"]
        if isinstance(cap, bool) or not isinstance(cap, int) or cap < 1 or cap > 4:
            raise ValueError("local_concurrency must be from 1 to 4.")
        body["local_concurrency"] = cap
    if "order" in args:
        order = args["order"]
        if not isinstance(order, list) or sorted(order) != sorted(_IDS) or len(order) != len(_IDS):
            raise ValueError("order must list ollama, grok, and openai once each.")
        body["order"] = order
    if "enabled" in args:
        enabled = args["enabled"]
        if not isinstance(enabled, list) or any(item not in _IDS for item in enabled):
            raise ValueError("enabled must list ollama, grok, or openai.")
        body["enabled"] = enabled
    for key in ("grok_model", "openai_model"):
        if key in args:
            _model(key, args[key])
            body[key] = args[key]
    for key in ("openai_url", "stt_url", "tts_url"):
        if key in args:
            _url(key, args[key])
            body[key] = args[key]
    for key in ("openai_token", "stt_token", "tts_token"):
        if key in args:
            token = args[key]
            if not isinstance(token, str) or len(token) > 500 or any(ch in token for ch in "\r\n\0"):
                raise ValueError(f"{key} cannot be saved.")
            body[key] = token
    if "stt_prefer" in args:
        prefer = args["stt_prefer"]
        if prefer not in ("browser", "server"):
            raise ValueError("stt_prefer is browser or server.")
        body["stt_prefer"] = prefer
    return body


def _model(key: str, value: Any) -> None:
    if not isinstance(value, str) or (value != "" and re.fullmatch(r"[A-Za-z0-9_.:-]{1,80}", value) is None):
        raise ValueError(f"{key} is not a valid model name.")


def _url(key: str, value: Any) -> None:
    if not isinstance(value, str):
        raise ValueError(f"{key} must be a URL.")
    if value == "":
        return
    if len(value) > 300 or not value.startswith(("http://", "https://")):
        raise ValueError(f"{key} must be an http or https URL.")
    host = value.split("://", 1)[1].split("/", 1)[0]
    if host == "" or "@" in host:
        raise ValueError(f"{key} must be an http or https URL with a host.")
