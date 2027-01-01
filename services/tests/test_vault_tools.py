import json

from lifedash.mcp_server import TOOLS, RequestLimiter, handle_message, resolve


VAULT_TOOLS = (
    "get_backlinks",
    "list_child_pages",
    "set_page_parent",
    "favorite_page",
    "unfavorite_page",
    "recent_pages",
    "resolve_wikilink",
    "upload_page_image",
    "read_page",
    "patch_page",
    "vault_find_replace",
    "archive_page",
    "unarchive_page",
    "list_folder_contents",
    "list_changed_pages",
    "get_page_meta",
    "changelog_add",
    "changelog_archive",
)


def test_vault_tools_are_advertised_and_resolve():
    names = [tool["name"] for tool in TOOLS]
    for name in VAULT_TOOLS:
        assert name in names
    assert resolve("get_backlinks", {"page_id": 4}) == ("GET", "/api/v1/pages/4/backlinks", None)
    assert resolve("list_child_pages", {"page_id": 4}) == ("GET", "/api/v1/pages/4/children", None)
    assert resolve("set_page_parent", {"page_id": 4, "parent_id": None}) == (
        "POST",
        "/api/v1/pages/4/parent",
        {"parent_id": None},
    )
    assert resolve("favorite_page", {"page_id": 4}) == (
        "POST",
        "/api/v1/pages/4/favorite",
        {"favorite": True},
    )
    assert resolve("unfavorite_page", {"page_id": 4}) == (
        "POST",
        "/api/v1/pages/4/favorite",
        {"favorite": False},
    )
    method, path, body = resolve("recent_pages", {"limit": 5})
    assert (method, body) == ("GET", None)
    assert path == "/api/v1/pages/recent?limit=5"
    method, path, body = resolve("upload_page_image", {
        "filename": "shot.png",
        "content_base64": "aGVsbG8=",
        "alt": "Shot",
    })
    assert (method, path) == ("POST", "/api/v1/pages/images")
    assert body["filename"] == "shot.png"
    assert body["alt"] == "Shot"
    method, path, body = resolve("resolve_wikilink", {"link": "[[Home|house]]"})
    assert method == "GET"
    assert path.startswith("/api/v1/pages/resolve?q=")
    assert "Home" in path
    assert body is None

    assert resolve("read_page", {"page_id": 4}) == resolve("get_page", {"page_id": 4})
    assert resolve("read_page", {"page_id": 4}) == ("GET", "/api/v1/pages/4?truncate=true", None)
    method, path, body = resolve("get_page", {"title": "Home IPTV"})
    assert method == "GET"
    assert path.startswith("/api/v1/pages/lookup?")
    assert "Home" in path
    assert body is None
    method, path, body = resolve("read_page", {"slug": "home-iptv"})
    assert method == "GET"
    assert "slug=home-iptv" in path

    method, path, body = resolve("patch_page", {
        "title": "Daily log",
        "mode": "append",
        "text": "done",
    })
    assert (method, path) == ("POST", "/api/v1/pages/patch")
    assert body == {"title": "Daily log", "mode": "append", "text": "done"}
    method, path, body = resolve("patch_page", {
        "page_id": 9,
        "mode": "replace_section",
        "heading": "Log",
        "text": "fresh",
        "position": "end",
    })
    assert body["heading"] == "Log"
    assert body["page_id"] == 9

    method, path, body = resolve("patch_page", {
        "page_id": 9,
        "mode": "replace",
        "find": "| a | 1 |",
        "replace": "| a | 1 |\n| b | 2 |",
        "occurrence": "first",
        "expected_version": 3,
    })
    assert (method, path) == ("POST", "/api/v1/pages/patch")
    assert body["find"] == "| a | 1 |"
    assert body["replace"].endswith("| b | 2 |")
    assert body["occurrence"] == "first"
    assert body["expected_version"] == 3
    assert "text" not in body

    method, path, body = resolve("vault_find_replace", {
        "scope": "folder",
        "folder_id": 4,
        "find": "alpha",
        "replace": "beta",
    })
    assert (method, path) == ("POST", "/api/v1/pages/find-replace")
    assert body["dry_run"] is True
    assert body["folder_id"] == 4
    assert "confirm" not in body

    method, path, body = resolve("vault_find_replace", {
        "scope": "vault",
        "find": "alpha",
        "replace": "",
        "dry_run": False,
        "confirm": True,
        "plan_token": "plan.sig",
        "regex": False,
    })
    assert body["dry_run"] is False
    assert body["confirm"] is True
    assert body["plan_token"] == "plan.sig"
    assert body["replace"] == ""

    assert resolve("archive_page", {"page_id": 9}) == ("POST", "/api/v1/pages/archive", {"page_id": 9})
    assert resolve("unarchive_page", {"slug": "old-note"}) == (
        "POST",
        "/api/v1/pages/unarchive",
        {"slug": "old-note"},
    )
    method, path, body = resolve("list_folder_contents", {"folder": "Home IPTV"})
    assert method == "GET"
    assert path.startswith("/api/v1/pages/folders/contents?")
    assert "Home" in path
    assert body is None
    method, path, body = resolve("get_page_meta", {"slug": "vault-changelog"})
    assert method == "GET"
    assert "slug=vault-changelog" in path
    assert path.startswith("/api/v1/pages/meta?")
    method, path, body = resolve("changelog_add", {"bot": "Ada", "folder": "Vault", "text": "note", "page_id": 91})
    assert (method, path, body) == ("POST", "/api/v1/pages/changelog", {"bot": "Ada", "folder": "Vault", "text": "note", "page_id": 91})
    method, path, body = resolve("list_changed_pages", {"since": "2026-11-01", "include_archived": True, "last_editor": "Ada"})
    assert method == "GET"
    assert "updated_since=2026-11-01" in path
    assert "include_archived=true" in path
    assert "last_editor=Ada" in path
    assert body is None
    method, path, body = resolve("search_pages", {"q": "Home IPTV", "folder": "Health", "updated_since": "2026-11-01"})
    assert "q=Home" in path or "q=Home+IPTV" in path or "Home" in path
    assert "folder=Health" in path
    assert "updated_since=2026-11-01" in path
    method, path, body = resolve("search_pages", {"all": True, "limit": 50, "offset": 100})
    assert method == "GET"
    assert path.startswith("/api/v1/pages?")
    assert "all=1" in path
    assert "limit=50" in path
    assert "offset=100" in path
    method, path, body = resolve("search_pages", {"all": True})
    assert "all=1" in path
    assert "limit=2000" in path
    method, path, body = resolve("search_pages", {"all": True, "limit": 5000})
    assert "limit=2000" in path
    method, path, body = resolve("list_changed_pages", {"since": "2026-11-01", "all": True, "offset": 20})
    assert "all=1" in path
    assert "offset=20" in path
    method, path, body = resolve("pages_changed_since", {"timestamp": "2026-11-01", "all": True, "limit": 40, "offset": 10})
    assert path.startswith("/api/v1/pages/changed?")
    assert "all=1" in path
    assert "limit=40" in path
    assert "offset=10" in path
    method, path, body = resolve("get_brain_activity", {"today": True, "limit": 500})
    assert method == "GET"
    assert path.startswith("/api/v1/pages/graph/access?")
    assert "limit=500" in path
    assert "today=" in path
    described = {tool["name"]: tool["description"] for tool in TOOLS}
    assert "all" in described["search_pages"]
    assert "offset" in described["search_pages"]
    assert "next_offset" in described["search_pages"]
    assert "all" in described["list_changed_pages"]
    assert "today" in described["get_brain_activity"]

    def fetch(method, path, body, authorization, tool):
        if path == "/api/v1/agent-prompt":
            return 200, {"prompt": "ok"}
        return 500, {"error": "unexpected"}

    reply = handle_message(
        {"jsonrpc": "2.0", "id": 1, "method": "tools/list"},
        "Bearer ld_ok",
        fetch,
    )
    listed = [tool["name"] for tool in reply["result"]["tools"]]
    assert listed == names
    assert "nextCursor" not in reply["result"]
    for name in VAULT_TOOLS:
        assert name in listed


def test_mcp_page_list_is_compact_and_stops_at_two_thousand():
    rows = [
        {
            "id": n,
            "title": f"Page {n}",
            "folder": "Notes",
            "updated_at": "2026-11-01 00:00:00",
            "slug": f"page-{n}",
            "snippet": "a long snippet that should not travel over MCP",
            "url": f"/brain/{n}",
            "rank": 40,
        }
        for n in range(1, 2002)
    ]

    def fetch(method, path, body, authorization, tool):
        if path == "/api/v1/agent-prompt":
            return 200, {"ok": True}
        assert path.startswith("/api/v1/pages?")
        assert "limit=2000" in path
        return 200, {"pages": rows, "total": 2001, "next_offset": 2000, "total_is_estimate": False}

    reply = handle_message(
        {"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "search_pages", "arguments": {"all": True}}},
        "Bearer ld_ok",
        fetch,
        RequestLimiter(limit=10),
    )
    payload = json.loads(reply["result"]["content"][0]["text"])
    assert reply["result"]["isError"] is False
    assert len(payload["pages"]) == 2000
    assert payload["truncated"] is True
    assert payload["next_offset"] == 2000
    assert payload["pages"][0] == {
        "id": 1,
        "title": "Page 1",
        "folder": "Notes",
        "updated_at": "2026-11-01 00:00:00",
    }
    assert "snippet" not in payload["pages"][0]
    assert "url" not in payload["pages"][0]
