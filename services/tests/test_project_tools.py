import pytest

from lifedash.mcp_server import TOOLS, oauth_scopes, resolve
from lifedash.project_tools import resolve_project


def test_project_and_board_tools_are_registered():
    names = [tool["name"] for tool in TOOLS]
    expected = [
        "list_projects",
        "get_project",
        "create_project",
        "update_project",
        "delete_project",
        "add_project_link",
        "update_project_link",
        "remove_project_link",
        "list_todo_board",
        "move_todo",
    ]
    for name in expected:
        assert name in names
    described = {tool["name"]: tool["description"] for tool in TOOLS if tool["name"] in expected}
    assert "projects:read" in described["list_projects"]
    assert "projects:write" in described["create_project"]
    assert "confirm" in described["delete_project"]
    assert "todos:read" in described["list_todo_board"]
    assert "todos:write" in described["move_todo"]
    assert "projects:read" in oauth_scopes()
    assert "projects:write" in oauth_scopes()


def test_project_tools_resolve_onto_the_project_api():
    method, path, body = resolve("create_project", {"name": "Life Dashboard", "summary": "Home"})
    assert method == "POST" and path == "/api/v1/projects"
    assert body == {"name": "Life Dashboard", "summary": "Home"}
    assert resolve("list_projects", {}) == ("GET", "/api/v1/projects", None)
    assert resolve("get_project", {"project_id": 3}) == ("GET", "/api/v1/projects/3", None)
    assert resolve("update_project", {"project_id": 3, "name": "Hub"}) == (
        "POST",
        "/api/v1/projects/3",
        {"name": "Hub"},
    )
    assert resolve("delete_project", {"project_id": 3, "confirm": True}) == (
        "POST",
        "/api/v1/projects/3/delete",
        {"confirm": True},
    )
    method, path, body = resolve("add_project_link", {
        "project_id": 3,
        "kind": "dropbox",
        "label": "Files",
        "target": "/Work/Life Dashboard",
    })
    assert method == "POST" and path == "/api/v1/projects/3/links"
    assert body["kind"] == "dropbox"
    assert body["target"] == "/Work/Life Dashboard"
    assert resolve("update_project_link", {"project_id": 3, "link_id": 8, "label": "Repo"}) == (
        "POST",
        "/api/v1/projects/3/links/8",
        {"label": "Repo"},
    )
    assert resolve("remove_project_link", {"project_id": 3, "link_id": 8, "confirm": True}) == (
        "POST",
        "/api/v1/projects/3/links/8/delete",
        {"confirm": True},
    )
    assert resolve_project("list_metrics", {}) is None


def test_board_tools_resolve_onto_the_todo_rows():
    method, path, body = resolve("list_todo_board", {
        "project_id": 4,
        "list_id": 2,
        "group": "project",
    })
    assert method == "GET" and body is None
    assert path.startswith("/api/v1/todos/board?")
    assert "project_id=4" in path
    assert "list_id=2" in path
    assert "group=project" in path
    assert resolve("list_todo_board", {"project_id": "none"})[1].endswith("project_id=none")
    assert resolve("move_todo", {"todo_id": 9, "status": "done", "project_id": None, "sort_order": 1}) == (
        "POST",
        "/api/v1/todos/items/9/move",
        {"status": "completed", "project_id": None, "sort_order": 1},
    )
    assert resolve("move_todo", {"todo_id": 9, "status": "open", "project_id": 4}) == (
        "POST",
        "/api/v1/todos/items/9/move",
        {"status": "open", "project_id": 4},
    )


def test_project_tools_reject_bad_arguments():
    with pytest.raises(ValueError, match="confirm"):
        resolve("delete_project", {"project_id": 1, "confirm": False})
    with pytest.raises(ValueError, match="kind"):
        resolve("add_project_link", {"project_id": 1, "kind": "file"})
    with pytest.raises(ValueError, match="status"):
        resolve("move_todo", {"todo_id": 1, "status": "later"})
    with pytest.raises(ValueError, match="group"):
        resolve("list_todo_board", {"group": "lane"})
    with pytest.raises(ValueError, match="project_id"):
        resolve("get_project", {"project_id": True})
    with pytest.raises(ValueError, match="name"):
        resolve("create_project", {})
