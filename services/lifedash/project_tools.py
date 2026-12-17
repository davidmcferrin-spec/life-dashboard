"""MCP tools for project hubs and the todo board.

Hubs store pointers. Todo status still lives on the todo row.
"""

from __future__ import annotations

from typing import Any
from urllib.parse import urlencode

_KINDS = ("github", "vault", "dropbox", "link", "snippet")
_STATUSES = ("open", "completed", "archived", "done", "active")
_GROUPS = ("status", "project")


PROJECT_TOOLS: list[dict[str, Any]] = [
    {
        "name": "list_projects",
        "description": "Project hubs for this user, with open-todo and link counts. Requires projects:read.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "get_project",
        "description": (
            "One project hub: GitHub repos, vault pages, Dropbox paths, links, snippets, and the todos that point at it. "
            "The hub stores those pointers. Requires projects:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"project_id": {"type": "integer"}},
            "required": ["project_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "create_project",
        "description": "Create a project hub. summary is optional. Requires projects:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "summary": {"type": ["string", "null"]},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_project",
        "description": "Rename a project hub or change its summary. Requires projects:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer"},
                "name": {"type": "string"},
                "summary": {"type": ["string", "null"]},
            },
            "required": ["project_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "delete_project",
        "description": (
            "Delete a project hub. confirm must be true. Todos stay on their lists. Requires projects:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer"},
                "confirm": {"type": "boolean"},
            },
            "required": ["project_id", "confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "add_project_link",
        "description": (
            "Add a pointer on a hub. kind is github, vault, dropbox, link, or snippet. "
            "target is the repo, page title, Dropbox path, URL, or snippet text. "
            "ref_id is a vault page id. Requires projects:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer"},
                "kind": {"type": "string"},
                "label": {"type": "string"},
                "target": {"type": ["string", "null"]},
                "ref_id": {"type": ["integer", "null"]},
            },
            "required": ["project_id", "kind"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_project_link",
        "description": "Change a pointer on a hub. Requires projects:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer"},
                "link_id": {"type": "integer"},
                "kind": {"type": "string"},
                "label": {"type": "string"},
                "target": {"type": ["string", "null"]},
                "ref_id": {"type": ["integer", "null"]},
            },
            "required": ["project_id", "link_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "remove_project_link",
        "description": "Remove a pointer from a hub. confirm must be true. Requires projects:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": "integer"},
                "link_id": {"type": "integer"},
                "confirm": {"type": "boolean"},
            },
            "required": ["project_id", "link_id", "confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_todo_board",
        "description": (
            "Todos grouped into Open, Done, and Archived. "
            "Filter with project_id, project (name), or list_id. "
            "group is status or project. Requires todos:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "project_id": {"type": ["integer", "string", "null"]},
                "project": {"type": "string"},
                "list_id": {"type": "integer"},
                "group": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "move_todo",
        "description": (
            "Move a todo on the board. status is open, completed, or archived. "
            "done means completed. project_id null clears the hub. sort_order is optional. Requires todos:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "todo_id": {"type": "integer"},
                "status": {"type": "string"},
                "project_id": {"type": ["integer", "null"]},
                "sort_order": {"type": "integer"},
            },
            "required": ["todo_id", "status"],
            "additionalProperties": False,
        },
    },
]


def resolve_project(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name == "list_projects":
        if args:
            raise ValueError("list_projects takes no arguments.")
        return "GET", "/api/v1/projects", None
    if name == "get_project":
        return "GET", f"/api/v1/projects/{_id(args.get('project_id'), 'project_id')}", None
    if name == "create_project":
        body = {"name": _text(args.get("name"), "name", 120, True)}
        if "summary" in args:
            body["summary"] = _text(args.get("summary"), "summary", 4000, False)
        return "POST", "/api/v1/projects", body
    if name == "update_project":
        project_id = _id(args.get("project_id"), "project_id")
        body: dict[str, Any] = {}
        if "name" in args:
            body["name"] = _text(args.get("name"), "name", 120, True)
        if "summary" in args:
            body["summary"] = _text(args.get("summary"), "summary", 4000, False)
        if not body:
            raise ValueError("update_project needs a name or a summary.")
        return "POST", f"/api/v1/projects/{project_id}", body
    if name == "delete_project":
        project_id = _id(args.get("project_id"), "project_id")
        return "POST", f"/api/v1/projects/{project_id}/delete", {"confirm": _confirm(args.get("confirm"))}
    if name == "add_project_link":
        project_id = _id(args.get("project_id"), "project_id")
        return "POST", f"/api/v1/projects/{project_id}/links", _link_body(args, True)
    if name == "update_project_link":
        project_id = _id(args.get("project_id"), "project_id")
        link_id = _id(args.get("link_id"), "link_id")
        return "POST", f"/api/v1/projects/{project_id}/links/{link_id}", _link_body(args, False)
    if name == "remove_project_link":
        project_id = _id(args.get("project_id"), "project_id")
        link_id = _id(args.get("link_id"), "link_id")
        return "POST", f"/api/v1/projects/{project_id}/links/{link_id}/delete", {"confirm": _confirm(args.get("confirm"))}
    if name == "list_todo_board":
        unknown = set(args) - {"project_id", "project", "list_id", "group"}
        if unknown:
            raise ValueError("list_todo_board accepts project_id, project, list_id, and group.")
        query: dict[str, str] = {}
        if "project_id" in args and args.get("project_id") not in (None, ""):
            project_id = args.get("project_id")
            if project_id == "none":
                query["project_id"] = "none"
            else:
                query["project_id"] = str(_id(project_id, "project_id"))
        if args.get("project") not in (None, ""):
            query["project"] = _text(args.get("project"), "project", 120, True)
        if args.get("list_id") not in (None, ""):
            query["list_id"] = str(_id(args.get("list_id"), "list_id"))
        if args.get("group") not in (None, ""):
            group = args.get("group")
            if group not in _GROUPS:
                raise ValueError("group must be status or project.")
            query["group"] = str(group)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/todos/board" + suffix, None
    if name == "move_todo":
        unknown = set(args) - {"todo_id", "status", "project_id", "sort_order"}
        if unknown:
            raise ValueError("move_todo accepts todo_id, status, project_id, and sort_order.")
        status = args.get("status")
        if status not in _STATUSES:
            raise ValueError("status must be open, completed, or archived.")
        if status == "done":
            status = "completed"
        if status == "active":
            status = "open"
        body = {"status": status}
        if "project_id" in args:
            project_id = args.get("project_id")
            body["project_id"] = None if project_id in (None, 0) else _id(project_id, "project_id")
        if "sort_order" in args and args.get("sort_order") not in (None, ""):
            sort = args.get("sort_order")
            if isinstance(sort, bool) or not isinstance(sort, int) or sort < 0 or sort > 100000:
                raise ValueError("sort_order must be a whole number.")
            body["sort_order"] = sort
        return "POST", f"/api/v1/todos/items/{_id(args.get('todo_id'), 'todo_id')}/move", body
    return None


def _link_body(args: dict[str, Any], creating: bool) -> dict[str, Any]:
    allowed = {"project_id", "link_id", "kind", "label", "target", "ref_id"}
    unknown = set(args) - allowed
    if unknown:
        raise ValueError("A project link accepts kind, label, target, and ref_id.")
    body: dict[str, Any] = {}
    if "kind" in args or creating:
        kind = args.get("kind")
        if kind not in _KINDS:
            raise ValueError("kind must be github, vault, dropbox, link, or snippet.")
        body["kind"] = kind
    if "label" in args:
        body["label"] = _text(args.get("label"), "label", 200, False)
    if "target" in args:
        body["target"] = _text(args.get("target"), "target", 4000, False)
    if "ref_id" in args and args.get("ref_id") not in (None, ""):
        body["ref_id"] = _id(args.get("ref_id"), "ref_id")
    return body


def _id(value: Any, field: str) -> int:
    if isinstance(value, bool) or not isinstance(value, int) or value < 1:
        raise ValueError(f"{field} must be a positive id.")
    return value


def _text(value: Any, field: str, limit: int, required: bool) -> str:
    if value is None or value == "":
        if required:
            raise ValueError(f"{field} is required.")
        return ""
    if not isinstance(value, str):
        raise ValueError(f"{field} must be text.")
    text = value.strip()
    if required and text == "":
        raise ValueError(f"{field} is required.")
    if len(text) > limit:
        raise ValueError(f"{field} must be {limit} characters or less.")
    return text


def _confirm(value: Any) -> bool:
    if value is not True:
        raise ValueError("confirm must be true.")
    return True
