"""Name resolution for Hermes, OpenCode, and OpenClaw."""

import pytest

from lifedash.agent_tools import AGENT_TOOLS, resolve_agent
from lifedash.mcp_server import TOOLS, resolve


def test_opencode_settings_name_the_dedicated_config():
    get_tool = next(row for row in AGENT_TOOLS if row["name"] == "opencode_get_settings")
    save_tool = next(row for row in AGENT_TOOLS if row["name"] == "opencode_save_settings")
    dedicated = "/etc/lifedash/opencode/opencode.json"
    legacy = "/etc/lifedash/opencode.json"
    for tool in (get_tool, save_tool):
        text = tool["description"]
        assert dedicated in text
        assert legacy not in text
    assert "/etc/lifedash/opencode-review" in get_tool["description"]
    assert "not written" in get_tool["description"]


def test_agents_status_describes_the_lan_ui():
    tool = next(row for row in AGENT_TOOLS if row["name"] == "agents_status")
    text = tool["description"]
    assert "0.0.0.0" in text
    assert "basic auth" in text
    assert "LAN" in text
    assert "127.0.0.1 only" not in text
    assert "Cloudflare" in text


def test_agent_tools_are_in_the_catalog():
    names = [tool["name"] for tool in TOOLS]
    for name in (
        "hermes_status",
        "hermes_list_sessions",
        "hermes_start_session",
        "hermes_send",
        "hermes_poll",
        "hermes_thread",
        "opencode_status",
        "agents_status",
        "agent_activity_list",
        "agent_activity_record",
        "opencode_list_jobs",
        "opencode_queue_job",
        "opencode_approve_job",
        "opencode_pump_jobs",
        "opencode_list_models",
        "opencode_get_settings",
        "opencode_save_settings",
        "opencode_reject_job",
        "openclaw_status",
        "openclaw_ask",
    ):
        assert name in names
    assert "opencode_run" not in names
    assert "opencode_ask" not in names
    assert names.count("list_bills") == 1


def test_hermes_and_openclaw_routes():
    assert resolve("hermes_status", {}) == ("GET", "/api/v1/agents/hermes/status", None)
    assert resolve("hermes_list_sessions", {}) == ("GET", "/api/v1/agents/hermes/sessions", None)
    method, path, body = resolve("hermes_start_session", {"title": "Pantry"})
    assert (method, path, body) == ("POST", "/api/v1/agents/hermes/sessions", {"title": "Pantry"})
    method, path, body = resolve("hermes_send", {"message": "Hello", "session_id": "api_1"})
    assert (method, path, body) == (
        "POST",
        "/api/v1/agents/hermes/runs",
        {"message": "Hello", "session_id": "api_1"},
    )
    assert resolve("hermes_poll", {"run_id": "run_1"}) == ("GET", "/api/v1/agents/hermes/runs/run_1", None)
    assert resolve("hermes_send", {"message": "Hello"})[1] == "/api/v1/agents/hermes/runs"
    assert resolve("hermes_thread", {}) == ("GET", "/api/v1/agents/hermes/thread", None)
    assert resolve("hermes_thread", {"before_id": "d.1700000000.4", "limit": 20}) == (
        "GET",
        "/api/v1/agents/hermes/thread?before_id=d.1700000000.4&limit=20",
        None,
    )
    assert resolve("opencode_status", {})[1] == "/api/v1/agents/opencode/status"
    assert resolve("agents_status", {}) == ("GET", "/api/v1/agents/status", None)
    assert resolve("agent_activity_list", {"limit": 10}) == ("GET", "/api/v1/agents/activity?limit=10", None)
    method, path, body = resolve(
        "agent_activity_record",
        {"source": "mcp", "kind": "chat", "status": "completed", "cost_usd": "0.010000", "total_tokens": 12},
    )
    assert (method, path, body["source"], body["cost_usd"], body["total_tokens"]) == (
        "POST",
        "/api/v1/agents/activity",
        "mcp",
        "0.010000",
        12,
    )
    method, path, body = resolve(
        "opencode_queue_job",
        {"kind": "review", "prompt": "Look at the diff", "title": "Review", "repo": "demo"},
    )
    assert (method, path, body) == (
        "POST",
        "/api/v1/agents/opencode/jobs",
        {"kind": "review", "prompt": "Look at the diff", "title": "Review", "repo": "demo"},
    )
    method, path, body = resolve("opencode_pump_jobs", {"confirm": True})
    assert (method, path, body) == ("POST", "/api/v1/agents/opencode/jobs/pump", {"confirm": True})
    assert resolve("opencode_list_models", {}) == ("GET", "/api/v1/opencode/models", None)
    assert resolve("opencode_get_settings", {})[1] == "/api/v1/agents/opencode/settings"
    method, path, body = resolve("opencode_save_settings", {"port": 4096, "password": "local-secret"})
    assert (method, path, body["port"], body["password"]) == (
        "POST",
        "/api/v1/agents/opencode/settings",
        4096,
        "local-secret",
    )
    with pytest.raises(ValueError, match="4096"):
        resolve("opencode_save_settings", {"port": 4097})
    method, path, body = resolve("opencode_approve_job", {"job_id": 4, "confirm": True})
    assert (method, path, body) == (
        "POST",
        "/api/v1/agents/opencode/jobs/4/approve",
        {"confirm": True},
    )
    assert resolve("opencode_reject_job", {"job_id": 4})[1] == "/api/v1/agents/opencode/jobs/4/reject"
    method, path, body = resolve("openclaw_ask", {"prompt": "Reply with ok"})
    assert (method, path, body) == ("POST", "/api/v1/agents/openclaw/ask", {"prompt": "Reply with ok"})
    assert resolve_agent("list_bills", {}) is None


def test_agent_tools_reject_shell_and_bad_ids():
    with pytest.raises(ValueError):
        resolve("hermes_send", {"message": "hi", "command": "rm -rf /"})
    with pytest.raises(ValueError):
        resolve("hermes_poll", {"run_id": "../etc/passwd"})
    with pytest.raises(ValueError):
        resolve("hermes_send", {"message": "hi", "session_id": "bad id"})
    with pytest.raises(ValueError):
        resolve("hermes_thread", {"before_id": "../secret"})
    with pytest.raises(ValueError):
        resolve("hermes_thread", {"limit": 0})
    with pytest.raises(ValueError):
        resolve("hermes_thread", {"command": "ls"})
    with pytest.raises(ValueError):
        resolve("openclaw_ask", {"prompt": "ok", "model": "other"})
    with pytest.raises(ValueError):
        resolve("opencode_list_models", {"command": "bash"})
    with pytest.raises(ValueError):
        resolve("opencode_status", {"command": "bash"})
    with pytest.raises(ValueError):
        resolve("opencode_approve_job", {"job_id": 1, "confirm": False})
    with pytest.raises(ValueError):
        resolve("opencode_approve_job", {"job_id": 1})
    with pytest.raises(ValueError):
        resolve("opencode_queue_job", {"kind": "code", "prompt": "x", "confirm": True})
    with pytest.raises(ValueError):
        resolve("opencode_queue_job", {"kind": "code", "prompt": "x", "command": "bash"})
    with pytest.raises(ValueError):
        resolve("opencode_queue_job", {"kind": "code", "prompt": "x"})
    with pytest.raises(ValueError):
        resolve("opencode_queue_job", {"kind": "code", "prompt": "x", "repo": "../etc"})
    with pytest.raises(ValueError):
        resolve("opencode_pump_jobs", {"confirm": False})
    with pytest.raises(ValueError):
        resolve("agent_activity_record", {"source": "mcp", "kind": "chat", "status": "completed", "command": "sh"})
    with pytest.raises(ValueError):
        resolve("agent_activity_record", {"source": "mcp", "kind": "chat", "status": "completed", "cost_usd": "-1"})
    with pytest.raises(ValueError):
        resolve("agents_status", {"host": "0.0.0.0"})
    with pytest.raises(ValueError):
        resolve("hermes_status", {"extra": 1})
    with pytest.raises(ValueError):
        resolve("openclaw_ask", {"prompt": ""})
    with pytest.raises(ValueError):
        resolve("openclaw_ask", {"prompt": "x" * 4001})


def test_queue_job_accepts_backend_and_model():
    method, path, body = resolve(
        "opencode_queue_job",
        {
            "kind": "code",
            "prompt": "edit",
            "repo": "demo",
            "backend": "claude",
            "model": "claude-sonnet-4-5",
        },
    )
    assert method == "POST"
    assert path == "/api/v1/agents/opencode/jobs"
    assert body == {
        "kind": "code",
        "prompt": "edit",
        "repo": "demo",
        "backend": "claude",
        "model": "claude-sonnet-4-5",
    }
    _method, _path, plain = resolve(
        "opencode_queue_job",
        {"kind": "code", "prompt": "edit", "repo": "demo"},
    )
    assert "backend" not in plain
    assert "model" not in plain
    _method, _path, bare = resolve(
        "opencode_queue_job",
        {"kind": "code", "prompt": "edit", "repo": "demo", "model": "claude-sonnet-4-5"},
    )
    assert "backend" not in bare
    assert bare["model"] == "claude-sonnet-4-5"
    with pytest.raises(ValueError):
        resolve("opencode_queue_job", {"kind": "review", "prompt": "x", "repo": "demo", "backend": "grok"})
    with pytest.raises(ValueError):
        resolve("opencode_queue_job", {"kind": "code", "prompt": "x", "repo": "demo", "model": "ollama/bad name"})
    _method, _path, saved = resolve(
        "opencode_save_settings",
        {"backend": "grok", "model": "xai/grok-4", "xai_api_key": "xai-test-secret-key"},
    )
    assert saved["backend"] == "grok"
    assert saved["model"] == "xai/grok-4"
    assert saved["xai_api_key"] == "xai-test-secret-key"
    _method, _path, quick = resolve(
        "opencode_queue_job",
        {"kind": "quick", "prompt": "edit", "repo": "demo"},
    )
    assert quick["kind"] == "quick"
    assert "model" not in quick
    _method, _path, routed = resolve(
        "opencode_save_settings",
        {
            "model_quick": "",
            "small_model": "ollama/lifedash-coder#low",
            "auto_router_plugin": "opencode-auto-model",
            "agent_models": {"plan": "router/auto", "explore": ""},
            "auto_router_tiers": {"simple": "ollama/lifedash-coder", "reasoning": "auto-router/default"},
        },
    )
    assert routed["model_quick"] == ""
    assert routed["small_model"] == "ollama/lifedash-coder#low"
    assert routed["auto_router_plugin"] == "opencode-auto-model"
    assert routed["agent_models"]["plan"] == "router/auto"
    assert routed["agent_models"]["explore"] == ""
    assert routed["auto_router_tiers"]["reasoning"] == "auto-router/default"
    with pytest.raises(ValueError):
        resolve("opencode_save_settings", {"auto_router_plugin": "other"})
    with pytest.raises(ValueError):
        resolve("opencode_save_settings", {"model_code": "ollama/bad;rm"})
    with pytest.raises(ValueError):
        resolve("opencode_save_settings", {"agent_models": {"title": "ollama/lifedash-coder"}})
    text = next(row["description"] for row in AGENT_TOOLS if row["name"] == "agents_status")
    assert "Claude Code" in text
    assert "Grok CLI" in text


def test_default_tools_list_returns_every_tool_without_a_cursor():
    from lifedash.mcp_server import handle_message

    def fetch(method, path, body, authorization, tool):
        assert path == "/api/v1/agent-prompt"
        return 200, {"prompt": "ok"}

    full = [tool["name"] for tool in TOOLS]
    for params in (None, {}, {"cursor": None}):
        message = {"jsonrpc": "2.0", "id": 1, "method": "tools/list"}
        if params is not None:
            message["params"] = params
        reply = handle_message(message, "Bearer token", fetch)
        result = reply["result"]
        names = [tool["name"] for tool in result["tools"]]
        assert "nextCursor" not in result
        assert "error" not in reply
        assert names == full
        for name in ("hermes_send", "brief_me", "health_status", "list_bills", "ollama_status"):
            assert name in names
    init = handle_message(
        {
            "jsonrpc": "2.0",
            "id": 2,
            "method": "initialize",
            "params": {"protocolVersion": "2026-07-28"},
        },
        "Bearer token",
        fetch,
    )
    assert init["result"]["protocolVersion"] == "2026-07-28"
    assert init["result"]["capabilities"]["tools"]["listChanged"] is False
    bad = handle_message(
        {"jsonrpc": "2.0", "id": 3, "method": "tools/list", "params": {"cursor": "2"}},
        "Bearer token",
        fetch,
    )
    assert bad["error"]["code"] == -32602
    assert "result" not in bad


def test_explicit_cursor_pages_the_same_registry():
    from lifedash.mcp_server import TOOL_PAGE, handle_message

    def fetch(method, path, body, authorization, tool):
        assert path == "/api/v1/agent-prompt"
        return 200, {"prompt": "ok"}

    names = []
    cursor = "0"
    pages = 0
    while cursor is not None:
        reply = handle_message(
            {"jsonrpc": "2.0", "id": 4, "method": "tools/list", "params": {"cursor": cursor}},
            "Bearer token",
            fetch,
        )
        result = reply["result"]
        batch = [tool["name"] for tool in result["tools"]]
        assert 0 < len(batch) <= TOOL_PAGE
        if pages == 0:
            assert result["nextCursor"] == str(TOOL_PAGE)
            assert "hermes_send" not in batch
        names.extend(batch)
        cursor = result.get("nextCursor")
        pages += 1
    assert pages > 1
    assert names == [tool["name"] for tool in TOOLS]
    for name in ("hermes_send", "brief_me", "health_status"):
        assert name in names
