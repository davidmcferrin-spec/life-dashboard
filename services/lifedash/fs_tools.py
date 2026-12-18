"""MCP tools for the allowlisted filesystem.

PHP checks fs:read or fs:write, the directory allowlist, and symlinks.
These tools never return a path outside that allowlist, and they do not log file contents.
"""

from __future__ import annotations

import re
from typing import Any
from urllib.parse import urlencode

_NAME = re.compile(r"^[A-Za-z0-9._-]{1,64}$")
_SHA = re.compile(r"^[a-fA-F0-9]{64}$")
_MAX = 1024 * 1024

FS_TOOLS: list[dict[str, Any]] = [
    {
        "name": "fs_list_roots",
        "description": (
            "Allowlisted MCP filesystem roots. A root can be any real directory, including /. "
            "When one root sits inside another, the longer path decides write. "
            "Each row has the write flag and whether the directory exists, is readable, "
            "is writable by lifedash, and sits inside open_basedir. Needs fs:read."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "fs_list_dir",
        "description": (
            "List one allowlisted directory. Pass root plus a relative path, or an absolute path. "
            "Overlapping roots use the longest match. Entries have name, path, type, size, and mtime. "
            "max_depth is 1 to 5. The list stops at 1000 entries. "
            ".git and .env files are omitted. Needs fs:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "root": {"type": "string"},
                "path": {"type": "string"},
                "max_depth": {"type": "integer", "minimum": 1, "maximum": 5},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "fs_stat",
        "description": (
            "Stat one allowlisted path: exists, type, size, mtime, writable, and sha256 for a regular file up to 1 MiB. "
            "Pass root plus a relative path, or an absolute path. writable follows the longest matching root. Needs fs:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "root": {"type": "string"},
                "path": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "fs_read_file",
        "description": (
            "Read up to 1 MiB from an allowlisted file. UTF-8 comes back as text. "
            "Anything else uses encoding base64. offset and limit are optional. Needs fs:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "root": {"type": "string"},
                "path": {"type": "string"},
                "offset": {"type": "integer", "minimum": 0},
                "limit": {"type": "integer", "minimum": 1, "maximum": _MAX},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "fs_write_file",
        "description": (
            "Write up to 1 MiB when the longest matching root is marked read and write. Needs fs:write. "
            "encoding is utf-8 or base64. expected_sha256 refuses the write when the current file differs. "
            "create_parents makes missing parent directories. The write is a temp file in the same directory plus rename."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "root": {"type": "string"},
                "path": {"type": "string"},
                "content": {"type": "string"},
                "encoding": {"type": "string", "enum": ["utf-8", "base64"]},
                "expected_sha256": {"type": "string"},
                "create_parents": {"type": "boolean"},
            },
            "required": ["content"],
            "additionalProperties": False,
        },
    },
    {
        "name": "fs_mkdir",
        "description": (
            "Create a directory when the longest matching root is marked read and write. Needs fs:write. "
            "recursive creates missing parents. The root directory itself is not created here."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "root": {"type": "string"},
                "path": {"type": "string"},
                "recursive": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "fs_delete",
        "description": (
            "Delete a file or directory when the longest matching root is marked read and write. Needs fs:write and confirm true. "
            "A directory must be empty unless recursive is true. recursive is refused when a read-only root sits inside that directory. "
            "The root directory itself is refused."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "root": {"type": "string"},
                "path": {"type": "string"},
                "confirm": {"type": "boolean"},
                "recursive": {"type": "boolean"},
            },
            "required": ["confirm"],
            "additionalProperties": False,
        },
    },
]


def resolve_fs(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name == "fs_list_roots":
        if args:
            raise ValueError("fs_list_roots takes no arguments.")
        return "GET", "/api/v1/fs/roots", None
    if name == "fs_list_dir":
        root, path = _place(name, args, {"root", "path", "max_depth"})
        query: dict[str, str] = {}
        if root != "":
            query["root"] = root
        if path != "":
            query["path"] = path
        if "max_depth" in args:
            depth = args["max_depth"]
            if isinstance(depth, bool) or not isinstance(depth, int) or depth < 1 or depth > 5:
                raise ValueError("max_depth must be from 1 to 5.")
            query["max_depth"] = str(depth)
        return "GET", _with_query("/api/v1/fs/list", query), None
    if name == "fs_stat":
        root, path = _place(name, args, {"root", "path"})
        return "GET", _with_query("/api/v1/fs/stat", _query(root, path)), None
    if name == "fs_read_file":
        root, path = _place(name, args, {"root", "path", "offset", "limit"})
        query = _query(root, path)
        if "offset" in args:
            query["offset"] = str(_bounded(args["offset"], "offset", 0, 67108864))
        if "limit" in args:
            query["limit"] = str(_bounded(args["limit"], "limit", 1, _MAX))
        return "GET", _with_query("/api/v1/fs/file", query), None
    if name == "fs_write_file":
        root, path = _place(name, args, {"root", "path", "content", "encoding", "expected_sha256", "create_parents"})
        if "content" not in args or not isinstance(args["content"], str):
            raise ValueError("content is required.")
        encoding = args.get("encoding", "utf-8")
        if encoding not in ("utf-8", "base64"):
            raise ValueError("encoding must be utf-8 or base64.")
        _content_size(args["content"], encoding)
        body: dict[str, Any] = {"root": root, "path": path, "content": args["content"], "encoding": encoding}
        if "expected_sha256" in args:
            sha = args["expected_sha256"]
            if not isinstance(sha, str) or _SHA.fullmatch(sha) is None:
                raise ValueError("expected_sha256 must be 64 hex characters.")
            body["expected_sha256"] = sha.lower()
        if "create_parents" in args:
            if not isinstance(args["create_parents"], bool):
                raise ValueError("create_parents must be true or false.")
            body["create_parents"] = args["create_parents"]
        return "POST", "/api/v1/fs/file", body
    if name == "fs_mkdir":
        root, path = _place(name, args, {"root", "path", "recursive"})
        body = {"root": root, "path": path}
        if "recursive" in args:
            if not isinstance(args["recursive"], bool):
                raise ValueError("recursive must be true or false.")
            body["recursive"] = args["recursive"]
        return "POST", "/api/v1/fs/mkdir", body
    if name == "fs_delete":
        root, path = _place(name, args, {"root", "path", "confirm", "recursive"})
        if args.get("confirm") is not True:
            raise ValueError("fs_delete requires confirm true and does not delete without it.")
        body = {"root": root, "path": path, "confirm": True}
        if "recursive" in args:
            if not isinstance(args["recursive"], bool):
                raise ValueError("recursive must be true or false.")
            body["recursive"] = args["recursive"]
        return "POST", "/api/v1/fs/delete", body
    if name.startswith("fs_"):
        raise ValueError(f"Unknown tool {name}")
    return None


def _place(name: str, args: dict[str, Any], allowed: set[str]) -> tuple[str, str]:
    unknown = set(args) - allowed
    if unknown:
        raise ValueError(f"{name} received an unexpected argument.")
    root = args.get("root", "")
    path = args.get("path", "")
    if not isinstance(root, str) or not isinstance(path, str):
        raise ValueError("root and path must be strings.")
    if root != "" and _NAME.fullmatch(root) is None:
        raise ValueError("root must be an allowlist name.")
    if "\0" in path or ".." in path or "//" in path or len(path) > 300:
        raise ValueError("That path is not allowed.")
    return root, path


def _query(root: str, path: str) -> dict[str, str]:
    query: dict[str, str] = {}
    if root != "":
        query["root"] = root
    if path != "":
        query["path"] = path
    return query


def _with_query(path: str, query: dict[str, str]) -> str:
    if not query:
        return path
    return path + "?" + urlencode(query)


def _bounded(value: Any, label: str, low: int, high: int) -> int:
    if isinstance(value, bool) or not isinstance(value, int) or value < low or value > high:
        raise ValueError(f"{label} is out of range.")
    return value


def _content_size(content: str, encoding: str) -> None:
    if encoding == "base64":
        if len(content) > ((_MAX + 2) // 3) * 4 + 4:
            raise ValueError("content is larger than 1 MiB.")
        return
    if len(content.encode("utf-8")) > _MAX:
        raise ValueError("content is larger than 1 MiB.")
