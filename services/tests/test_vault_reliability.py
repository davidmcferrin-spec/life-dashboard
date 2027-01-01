from lifedash.mcp_server import TOOLS, RequestLimiter, _search_tools, handle_message, resolve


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
