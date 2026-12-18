import pytest

from lifedash.fs_tools import FS_TOOLS, resolve_fs
from lifedash.oauth_client_scopes import call_allowed, effective_scopes


NAMES = [
    "fs_list_roots",
    "fs_list_dir",
    "fs_stat",
    "fs_read_file",
    "fs_write_file",
    "fs_mkdir",
    "fs_delete",
]


def test_fs_tool_definitions_are_closed():
    assert [tool["name"] for tool in FS_TOOLS] == NAMES
    for tool in FS_TOOLS:
        assert tool["inputSchema"]["additionalProperties"] is False
        assert "content" not in tool["description"].lower() or "file contents" not in tool["description"].lower()


def test_resolve_fs_routes():
    assert resolve_fs("fs_list_roots", {}) == ("GET", "/api/v1/fs/roots", None)
    assert resolve_fs("assist_ask", {}) is None
    method, path, body = resolve_fs("fs_list_dir", {"root": "dev", "path": "src", "max_depth": 2})
    assert (method, body) == ("GET", None)
    assert path == "/api/v1/fs/list?root=dev&path=src&max_depth=2"
    method, path, body = resolve_fs("fs_stat", {"path": "/srv/dev/app/note.txt"})
    assert method == "GET"
    assert path.startswith("/api/v1/fs/stat?")
    assert "note.txt" in path
    method, path, body = resolve_fs(
        "fs_read_file",
        {"root": "dev", "path": "note.txt", "offset": 4, "limit": 8},
    )
    assert path == "/api/v1/fs/file?root=dev&path=note.txt&offset=4&limit=8"
    sha = "ab" * 32
    method, path, body = resolve_fs(
        "fs_write_file",
        {
            "root": "dev",
            "path": "note.txt",
            "content": "hello",
            "encoding": "utf-8",
            "expected_sha256": sha.upper(),
            "create_parents": True,
        },
    )
    assert (method, path) == ("POST", "/api/v1/fs/file")
    assert body["expected_sha256"] == sha
    assert body["create_parents"] is True
    assert body["content"] == "hello"
    assert resolve_fs("fs_mkdir", {"root": "dev", "path": "dir", "recursive": True}) == (
        "POST",
        "/api/v1/fs/mkdir",
        {"root": "dev", "path": "dir", "recursive": True},
    )
    method, path, body = resolve_fs(
        "fs_delete",
        {"root": "dev", "path": "note.txt", "confirm": True, "recursive": False},
    )
    assert (method, path, body) == (
        "POST",
        "/api/v1/fs/delete",
        {"root": "dev", "path": "note.txt", "confirm": True, "recursive": False},
    )


def test_resolve_fs_rejects_escape_and_unconfirmed_delete():
    with pytest.raises(ValueError):
        resolve_fs("fs_list_roots", {"path": "x"})
    with pytest.raises(ValueError):
        resolve_fs("fs_read_file", {"path": "../etc/passwd"})
    with pytest.raises(ValueError):
        resolve_fs("fs_read_file", {"path": "/srv/dev//secret"})
    with pytest.raises(ValueError):
        resolve_fs("fs_delete", {"root": "dev", "path": "note.txt"})
    with pytest.raises(ValueError):
        resolve_fs("fs_delete", {"root": "dev", "path": "note.txt", "confirm": False})
    with pytest.raises(ValueError):
        resolve_fs("fs_write_file", {"content": "x" * (1024 * 1024 + 1)})
    with pytest.raises(ValueError):
        resolve_fs("fs_missing", {})


def test_star_does_not_grant_agents_or_filesystem():
    assert not call_allowed(["*"], "fs:read")
    assert not call_allowed(["*"], "fs:write")
    assert not call_allowed(["*"], "agents:write")
    assert not call_allowed(["agents:read"], "fs:read")
    assert call_allowed(["fs:write"], "fs:read")
    assert not call_allowed(["fs:read"], "fs:write")
    assert effective_scopes(["fs:write", "agents:read", "pages:read"], ["*"]) == ["pages:read"]
    assert effective_scopes(["fs:write", "pages:read"], ["*", "fs:write"]) == ["fs:write", "pages:read"]
