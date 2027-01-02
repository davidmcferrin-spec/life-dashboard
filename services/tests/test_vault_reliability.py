from lifedash.mcp_server import TOOLS, RequestLimiter, _search_tools, handle_message, limiter_identity, resolve
from lifedash.tool_aliases import ALIASES


def test_search_tools_ranks_append_page():
    found = _search_tools({"query": "append page", "limit": 5})
    names = [row["name"] for row in found["tools"]]
    assert "append_page" in names
    assert found["tools"][0]["description"]


def test_per_caller_budget_and_token_ceiling():
    limiter = RequestLimiter(limit=2, window=60, token_limit=3)
    auth = "Bearer shared"
    assert limiter.allow(auth, caller="bot-a").allowed
    assert limiter.allow(auth, caller="bot-a").allowed
    blocked = limiter.allow(auth, caller="bot-a")
    assert blocked.allowed is False
    assert blocked.reset_at
    other = limiter.allow(auth, caller="bot-b")
    assert other.allowed is True
    ceiling = limiter.allow(auth, caller="bot-c")
    assert ceiling.allowed is False


def test_token_ceiling_uses_normalized_bearer_and_token_id():
    limiter = RequestLimiter(limit=10, window=60, token_limit=2)
    assert limiter.allow("Bearer secret-token", caller="a").allowed
    assert limiter.allow("bearer  secret-token", caller="b").allowed
    blocked = limiter.allow("BEARER secret-token", caller="c")
    assert blocked.allowed is False
    assert limiter_identity("Bearer secret-token") == limiter_identity("bearer  secret-token")

    by_id = RequestLimiter(limit=10, window=60, token_limit=2)
    assert by_id.allow("Bearer one", caller="a", token_id=9).allowed
    assert by_id.allow("Bearer two", caller="b", token_id=9).allowed
    assert by_id.allow("Bearer three", caller="c", token_id=9).allowed is False


def test_caller_map_expires_and_stays_bounded():
    limiter = RequestLimiter(limit=10, window=10, token_limit=100, max_keys=4)
    now = 1000.0
    for i in range(6):
        assert limiter.allow("Bearer shared", now=now, caller=f"bot-{i}").allowed
    assert len(limiter._hits) <= 4
    limiter.allow("Bearer shared", now=now + 11, caller="later")
    assert all(now + 11 - stamp < 10 for stamps in limiter._hits.values() for stamp in stamps)


def test_saved_mcp_limits_are_applied_and_clamped():
    def fetch(method, path, body, authorization, tool):
        if path == "/api/v1/agent-prompt":
            return 200, {
                "token_id": 4,
                "mcp": {"caller_limit": 30, "token_limit": 90, "window": 45},
            }
        return 200, {"ok": True}

    limiter = RequestLimiter()
    first = handle_message(
        {"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "list_metrics", "arguments": {}}},
        "Bearer saved-limits",
        fetch,
        limiter,
        "bot",
    )
    assert first["result"]["rate_limit"]["limit"] == 30
    assert first["result"]["rate_limit"]["token_limit"] == 90
    limiter.configure(1, 1, 1)
    assert limiter.limit == 10
    assert limiter.token_limit == 20
    assert limiter.window == 10
    limiter.configure(900, 9000, 9000)
    assert limiter.limit == 600
    assert limiter.token_limit == 2000
    assert limiter.window == 3600


def test_tool_count_is_the_non_alias_registry():
    names = [tool["name"] for tool in TOOLS]
    assert len(ALIASES) == 25
    assert len([name for name in names if name not in ALIASES]) == 759
    assert len(TOOLS) == 784


def test_empty_dashboard_body_is_an_error():
    def fetch(method, path, body, authorization, tool):
        if path == "/api/v1/agent-prompt":
            return 200, {"ok": True}
        return 200, ""

    reply = handle_message(
        {"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "list_metrics", "arguments": {}}},
        "Bearer secret-token",
        fetch,
        RequestLimiter(limit=10),
    )
    assert reply["result"]["isError"] is True
    assert "empty" in reply["result"]["content"][0]["text"]


def test_new_vault_tools_are_registered():
    names = {tool["name"] for tool in TOOLS}
    for name in (
        "search_tools",
        "pages_changed_since",
        "get_section",
        "broken_links",
        "append_pages",
        "log_and_changelog",
        "move_section",
        "reorder_sections",
    ):
        assert name in names
    method, path, body = resolve("broken_links", {"page_id": 91})
    assert (method, path) == ("GET", "/api/v1/pages/broken-links?page_id=91")
