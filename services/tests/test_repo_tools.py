from lifedash.oauth_client_scopes import call_allowed
from lifedash.repo_tools import REPO_TOOLS, resolve_repo
import pytest


NAMES = [
    "repo_list",
    "repo_github",
    "repo_status",
    "repo_clone",
    "repo_delete",
    "repo_move",
    "repo_fetch",
    "repo_pull",
    "repo_checkout",
    "repo_create_branch",
    "repo_diff",
    "repo_commit",
    "repo_push",
    "repo_settings",
    "repo_save_settings",
]


def test_repo_tools_are_named_and_scoped_in_the_description():
    assert [tool["name"] for tool in REPO_TOOLS] == NAMES
    for tool in REPO_TOOLS:
        assert "repos:" in tool["description"]
        assert tool["inputSchema"]["additionalProperties"] is False


def test_repo_routes():
    assert resolve_repo("repo_list", {}) == ("GET", "/api/v1/repos", None)
    assert resolve_repo("repo_github", {}) == ("GET", "/api/v1/repos/github", None)
    assert resolve_repo("repo_github", {"q": "life dash"}) == ("GET", "/api/v1/repos/github?q=life%20dash", None)
    assert resolve_repo("repo_settings", {}) == ("GET", "/api/v1/repos/settings", None)
    assert resolve_repo("fs_list_roots", {}) is None
    assert resolve_repo("repo_status", {"name": "demo"}) == ("GET", "/api/v1/repos/demo", None)
    assert resolve_repo("repo_fetch", {"name": "demo"}) == ("POST", "/api/v1/repos/demo/fetch", {})
    assert resolve_repo("repo_pull", {"name": "demo"}) == ("POST", "/api/v1/repos/demo/pull", {})
    method, path, body = resolve_repo(
        "repo_clone",
        {"owner": "davidmcferrin-spec", "repo": "demo", "name": "demo", "add_to_allowlist": True},
    )
    assert method == "POST"
    assert path == "/api/v1/repos/clone"
    assert body["owner"] == "davidmcferrin-spec"
    assert body["add_to_allowlist"] is True
    assert resolve_repo("repo_checkout", {"name": "demo", "branch": "feature/one"})[2] == {"branch": "feature/one"}
    assert resolve_repo("repo_diff", {"name": "demo", "which": "staged"})[1].endswith("which=staged")
    method, path, body = resolve_repo("repo_commit", {"name": "demo", "message": "Save the note", "paths": ["README.md"]})
    assert body["message"] == "Save the note"
    assert body["paths"] == ["README.md"]
    assert resolve_repo("repo_push", {"name": "demo", "confirm": True})[2] == {"confirm": True}
    assert resolve_repo("repo_delete", {"name": "demo", "confirm": True}) == (
        "POST",
        "/api/v1/repos/demo/delete",
        {"confirm": True},
    )
    method, path, body = resolve_repo(
        "repo_move",
        {"name": "demo", "confirm": True, "new_name": "demo-2", "destination": "/srv/dev/sandbox"},
    )
    assert method == "POST"
    assert path == "/api/v1/repos/demo/move"
    assert body == {"confirm": True, "name": "demo-2", "destination": "/srv/dev/sandbox"}


def test_repo_push_and_names_are_refused():
    with pytest.raises(ValueError):
        resolve_repo("repo_list", {"name": "demo"})
    with pytest.raises(ValueError):
        resolve_repo("repo_status", {"name": "../etc"})
    with pytest.raises(ValueError):
        resolve_repo("repo_status", {"name": "-demo"})
    with pytest.raises(ValueError):
        resolve_repo("repo_checkout", {"name": "demo", "branch": "-feature"})
    with pytest.raises(ValueError):
        resolve_repo("repo_commit", {"name": "demo", "message": " "})
    with pytest.raises(ValueError):
        resolve_repo("repo_commit", {"name": "demo", "message": "note", "paths": ["../.env"]})
    with pytest.raises(ValueError):
        resolve_repo("repo_push", {"name": "demo", "confirm": False})
    with pytest.raises(ValueError):
        resolve_repo("repo_push", {"name": "demo"})
    with pytest.raises(ValueError):
        resolve_repo("repo_push", {"name": "demo", "confirm": True, "force": True})
    with pytest.raises(ValueError):
        resolve_repo("repo_push", {"name": "demo", "confirm": True, "refspec": "+feature"})
    with pytest.raises(ValueError):
        resolve_repo("repo_clone", {"owner": "not an owner", "repo": "demo"})
    with pytest.raises(ValueError):
        resolve_repo("repo_github", {"q": "x" * 201})
    with pytest.raises(ValueError):
        resolve_repo("repo_delete", {"name": "demo", "confirm": False})
    with pytest.raises(ValueError):
        resolve_repo("repo_delete", {"name": "demo"})
    with pytest.raises(ValueError):
        resolve_repo("repo_move", {"name": "demo", "confirm": True})
    with pytest.raises(ValueError):
        resolve_repo("repo_move", {"name": "demo", "confirm": True, "destination": "../etc"})
    with pytest.raises(ValueError):
        resolve_repo("repo_save_settings", {"root": "/etc/passwd"})
    with pytest.raises(ValueError):
        resolve_repo("repo_save_settings", {"root": "/srv/dev/."})
    with pytest.raises(ValueError):
        resolve_repo("repo_save_settings", {"root": "/srv/dev/./sandbox"})
    with pytest.raises(ValueError):
        resolve_repo("repo_save_settings", {"root": "/srv/dev/sandbox/."})
    assert resolve_repo("repo_save_settings", {"root": "/srv/dev/my.repo"})[2]["root"] == "/srv/dev/my.repo"
    with pytest.raises(ValueError):
        resolve_repo("repo_missing", {})


def test_repo_list_status_and_clone_include_the_local_path():
    by_name = {tool["name"]: tool["description"] for tool in REPO_TOOLS}
    assert "full local path" in by_name["repo_list"]
    assert "full local path" in by_name["repo_status"]
    assert "full local path" in by_name["repo_clone"]
    assert resolve_repo("repo_list", {}) == ("GET", "/api/v1/repos", None)
    assert resolve_repo("repo_status", {"name": "demo"}) == ("GET", "/api/v1/repos/demo", None)
    method, path, body = resolve_repo("repo_clone", {"owner": "davidmcferrin-spec", "repo": "demo"})
    assert (method, path, body) == ("POST", "/api/v1/repos/clone", {"owner": "davidmcferrin-spec", "repo": "demo"})


def test_repo_scopes_are_not_implied_by_a_full_grant():
    assert not call_allowed(["*"], "repos:read")
    assert not call_allowed(["*"], "repos:write")
    assert not call_allowed(["read"], "repos:read")
    assert not call_allowed(["write"], "repos:write")
    assert call_allowed(["repos:write"], "repos:read")
    assert not call_allowed(["repos:read"], "repos:write")
    assert call_allowed(["repos:read"], "repos:read")
