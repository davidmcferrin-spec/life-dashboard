"""MCP tools for GitHub repositories under /srv/dev/sandbox.

PHP checks repos:read or repos:write, the admin flag, and the owner allowlist.
The GitHub token is not an argument to these tools.
"""

from __future__ import annotations

import re
from typing import Any
from urllib.parse import quote

_NAME = re.compile(r"^[A-Za-z0-9._-]{1,64}$")
_OWNER = re.compile(r"^[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?$")
_BRANCH = re.compile(r"^[A-Za-z0-9._/-]{1,200}$")

REPO_TOOLS: list[dict[str, Any]] = [
    {
        "name": "repo_list",
        "description": (
            "Git repositories under /srv/dev/sandbox. Each row has branch, clean or dirty, "
            "a short HEAD sha, ahead and behind, a remote URL with credentials removed, "
            "and the full local path. Needs repos:read. The caller has to be an admin."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "repo_github",
        "description": (
            "GitHub repositories the saved token can see, filtered to the owner allowlist. "
            "Each row says whether that repository is already cloned under /srv/dev/sandbox. "
            "Optional q filters by name or description. The token is not returned. Needs repos:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"q": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_status",
        "description": (
            "Branch, HEAD, ahead and behind, staged, unstaged, and untracked files for one "
            "repository under /srv/dev/sandbox. The remote URL has credentials removed. "
            "The result includes the full local path. Needs repos:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"name": {"type": "string"}},
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_clone",
        "description": (
            "Clone an allowlisted owner/repo into /srv/dev/sandbox. Refuses an existing directory. "
            "add_to_allowlist adds that directory to the MCP filesystem allowlist. "
            "The result includes the full local path. Needs repos:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "owner": {"type": "string"},
                "repo": {"type": "string"},
                "name": {"type": "string"},
                "add_to_allowlist": {"type": "boolean"},
            },
            "required": ["owner", "repo"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_delete",
        "description": (
            "Delete one repository directory directly inside /srv/dev/sandbox. Requires confirm true. "
            "Refuses the repo directory itself, symlinks, and paths that leave it. Needs repos:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "confirm": {"type": "boolean"},
            },
            "required": ["name", "confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_move",
        "description": (
            "Rename a repository inside /srv/dev/sandbox, or move it into a writable filesystem allowlist directory. "
            "Requires confirm true. Refuses collisions, symlinks, and paths that leave those directories. Needs repos:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "new_name": {"type": "string"},
                "destination": {"type": "string"},
                "confirm": {"type": "boolean"},
            },
            "required": ["name", "confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_fetch",
        "description": "Fetch origin for one repository under /srv/dev/sandbox. Needs repos:write.",
        "inputSchema": {
            "type": "object",
            "properties": {"name": {"type": "string"}},
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_pull",
        "description": (
            "Fast-forward pull for one repository under /srv/dev/sandbox. Refused when the working tree is dirty. "
            "Needs repos:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"name": {"type": "string"}},
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_checkout",
        "description": "Check out a branch in one repository under /srv/dev/sandbox. Needs repos:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "branch": {"type": "string"},
            },
            "required": ["name", "branch"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_create_branch",
        "description": "Create a branch and check it out. Needs repos:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "branch": {"type": "string"},
            },
            "required": ["name", "branch"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_diff",
        "description": (
            "A capped diff with secrets removed. which is unstaged, staged, or ref. "
            "Needs repos:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "which": {"type": "string", "enum": ["unstaged", "staged", "ref"]},
                "ref": {"type": "string"},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_commit",
        "description": (
            "Commit with a message and explicit paths, or the staged files when paths is omitted. "
            ".env files and other blocked names are refused. Needs repos:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "message": {"type": "string"},
                "paths": {"type": "array", "items": {"type": "string"}},
            },
            "required": ["name", "message"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_push",
        "description": (
            "Push the current feature branch. Requires confirm true. "
            "Refuses main, master, and any force push. Needs repos:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "confirm": {"type": "boolean"},
                "force": {"type": "boolean"},
                "refspec": {"type": "string"},
            },
            "required": ["name", "confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "repo_settings",
        "description": (
            "GitHub owner allowlist and whether a token is saved. The token is not returned. "
            "Needs repos:read."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "repo_save_settings",
        "description": (
            "Save the GitHub owner allowlist and the checkout directory. A token value replaces the saved token. "
            "clear_token removes it when no new token is sent. The directory defaults to /srv/dev/sandbox. "
            "The token is not returned. Needs repos:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "owners": {"type": "array", "items": {"type": "string"}},
                "root": {"type": "string"},
                "token": {"type": "string"},
                "clear_token": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
]


def resolve_repo(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name == "repo_list":
        _empty(name, args)
        return "GET", "/api/v1/repos", None
    if name == "repo_github":
        _known(name, args, {"q"})
        path = "/api/v1/repos/github"
        if "q" in args:
            query = args["q"]
            if not isinstance(query, str) or len(query) > 200 or "\x00" in query or "\n" in query:
                raise ValueError("q must be a short search string.")
            if query != "":
                path += "?q=" + quote(query)
        return "GET", path, None
    if name == "repo_settings":
        _empty(name, args)
        return "GET", "/api/v1/repos/settings", None
    if name == "repo_status":
        repo = _repo(name, args, {"name"})
        return "GET", "/api/v1/repos/" + quote(repo), None
    if name == "repo_diff":
        repo = _repo(name, args, {"name", "which", "ref"})
        which = args.get("which", "unstaged")
        if which not in ("unstaged", "staged", "ref"):
            raise ValueError("which must be unstaged, staged, or ref.")
        query = "which=" + quote(str(which))
        if which == "ref":
            query += "&ref=" + quote(_branch(args.get("ref")))
        return "GET", "/api/v1/repos/" + quote(repo) + "/diff?" + query, None
    if name == "repo_clone":
        _known(name, args, {"owner", "repo", "name", "add_to_allowlist"})
        owner = args.get("owner")
        repo = args.get("repo")
        if not isinstance(owner, str) or _OWNER.fullmatch(owner) is None:
            raise ValueError("owner must be a GitHub username.")
        if not isinstance(repo, str) or not _dir(repo):
            raise ValueError("repo must be a directory name.")
        body: dict[str, Any] = {"owner": owner, "repo": repo}
        if "name" in args:
            if not isinstance(args["name"], str) or not _dir(args["name"]):
                raise ValueError("name must be a directory name.")
            body["name"] = args["name"]
        if "add_to_allowlist" in args:
            if not isinstance(args["add_to_allowlist"], bool):
                raise ValueError("add_to_allowlist must be true or false.")
            body["add_to_allowlist"] = args["add_to_allowlist"]
        return "POST", "/api/v1/repos/clone", body
    if name == "repo_delete":
        repo = _repo(name, args, {"name", "confirm"})
        if args.get("confirm") is not True:
            raise ValueError("repo_delete requires confirm true and does not delete without it.")
        return "POST", "/api/v1/repos/" + quote(repo) + "/delete", {"confirm": True}
    if name == "repo_move":
        repo = _repo(name, args, {"name", "confirm", "new_name", "destination"})
        if args.get("confirm") is not True:
            raise ValueError("repo_move requires confirm true and does not move without it.")
        body = {"confirm": True}
        if "new_name" in args:
            if not isinstance(args["new_name"], str) or not _dir(args["new_name"]):
                raise ValueError("new_name must be a directory name.")
            body["name"] = args["new_name"]
        if "destination" in args:
            destination = args["destination"]
            if not isinstance(destination, str) or not destination.startswith("/") or ".." in destination or "\x00" in destination:
                raise ValueError("destination must be an absolute directory.")
            body["destination"] = destination
        if "name" not in body and "destination" not in body:
            raise ValueError("repo_move needs a new name or a destination.")
        return "POST", "/api/v1/repos/" + quote(repo) + "/move", body
    if name == "repo_fetch":
        return "POST", "/api/v1/repos/" + quote(_repo(name, args, {"name"})) + "/fetch", {}
    if name == "repo_pull":
        return "POST", "/api/v1/repos/" + quote(_repo(name, args, {"name"})) + "/pull", {}
    if name == "repo_checkout":
        repo, branch = _named_branch(name, args)
        return "POST", "/api/v1/repos/" + quote(repo) + "/checkout", {"branch": branch}
    if name == "repo_create_branch":
        repo, branch = _named_branch(name, args)
        return "POST", "/api/v1/repos/" + quote(repo) + "/branch", {"branch": branch}
    if name == "repo_commit":
        repo = _repo(name, args, {"name", "message", "paths"})
        message = args.get("message")
        if not isinstance(message, str) or message.strip() == "":
            raise ValueError("message is required.")
        body = {"message": message}
        if "paths" in args:
            paths = args["paths"]
            if not isinstance(paths, list) or any(not isinstance(path, str) for path in paths):
                raise ValueError("paths must be a list of files.")
            for path in paths:
                if path.startswith("-") or ".." in path or path.startswith("/") or "\\" in path:
                    raise ValueError("That path is not allowed.")
            body["paths"] = paths
        return "POST", "/api/v1/repos/" + quote(repo) + "/commit", body
    if name == "repo_push":
        repo = _repo(name, args, {"name", "confirm", "force", "refspec"})
        if args.get("confirm") is not True:
            raise ValueError("repo_push requires confirm true and does not push without it.")
        if args.get("force") is True:
            raise ValueError("Force push is refused.")
        body = {"confirm": True}
        if "force" in args:
            if not isinstance(args["force"], bool):
                raise ValueError("force must be true or false.")
            body["force"] = args["force"]
        if "refspec" in args:
            refspec = args["refspec"]
            if not isinstance(refspec, str) or refspec.startswith("+") or "--force" in refspec:
                raise ValueError("Force push is refused.")
            body["refspec"] = refspec
        return "POST", "/api/v1/repos/" + quote(repo) + "/push", body
    if name == "repo_save_settings":
        _known(name, args, {"owners", "root", "token", "clear_token"})
        body = {}
        if "owners" in args:
            owners = args["owners"]
            if not isinstance(owners, list) or owners == [] or any(not isinstance(owner, str) or _OWNER.fullmatch(owner) is None for owner in owners):
                raise ValueError("owners must be GitHub usernames.")
            body["owners"] = owners
        if "root" in args:
            root = args["root"]
            parts = root.split("/") if isinstance(root, str) else []
            if (
                not isinstance(root, str)
                or re.fullmatch(r"/srv/dev(?:/[A-Za-z0-9._-]{1,64})+", root) is None
                or ".." in root
                or any(part in {".", ".."} for part in parts)
            ):
                raise ValueError("root must be a directory under /srv/dev.")
            body["root"] = root
        if "token" in args:
            token = args["token"]
            if not isinstance(token, str) or any(ch.isspace() for ch in token) or "://" in token or "@" in token:
                raise ValueError("That GitHub token cannot be saved.")
            body["token"] = token
        if "clear_token" in args:
            if not isinstance(args["clear_token"], bool):
                raise ValueError("clear_token must be true or false.")
            body["clear_token"] = args["clear_token"]
        if not body:
            raise ValueError("repo_save_settings needs owners, root, token, or clear_token.")
        return "POST", "/api/v1/repos/settings", body
    if name.startswith("repo_"):
        raise ValueError(f"Unknown tool {name}")
    return None


def _empty(name: str, args: dict[str, Any]) -> None:
    if args:
        raise ValueError(f"{name} takes no arguments.")


def _known(name: str, args: dict[str, Any], allowed: set[str]) -> None:
    unknown = set(args) - allowed
    if unknown:
        raise ValueError(f"{name} received an unexpected argument.")


def _dir(name: str) -> bool:
    return name not in (".", "..") and not name.startswith("-") and ".." not in name and _NAME.fullmatch(name) is not None


def _repo(name: str, args: dict[str, Any], allowed: set[str]) -> str:
    _known(name, args, allowed)
    repo = args.get("name")
    if not isinstance(repo, str) or not _dir(repo):
        raise ValueError("name must be a directory name.")
    return repo


def _branch(value: Any) -> str:
    if not isinstance(value, str) or value.startswith("-") or ".." in value or "@{" in value or _BRANCH.fullmatch(value) is None:
        raise ValueError("That branch name is not allowed.")
    return value


def _named_branch(name: str, args: dict[str, Any]) -> tuple[str, str]:
    repo = _repo(name, args, {"name", "branch"})
    return repo, _branch(args.get("branch"))
