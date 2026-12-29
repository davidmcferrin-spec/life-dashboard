"""Shortcut router and provider-fallback MCP tools."""

from lifedash.assist_tools import resolve_assist
from lifedash.mcp_server import resolve


def test_command_route_posts_text_and_rejects_extras():
    assert resolve_assist("command_route", {"text": "what's playing"}) == (
        "POST",
        "/api/v1/assist/commands",
        {"text": "what's playing"},
    )
    method, path, body = resolve("assist_ask", {"text": "host status", "channel": "voice"})
    assert (method, path, body) == (
        "POST",
        "/api/v1/assist/ask",
        {"text": "host status", "channel": "voice"},
    )
    assert resolve("assist_settings", {}) == ("GET", "/api/v1/assist/settings", None)
    assert resolve("assist_turns", {"limit": 5}) == ("GET", "/api/v1/assist/turns?limit=5", None)
    assert resolve("palette_search", {"q": "todos"}) == ("GET", "/api/v1/search/palette?q=todos", None)
    assert resolve("home_briefing", {"take": True}) == ("GET", "/api/v1/home/briefing?take=1", None)
    assert resolve("tool_settings_get", {"tool": "todos"}) == ("GET", "/api/v1/settings/tool/todos", None)
    assert resolve("palette_act", {"id": "add_todo", "title": "Pack"}) == (
        "POST",
        "/api/v1/search/palette",
        {"id": "add_todo", "title": "Pack"},
    )


def test_configure_keeps_the_provider_order():
    method, path, body = resolve_assist("assist_configure", {
        "local_concurrency": 1,
        "order": ["grok", "ollama", "openai"],
        "enabled": ["ollama"],
        "openai_url": "http://127.0.0.1:8080/v1",
        "openai_token": "",
    })
    assert method == "POST"
    assert path == "/api/v1/assist/settings"
    assert body["order"] == ["grok", "ollama", "openai"]
    assert body["local_concurrency"] == 1
    assert body["openai_token"] == ""


def test_configure_refuses_a_secret_in_the_url():
    try:
        resolve_assist("assist_configure", {"stt_url": "http://user:pass@127.0.0.1/stt"})
    except ValueError as exc:
        assert "host" in str(exc)
    else:
        raise AssertionError("a URL with userinfo should be refused")

    try:
        resolve_assist("command_route", {})
    except ValueError as exc:
        assert "text" in str(exc)
    else:
        raise AssertionError("text is required")

    try:
        resolve_assist("assist_configure", {"local_concurrency": 8})
    except ValueError as exc:
        assert "local_concurrency" in str(exc)
    else:
        raise AssertionError("concurrency above 4 should be refused")
