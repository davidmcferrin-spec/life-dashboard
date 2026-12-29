"""MCP tools for Hermes, OpenCode, and OpenClaw.

The Hermes API key stays in the gateway env file. These tools never take a
shell command. OpenCode runs only after opencode_approve_job with confirm true.
There is no opencode_run tool. The web UI is on the LAN at port 4096, with basic auth.
"""

from __future__ import annotations

import re
from typing import Any

_ID = re.compile(r"^[A-Za-z0-9_-]{1,80}$")
_EXTERNAL = re.compile(r"^[A-Za-z0-9_.:-]{1,80}$")
_CURSOR = re.compile(r"^[A-Za-z0-9_.:-]{1,120}$")
_EMPTY = {"type": "object", "properties": {}, "additionalProperties": False}

AGENT_TOOLS: list[dict[str, Any]] = [
    {
        "name": "hermes_status",
        "description": (
            "Hermes install and gateway health: binary path, version, and whether 127.0.0.1:8642 answers. "
            "Does not return the gateway key."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "hermes_list_sessions",
        "description": "Hermes sessions on the loopback gateway. Ids and titles only.",
        "inputSchema": _EMPTY,
    },
    {
        "name": "hermes_start_session",
        "description": "Open a Hermes session on the loopback gateway. title is optional.",
        "inputSchema": {
            "type": "object",
            "properties": {"title": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "hermes_send",
        "description": (
            "Start one Hermes turn and return its run id. Poll hermes_poll for the reply. "
            "Omit session_id to continue the /hermes chat shared with the signed-in user. "
            "Pass session_id only for a separate session from hermes_start_session. "
            "This does not run a shell command."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "message": {"type": "string"},
                "session_id": {"type": "string"},
            },
            "required": ["message"],
            "additionalProperties": False,
        },
    },
    {
        "name": "hermes_poll",
        "description": "Read one Hermes turn started by hermes_send. Does not run a shell command.",
        "inputSchema": {
            "type": "object",
            "properties": {"run_id": {"type": "string"}},
            "required": ["run_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "hermes_thread",
        "description": (
            "Read the shared Hermes chat shown on /hermes. Each message includes sender. "
            "before_id and limit are optional. Does not run a shell command."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "before_id": {"type": "string"},
                "limit": {"type": "integer", "minimum": 1, "maximum": 100},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "hermes_stop",
        "description": (
            "Ask the Hermes gateway to stop one turn started by hermes_send. "
            "If that gateway has no cancel route, supported is false. Does not run a shell command."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"run_id": {"type": "string"}},
            "required": ["run_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "opencode_status",
        "description": (
            "OpenCode install: binary path, version, and the loopback Ollama model. "
            "This does not start the CLI. Use opencode_queue_job and opencode_approve_job."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "agents_status",
        "description": (
            "OpenCode, Claude Code, Grok CLI, Ollama, and Hermes on one card: install, model, "
            "OpenCode providers, loopback URL, Ollama models, Hermes sessions, and the local job cap. "
            "Claude Code and Grok CLI report installed false until those binaries are on the machine. "
            "Does not start a job. "
            "The OpenCode web UI listens on 0.0.0.0 port 4096 with basic auth, for the LAN. "
            "OpenTunnel and Cloudflare are not used."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "agent_activity_list",
        "description": (
            "Recent agent runs with steps, duration, provider, model, tokens, and cost. "
            "limit is optional, from 1 to 50. Does not start a job."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"limit": {"type": "integer", "minimum": 1, "maximum": 50}},
            "additionalProperties": False,
        },
    },
    {
        "name": "agent_activity_record",
        "description": (
            "Record one finished agent run: source, kind, status, and any reported tokens or cost. "
            "This does not start OpenCode or a shell command."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "source": {"type": "string"},
                "kind": {"type": "string"},
                "status": {"type": "string"},
                "title": {"type": "string"},
                "provider": {"type": "string"},
                "model": {"type": "string"},
                "steps": {"type": "integer", "minimum": 0},
                "duration_ms": {"type": "integer", "minimum": 0},
                "prompt_tokens": {"type": "integer", "minimum": 0},
                "completion_tokens": {"type": "integer", "minimum": 0},
                "total_tokens": {"type": "integer", "minimum": 0},
                "cost_usd": {"type": "string"},
                "detail": {"type": "string"},
                "external_id": {"type": "string"},
            },
            "required": ["source", "kind", "status"],
            "additionalProperties": False,
        },
    },
    {
        "name": "opencode_list_jobs",
        "description": "OpenCode jobs and the concurrency cap. Does not start a job.",
        "inputSchema": {
            "type": "object",
            "properties": {"limit": {"type": "integer", "minimum": 1, "maximum": 50}},
            "additionalProperties": False,
        },
    },
    {
        "name": "opencode_get_job",
        "description": "One OpenCode job, including its reply, diff, and test output. Does not start a job.",
        "inputSchema": {
            "type": "object",
            "properties": {"job_id": {"type": "integer", "minimum": 1}},
            "required": ["job_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "opencode_queue_job",
        "description": (
            "Queue a coding, quick, review, or preflight job. "
            "backend is opencode, claude, or grok. model overrides the model for that kind. "
            "Leave model blank to use the saved model for the kind, then the default model. "
            "Review and preflight stay on opencode. "
            "This does not run it. Approve the job afterwards with confirm true."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "kind": {"type": "string"},
                "title": {"type": "string"},
                "prompt": {"type": "string"},
                "repo": {"type": "string"},
                "backend": {"type": "string"},
                "model": {"type": "string"},
            },
            "required": ["kind", "prompt", "repo"],
            "additionalProperties": False,
        },
    },
    {
        "name": "opencode_approve_job",
        "description": (
            "Dispatch one approved OpenCode job and return. confirm must be true. "
            "The worker is detached, so this does not wait for the run. "
            "A review uses the read-only config and does not attach to the shared server. "
            "A preflight runs lifedash-preflight."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "job_id": {"type": "integer", "minimum": 1},
                "confirm": {"type": "boolean"},
            },
            "required": ["job_id", "confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "opencode_pump_jobs",
        "description": (
            "Dispatch queued OpenCode jobs up to the machine-wide cap. confirm must be true. "
            "This returns when the workers have started. It does not wait for them to finish."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"confirm": {"type": "boolean"}},
            "required": ["confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "opencode_list_models",
        "description": (
            "Models the local OpenCode server is advertising on 127.0.0.1:4096, grouped by provider. "
            "Needs agents:read. The web password is not returned. "
            "reachable is false when that server does not answer, and providers is then empty."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "opencode_get_settings",
        "description": (
            "OpenCode binary, model, port, cap, allowlisted repos, job models, role models, and auto-router settings. "
            "repos is the merged allowlist. discovered_repos are the git checkouts from /repos. "
            "additional_repos is the saved list for other directories. "
            "routing_preview is the managed fragment of /etc/lifedash/opencode/opencode.json. "
            "config_notice is set when that file could not be updated. "
            "The read-only reviewer at /etc/lifedash/opencode-review is not written. "
            "The web password and API keys are masked. This does not start a job."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "opencode_save_settings",
        "description": (
            "Save OpenCode settings and the Claude Code and Grok CLI defaults. "
            "Needs agents:write and Allow MCP updates. "
            "Leave password and API keys blank to keep them. "
            "repos is the additional list of {name, path}. Git checkouts on /repos are included automatically. "
            "model_code, model_review, model_preflight, and model_quick are optional. Blank uses the default model. "
            "small_model and agent_models (plan, build, explore, review) are optional OpenCode roles. "
            "auto_router_plugin is none, opencode-auto-model, or opencode-auto-router. "
            "auto_router_tiers maps simple, medium, complex, and reasoning to model ids. "
            "A missing or unwritable /etc/lifedash/opencode/opencode.json is reported and does not reject the save. "
            "The web UI listens on the LAN at port 4096 with basic auth. A different port is refused."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "binary": {"type": "string"},
                "model": {"type": "string"},
                "port": {"type": "integer"},
                "concurrency": {"type": "integer"},
                "password": {"type": "string"},
                "backend": {"type": "string"},
                "claude_model": {"type": "string"},
                "grok_model": {"type": "string"},
                "claude_binary": {"type": "string"},
                "grok_binary": {"type": "string"},
                "anthropic_api_key": {"type": "string"},
                "xai_api_key": {"type": "string"},
                "model_code": {"type": "string"},
                "model_review": {"type": "string"},
                "model_preflight": {"type": "string"},
                "model_quick": {"type": "string"},
                "small_model": {"type": "string"},
                "auto_router_plugin": {"type": "string"},
                "auto_router_decider": {"type": "string"},
                "auto_router_fallback": {"type": "string"},
                "agent_models": {
                    "type": "object",
                    "properties": {
                        "plan": {"type": "string"},
                        "build": {"type": "string"},
                        "explore": {"type": "string"},
                        "review": {"type": "string"},
                    },
                    "additionalProperties": False,
                },
                "auto_router_tiers": {
                    "type": "object",
                    "properties": {
                        "simple": {"type": "string"},
                        "medium": {"type": "string"},
                        "complex": {"type": "string"},
                        "reasoning": {"type": "string"},
                    },
                    "additionalProperties": False,
                },
                "repos": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "properties": {
                            "name": {"type": "string"},
                            "path": {"type": "string"},
                        },
                        "required": ["name", "path"],
                        "additionalProperties": False,
                    },
                },
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "opencode_reject_job",
        "description": "Reject an OpenCode job that is still waiting. This does not run it.",
        "inputSchema": {
            "type": "object",
            "properties": {"job_id": {"type": "integer", "minimum": 1}},
            "required": ["job_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "openclaw_status",
        "description": (
            "Deprecated. Use hermes_status. "
            "OpenClaw CLI install: binary path, version, and the loopback Ollama model. "
            "The gateway daemon is not started. Channels are not enabled."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "openclaw_ask",
        "description": (
            "Deprecated. Use assist_ask. "
            "Ask the local lifedash-coder model through the OpenClaw CLI. "
            "prompt is text. This does not take a shell command, a model override, or extra flags."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"prompt": {"type": "string"}},
            "required": ["prompt"],
            "additionalProperties": False,
        },
    },
]


def resolve_agent(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name == "hermes_status":
        _empty(name, args)
        return "GET", "/api/v1/agents/hermes/status", None
    if name == "hermes_list_sessions":
        _empty(name, args)
        return "GET", "/api/v1/agents/hermes/sessions", None
    if name == "hermes_start_session":
        unknown = set(args) - {"title"}
        if unknown:
            raise ValueError("hermes_start_session accepts only title.")
        body: dict[str, Any] = {}
        title = args.get("title")
        if title not in (None, ""):
            if not isinstance(title, str) or len(title) > 80 or "\n" in title or "\r" in title:
                raise ValueError("title must be 80 characters or less, on one line.")
            body["title"] = title
        return "POST", "/api/v1/agents/hermes/sessions", body
    if name == "hermes_send":
        unknown = set(args) - {"message", "session_id"}
        if unknown:
            raise ValueError("hermes_send accepts only message and session_id.")
        message = args.get("message")
        if not isinstance(message, str) or message.strip() == "":
            raise ValueError("message is required.")
        if len(message) > 8000:
            raise ValueError("message must be 8000 characters or less.")
        body = {"message": message}
        session = args.get("session_id")
        if session not in (None, ""):
            if not isinstance(session, str) or _ID.fullmatch(session) is None:
                raise ValueError("session_id is not valid.")
            body["session_id"] = session
        return "POST", "/api/v1/agents/hermes/runs", body
    if name == "hermes_poll":
        if set(args) != {"run_id"}:
            raise ValueError("hermes_poll accepts only run_id.")
        run_id = args.get("run_id")
        if not isinstance(run_id, str) or _ID.fullmatch(run_id) is None:
            raise ValueError("run_id is not valid.")
        return "GET", f"/api/v1/agents/hermes/runs/{run_id}", None
    if name == "hermes_thread":
        unknown = set(args) - {"before_id", "limit"}
        if unknown:
            raise ValueError("hermes_thread accepts only before_id and limit.")
        query: list[str] = []
        before = args.get("before_id")
        if before not in (None, ""):
            if not isinstance(before, str) or _CURSOR.fullmatch(before) is None:
                raise ValueError("before_id is not valid.")
            query.append("before_id=" + before)
        limit = args.get("limit")
        if limit is not None:
            if isinstance(limit, bool) or not isinstance(limit, int) or limit < 1 or limit > 100:
                raise ValueError("limit must be from 1 to 100.")
            query.append("limit=" + str(limit))
        path = "/api/v1/agents/hermes/thread"
        if query:
            path += "?" + "&".join(query)
        return "GET", path, None
    if name == "hermes_stop":
        if set(args) != {"run_id"}:
            raise ValueError("hermes_stop accepts only run_id.")
        run_id = args.get("run_id")
        if not isinstance(run_id, str) or _ID.fullmatch(run_id) is None:
            raise ValueError("run_id is not valid.")
        return "POST", f"/api/v1/agents/hermes/runs/{run_id}/stop", {}
    if name == "opencode_status":
        _empty(name, args)
        return "GET", "/api/v1/agents/opencode/status", None
    if name == "agents_status":
        _empty(name, args)
        return "GET", "/api/v1/agents/status", None
    if name == "agent_activity_list":
        return "GET", _limit_path(name, "/api/v1/agents/activity", args), None
    if name == "agent_activity_record":
        return "POST", "/api/v1/agents/activity", _activity_body(args)
    if name == "opencode_list_jobs":
        return "GET", _limit_path(name, "/api/v1/agents/opencode/jobs", args), None
    if name == "opencode_get_job":
        job_id = _job_id(name, args, extra=set())
        return "GET", f"/api/v1/agents/opencode/jobs/{job_id}", None
    if name == "opencode_queue_job":
        return "POST", "/api/v1/agents/opencode/jobs", _queue_body(args)
    if name == "opencode_approve_job":
        job_id = _job_id(name, args, extra={"confirm"})
        if args.get("confirm") is not True:
            raise ValueError("opencode_approve_job requires confirm true and does not run without it.")
        return "POST", f"/api/v1/agents/opencode/jobs/{job_id}/approve", {"confirm": True}
    if name == "opencode_pump_jobs":
        if set(args) != {"confirm"}:
            raise ValueError("opencode_pump_jobs accepts only confirm.")
        if args.get("confirm") is not True:
            raise ValueError("opencode_pump_jobs requires confirm true and does not run without it.")
        return "POST", "/api/v1/agents/opencode/jobs/pump", {"confirm": True}
    if name == "opencode_list_models":
        _empty(name, args)
        return "GET", "/api/v1/opencode/models", None
    if name == "opencode_get_settings":
        _empty(name, args)
        return "GET", "/api/v1/agents/opencode/settings", None
    if name == "opencode_save_settings":
        return "POST", "/api/v1/agents/opencode/settings", _settings_body(args)
    if name == "opencode_reject_job":
        job_id = _job_id(name, args, extra=set())
        return "POST", f"/api/v1/agents/opencode/jobs/{job_id}/reject", {}
    if name == "openclaw_status":
        _empty(name, args)
        return "GET", "/api/v1/agents/openclaw/status", None
    if name == "openclaw_ask":
        if set(args) != {"prompt"}:
            raise ValueError("openclaw_ask accepts only prompt.")
        prompt = args.get("prompt")
        if not isinstance(prompt, str) or prompt.strip() == "":
            raise ValueError("prompt is required.")
        if len(prompt) > 4000:
            raise ValueError("prompt must be 4000 characters or less.")
        return "POST", "/api/v1/agents/openclaw/ask", {"prompt": prompt}
    if name.startswith(("hermes_", "opencode_", "openclaw_")):
        raise ValueError(f"Unknown tool {name}")
    return None


def _empty(name: str, args: dict[str, Any]) -> None:
    if args:
        raise ValueError(f"{name} takes no arguments.")


def _limit_path(name: str, path: str, args: dict[str, Any]) -> str:
    unknown = set(args) - {"limit"}
    if unknown:
        raise ValueError(f"{name} accepts only limit.")
    limit = args.get("limit")
    if limit is None:
        return path
    if isinstance(limit, bool) or not isinstance(limit, int) or limit < 1 or limit > 50:
        raise ValueError("limit must be from 1 to 50.")
    return path + "?limit=" + str(limit)


def _job_id(name: str, args: dict[str, Any], extra: set[str]) -> int:
    unknown = set(args) - ({"job_id"} | extra)
    if unknown:
        raise ValueError(f"{name} does not take a shell command.")
    job_id = args.get("job_id")
    if isinstance(job_id, bool) or not isinstance(job_id, int) or job_id < 1:
        raise ValueError("job_id must be a positive integer.")
    return job_id


_SOURCES = {"hermes", "opencode", "openclaw", "ollama", "mcp"}
_KINDS = {"chat", "code", "review", "preflight", "generate"}
_STATUSES = {"running", "completed", "failed", "cancelled"}


def _activity_body(args: dict[str, Any]) -> dict[str, Any]:
    unknown = set(args) - {
        "source", "kind", "status", "title", "provider", "model", "steps", "duration_ms",
        "prompt_tokens", "completion_tokens", "total_tokens", "cost_usd", "detail", "external_id",
    }
    if unknown:
        raise ValueError("agent_activity_record does not take a shell command.")
    source = args.get("source")
    kind = args.get("kind")
    status = args.get("status")
    if source not in _SOURCES or kind not in _KINDS or status not in _STATUSES:
        raise ValueError("source, kind, or status is not valid.")
    body: dict[str, Any] = {"source": source, "kind": kind, "status": status}
    for key in ("title", "provider", "model", "detail"):
        value = args.get(key)
        if value in (None, ""):
            continue
        if not isinstance(value, str):
            raise ValueError(f"{key} must be text.")
        body[key] = value
    for key in ("steps", "duration_ms", "prompt_tokens", "completion_tokens", "total_tokens"):
        value = args.get(key)
        if value is None:
            continue
        if isinstance(value, bool) or not isinstance(value, int) or value < 0:
            raise ValueError(f"{key} must be a positive integer.")
        body[key] = value
    cost = args.get("cost_usd")
    if cost not in (None, ""):
        if not isinstance(cost, str) or not re.fullmatch(r"\d+(\.\d{1,6})?", cost):
            raise ValueError("cost_usd must be a positive amount.")
        body["cost_usd"] = cost
    external = args.get("external_id")
    if external not in (None, ""):
        if not isinstance(external, str) or _EXTERNAL.fullmatch(external) is None:
            raise ValueError("external_id is not valid.")
        body["external_id"] = external
    return body


_BACKENDS = {"opencode", "claude", "grok"}
_OPENCODE_MODEL = re.compile(r"^[a-z0-9][a-z0-9._-]{0,39}/[A-Za-z0-9][A-Za-z0-9._:@/#-]{0,119}$")
_CLI_MODEL = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._:@/-]{0,119}$")


def _model_ok(backend: str, model: str) -> bool:
    if model == "" or model.startswith("-") or ".." in model or any(ch.isspace() for ch in model):
        return False
    if backend == "opencode":
        return _OPENCODE_MODEL.fullmatch(model) is not None
    return backend in {"claude", "grok"} and _CLI_MODEL.fullmatch(model) is not None


def _queue_body(args: dict[str, Any]) -> dict[str, Any]:
    unknown = set(args) - {"kind", "title", "prompt", "repo", "backend", "model"}
    if unknown:
        raise ValueError("opencode_queue_job accepts only kind, title, prompt, repo, backend, and model. It does not run the job.")
    kind = args.get("kind")
    if kind not in {"code", "review", "preflight", "quick"}:
        raise ValueError("kind must be code, review, preflight, or quick.")
    prompt = args.get("prompt")
    if not isinstance(prompt, str) or prompt.strip() == "":
        raise ValueError("prompt is required.")
    if len(prompt) > 8000:
        raise ValueError("prompt must be 8000 characters or less.")
    repo = args.get("repo")
    if not isinstance(repo, str) or re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._-]{0,63}", repo) is None or ".." in repo:
        raise ValueError("repo must be an allowlisted name.")
    body: dict[str, Any] = {"kind": kind, "prompt": prompt, "repo": repo}
    backend = args.get("backend")
    explicit = backend not in (None, "")
    if explicit:
        if backend not in _BACKENDS:
            raise ValueError("backend must be opencode, claude, or grok.")
        body["backend"] = backend
    model = args.get("model")
    if model not in (None, ""):
        if not isinstance(model, str):
            raise ValueError("model is not allowed.")
        # An omitted backend lets PHP check the model against the saved default.
        allowed = _model_ok(str(backend), model) if explicit else (
            _model_ok("opencode", model) or _model_ok("claude", model)
        )
        if not allowed:
            raise ValueError("model is not allowed.")
        body["model"] = model
    if body.get("backend") in {"claude", "grok"} and kind not in {"code", "quick"}:
        raise ValueError("Review and preflight stay on opencode.")
    title = args.get("title")
    if title not in (None, ""):
        if not isinstance(title, str) or len(title) > 200 or "\n" in title or "\r" in title:
            raise ValueError("title must be 200 characters or less, on one line.")
        body["title"] = title
    return body


def _settings_body(args: dict[str, Any]) -> dict[str, Any]:
    unknown = set(args) - {
        "binary", "model", "port", "concurrency", "password", "repos",
        "backend", "claude_model", "grok_model", "claude_binary", "grok_binary",
        "anthropic_api_key", "xai_api_key",
        "model_code", "model_review", "model_preflight", "model_quick",
        "small_model", "agent_models", "auto_router_plugin",
        "auto_router_decider", "auto_router_fallback", "auto_router_tiers",
    }
    if unknown:
        raise ValueError("opencode_save_settings does not take a shell command.")
    body: dict[str, Any] = {}
    for key in ("binary", "model", "password", "claude_model", "grok_model", "claude_binary", "grok_binary", "anthropic_api_key", "xai_api_key"):
        value = args.get(key)
        if value in (None, ""):
            continue
        if not isinstance(value, str) or "\n" in value or "\r" in value or "\0" in value:
            raise ValueError(f"{key} must be one line.")
        if key == "model" and not _model_ok("opencode", value):
            raise ValueError("model is not allowed.")
        if key == "claude_model" and not _model_ok("claude", value):
            raise ValueError("model is not allowed.")
        if key == "grok_model" and not _model_ok("grok", value):
            raise ValueError("model is not allowed.")
        if key in {"anthropic_api_key", "xai_api_key"} and (len(value) < 8 or value.startswith("-") or any(ch.isspace() for ch in value)):
            raise ValueError(f"{key} is not a usable key.")
        body[key] = value
    backend = args.get("backend")
    if backend not in (None, ""):
        if backend not in _BACKENDS:
            raise ValueError("backend must be opencode, claude, or grok.")
        body["backend"] = backend
    port = args.get("port")
    if port is not None:
        if isinstance(port, bool) or not isinstance(port, int) or port != 4096:
            raise ValueError("The OpenCode server port is 4096.")
        body["port"] = port
    value = args.get("concurrency")
    if value is not None:
        if isinstance(value, bool) or not isinstance(value, int) or value < 1 or value > 4:
            raise ValueError("concurrency is out of range.")
        body["concurrency"] = value
    repos = args.get("repos")
    if repos is not None:
        if not isinstance(repos, list) or len(repos) > 20:
            raise ValueError("repos must be a short list.")
        cleaned = []
        for row in repos:
            if not isinstance(row, dict) or set(row) - {"name", "path"}:
                raise ValueError("Each repo needs a name and a path.")
            name = row.get("name")
            path = row.get("path")
            if not isinstance(name, str) or re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._-]{0,63}", name) is None:
                raise ValueError("repo name is not valid.")
            if not isinstance(path, str) or ".." in path or "\0" in path or not path.startswith("/"):
                raise ValueError("repo path is not on the allowlist.")
            cleaned.append({"name": name, "path": path})
        body["repos"] = cleaned
    for key in (
        "model_code", "model_review", "model_preflight", "model_quick",
        "small_model", "auto_router_decider", "auto_router_fallback",
    ):
        if key not in args:
            continue
        body[key] = _optional_opencode_model(key, args.get(key))
    if "auto_router_plugin" in args:
        plugin = args.get("auto_router_plugin")
        if plugin not in {"none", "opencode-auto-model", "opencode-auto-router"}:
            raise ValueError("auto_router_plugin must be none, opencode-auto-model, or opencode-auto-router.")
        body["auto_router_plugin"] = plugin
    if "agent_models" in args:
        body["agent_models"] = _model_map("agent_models", args.get("agent_models"), ("plan", "build", "explore", "review"))
    if "auto_router_tiers" in args:
        body["auto_router_tiers"] = _model_map(
            "auto_router_tiers", args.get("auto_router_tiers"), ("simple", "medium", "complex", "reasoning")
        )
    return body


def _optional_opencode_model(key: str, value: Any) -> str:
    if value in (None, ""):
        return ""
    if not isinstance(value, str) or not _model_ok("opencode", value):
        raise ValueError(f"{key} is not allowed.")
    return value


def _model_map(key: str, value: Any, names: tuple[str, ...]) -> dict[str, str]:
    if not isinstance(value, dict) or set(value) - set(names):
        raise ValueError(f"{key} has an unknown model slot.")
    cleaned: dict[str, str] = {}
    for name in names:
        if name not in value:
            continue
        cleaned[name] = _optional_opencode_model(name, value.get(name))
    return cleaned
