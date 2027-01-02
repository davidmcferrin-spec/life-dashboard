"""``lifedash-mcp`` — MCP endpoint on port 8765.

Listens on 0.0.0.0 unless MCP_BIND=loopback. Plain HTTP off rejects the call
and leaves the socket where it is, so a deploy restart stays on 0.0.0.0:8765.
Cloudflare Tunnel and the HTTPS proxy send ``/mcp`` to loopback.
Each tool call is an HTTP request to the PHP ``/api/v1`` API with the caller's
bearer token and ``X-Lifedash-Tool``.
This process does not hold a token of its own and does not place trades.
The tool registry is the ``TOOLS`` list in this module: one list for every
authenticated caller, not a per-session cache. ``tools/list`` does not filter
that list by protocol version, token scope, or sector. Calling a tool still
requires a bearer the PHP API accepts, and PHP still enforces that key's
scopes, session-only routes, and the user id on the key. Plain HTTP off
rejects the JSON-RPC call before that check. Discovery documents and
``/healthz`` stay open. ``/healthz`` does not run a tool.
"""
from __future__ import annotations

import hashlib
import json
import logging
import math
import re
import threading
import time
from collections import OrderedDict
from contextvars import ContextVar
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any, Callable
from urllib.error import HTTPError, URLError
from urllib.parse import quote, urlencode, urlparse
from urllib.request import Request, urlopen

from . import __version__
from .config import Config
from .log import setup as setup_logging
from .agent_tools import AGENT_TOOLS, resolve_agent
from .board_tools import BOARD_TOOLS, resolve_board, _contact
from .handoff_tools import HANDOFF_TOOLS, resolve_handoff
from .project_tools import PROJECT_TOOLS, resolve_project
from .platform_tools import PLATFORM_TOOLS, resolve_platform, _day, _meal_log_body
from .stock_sheet_tools import STOCK_SHEET_TOOLS, resolve_stock_sheet
from .host_tools import HOST_TOOLS, resolve_host
from .homelab_tools import HOMELAB_TOOLS, resolve_homelab
from .wakehub_tools import WAKEHUB_TOOLS, resolve_wakehub
from .ollama_tools import OLLAMA_TOOLS, resolve_ollama
from .assist_tools import ASSIST_TOOLS, resolve_assist
from .fs_tools import FS_TOOLS, resolve_fs
from .repo_tools import REPO_TOOLS, resolve_repo
from .spotify_tools import SPOTIFY_TOOLS, resolve_spotify
from .fitness_tools import FITNESS_TOOLS, resolve_fitness
from .gap_tools import GAP_TOOLS, resolve_gap
from .parity_tools import PARITY_TOOLS, resolve_parity
from .tool_aliases import (
    ALIASES,
    mark_alias_descriptions,
    order_canonical_then_aliases,
    prepare_alias,
)

LOG = logging.getLogger("lifedash.mcp")
PROTOCOL = "2025-03-26"
# Echo the client's version when we know it. The tool list does not change with it.
SUPPORTED_PROTOCOLS = ("2024-11-05", "2025-03-26", "2025-06-18", "2025-11-25", "2026-07-28")
# Page size only when the client sends a cursor. The default response is the
# whole registry: some clients keep the first tools/list page and ignore nextCursor.
TOOL_PAGE = 80

Fetch = Callable[[str, str, dict[str, Any] | None, str, str], tuple[int, Any]]
# Set for the request thread before a tool call is forwarded. PHP records it
# only when the peer is loopback, which is this process.
_TRANSPORT: ContextVar[str] = ContextVar("lifedash_mcp_transport", default="http")
PLAIN_HTTP_CODE = -32003
PLAIN_HTTP_FLAG = "mcp_plain_http"

_DEBT_PROPS: dict[str, Any] = {
    "collector_name": {"type": "string"},
    "agency": {"type": "string"},
    "agency_address": {"type": "string"},
    "agency_phone": {"type": "string"},
    "website": {"type": "string"},
    "original_creditor": {"type": "string"},
    "reference_last4": {"type": "string"},
    "amount_claimed": {"type": "number"},
    "debt_date": {"type": "string"},
    "validation_requested": {"type": "boolean"},
    "verdict": {
        "type": "string",
        "enum": ["unverified", "likely_legit", "unclear", "suspicious", "known_scam"],
    },
    "scam_reasons": {"type": "string"},
    "verification_notes": {"type": "string"},
    "cfpb_complaints": {"type": "string"},
    "state_license": {"type": "string"},
    "ag_ftc_warnings": {"type": "string"},
    "evidence_urls": {"type": "array", "items": {"type": "string"}},
    "vetted_at": {"type": "string"},
    "referred_to_penny": {"type": "boolean"},
}

_CALL_PROPS: dict[str, Any] = {
    "call_at": {"type": "string"},
    "direction": {"type": "string", "enum": ["inbound", "outbound"]},
    "phone": {"type": "string"},
    "callback_number": {"type": "string"},
    "name": {"type": "string"},
    "company": {"type": "string"},
    "category": {
        "type": "string",
        "enum": ["work", "personal", "vip", "debt_collector", "spam", "urgent"],
    },
    "reason": {"type": "string"},
    "summary": {"type": "string"},
    "notes": {"type": "string"},
    "urgency": {"type": "string", "enum": ["low", "normal", "high", "urgent"]},
    "deadline": {"type": "string"},
    "return_needed": {"type": "boolean"},
    "status": {
        "type": "string",
        "enum": [
            "new", "needs_return", "returned", "waiting", "resolved",
            "spam", "ignored", "escalated_to_penny",
        ],
    },
    "duration_sec": {"type": "integer"},
    "duration": {"type": "integer"},
    "to_number": {"type": "string"},
    "from_number": {"type": "string"},
    "purpose": {"type": "string"},
    "started_at": {"type": "string"},
    "outcome": {"type": "string"},
    "placed_by": {"type": "string"},
    "transcript_url": {"type": "string"},
    "recording_url": {"type": "string"},
    "transcript_text": {"type": "string"},
    "has_recording": {"type": "boolean"},
    "source": {"type": "string", "enum": ["ai", "manual", "bland"]},
    "source_call_id": {"type": "string"},
    "linked_todo_id": {"type": ["integer", "null"]},
    "contact_id": {"type": ["integer", "null"]},
    "handled_by": {"type": "string", "enum": ["claire", "cos", "david"]},
    "notified_david": {"type": "boolean"},
    "notified_at": {"type": "string"},
    "debt": {
        "type": ["object", "null"],
        "properties": _DEBT_PROPS,
        "additionalProperties": False,
    },
}

_CONTACT_PROPS: dict[str, Any] = {
    "id": {"type": "integer"},
    "name": {"type": "string"},
    "phones": {"type": "array", "items": {"type": "string"}},
    "relationship": {"type": "string"},
    "vip_tier": {"type": "string"},
    "handling_rule": {"type": "string"},
    "notes": {"type": "string"},
    "emails": {"type": "array", "items": {"type": "string"}},
    "org": {"type": "string"},
    "tags": {"type": "array", "items": {"type": "string"}},
}

_AGENCY_PROPS: dict[str, Any] = {
    "id": {"type": "integer"},
    "name": {"type": "string"},
    "phones": {"type": "array", "items": {"type": "string"}},
    "website": {"type": "string"},
    "verdict": {
        "type": "string",
        "enum": ["unverified", "likely_legit", "unclear", "suspicious", "known_scam"],
    },
    "notes": {"type": "string"},
    "evidence_urls": {"type": "array", "items": {"type": "string"}},
    "vetted_at": {"type": "string"},
}

_CALL_KEYS = tuple(_CALL_PROPS)

PANTRY_UNITS = "each, ct, head, bunch, lb, oz, g, kg, gal, qt, pt, ml, l, pkg, bag, box, can, bottle, dozen, slice, piece, serving"
PANTRY_UNIT_NOTE = " Units: " + PANTRY_UNITS + ". Plurals such as slices, pieces, and servings are accepted."


TOOLS: list[dict[str, Any]] = [
    {
        "name": "list_metrics",
        "description": "List metrics (habits, scales, numbers, durations).",
        "inputSchema": {"type": "object", "properties": {"kind": {"type": "string"}}, "additionalProperties": False},
    },
    {
        "name": "create_metric",
        "description": "Create a metric. kind is habit, scale, number, or duration.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "kind": {"type": "string"},
                "unit": {"type": "string"},
                "key": {"type": "string"},
            },
            "required": ["name", "kind"],
            "additionalProperties": False,
        },
    },
    {
        "name": "record_datapoint",
        "description": "Record a metric value. Pass dedupe_key so a retry updates the same row. source is set to ai. When dedupe_key replaces a point, the result includes previous, the point that was there. Health metrics such as steps and water_ml return a negative datapoint id.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "metric_id": {"type": "integer"},
                "value": {"type": "number"},
                "date": {"type": "string"},
                "ts": {"type": "string"},
                "note": {"type": "string"},
                "dedupe_key": {"type": "string"},
            },
            "required": ["metric_id", "value"],
            "additionalProperties": False,
        },
    },
    {
        "name": "log_metric",
        "description": (
            "Record a metric value. dedupe_key upserts that point instead of inserting another. "
            "When a point is replaced, previous is the prior value and point. source is set to ai. "
            "delta true adds amount (default 1) to a count habit or a number goal. Pass metric_id or key."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "metric_id": {"type": "integer"},
                "value": {"type": "number"},
                "date": {"type": "string"},
                "ts": {"type": "string"},
                "note": {"type": "string"},
                "dedupe_key": {"type": "string"},
                "delta": {"type": "boolean"},
                "key": {"type": "string"},
                "amount": {"type": "number"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "query_series",
        "description": "Bucketed series for one metric.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "metric_id": {"type": "integer"},
                "bucket": {"type": "string"},
                "agg": {"type": "string"},
                "from": {"type": "string"},
                "to": {"type": "string"},
            },
            "required": ["metric_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_habits",
        "description": (
            "Habit streaks plus today's target, threshold, progress, done, and remaining. "
            "done is true only when the day is checked. A check-off habit has target 1. "
            "A count habit (daily_target) is checked only when progress reaches that target; "
            "a smaller total is partial and done is false. done_today is the same boolean as done. "
            "A habit linked to a number metric shows that metric's value as progress."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "get_daily_briefing",
        "description": (
            "One daily briefing read. shape is today, context, dashboard, or brief. "
            "today is every active habit and number goal. context adds today's metric points and the overview agenda. "
            "dashboard is net worth, Baby Step, debts, food, budget, bills, and credit. "
            "brief writes the morning brief. Each shape returns that section's own fields."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"shape": {"type": "string"}},
            "required": ["shape"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_today_status",
        "description": (
            "Every active habit and every number goal for today, in one call. "
            "Each row has target and threshold (the same number), progress, done, remaining, and streak. "
            "A habit is done when it is checked. A check-off habit has target 1. "
            "A count habit is checked only when progress reaches daily_target. "
            "A linked habit shows the number metric as progress and is checked when that value "
            "reaches goal_threshold (or the metric's goal) or when it is checked by hand. "
            "A number goal is done when progress reaches its goal. done_today is the same boolean as done. "
            "today_context is this list plus today's metric points and the overview agenda."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "today_context",
        "description": (
            "One read for today: each habit and whether it is done, number goals, "
            "metric points logged today, and the overview agenda (open tasks due today or earlier, flights, packages)."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "increment_datapoint",
        "description": (
            "Add amount (default 1) to a count habit or a number goal for a local date (default today). "
            "The add is one write, so two calls cannot lose a count. "
            "Pass metric_id or key. A check-off habit stops at 1. A habit with daily_target keeps the running total. "
            "A habit linked to a number metric adds to that metric. "
            "water_ml uses water:YYYY-MM-DD and movement_sessions uses movement:YYYY-MM-DD. "
            "Returns target, threshold, progress, done, remaining, and streak."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "metric_id": {"type": "integer"},
                "key": {"type": "string"},
                "amount": {"type": "number"},
                "date": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "set_habit",
        "description": (
            "Set a habit to done or not done for a local date (default today). "
            "habit_id is the habit. Repeating the same done value is a no-op: unchanged is true and nothing is written again. "
            "A count habit that is marked done is set to its daily_target. Requires metrics:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "habit_id": {"type": "integer"},
                "date": {"type": "string"},
                "done": {"type": "boolean"},
            },
            "required": ["habit_id", "done"],
            "additionalProperties": False,
        },
    },
    {
        "name": "set_habit_state",
        "description": (
            "Set a habit to done or not done for a local date (default today). "
            "Repeating the same done value is a no-op: unchanged is true and no second point or count is written. "
            "A count habit that is marked done is set to its daily_target. "
            "state toggle flips the day and returns the resulting state. "
            "Prefer done when the desired state is already known."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "metric_id": {"type": "integer"},
                "habit": {"type": "integer"},
                "date": {"type": "string"},
                "done": {"type": "boolean"},
                "state": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "toggle_habit",
        "description": (
            "Flip a habit for a local date (default today) and return the resulting state: "
            "target, threshold, progress, done, remaining, and streak. "
            "A count habit that is still short is set to its target; clearing it removes the total. "
            "Use set_habit_state when you already know whether it should be done."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"metric_id": {"type": "integer"}, "date": {"type": "string"}},
            "required": ["metric_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "create_habit",
        "description": (
            "Create a habit on the dashboard. key (or slug) is idempotent: if that key already "
            "exists, the existing habit is returned unchanged. frequency defaults to daily. "
            "Also accepts weekdays, weekly, or a number 1–7 (days per week). icon is an emoji. "
            "color is #rrggbb. Optional goal_metric_id is a number metric; goal_threshold is the "
            "day's last value that checks the habit off (omit it to use that metric's goal). "
            "daily_target makes a count habit, such as glasses of water: it is done only when today's total reaches that number. "
            "An existing key is returned unchanged — use update_habit to link it or set daily_target."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "key": {"type": "string"},
                "slug": {"type": "string"},
                "icon": {"type": "string"},
                "color": {"type": "string"},
                "frequency": {"type": ["string", "integer"]},
                "target": {"type": ["string", "integer"]},
                "sort_order": {"type": "integer"},
                "goal_metric_id": {"type": "integer"},
                "goal_threshold": {"type": "number"},
                "daily_target": {"type": "number"},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_habit",
        "description": (
            "Change a habit's name, icon, color, frequency, or sort order. The key cannot change. "
            "goal_metric_id links a number metric; the habit is checked when that day's last value "
            "reaches goal_threshold (or the metric's goal when threshold is omitted). "
            "goal_metric_id 0 removes the link. daily_target is the count that marks a count habit done; 0 clears it. A manual toggle still works."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "metric_id": {"type": "integer"},
                "name": {"type": "string"},
                "icon": {"type": "string"},
                "color": {"type": "string"},
                "frequency": {"type": ["string", "integer"]},
                "target": {"type": ["string", "integer"]},
                "sort_order": {"type": "integer"},
                "goal_metric_id": {"type": "integer"},
                "goal_threshold": {"type": "number"},
                "daily_target": {"type": "number"},
            },
            "required": ["metric_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "archive_habit",
        "description": "Hide a habit. Pass archived false to restore it. Check-ins are kept.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "metric_id": {"type": "integer"},
                "archived": {"type": "boolean"},
            },
            "required": ["metric_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "reorder_habits",
        "description": "Set habit display order. ids is the order to show, first id first.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "ids": {"type": "array", "items": {"type": "integer"}},
            },
            "required": ["ids"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_widgets",
        "description": "Dashboard widgets.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "widget_data",
        "description": (
            "What a widget is currently showing, including the latest YouTube, Reddit, and X cards. "
            "A goal widget returns view (day or week) and goals, one per metric (1–4): mode amount or count, "
            "goal, today's value, ratio capped at 2 (200%), percent, increments, dedupe_key, and pips for a count. "
            "Week view adds seven day cells on each goal. "
            "config.metric_ids lists the metrics. config.logs, keyed by metric id, stores mode, increments, and dedupe_prefix. "
            "POST /widgets/{id}/goal-log with delta and metric_id writes today's running total "
            "(water_ml uses water:YYYY-MM-DD, movement_sessions uses movement:YYYY-MM-DD); last value wins."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"widget_id": {"type": "integer"}},
            "required": ["widget_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_widget",
        "description": "Read one widget, including its config. Use this before changing sources.",
        "inputSchema": {
            "type": "object",
            "properties": {"widget_id": {"type": "integer"}},
            "required": ["widget_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_widget_types",
        "description": "Widget types and their config fields.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "save_widget",
        "description": (
            "Create a widget, or update it when widget_id is set. "
            "youtube, reddit, and x use config.sources with one channel, subreddit, or account per line. "
            "A goal widget uses config.metric_ids (1–4 number metrics), config.view day or week, and "
            "config.logs keyed by metric id (mode amount or count, increments, dedupe_prefix). "
            "Amount increments default to 250,500. Count increments default to 1. "
            "On update, send the full config from get_widget so the other settings stay."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "widget_id": {"type": "integer"},
                "type": {"type": "string"},
                "title": {"type": "string"},
                "config": {"type": "object"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "life_today",
        "description": "Sleep, steps, exercise, weight, and travel for today.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "life_ingest",
        "description": "Write life entries or Health Connect records.",
        "inputSchema": {"type": "object", "properties": {"entries": {"type": "array"}, "records": {"type": "array"}}},
    },
    {
        "name": "search_pages",
        "description": (
            "Search the markdown vault, or list recent pages when q is empty. "
            "An exact title or phrase ranks above a body mention, and a former title still matches after a rename. "
            "folder_id or folder limits the search. A unique folder name such as Health resolves; an ambiguous or missing name returns full paths. "
            "folder_id 0 is the root. include_archived includes soft-archived pages. "
            "updated_since (YYYY-MM-DD or a timestamp, UTC) lists pages changed since then. "
            "last_editor filters to the token or user that last wrote the page. "
            "Pages do not store an owner bot. There is no owner column. "
            "Search still ranks title and body matches. "
            "limit defaults to 20 when q is set. Without all, at most 200 pages come back. "
            "all true sends all=1 and lifts that cap. offset skips that many matches. "
            "The reply lists id, title, folder, and updated_at, at most 2000 rows. "
            "truncated and next_offset say when to ask for the rest. total_is_estimate is set when the count is capped."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "q": {"type": "string"},
                "folder_id": {"type": "integer"},
                "folder": {"type": "string"},
                "include_archived": {"type": "boolean"},
                "updated_since": {"type": "string"},
                "last_editor": {"type": "string"},
                "limit": {"type": "integer"},
                "offset": {"type": "integer"},
                "all": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "list_changed_pages",
        "description": (
            "List vault pages updated since a UTC date (YYYY-MM-DD or a timestamp). "
            "Each page includes id, title, folder, updated_at, and last_editor, the token name or user that last wrote it, plus url. "
            "last_editor limits the list to that writer. Pages do not store an owner bot, and this does not add one. "
            "Archived pages are omitted unless include_archived is true. "
            "Without all, at most 200 pages come back. all true sends all=1 and lifts that cap. "
            "offset skips that many pages. The reply lists id, title, folder, and updated_at, at most 2000 rows. "
            "truncated and next_offset say when to ask for the rest."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "since": {"type": "string"},
                "include_archived": {"type": "boolean"},
                "folder_id": {"type": "integer"},
                "folder": {"type": "string"},
                "last_editor": {"type": "string"},
                "limit": {"type": "integer"},
                "offset": {"type": "integer"},
                "all": {"type": "boolean"},
            },
            "required": ["since"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_page",
        "description": (
            "Read one vault page, including backlinks, former titles, and url. "
            "Pass page_id, title, or slug. A former title still resolves after a rename. "
            "heading returns that one markdown section (a duplicate heading is an error). "
            "tail_lines returns the last N lines, after heading when both are set. "
            "revisions, links, and backlinks default to true. Set one to false to omit it. The body is still included. "
            "include_body false returns version, updated_at, title, folder, url, last_editor, size, and section headings with no body. "
            "A read without heading, tail_lines, newest_sections, max_bytes, or full true is truncated at the Vault page_read_bytes setting, with a notice and next_offset. "
            "full true returns the whole body for the editor."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "slug": {"type": "string"},
                "heading": {"type": "string"},
                "tail_lines": {"type": "integer"},
                "revisions": {"type": "boolean"},
                "links": {"type": "boolean"},
                "backlinks": {"type": "boolean"},
                "include_body": {"type": "boolean"},
                "newest_sections": {"type": "integer"},
                "max_bytes": {"type": "integer"},
                "offset": {"type": "integer"},
                "full": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "get_page_meta",
        "description": (
            "Version, updated_at, size, section headings, title, folder path, url, and last_editor for one vault page. "
            "The body is not returned. Pass page_id, title, or slug. "
            "Pages do not store an owner bot. last_editor is the token or user that last wrote the page."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "slug": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "read_page",
        "description": (
            "Alias of get_page. Read one vault page by page_id, title, or slug, including former titles and url. "
            "heading, tail_lines, revisions, links, and backlinks match get_page."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "slug": {"type": "string"},
                "heading": {"type": "string"},
                "tail_lines": {"type": "integer"},
                "revisions": {"type": "boolean"},
                "links": {"type": "boolean"},
                "backlinks": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "page_version_diff",
        "description": "Read one vault revision against the current page. Returns additions, deletions, and escaped HTML using ins and del. Requires pages:read.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "version": {"type": "integer"},
            },
            "required": ["page_id", "version"],
            "additionalProperties": False,
        },
    },
    {
        "name": "write_page",
        "description": (
            "Create a vault page, or replace its title and body when page_id is set. This sends the whole body. "
            "For a log or changelog, use append_page so a concurrent line is not dropped. "
            "To prepend or edit one heading, use patch_page. "
            "Optional expected_updated_at or expected_version must match the page you read. "
            "A mismatch is a stale_write error with the current version and updated_at, and the page is not overwritten. "
            "Omit both to replace the page as before. Pages listed as append-only in Vault settings, page 91 by default, "
            "refuse write_page. append_page and patch_page still add lines. "
            "Body is Markdown; use [[wikilinks]]. folder_id or folder (a path like Travel/2026, or a unique folder name) places it. "
            "folder_id null, or folder \"root\", is the root. Omitting both leaves the folder unchanged on update. "
            "The result includes url and version. A page created at the root may include suggested_folder."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "body": {"type": "string"},
                "kind": {"type": "string"},
                "folder_id": {"type": ["integer", "null"]},
                "folder": {"type": "string"},
                "expected_updated_at": {"type": "string"},
                "expected_version": {"type": "integer"},
            },
            "required": ["title"],
            "additionalProperties": False,
        },
    },
    {
        "name": "append_page",
        "description": (
            "Add text to a vault page without replacing the rest of the body. "
            "Use this for logs and changelogs when several bots write the same page. "
            "The insert is locked on the server, so another append is not dropped, and a revision is saved like any other edit. "
            "under_heading inserts in that markdown section. A heading that appears more than once is an error and writes nothing. "
            "under_subheading inserts under that heading inside under_heading, including a ### subheading. "
            "Omit under_heading to add the text at the end of the page. "
            "position is end (default) or top (also prepend or start) for the text inside the section. "
            "create_heading true creates a missing under_heading. A YYYY-MM-DD heading is inserted newest-first after the page intro "
            "and existing headings are not moved. Any other new heading is added at the end of the page as a level-2 heading. "
            "create_heading also creates a missing under_subheading at the end of that section, one level deeper. "
            "dedupe true skips a line that is already present under that heading and reports skipped. "
            "A literal backslash followed by n outside a code span is rejected. Send a real newline. "
            "allow_escaped_newlines true keeps those two characters. Existing page text is not rewritten. "
            "return_body false returns id, version, updated_at, heading, url, and the snippet instead of the page body. "
            "return_body true still returns those fields, and truncates a large body with a notice. "
            "expected_version must match the page you read or the call returns stale_write and writes nothing. "
            "newest_first true inserts at the top of the section, after any intro lines under the heading. "
            "Identify the page with page_id. Requires pages:write. The result includes url and version."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "text": {"type": "string"},
                "under_heading": {"type": "string"},
                "under_subheading": {"type": "string"},
                "position": {"type": "string"},
                "create_heading": {"type": "boolean"},
                "dedupe": {"type": "boolean"},
                "return_body": {"type": "boolean"},
                "allow_escaped_newlines": {"type": "boolean"},
                "expected_version": {"type": "integer"},
                "newest_first": {"type": "boolean"},
            },
            "required": ["page_id", "text"],
            "additionalProperties": False,
        },
    },
    {
        "name": "changelog_add",
        "description": (
            "Add one line to the Vault Changelog (page 91) under today's date heading in the dashboard timezone. "
            "The line is \"- YYYY-MM-DD · <bot> · <folder> · <text>\". "
            "Today's heading is created newest-first after the intro when it is missing. Existing headings are not moved. "
            "The same line is not added twice. return_body defaults to false, so the full page is not echoed. "
            "Pass return_body true to include it. page_id overrides 91."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "bot": {"type": "string"},
                "folder": {"type": "string"},
                "text": {"type": "string"},
                "page_id": {"type": "integer"},
                "return_body": {"type": "boolean"},
            },
            "required": ["bot", "folder", "text"],
            "additionalProperties": False,
        },
    },
    {
        "name": "changelog_archive",
        "description": (
            "Move date sections on page 91 that are older than before (YYYY-MM-DD), or older than days, onto per-month archive pages. "
            "Each month becomes Vault Changelog YYYY-MM, nested under the changelog, and the changelog gains an Archives link. "
            "confirm defaults to false and only previews the headings plus a plan_token. "
            "Nothing is written unless confirm is true and plan_token is the one from that preview. "
            "A page whose version changed since the preview is skipped. Text is moved, never deleted. "
            "Duplicate or out-of-order headings move only when their own date is older than before. "
            "This tool does not run by itself. page_id overrides 91. Requires pages:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "before": {"type": "string"},
                "days": {"type": "integer"},
                "confirm": {"type": "boolean"},
                "plan_token": {"type": "string"},
                "page_id": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "patch_page",
        "description": (
            "Change a vault page without sending the whole body, and save a revision so history and diff still work. "
            "mode is append, prepend, replace_section, insert_section, prepend_section, or replace. "
            "prepend_section inserts at the top of the named heading, after any intro lines. "
            "replace_section replaces that one heading's body. "
            "heading is the markdown heading text for the section modes (a leading # is optional). "
            "position is end (default), start, top, or prepend, and applies to insert_section. "
            "mode replace changes the body only, under the same row lock as append_page, so a concurrent edit is not lost. "
            "find is required. replace may be an empty string to delete the match. regex defaults to false (literal). "
            "occurrence is all (default), first, or a 1-based index. expect_count fails with no write when the match count differs. "
            "heading limits replace to one markdown section. expected_version on every mode must match the page you read or the call returns stale_write and writes nothing. "
            "Zero matches is an error and writes nothing. The result includes the match count, version, and a short snippet per change. "
            "A literal backslash followed by n in text or replace, outside a code span, is rejected. Send a real newline. "
            "allow_escaped_newlines true keeps those two characters. Existing page text is not scanned for this. "
            "When the intro has an Updated date line before the first heading, a section patch sets that date to today. "
            "An unscoped replace does not change that line. return_body false omits the page body and returns id, version, url, and the snippet. "
            "A save can include lint for a date or number containing \" ind\", or a wikilink whose id is null. Lint does not rewrite the page. "
            "To add a table row, find the anchor row and replace it with that row, a real newline, and the new row. "
            "Identify the page with page_id, title, or slug. For a log or changelog line, use append_page instead. The result includes url."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "slug": {"type": "string"},
                "mode": {"type": "string"},
                "text": {"type": "string"},
                "heading": {"type": "string"},
                "position": {"type": "string"},
                "find": {"type": "string"},
                "replace": {"type": "string"},
                "regex": {"type": "boolean"},
                "occurrence": {"type": ["string", "integer"]},
                "expect_count": {"type": "integer"},
                "expected_version": {"type": "integer"},
                "return_body": {"type": "boolean"},
                "allow_escaped_newlines": {"type": "boolean"},
            },
            "required": ["mode"],
            "additionalProperties": False,
        },
    },
    {
        "name": "search_tools",
        "description": "Find MCP tools by name or description. Returns a short ranked list of names and one-line descriptions.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "query": {"type": "string"},
                "limit": {"type": "integer"},
            },
            "required": ["query"],
            "additionalProperties": False,
        },
    },
    {
        "name": "pages_changed_since",
        "description": (
            "Vault pages updated since a UTC timestamp or YYYY-MM-DD. "
            "Each row is id, title, folder, updated_at, and last_editor. "
            "all true sends all=1 so the default page cap does not hide older matches. "
            "limit and offset walk the list. The reply lists id, title, folder, and updated_at, at most 2000 rows. "
            "truncated and next_offset say when to ask for the rest."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "timestamp": {"type": "string"},
                "since": {"type": "string"},
                "include_archived": {"type": "boolean"},
                "folder_id": {"type": "integer"},
                "folder": {"type": "string"},
                "last_editor": {"type": "string"},
                "limit": {"type": "integer"},
                "offset": {"type": "integer"},
                "all": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "get_section",
        "description": "Read one markdown heading from a vault page. Returns the section, version, and updated_at.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "slug": {"type": "string"},
                "heading": {"type": "string"},
            },
            "required": ["heading"],
            "additionalProperties": False,
        },
    },
    {
        "name": "broken_links",
        "description": "List unresolved [[wikilinks]] per vault page. A single prefix match such as Coder - Director to Coder - Director — Log is resolved, not broken.",
        "inputSchema": {
            "type": "object",
            "properties": {"page_id": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "append_pages",
        "description": "Append to several vault pages in one call. Each item is an append_page body. At most 20.",
        "inputSchema": {
            "type": "object",
            "properties": {"items": {"type": "array"}},
            "required": ["items"],
            "additionalProperties": False,
        },
    },
    {
        "name": "log_and_changelog",
        "description": "Append a line to a vault page and the matching changelog line on page 91 in one call.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "text": {"type": "string"},
                "under_heading": {"type": "string"},
                "bot": {"type": "string"},
                "folder": {"type": "string"},
                "changelog": {"type": "string"},
                "dedupe": {"type": "boolean"},
                "expected_version": {"type": "integer"},
            },
            "required": ["page_id", "text", "bot", "folder"],
            "additionalProperties": False,
        },
    },
    {
        "name": "move_section",
        "description": "Move one markdown section on a vault page. before_heading places it before that heading. Omit before_heading to move it to the end. expected_version refuses a stale write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "slug": {"type": "string"},
                "heading": {"type": "string"},
                "before_heading": {"type": "string"},
                "expected_version": {"type": "integer"},
                "return_body": {"type": "boolean"},
            },
            "required": ["heading"],
            "additionalProperties": False,
        },
    },
    {
        "name": "reorder_sections",
        "description": "Reorder level-2 sections on a vault page. reverse true, or omitting order, reverses H2 order. expected_version refuses a stale write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "slug": {"type": "string"},
                "order": {"type": "array", "items": {"type": "string"}},
                "reverse": {"type": "boolean"},
                "expected_version": {"type": "integer"},
                "return_body": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "vault_find_replace",
        "description": (
            "Find and replace across one vault page, one folder, or every non-archived page. "
            "The body is searched. Titles are not. Archived pages and another user's pages are left alone. "
            "scope is page (page_id required), folder (folder_id required, include_subfolders defaults to false), or vault. "
            "find is required. replace may be an empty string. regex defaults to false. occurrence is all, first, or a 1-based index. "
            "heading limits matches to one markdown section. expect_count fails the call when a matching page has a different count. "
            "dry_run defaults to true and returns per-page match counts, snippets, and a plan_token (a signature over the scope, the find and replace, and each matched page version). "
            "Applying a folder or vault scope needs dry_run false, confirm true, and that plan_token. A page whose version changed since the preview is skipped and reported, not overwritten. "
            "More than 50 pages or 500 matches is refused. "
            "Page scope uses pages:write, the same as patch_page mode replace. Folder scope needs pages:write. Vault scope needs pages:bulk, which read, write, *, and pages:write do not grant. "
            "An apply writes one audit row with the scope, counts, and page ids, and no page text. "
            "To add a table row, find the anchor row and replace it with that row plus the new row."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "scope": {"type": "string"},
                "page_id": {"type": "integer"},
                "folder_id": {"type": "integer"},
                "include_subfolders": {"type": "boolean"},
                "find": {"type": "string"},
                "replace": {"type": "string"},
                "regex": {"type": "boolean"},
                "occurrence": {"type": ["string", "integer"]},
                "expect_count": {"type": "integer"},
                "heading": {"type": "string"},
                "dry_run": {"type": "boolean"},
                "confirm": {"type": "boolean"},
                "plan_token": {"type": "string"},
                "expected_version": {"type": "integer"},
            },
            "required": ["scope", "find", "replace"],
            "additionalProperties": False,
        },
    },
    {
        "name": "archive_page",
        "description": (
            "Soft-archive a vault page. It leaves search unless include_archived is set, and it is not deleted. "
            "Moving a page into the 99 Archive folder is move_page, not this tool. "
            "Identify the page with page_id, title, or slug."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "slug": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "unarchive_page",
        "description": "Restore a soft-archived vault page to search. Identify it with page_id, title, or slug. The page is not deleted by archive_page.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "title": {"type": "string"},
                "slug": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "list_folders",
        "description": "Vault folders as a tree. Pages without a folder are at the root.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "list_folder_contents",
        "description": (
            "Return one vault folder plus the pages and subfolders directly inside it. "
            "An empty folder still returns the folder, with empty pages and folders lists. "
            "folder_id or folder (a path, or a unique folder name) selects it. Omit both for the root. "
            "folder_id 0 is the root."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "folder_id": {"type": ["integer", "null"]},
                "folder": {"type": "string"},
                "include_archived": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "create_folder",
        "description": "Create a vault folder. parent_id nests it. Omit parent_id for the root.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "parent_id": {"type": ["integer", "null"]},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "rename_folder",
        "description": "Rename a vault folder.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "folder_id": {"type": "integer"},
                "name": {"type": "string"},
            },
            "required": ["folder_id", "name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "move_folder",
        "description": "Move a vault folder. parent_id null places it at the root.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "folder_id": {"type": "integer"},
                "parent_id": {"type": ["integer", "null"]},
            },
            "required": ["folder_id", "parent_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "delete_folder",
        "description": "Delete a vault folder. It must be empty unless move_contents is true, which moves pages and child folders to the parent.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "folder_id": {"type": "integer"},
                "move_contents": {"type": "boolean"},
            },
            "required": ["folder_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "move_page",
        "description": "Move a vault page into a folder. folder_id null, or folder \"root\", places it at the root. folder is a path like Travel/2026.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "folder_id": {"type": ["integer", "null"]},
                "folder": {"type": "string"},
            },
            "required": ["page_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_backlinks",
        "description": "Pages that link to this vault page with [[wikilinks]]. Requires pages:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"page_id": {"type": "integer"}},
            "required": ["page_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_child_pages",
        "description": "Subpages nested under a vault page. Requires pages:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"page_id": {"type": "integer"}},
            "required": ["page_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "set_page_parent",
        "description": "Nest a vault page under a parent page. parent_id null lifts it to the top level. Refuses a cycle and a nest deeper than 8. Requires pages:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "page_id": {"type": "integer"},
                "parent_id": {"type": ["integer", "null"]},
            },
            "required": ["page_id", "parent_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "favorite_page",
        "description": "Mark a vault page as a favorite. Requires pages:write.",
        "inputSchema": {
            "type": "object",
            "properties": {"page_id": {"type": "integer"}},
            "required": ["page_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "unfavorite_page",
        "description": "Remove a vault page from favorites. Requires pages:write.",
        "inputSchema": {
            "type": "object",
            "properties": {"page_id": {"type": "integer"}},
            "required": ["page_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "recent_pages",
        "description": "Vault pages opened most recently. When none have been opened, returns recently updated pages. Requires pages:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"limit": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "upload_page_image",
        "description": "Store a private vault image and return Markdown for it. content_base64 is a JPEG, PNG, GIF, or WebP, at most 8 MB. SVG is refused. The image is not shared. Requires pages:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "filename": {"type": "string"},
                "content_base64": {"type": "string"},
                "alt": {"type": "string"},
            },
            "required": ["filename", "content_base64"],
            "additionalProperties": False,
        },
    },
    {
        "name": "resolve_wikilink",
        "description": "Resolve a [[Page title]] link to a page id. Accepts [[Title]], [[Title#heading]], and [[Title|label]]. page_id is null when no page has that title. Requires pages:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"link": {"type": "string"}},
            "required": ["link"],
            "additionalProperties": False,
        },
    },
    {
        "name": "money_summary",
        "description": "Spending and net worth for a date range. Dates are YYYY-MM-DD.",
        "inputSchema": {
            "type": "object",
            "properties": {"from": {"type": "string"}, "to": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "get_money_summary",
        "description": (
            "One money read: net worth from account balances (credit balances subtract), cash, debts, "
            "credit utilization, upcoming scheduled or pending payments, expected inflows, benefit pots, "
            "and the Sunday–Saturday food week. stale, last_balance_at, and stale_accounts say whether balances are fresh. "
            "safe_to_spend is balance minus bills before payday minus the floor, with that breakdown. "
            "Accounts, debts, pots, and cards include last_synced_at and stale. "
            "range true, or from and to, returns spending and net worth for that date range. "
            "Requires money:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "from": {"type": "string"},
                "to": {"type": "string"},
                "range": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "refresh_accounts",
        "description": (
            "Refresh one account or every account. A linked Plaid account calls /accounts/balance/get, "
            "then imports new transactions and liability fields. Returns last_synced_at and stale. "
            "When no live sync is connected, the result says so and does not change the stored timestamps. "
            "Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"account_id": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "list_plaid_items",
        "description": (
            "Linked banks: institution, status, last sync, sync error, and which dashboard account each Plaid account maps to. "
            "The access token is not included. Requires money:read."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "get_sync_status",
        "description": (
            "Whether Plaid is configured, each linked item, account freshness, and sync errors. "
            "Does not return the client secret or the access token. Requires money:read."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "set_debt_components",
        "description": (
            "Store principal, unapplied funds, late charges, fees, and interest on a debt. "
            "Unapplied funds reduce the component sum. The debt balance is not changed. "
            "A sum that disagrees with the balance is flagged on read. Null clears one component. "
            "Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "debt_id": {"type": "integer"},
                "principal": {"type": ["number", "null"]},
                "unapplied_funds": {"type": ["number", "null"]},
                "late_charges": {"type": ["number", "null"]},
                "fees": {"type": ["number", "null"]},
                "interest": {"type": ["number", "null"]},
            },
            "required": ["debt_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_debt_components",
        "description": "One debt, including component amounts, the component sum, and whether that sum matches the balance. Requires money:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"debt_id": {"type": "integer"}},
            "required": ["debt_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "add_payment",
        "description": (
            "Record a bill or debt payment as scheduled, pending, posted, or failed. "
            "Pass bill_id, debt_id, or both. Does not pay the bill, change the debt balance, or create a transaction. "
            "Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "bill_id": {"type": ["integer", "null"]},
                "debt_id": {"type": ["integer", "null"]},
                "amount": {"type": "number"},
                "status": {"type": "string", "enum": ["scheduled", "pending", "posted", "failed"]},
                "due_on": {"type": ["string", "null"]},
                "note": {"type": ["string", "null"]},
                "transaction_id": {"type": ["integer", "null"]},
            },
            "required": ["amount"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_payment",
        "description": "Update a payment's amount, status, due date, bill, debt, or linked transaction. Does not move money. Requires money:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "payment_id": {"type": "integer"},
                "bill_id": {"type": ["integer", "null"]},
                "debt_id": {"type": ["integer", "null"]},
                "amount": {"type": "number"},
                "status": {"type": "string", "enum": ["scheduled", "pending", "posted", "failed"]},
                "due_on": {"type": ["string", "null"]},
                "note": {"type": ["string", "null"]},
                "transaction_id": {"type": ["integer", "null"]},
            },
            "required": ["payment_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_payments",
        "description": "Bill and debt payments. status is scheduled, pending, posted, or failed. Does not move money. Requires money:read.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "status": {"type": "string"},
                "bill_id": {"type": "integer"},
                "debt_id": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "add_expected_inflow",
        "description": (
            "Add an expected inflow: reimbursement, paycheck, refund, or other. "
            "expected_on is YYYY-MM-DD. status defaults to expected. Does not create a transaction. Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "kind": {"type": "string", "enum": ["reimbursement", "paycheck", "refund", "other"]},
                "source": {"type": "string"},
                "amount": {"type": "number"},
                "expected_on": {"type": "string"},
                "status": {"type": "string", "enum": ["expected", "received", "cancelled"]},
                "note": {"type": ["string", "null"]},
                "transaction_id": {"type": ["integer", "null"]},
            },
            "required": ["source", "amount", "expected_on"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_expected_inflow",
        "description": "Update an expected inflow. Does not change a linked transaction. Requires money:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "inflow_id": {"type": "integer"},
                "kind": {"type": "string"},
                "source": {"type": "string"},
                "amount": {"type": "number"},
                "expected_on": {"type": "string"},
                "status": {"type": "string", "enum": ["expected", "received", "cancelled"]},
                "note": {"type": ["string", "null"]},
                "transaction_id": {"type": ["integer", "null"]},
                "received_on": {"type": ["string", "null"]},
            },
            "required": ["inflow_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_expected_inflows",
        "description": "Expected inflows. status filters to expected, received, or cancelled. Requires money:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"status": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "mark_inflow_received",
        "description": (
            "Mark an expected inflow received. transaction_id may link a transaction that belongs to this user. "
            "The transaction amount, payee, and category are not changed. Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "inflow_id": {"type": "integer"},
                "transaction_id": {"type": ["integer", "null"]},
                "received_on": {"type": "string"},
            },
            "required": ["inflow_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_credit_utilization",
        "description": (
            "Per-card and overall balance, limit, and utilization percent. "
            "A card with no limit is listed with limit_missing and left out of the overall percent. "
            "Each card includes last_synced_at and stale. Requires money:read."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "list_benefit_pots",
        "description": "FSA and HSA pots: balance, plan year, deadline, use-it-or-lose-it amount, last_synced_at, and stale. Requires money:read.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "save_benefit_pot",
        "description": (
            "Add or update an FSA or HSA pot. kind is fsa or hsa. pot_id updates that pot. "
            "Does not import a balance from a plan administrator. Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "pot_id": {"type": "integer"},
                "kind": {"type": "string", "enum": ["fsa", "hsa"]},
                "name": {"type": "string"},
                "balance": {"type": "number"},
                "plan_year": {"type": "integer"},
                "deadline": {"type": ["string", "null"]},
                "use_it_or_lose_it": {"type": ["number", "null"]},
                "archived": {"type": "boolean"},
            },
            "required": ["kind", "name", "plan_year"],
            "additionalProperties": False,
        },
    },
    {
        "name": "set_transaction_category",
        "description": (
            "Set the category shown for one transaction. The imported category is kept. "
            "sticky true also saves a merchant rule applied to later imports of that payee. "
            "Existing transactions are not recategorized. Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "transaction_id": {"type": "integer"},
                "category": {"type": "string"},
                "sticky": {"type": "boolean"},
            },
            "required": ["transaction_id", "category"],
            "additionalProperties": False,
        },
    },
    {
        "name": "revert_transaction_category",
        "description": (
            "Remove the category override so the imported category shows again. "
            "drop_rule also removes the merchant rule for that payee. Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "transaction_id": {"type": "integer"},
                "drop_rule": {"type": "boolean"},
            },
            "required": ["transaction_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "set_eaten_on",
        "description": "Set or clear the eaten_on date on a transaction. Null clears it. Amount and category stay as stored. Requires money:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "transaction_id": {"type": "integer"},
                "eaten_on": {"type": ["string", "null"]},
            },
            "required": ["transaction_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_food_week_totals",
        "description": (
            "Groceries, eating out, and other food for a Sunday–Saturday week. week_start may be any day in that week. "
            "Food and Plaid's Food And Drink count in the total. eaten_on is used when set, otherwise the posted date. "
            "A pending row that was replaced by its posted charge is left out. "
            "Targets default to 150 groceries and 125 eating out. "
            "Includes the previous week and a two-week average. Requires money:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"week_start": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "get_money_options",
        "description": "Stale-balance threshold in hours and the weekly grocery and eating-out targets. Requires money:read.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "save_money_options",
        "description": (
            "Set stale_hours (default 24), groceries_weekly (default 150), eating_out_weekly (default 125), "
            "floor_amount, and floor_account_id. Until the floor is saved, it is 250 on a Citi checking account when one matches. "
            "These are per-user settings, not environment variables. Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "stale_hours": {"type": "integer"},
                "groceries_weekly": {"type": "number"},
                "eating_out_weekly": {"type": "number"},
                "floor_amount": {"type": ["number", "null"]},
                "floor_account_id": {"type": ["integer", "null"]},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "list_accounts",
        "description": "Money accounts and balances. Each account includes last_synced_at and stale.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "save_account",
        "description": (
            "Create a money account, or update it when account_id is set. "
            "kind is checking, savings, credit, cash, investment, or other. "
            "credit_limit is the card limit. available_credit is stored when sent; "
            "otherwise reads return credit_limit minus balance. last4 is four digits."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "account_id": {"type": "integer"},
                "name": {"type": "string"},
                "kind": {"type": "string"},
                "balance": {"type": "number"},
                "credit_limit": {"type": "number"},
                "available_credit": {"type": "number"},
                "last4": {"type": "string"},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "archive_account",
        "description": "Archive a money account. Transactions stay.",
        "inputSchema": {
            "type": "object",
            "properties": {"account_id": {"type": "integer"}},
            "required": ["account_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "add_transactions",
        "description": (
            "Upsert transactions. Same date, amount to the cent, account, and description update one row. "
            "Pass transactions for a batch, or account_id and amount for one row. "
            "A single row accepts date, payee, category, note, dedupe_key, and eaten_on. "
            "Do not send full account numbers."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "transactions": {"type": "array"},
                "account_id": {"type": "integer"},
                "amount": {"type": "number"},
                "date": {"type": "string"},
                "payee": {"type": "string"},
                "category": {"type": "string"},
                "note": {"type": "string"},
                "dedupe_key": {"type": "string"},
                "eaten_on": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "list_transactions",
        "description": (
            "Transactions in a date range. Amount is signed: negative is money spent. "
            "Optional category and account name filters. Replaced and dropped pending rows are omitted "
            "unless include_replaced is true. Requires money:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "from": {"type": "string"},
                "to": {"type": "string"},
                "category": {"type": "string"},
                "account": {"type": "string"},
                "limit": {"type": "integer"},
                "include_replaced": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "add_transaction",
        "description": (
            "Add a transaction on an account. Amount is signed: negative is money spent. "
            "Pass dedupe_key so a retry updates the same row. eaten_on is optional and is the day the food was eaten."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "account_id": {"type": "integer"},
                "amount": {"type": "number"},
                "date": {"type": "string"},
                "payee": {"type": "string"},
                "category": {"type": "string"},
                "note": {"type": "string"},
                "dedupe_key": {"type": "string"},
                "eaten_on": {"type": "string"},
            },
            "required": ["account_id", "amount"],
            "additionalProperties": False,
        },
    },
    {
        "name": "replace_pending_transaction",
        "description": (
            "Link a pending transaction to the posted charge that replaced it. "
            "The bank link is used when the posted row names that pending id. Otherwise the rows must be the same account, "
            "a close amount, and a close date, and they must not look like two purchases. "
            "The pending row stays and is left out of totals and lists. Does not delete a transaction or move money. "
            "Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "pending_id": {"type": "integer"},
                "posted_id": {"type": "integer"},
            },
            "required": ["pending_id", "posted_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "restore_pending_transaction",
        "description": (
            "Undo a pending replacement. The pending row counts again. The posted row stays. "
            "Does not delete a transaction or move money. Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"pending_id": {"type": "integer"}},
            "required": ["pending_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "import_money",
        "description": "Import a Monarch-style money CSV. Columns are Date, Amount, Merchant, Category, Account.",
        "inputSchema": {
            "type": "object",
            "properties": {"csv": {"type": "string"}},
            "required": ["csv"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_budget",
        "description": "Planned budget lines and amount spent for one month.",
        "inputSchema": {
            "type": "object",
            "properties": {"year": {"type": "integer"}, "month": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "set_budget_line",
        "description": "Set the planned amount for one category in one month. due_day is optional, 1-31.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "year": {"type": "integer"},
                "month": {"type": "integer"},
                "category": {"type": "string"},
                "amount": {"type": "number"},
                "due_day": {"type": "integer"},
            },
            "required": ["year", "month", "category", "amount"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_debts",
        "description": (
            "Debts in snowball order: balance, APR, minimum, target date, and an estimated payoff date. "
            "Each debt includes last_synced_at, stale, and component amounts when they are set. "
            "components_mismatch is true when those amounts do not add up to the balance."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "create_debt",
        "description": (
            "Create a debt. last4 is four digits or a mask like ****1234. "
            "A last4 that matches exactly one credit account links them. "
            "account_id links a specific account. Do not send a full account number."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "last4": {"type": "string"},
                "balance": {"type": "number"},
                "credit_limit": {"type": "number"},
                "apr_percent": {"type": "number"},
                "minimum_payment": {"type": "number"},
                "due_day": {"type": "integer"},
                "payoff_order": {"type": "integer"},
                "notes": {"type": "string"},
                "account_id": {"type": "integer"},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_debt",
        "description": (
            "Update a debt. Any of name, last4, balance, credit_limit, apr or apr_percent, "
            "minimum or minimum_payment, due_day, payoff_order, notes, and account_id. "
            "account_id null unlinks the debt."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "debt_id": {"type": "integer"},
                "name": {"type": "string"},
                "last4": {"type": "string"},
                "balance": {"type": "number"},
                "credit_limit": {"type": "number"},
                "apr": {"type": "number"},
                "apr_percent": {"type": "number"},
                "minimum": {"type": "number"},
                "minimum_payment": {"type": "number"},
                "due_day": {"type": "integer"},
                "payoff_order": {"type": "integer"},
                "notes": {"type": "string"},
                "account_id": {"type": "integer"},
            },
            "required": ["debt_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "archive_debt",
        "description": "Archive a debt. It leaves the snowball list. The row stays.",
        "inputSchema": {
            "type": "object",
            "properties": {"debt_id": {"type": "integer"}},
            "required": ["debt_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "delete_debt",
        "description": "Delete a debt only when nothing else points at it. Otherwise archive it.",
        "inputSchema": {
            "type": "object",
            "properties": {"debt_id": {"type": "integer"}},
            "required": ["debt_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_sinking_funds",
        "description": "Sinking funds with target, balance, due date, and percent saved.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "create_sinking_fund",
        "description": "Create a sinking fund. balance defaults to 0. due_on is YYYY-MM-DD. A name that belongs to an archived fund brings that fund back with these amounts and answers restored true.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "target_amount": {"type": "number"},
                "balance": {"type": "number"},
                "due_on": {"type": "string"},
                "notes": {"type": "string"},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_sinking_fund",
        "description": "Update a sinking fund's target, balance, due date, or notes.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "sinking_fund_id": {"type": "integer"},
                "target": {"type": "number"},
                "balance": {"type": "number"},
                "due_on": {"type": "string"},
                "notes": {"type": "string"},
            },
            "required": ["sinking_fund_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "archive_sinking_fund",
        "description": "Archive a sinking fund. It leaves the active list. The row stays.",
        "inputSchema": {
            "type": "object",
            "properties": {"sinking_fund_id": {"type": "integer"}},
            "required": ["sinking_fund_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_bills",
        "description": (
            "Recurring bills for this cycle: amount, due date, pay-from account, autopay, status, and risk flags. "
            "A bill linked to a debt is the payment event. The snowball balance stays on the debt. "
            "Does not pay anything."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "get_bill",
        "description": "One bill, including recent paid or skipped cycles. Does not pay anything.",
        "inputSchema": {
            "type": "object",
            "properties": {"bill_id": {"type": "integer"}},
            "required": ["bill_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "create_bill",
        "description": (
            "Create a recurring bill. cadence is monthly, biweekly, or yearly. "
            "Monthly needs due_day. Yearly needs due_month and due_day. Biweekly needs anchor_on (YYYY-MM-DD). "
            "pay_from_account_id is an existing account. debt_id links a snowball debt without copying its balance. "
            "statement_min is the card minimum when amount is unknown. Does not pay the bill or move money."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "amount": {"type": "number"},
                "estimated": {"type": "boolean"},
                "cadence": {"type": "string", "enum": ["monthly", "biweekly", "yearly"]},
                "due_day": {"type": "integer"},
                "due_month": {"type": "integer"},
                "anchor_on": {"type": "string"},
                "pay_from_account_id": {"type": ["integer", "null"]},
                "pay_from_label": {"type": ["string", "null"]},
                "autopay": {"type": "boolean"},
                "debt_id": {"type": ["integer", "null"]},
                "category_id": {"type": ["integer", "null"]},
                "statement_min": {"type": ["number", "null"]},
                "default_notice": {"type": "boolean"},
                "cancelled_charging": {"type": "boolean"},
                "notes": {"type": ["string", "null"]},
            },
            "required": ["name", "amount", "cadence"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_bill",
        "description": (
            "Update a bill definition. Null clears pay_from_account_id, debt_id, category_id, or statement_min. "
            "Does not pay the bill or move money."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "bill_id": {"type": "integer"},
                "name": {"type": "string"},
                "amount": {"type": "number"},
                "estimated": {"type": "boolean"},
                "cadence": {"type": "string", "enum": ["monthly", "biweekly", "yearly"]},
                "due_day": {"type": ["integer", "null"]},
                "due_month": {"type": ["integer", "null"]},
                "anchor_on": {"type": ["string", "null"]},
                "pay_from_account_id": {"type": ["integer", "null"]},
                "pay_from_label": {"type": ["string", "null"]},
                "autopay": {"type": "boolean"},
                "debt_id": {"type": ["integer", "null"]},
                "category_id": {"type": ["integer", "null"]},
                "statement_min": {"type": ["number", "null"]},
                "default_notice": {"type": "boolean"},
                "cancelled_charging": {"type": "boolean"},
                "notes": {"type": ["string", "null"]},
            },
            "required": ["bill_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "archive_bill",
        "description": "Archive a bill. It leaves the active list. The row stays. Does not move money.",
        "inputSchema": {
            "type": "object",
            "properties": {"bill_id": {"type": "integer"}},
            "required": ["bill_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "mark_bill_paid",
        "description": (
            "Record a bill cycle as paid or skipped. status defaults to paid. "
            "paid false clears that cycle's confirmation. cycle_due_on and paid_on are YYYY-MM-DD. "
            "transaction_id optionally names the matching transaction and does not change it. "
            "The bill read includes paid, paid_on, and transaction_id. "
            "This does not create a transaction, pay the bill, or move money. Requires money:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "bill_id": {"type": "integer"},
                "status": {"type": "string", "enum": ["paid", "skipped"]},
                "paid": {"type": "boolean"},
                "cycle_due_on": {"type": "string"},
                "paid_on": {"type": "string"},
                "amount": {"type": "number"},
                "note": {"type": "string"},
                "transaction_id": {"type": ["integer", "null"]},
            },
            "required": ["bill_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_envelopes",
        "description": (
            "Envelopes: name, job type, target, funded amount, and progress. "
            "A linked account balance is the funded amount. Otherwise the manual amount is used. "
            "Does not move money. Weekly food is not an envelope."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "get_envelope",
        "description": "One envelope. Linked account balance wins over the manual funded amount. Does not move money.",
        "inputSchema": {
            "type": "object",
            "properties": {"envelope_id": {"type": "integer"}},
            "required": ["envelope_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "create_envelope",
        "description": (
            "Create an envelope. job_type is sinking, buffer, gifts, trip, escrow, deep_clean, or other. "
            "account_id links one real account, such as an X Money bucket. "
            "funded_amount is the manual amount used when no account is linked. Does not transfer money."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "job_type": {"type": "string", "enum": ["sinking", "buffer", "gifts", "trip", "escrow", "deep_clean", "other"]},
                "target_amount": {"type": "number"},
                "funded_amount": {"type": "number"},
                "target_on": {"type": ["string", "null"]},
                "account_id": {"type": ["integer", "null"]},
                "notes": {"type": ["string", "null"]},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_envelope",
        "description": (
            "Update an envelope definition. account_id null unlinks the account. "
            "Does not transfer money. A linked balance still wins on read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "envelope_id": {"type": "integer"},
                "name": {"type": "string"},
                "job_type": {"type": "string"},
                "target_amount": {"type": "number"},
                "funded_amount": {"type": "number"},
                "target_on": {"type": ["string", "null"]},
                "account_id": {"type": ["integer", "null"]},
                "notes": {"type": ["string", "null"]},
            },
            "required": ["envelope_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_envelope_funded",
        "description": (
            "Set the manual funded amount on an envelope. Does not transfer money and does not change the account balance. "
            "When an account is linked, reads still show that balance."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "envelope_id": {"type": "integer"},
                "funded_amount": {"type": "number"},
            },
            "required": ["envelope_id", "funded_amount"],
            "additionalProperties": False,
        },
    },
    {
        "name": "archive_envelope",
        "description": "Archive an envelope. It leaves the active list. The row stays. Does not move money.",
        "inputSchema": {
            "type": "object",
            "properties": {"envelope_id": {"type": "integer"}},
            "required": ["envelope_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_payday_pressure",
        "description": (
            "Bills and autopays between today and the next payday, unlinked debt minimums, and unassigned leftover. "
            "Unassigned is paycheck minus those pulls, those minimums, and the living float. "
            "Weekly food is reported beside this and is not subtracted. Does not move money."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "save_payday",
        "description": (
            "Save payday settings: cadence (weekly, biweekly, monthly), anchor_on, next_on, paycheck_amount, and living_float. "
            "Living float is a reserve on this check, not a food envelope. Does not move money."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "cadence": {"type": "string", "enum": ["weekly", "biweekly", "monthly"]},
                "anchor_on": {"type": ["string", "null"]},
                "next_on": {"type": ["string", "null"]},
                "paycheck_amount": {"type": ["number", "null"]},
                "living_float": {"type": ["number", "null"]},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "propose_envelope_assignment",
        "description": (
            "Propose assigning an amount from unassigned leftover to an envelope on a payday. "
            "Returns a proposal object only. Does not transfer, update funded, or change a balance."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "envelope_id": {"type": "integer"},
                "amount": {"type": "number"},
                "payday_on": {"type": "string"},
            },
            "required": ["envelope_id", "amount"],
            "additionalProperties": False,
        },
    },
    {
        "name": "set_category_cap",
        "description": (
            "Set a weekly and/or monthly spending cap for a category, starting on effective_from (YYYY-MM-DD). "
            "Earlier weeks keep the older cap. A weekly-only change does not clear the monthly cap. "
            "The weekly caps for Groceries and Eating out are the Money options and start now."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "category": {"type": "string"},
                "weekly_cap": {"type": "number"},
                "monthly_cap": {"type": "number"},
                "effective_from": {"type": "string"},
            },
            "required": ["category", "effective_from"],
            "additionalProperties": False,
        },
    },
    {
        "name": "add_net_worth_snapshot",
        "description": "Record one day's net worth. breakdown is an optional map of label to signed amount.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "date": {"type": "string"},
                "net_worth": {"type": "number"},
                "breakdown": {"type": "object"},
            },
            "required": ["date"],
            "additionalProperties": False,
        },
    },
    {
        "name": "add_credit_score",
        "description": "Record a credit score for a date, with optional utilization percent.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "date": {"type": "string"},
                "score": {"type": "integer"},
                "utilization": {"type": "number"},
            },
            "required": ["date", "score"],
            "additionalProperties": False,
        },
    },
    {
        "name": "weekly_review",
        "description": (
            "This week's money review. write_page defaults to false and returns the review without writing a vault page. "
            "Pass write_page true to save it as a review page."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"write_page": {"type": "boolean"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "get_audit_log",
        "description": (
            "Audit trail. Filters: since, until, actor (ai, user, system, integration; source is the same filter), "
            "tool, entity (debt, account, transaction, budget, sinking_fund, bill, envelope, payday, todo, todo_category), entity_id, limit. "
            "A money-only token sees money entities. A todos-only token sees todos. audit:read sees every entity. "
            "Rows do not include notes, titles, payees, or full account numbers."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "since": {"type": "string"},
                "until": {"type": "string"},
                "actor": {"type": "string"},
                "source": {"type": "string"},
                "tool": {"type": "string"},
                "entity": {"type": "string"},
                "entity_id": {"type": "integer"},
                "limit": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "get_dashboard_summary",
        "description": "Net worth, Baby Step, debts, food this week versus the cap, this month's budget, sinking funds, bills due in 10 days, retirement rate versus 15%, and credit score.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "list_todos",
        "description": (
            "Todos on lists you own. category is the list name. "
            "category all, or leaving category out, is every list. "
            "status is open, done, or all. "
            "due_before and due_after are inclusive YYYY-MM-DD. priority is 1-5. "
            "project and tag narrow the same list. overdue is due before today and not done. "
            "completed_within_days lists tasks completed in that many days, 1 to 365. "
            "Filters combine. Archived tasks stay out."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "category": {"type": "string"},
                "status": {"type": "string", "enum": ["open", "done", "all"]},
                "due_before": {"type": "string"},
                "due_after": {"type": "string"},
                "priority": {"type": "integer"},
                "project": {"type": "string"},
                "tag": {"type": "string"},
                "overdue": {"type": "boolean"},
                "completed_within_days": {"type": "integer"},
                "limit": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "create_todo",
        "description": (
            "Add a todo to a list. category is the list name (Work, Personal, Home, or one you created). "
            "An unknown category is an error. due_date is YYYY-MM-DD. priority is 1-5, 1 highest. "
            "project is a short name. tags is a list of short labels."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "title": {"type": "string"},
                "category": {"type": "string"},
                "due_date": {"type": "string"},
                "notes": {"type": "string"},
                "priority": {"type": "integer"},
                "project": {"type": "string"},
                "tags": {"type": "array", "items": {"type": "string"}},
            },
            "required": ["title"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_todo",
        "description": "Update a todo's title, category (moves it to that list), due_date, notes, priority, project, or tags.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "todo_id": {"type": "integer"},
                "title": {"type": "string"},
                "category": {"type": "string"},
                "due_date": {"type": "string"},
                "notes": {"type": "string"},
                "priority": {"type": "integer"},
                "project": {"type": "string"},
                "tags": {"type": "array", "items": {"type": "string"}},
            },
            "required": ["todo_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "complete_todo",
        "description": "Mark a todo done. reopen true puts it back to open.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "todo_id": {"type": "integer"},
                "reopen": {"type": "boolean"},
            },
            "required": ["todo_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_todo_categories",
        "description": "Todo lists you own. The dashboard calls these categories.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "create_todo_category",
        "description": "Create a todo list. New tasks use that name as category.",
        "inputSchema": {
            "type": "object",
            "properties": {"name": {"type": "string"}},
        "required": ["name"],
        "additionalProperties": False,
        },
    },
    {
        "name": "list_shopping_lists",
        "description": "Shopping lists for this user, such as Groceries, Costco, or Hardware. The first call creates Groceries when none exist. open_count omits items whose order_wave is deferred.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "create_shopping_list",
        "description": "Create a shopping list. The same name returns the existing list.",
        "inputSchema": {
            "type": "object",
            "properties": {"name": {"type": "string"}},
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_shopping_items",
        "description": (
            "Items on a shopping list. Bought items older than clear_hours are removed. clear_hours 0 keeps them. "
            "Each item includes source, dedupe_key, needed_by, and order_wave. "
            "The default list omits order_wave deferred so those items stay out of the next cart. "
            "Pass include_deferred true to see them. order_wave filters to one label, including deferred. "
            "needed_by is that date. needed_before and needed_after bound the date and skip items with no date."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "list_id": {"type": "integer"},
                "include_bought": {"type": "boolean"},
                "clear_hours": {"type": "integer"},
                "include_deferred": {"type": "boolean"},
                "order_wave": {"type": "string"},
                "needed_by": {"type": "string"},
                "needed_before": {"type": "string"},
                "needed_after": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "add_shopping_items",
        "description": (
            "Add items to a list. Each item is a string such as '2 lb chicken', or an object with "
            "name, quantity, unit, store, category, notes, source, dedupe_key, needed_by, order_wave, and trip_id. "
            "source is a short label such as ai. needed_by is YYYY-MM-DD. order_wave is a label such as "
            "'homecoming Nov 4' or deferred. An open item with the same dedupe_key is updated and its "
            "quantity is increased instead of inserting a near-duplicate. The same name and unit still merges. "
            "Category is guessed from the name when omitted."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "list_id": {"type": "integer"},
                "items": {"type": "array", "items": {"type": ["string", "object"]}},
            },
            "required": ["list_id", "items"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_shopping_item",
        "description": (
            "Change an item's name, quantity, unit, store, category, notes, source, dedupe_key, "
            "needed_by, order_wave, or trip_id. list_id moves it to another list. An empty string clears source, dedupe_key, needed_by, order_wave, "
            "notes, store, or unit. needed_by is YYYY-MM-DD. A deferred order_wave stays out of the next cart."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "item_id": {"type": "integer"},
                "list_id": {"type": "integer"},
                "name": {"type": "string"},
                "quantity": {"type": "number"},
                "unit": {"type": ["string", "null"]},
                "store": {"type": ["string", "null"]},
                "category": {"type": "string"},
                "notes": {"type": ["string", "null"]},
                "source": {"type": ["string", "null"]},
                "dedupe_key": {"type": ["string", "null"]},
                "needed_by": {"type": ["string", "null"]},
                "order_wave": {"type": ["string", "null"]},
                "trip_id": {"type": ["integer", "null"]},
            },
            "required": ["item_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "check_shopping_item",
        "description": "Mark a shopping item bought. Pass bought false to return it to the list.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "item_id": {"type": "integer"},
                "bought": {"type": "boolean"},
            },
            "required": ["item_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "remove_shopping_item",
        "description": "Delete one shopping item.",
        "inputSchema": {
            "type": "object",
            "properties": {"item_id": {"type": "integer"}},
            "required": ["item_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "clear_bought",
        "description": "Remove every bought item on a list. Omit list_id to clear every list.",
        "inputSchema": {
            "type": "object",
            "properties": {"list_id": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "log_call",
        "description": (
            "Log a call. The same source_call_id updates the existing row. create_call is this tool. "
            "A dial-bot call can send to_number, from_number, purpose, started_at, duration, outcome, "
            "summary, transcript_url, contact_id, and placed_by. Direction defaults to outbound when a number is sent. "
            "debt is the collector record. reference_last4 is stored as the last 4 digits. "
            "Do not send a full account number or an SSN. An SSN-shaped value is rejected."
        ),
        "inputSchema": {
            "type": "object",
            "properties": _CALL_PROPS,
            "additionalProperties": False,
        },
    },
    {
        "name": "create_call",
        "description": "Alias of log_call. Upserts on source_call_id and accepts every call field.",
        "inputSchema": {
            "type": "object",
            "properties": _CALL_PROPS,
            "additionalProperties": False,
        },
    },
    {
        "name": "get_call",
        "description": "One call, including debt, contact, transcript, and recording fields.",
        "inputSchema": {
            "type": "object",
            "properties": {"call_id": {"type": "integer"}},
            "required": ["call_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_call",
        "description": (
            "Change any call field. Pass debt to replace the collector record, or debt null to remove it. "
            "Omitted fields stay as they are. reference_last4 is last 4 only."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"call_id": {"type": "integer"}, **_CALL_PROPS},
            "required": ["call_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "set_call_status",
        "description": "Set status. Returned, resolved, spam, and ignored clear return_needed unless you pass it.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "call_id": {"type": "integer"},
                "status": {
                    "type": "string",
                    "enum": ["new", "needs_return", "returned", "waiting", "resolved", "spam", "ignored", "escalated_to_penny"],
                },
                "return_needed": {"type": "boolean"},
            },
            "required": ["call_id", "status"],
            "additionalProperties": False,
        },
    },
    {
        "name": "link_call_todo",
        "description": "Attach a dashboard task to a call. todo_id null clears the link.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "call_id": {"type": "integer"},
                "todo_id": {"type": ["integer", "null"]},
            },
            "required": ["call_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_calls",
        "description": (
            "Calls, open returns first. Filter by status, category, urgency, return_needed, from, to, phone, "
            "handled_by, placed_by, outcome, or contact_id. q searches name, phone, company, reason, summary, notes, or transcript."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "status": {"type": "string"},
                "category": {"type": "string"},
                "urgency": {"type": "string"},
                "return_needed": {"type": "boolean"},
                "from": {"type": "string"},
                "to": {"type": "string"},
                "phone": {"type": "string"},
                "handled_by": {"type": "string"},
                "placed_by": {"type": "string"},
                "outcome": {"type": "string"},
                "contact_id": {"type": "integer"},
                "limit": {"type": "integer"},
                "q": {"type": "string"},
                "search": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "search_calls",
        "description": "Find calls by name, phone, company, reason, summary, notes, or transcript.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "q": {"type": "string"},
                "limit": {"type": "integer"},
            },
            "required": ["q"],
            "additionalProperties": False,
        },
    },
    {
        "name": "call_stats",
        "description": "Counts by category and status, plus open returns, urgent, debt, and VIP.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "lookup_caller",
        "description": "Match a phone number to a contact and that person's earlier calls.",
        "inputSchema": {
            "type": "object",
            "properties": {"phone": {"type": "string"}},
            "required": ["phone"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_contacts",
        "description": (
            "Saved contacts: phones, relationship, VIP tier, and the handling rule for Norma. "
            "q filters by name, phone, email, org, notes, or tag."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"q": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "upsert_contact",
        "description": (
            "Create or update a contact. Matches an id, then a phone, then a unique name. contact_id is the same as id. "
            "insert_only true always inserts a new row and does not match an existing contact."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                **_CONTACT_PROPS,
                "contact_id": {"type": "integer"},
                "org": {"type": ["string", "null"]},
                "notes": {"type": ["string", "null"]},
                "insert_only": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "list_vetted_agencies",
        "description": "Agencies already vetted, with phones, website, verdict, and evidence URLs.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "upsert_vetted_agency",
        "description": "Create or update a vetted agency by id or name. Verdict applies to later debt logs that omit one.",
        "inputSchema": {
            "type": "object",
            "properties": _AGENCY_PROPS,
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "search",
        "description": (
            "Search every stored dataset. A hit means the text contains the query letters. "
            "include and exclude are dataset names: pages, feeds, metrics, todos, bookmarks, "
            "clipboards, money, invest, widgets, files, stocks, cloudpad, youtube, reddit, x. Omit both to search all. "
            "Hits labeled similar are extra and only appear when embeddings exist."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "q": {"type": "string"},
                "include": {"type": "array", "items": {"type": "string"}},
                "exclude": {"type": "array", "items": {"type": "string"}},
            },
            "required": ["q"],
            "additionalProperties": False,
        },
    },
    {
        "name": "invest_scorecard",
        "description": "Positions and unrealized result. Do not place trades.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "dashboard",
        "description": (
            "Read or write a dashboard path the signed-in user can use. method is GET or POST. "
            "Examples: /metrics/4/update, /bookmarks, /todos, /flights, /packages, /stocks, /clipboards/1/save. "
            "Files, favicons, Dropbox, S3, public share links, CloudPad, tokens, and trades are closed."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "method": {"type": "string", "enum": ["GET", "POST"]},
                "path": {"type": "string"},
                "query": {"type": "object"},
                "body": {"type": "object"},
            },
            "required": ["method", "path"],
        },
    },
    {
        "name": "list_tracked_subreddits",
        "description": "Subreddits this person tracks, with sort and keyword filters.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "add_tracked_subreddit",
        "description": "Track a subreddit. sort is hot, new, or top. include and exclude are optional comma-separated words.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "sort": {"type": "string"},
                "include": {"type": "string"},
                "exclude": {"type": "string"},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "remove_tracked_subreddit",
        "description": "Stop tracking a subreddit and delete the posts saved from it.",
        "inputSchema": {
            "type": "object",
            "properties": {"name": {"type": "string"}},
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_reddit_posts",
        "description": "Posts saved locally. Filter by subreddit, since (YYYY-MM-DD), min_score, keyword, and limit.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "subreddit": {"type": "string"},
                "since": {"type": "string"},
                "min_score": {"type": "integer"},
                "keyword": {"type": "string"},
                "limit": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "get_reddit_post_comments",
        "description": "Top-level comments for a stored post. Fetched when asked, not stored.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "post_id": {"type": "string"},
                "limit": {"type": "integer"},
            },
            "required": ["post_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "get_food_preferences",
        "description": (
            "Likes, dislikes, and the UPC table on the vault page David — Shopping Preferences. "
            "This reads that page for the signed-in user. It does not edit the page, the meal builder, "
            "or the product catalog. Likes and dislikes are the bullet lists under those headings. "
            "A page with no such headings still returns its body."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "list_pantry_units",
        "description": "Canonical pantry units. " + PANTRY_UNITS + ". Plurals such as slices, pieces, and servings normalize to the singular.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "list_pantry",
        "description": "Pantry lots. Omit status for on hand. status any is every lot except tossed. Also filter by location (pantry, fridge, freezer), category, search, or expiring_within_days. Each lot includes use_by and freshness.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "location": {"type": "string"},
                "category": {"type": "string"},
                "status": {"type": "string"},
                "search": {"type": "string"},
                "expiring_within_days": {"type": "integer"},
                "soon_days": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "get_product_by_upc",
        "description": "Look up a UPC in the local catalog. external true also asks Open Food Facts, then UPCitemdb, and does not save a product. A miss leaves the name blank.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "upc": {"type": "string"},
                "external": {"type": "boolean"},
            },
            "required": ["upc"],
            "additionalProperties": False,
        },
    },
    {
        "name": "upsert_product",
        "description": "Create or update a catalog product. Pass product_id to edit. Shelf-life days left empty inherit the category default. units_per_package and piece_unit describe a pack, such as 11 slices. Products with no pack size are unchanged." + PANTRY_UNIT_NOTE,
        "inputSchema": {
            "type": "object",
            "properties": {
                "product_id": {"type": "integer"},
                "upc": {"type": "string"},
                "name": {"type": "string"},
                "brand": {"type": "string"},
                "category": {"type": "string"},
                "default_size": {"type": "string"},
                "default_unit": {"type": "string"},
                "units_per_package": {"type": "integer"},
                "piece_unit": {"type": "string"},
                "shelf_life_pantry_days": {"type": "integer"},
                "shelf_life_fridge_days": {"type": "integer"},
                "shelf_life_freezer_days": {"type": "integer"},
                "opened_life_days": {"type": "integer"},
                "min_on_hand": {"type": "number"},
                "image_url": {"type": "string"},
                "notes": {"type": "string"},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_products",
        "description": "Product catalog, including produce with no UPC. search matches name, brand, or UPC.",
        "inputSchema": {
            "type": "object",
            "properties": {"search": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "add_pantry_items",
        "description": "Add lots. Each item needs upc, product_id, or name. At most 200 items per call; more is refused. use_by is filled from the location shelf life unless you set it. Freezer life starts today. Fridge and pantry life starts on the purchase date. location is pantry, fridge, or freezer. When the product has a pack size, a missing unit or a package unit (pkg, box, bag, each) is packages times units_per_package, stored in the piece unit. Passing the piece unit keeps that quantity." + PANTRY_UNIT_NOTE,
        "inputSchema": {
            "type": "object",
            "properties": {
                "items": {"type": "array", "items": {"type": "object"}},
            },
            "required": ["items"],
            "additionalProperties": False,
        },
    },
    {
        "name": "consume_pantry_item",
        "description": "Consume by name, upc, or lot_id. Omit quantity to take one unit. Quantity may be a fraction, such as 0.5. Lots are taken soonest use_by first and can span lots. A counted lot stays on hand while any quantity remains and is marked used at zero. A lot with qty_level steps full or most to half, half to low, and low or nearly_empty to empty. Empty marks the lot used.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "upc": {"type": "string"},
                "lot_id": {"type": "integer"},
                "quantity": {"type": "number"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "split_or_move_lot",
        "description": "Move a lot, or split it. Quantities are the lot unit (slices or bottles after a pack is expanded), not packages. pieces is a list of {quantity, location} or {quantity, consume: true} that adds up to the lot, so one call can put 2 in the fridge and 2 in the freezer. Each piece keeps the product, unit, purchase date, and opened_at. A piece that changes place recomputes use_by: freezer life from the move date, fridge or pantry life from the purchase date, and the earlier of that date and opened life when the lot is open. An overridden use_by is kept on a whole-lot move unless reset_use_by is true.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "lot_id": {"type": "integer"},
                "location": {"type": "string"},
                "quantity": {"type": "number"},
                "reset_use_by": {"type": "boolean"},
                "pieces": {"type": "array", "items": {"type": "object"}},
            },
            "required": ["lot_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "open_lot",
        "description": "Mark a lot opened and always recompute use_by. The date is opened today plus opened life when that life is known (the product's opened days, otherwise the category default), otherwise the location life. When both exist, the earlier date wins. Freezer life starts today. Fridge and pantry life starts on the purchase date.",
        "inputSchema": {
            "type": "object",
            "properties": {"lot_id": {"type": "integer"}},
            "required": ["lot_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "toss_lot",
        "description": (
            "Mark one or many lots tossed and log a toss event for each. Use this for a purge. "
            "A lot already marked used can be tossed. The toss event notes that it was used, and earlier "
            "consume events stay. Expired lots stay closed."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "lot_id": {"type": "integer"},
                "lot_ids": {"type": "array", "items": {"type": "integer"}},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "dispose_lots",
        "description": (
            "Mark many lots tossed or eaten. status is tossed or eaten. reason is required. "
            "Each lot is its own result: a missing or closed lot does not undo the others. "
            "Repeating the same status leaves that lot unchanged. "
            "disposition tossed with no reason tosses one lot or purges lot_ids. Requires pantry:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "lot_id": {"type": "integer"},
                "lot_ids": {"type": "array", "items": {"type": "integer"}},
                "status": {"type": "string"},
                "disposition": {"type": "string"},
                "reason": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "adjust_lot",
        "description": "Change quantity, location, unit, use_by, qty_level, store, or purchased_at. qty_level is full, most, half, low, nearly_empty, or empty. Setting use_by overrides the calculated date. Quantity 0 marks the lot used. A quantity above zero puts a used lot back on hand. Tossed and expired lots stay closed. reset_use_by recomputes from opened life and the location life, and keeps the earlier date when the lot is open." + PANTRY_UNIT_NOTE,
        "inputSchema": {
            "type": "object",
            "properties": {
                "lot_id": {"type": "integer"},
                "quantity": {"type": "number"},
                "location": {"type": "string"},
                "unit": {"type": "string"},
                "qty_level": {"type": "string"},
                "use_by": {"type": "string"},
                "best_by": {"type": "string"},
                "store": {"type": "string"},
                "purchased_at": {"type": "string"},
                "reset_use_by": {"type": "boolean"},
            },
            "required": ["lot_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "expiring_items",
        "description": "On-hand lots due within days, including lots already past use_by. days defaults to 3. past_shelf_life is the lots already past use-by or best-by, with an optional days lookahead.",
        "inputSchema": {
            "type": "object",
            "properties": {"days": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "past_shelf_life",
        "description": (
            "On-hand and expired lots that are past use-by or past best-by. "
            "days is a lookahead: 0 is already past, and a larger number also includes lots due that many days ahead. "
            "Requires pantry:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"days": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "low_stock",
        "description": "Products below min_on_hand, plus on-hand lots at low, nearly_empty, or empty, plus a product whose last lot was used up at empty. add_to_shopping_list adds the shortfall to list_id (default 1, Groceries) and skips a name already unchecked on that list.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "add_to_shopping_list": {"type": "boolean"},
                "list_id": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "pantry_stats",
        "description": "Quantity used and tossed per product between from and to (YYYY-MM-DD). Defaults to the last 30 days.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "from": {"type": "string"},
                "to": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "import_order",
        "description": "Create lots from an order. Each line needs a name, a known UPC, or both. Lines that cannot be matched exactly are returned as unmatched and are not guessed. At most 200 lines per call. text, csv, or json may be a Walmart order from the order page or email; substitutions are kept as original item, substituted item, and approved. dry_run true parses and compares with the stored order and writes nothing. A declined substitution is recorded and not added to the pantry. The same store and order_ref updates that order instead of adding a second copy. A product with a pack size expands a line that omits unit, or uses pkg, box, bag, or each, into piece units. A line that already uses the piece unit is not expanded." + PANTRY_UNIT_NOTE,
        "inputSchema": {
            "type": "object",
            "properties": {
                "store": {"type": "string"},
                "order_ref": {"type": "string"},
                "purchased_at": {"type": "string"},
                "items": {"type": "array", "items": {"type": "object"}},
                "text": {"type": "string"},
                "csv": {"type": "string"},
                "json": {},
                "dry_run": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "list_recipes",
        "description": "Recipes and their ingredients (a product or a category, with an optional quantity). Each recipe includes servings, keeps_days, meal_prep, and protein_g (grams per serving, or null). meal_prep true returns only meal-prep recipes; false returns the rest; omit it for both.",
        "inputSchema": {
            "type": "object",
            "properties": {"meal_prep": {"type": "boolean"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "upsert_recipe",
        "description": "Create a recipe, or replace it when recipe_id is set. ingredients is a list of {product_id or category, quantity, unit}. servings is 1 to 30 or null. keeps_days is 1 to 30 (default 3). meal_prep marks a make-ahead recipe. protein_g is grams per serving, or null. notes may be null to clear.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "recipe_id": {"type": "integer"},
                "name": {"type": "string"},
                "notes": {"type": ["string", "null"]},
                "ingredients": {"type": "array", "items": {"type": "object"}},
                "servings": {"type": ["integer", "null"]},
                "keeps_days": {"type": "integer"},
                "meal_prep": {"type": "boolean"},
                "protein_g": {"type": ["number", "null"]},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_recipe",
        "description": "Replace a recipe's name, notes, and ingredients. ingredients is a list of {product_id or category, quantity, unit}. servings, keeps_days, meal_prep, and protein_g follow upsert_recipe. Omit a field to leave it. null clears servings or protein_g.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "recipe_id": {"type": "integer"},
                "name": {"type": "string"},
                "notes": {"type": ["string", "null"]},
                "ingredients": {"type": "array", "items": {"type": "object"}},
                "servings": {"type": ["integer", "null"]},
                "keeps_days": {"type": "integer"},
                "meal_prep": {"type": "boolean"},
                "protein_g": {"type": ["number", "null"]},
            },
            "required": ["recipe_id", "name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_pantry_category",
        "description": "Edit one category's shelf-life days. pantry_days, fridge_days, freezer_days, and opened_days are a whole number from 1 to 3650, or null to clear that place. Omitted fields stay as they are. Requires pantry:write, the same scope as the other pantry writes.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "category": {"type": "string"},
                "pantry_days": {"type": ["integer", "null"]},
                "fridge_days": {"type": ["integer", "null"]},
                "freezer_days": {"type": ["integer", "null"]},
                "opened_days": {"type": ["integer", "null"]},
            },
            "required": ["category"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_pantry_product",
        "description": "Set a product's own shelf-life days. Each field is a whole number from 1 to 3650, or null so that place inherits the category. Omitted fields stay as they are. Requires pantry:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "product_id": {"type": "integer"},
                "shelf_life_pantry_days": {"type": ["integer", "null"]},
                "shelf_life_fridge_days": {"type": ["integer", "null"]},
                "shelf_life_freezer_days": {"type": ["integer", "null"]},
                "opened_life_days": {"type": ["integer", "null"]},
            },
            "required": ["product_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "what_can_i_make",
        "description": "Rank recipes by how much of each ingredient is on hand, then by the soonest use_by among the matching lots.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "list_meal_components",
        "description": (
            "Meal builder components. category is protein, base, sauce, side, aromatic, vegetable, or spice. "
            "on_hand true keeps components whose linked product has an active lot; false keeps the rest; omit it for both. "
            "Requires pantry:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "category": {"type": "string"},
                "on_hand": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "add_meal_component",
        "description": (
            "Add a meal component. category is protein, base, sauce, side, aromatic, vegetable, or spice. "
            "source is david, past_meal, or research. product_id is optional and may be null. "
            "Requires pantry:write. A token write is refused until Allow MCP updates is on."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "category": {"type": "string"},
                "product_id": {"type": ["integer", "null"]},
                "notes": {"type": ["string", "null"]},
                "source": {"type": "string"},
            },
            "required": ["name", "category", "source"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_meal_component",
        "description": (
            "Change a meal component. Omitted fields stay. product_id null clears the pantry link. "
            "category and source use the same values as add_meal_component. "
            "Requires pantry:write. A token write is refused until Allow MCP updates is on."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "component_id": {"type": "integer"},
                "name": {"type": "string"},
                "category": {"type": "string"},
                "product_id": {"type": ["integer", "null"]},
                "notes": {"type": ["string", "null"]},
                "source": {"type": "string"},
            },
            "required": ["component_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "remove_meal_component",
        "description": (
            "Delete a meal component and the pairings that use it. "
            "Requires pantry:write. A token write is refused until Allow MCP updates is on."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"component_id": {"type": "integer"}},
            "required": ["component_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "add_meal_pairing",
        "description": (
            "Store that two components go together. Pass component_a_id or component_a, and component_b_id or component_b. "
            "The pair is stored once, with the lower id first, and a second call updates it. "
            "score is 1 to 5 or null. source is david, past_meal, or research, and is required when the pair is new. "
            "Requires pantry:write. A token write is refused until Allow MCP updates is on."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "component_a_id": {"type": "integer"},
                "component_a": {"type": "string"},
                "component_b_id": {"type": "integer"},
                "component_b": {"type": "string"},
                "score": {"type": ["integer", "null"]},
                "note": {"type": ["string", "null"]},
                "source": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "remove_meal_pairing",
        "description": (
            "Remove one pairing. Pass component_a_id or component_a, and component_b_id or component_b. "
            "Requires pantry:write. A token write is refused until Allow MCP updates is on."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "component_a_id": {"type": "integer"},
                "component_a": {"type": "string"},
                "component_b_id": {"type": "integer"},
                "component_b": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "list_meal_pairings",
        "description": "Pairings stored for one component. Requires pantry:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"component_id": {"type": "integer"}},
            "required": ["component_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "suggest_meal",
        "description": (
            "For the picked component ids, return each filter category's components that pair with every pick, "
            "supporting aromatic, vegetable, and spice suggestions ranked by how many picks they pair with and then by score, "
            "and on-hand flags. made_before matches a recipe when its protein, base, sauce, and side ingredients "
            "are exactly the picks. Aromatic, vegetable, spice, and unmapped ingredients are not compared. "
            "Each match includes also_uses, a list of those ignored ingredients: name, category or null, "
            "component_id or null, and on_hand. A recipe with no filter-category ingredient is not a match. "
            "matching_recipes lists recipes whose protein, base, sauce, and side ingredients include every pick. "
            "Exact matches come first, then the fewest extra filter-category ingredients, then the most ingredients "
            "on hand, then the name. An empty pick list returns every recipe, sorted by ingredients on hand. "
            "Each matching_recipes item has exact, picks (the filter-category component ids), and ingredients "
            "with name, category or null, component_id or null, and on_hand. made_before is unchanged. "
            "Recipe rows include protein_g, meal_prep, keeps_days, and servings. "
            "An off-hand pick or ingredient includes swaps: on-hand components in the same category that pair with the other picks. "
            "An empty pick list returns every component. on_hand_only hides components that are not on hand. "
            "suggest_meal does not store what was eaten. log_meal does. Requires pantry:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "picks": {"type": "array", "items": {"type": "integer"}},
                "on_hand_only": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "plan_meal_prep",
        "description": (
            "Read-only preview of a make-ahead prep. Pass servings (1 to 30) and either recipe_id or picks "
            "(component ids). name overrides the lot title. Scales quantities and returns ordered steps: "
            "what to cook ahead, what to pack raw, layering from sauce on the bottom through base, fibre/side, "
            "vegetables, protein on top, and garnish, then the hot-water or microwave finish. "
            "Also returns use_by from keeps_days (default 3), shortages, and swaps for anything not on hand. "
            "Does not change the pantry. Requires pantry:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "servings": {"type": "integer"},
                "recipe_id": {"type": "integer"},
                "picks": {"type": "array", "items": {"type": "integer"}},
                "name": {"type": "string"},
            },
            "required": ["servings"],
            "additionalProperties": False,
        },
    },
    {
        "name": "log_meal_prep",
        "description": (
            "Log a make-ahead prep. Same arguments as plan_meal_prep. Creates a fridge lot named with the "
            "serving count (for example a recipe called Spicy chicken noodle jar logged for 3 becomes "
            "Spicy chicken noodle jar x3), unit serving, and use_by from keeps_days (default 3). "
            "Deducts each linked ingredient from its pantry lots, soonest use-by first. "
            "Refuses when a product is not linked or there is not enough on hand, and does not leave a negative quantity. "
            "Requires pantry:write. A token write is refused until Allow MCP updates is on."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "servings": {"type": "integer"},
                "recipe_id": {"type": "integer"},
                "picks": {"type": "array", "items": {"type": "integer"}},
                "name": {"type": "string"},
            },
            "required": ["servings"],
            "additionalProperties": False,
        },
    },
    {
        "name": "deploy_status",
        "description": (
            "Current commit, origin/main, commits on origin/main that are not checked out (sha and title), "
            "pending migrations, the last deploy, and mcp_updates (whether deploy_update is allowed). "
            "Fetches origin main first (15s timeout, reused for about 60s). A fetch failure is git_error; "
            "the last known origin/main is still returned. Requires system:read. Does not deploy."
        ),
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "deploy_update",
        "description": (
            "Queue an update of main to confirm_sha. confirm_sha must be the origin/main commit from "
            "deploy_status, 40 lowercase hex. Fetches origin main before that compare and refuses to "
            "queue while git_error is set. dry_run checks that and does not deploy. Returns a job id "
            "immediately; poll deploy_status and deploy_log. Requires system:deploy. Refused with "
            "'MCP updates are disabled in Settings' until an admin turns Allow MCP updates on. "
            "No other ref or command."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "confirm_sha": {"type": "string"},
                "dry_run": {"type": "boolean"},
            },
            "required": ["confirm_sha"],
            "additionalProperties": False,
        },
    },
    {
        "name": "deploy_log",
        "description": "Output of the last deploy, or of job_id (32 lowercase hex). Requires system:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"job_id": {"type": "string"}},
            "additionalProperties": False,
        },
    },
]

TOOLS.extend(SPOTIFY_TOOLS)
TOOLS.extend(OLLAMA_TOOLS)
TOOLS.extend(ASSIST_TOOLS)
TOOLS.extend(FS_TOOLS)
TOOLS.extend(REPO_TOOLS)
TOOLS.extend(AGENT_TOOLS)
TOOLS.extend(PLATFORM_TOOLS)
TOOLS.extend(HANDOFF_TOOLS)
TOOLS.extend(PROJECT_TOOLS)
TOOLS.extend(BOARD_TOOLS)
TOOLS.extend(STOCK_SHEET_TOOLS)
TOOLS.extend(HOST_TOOLS)
TOOLS.extend(WAKEHUB_TOOLS)
TOOLS.extend(HOMELAB_TOOLS)
TOOLS.extend(FITNESS_TOOLS)
TOOLS.extend(GAP_TOOLS)
TOOLS.extend(PARITY_TOOLS)
TOOLS.extend([
    {
        "name": "list_digest_items",
        "description": "Changelog entries, newest first. Each item has summary (one or two sentences), body (the longer note), published_on (the release date), and date_source (published when the source gave a release date, found when the row only records the day it was first stored). Filter by product (cursor_ide, grok_bot, grok, grok_build), since (YYYY-MM-DD), unread true, q, limit, or offset.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "product": {"type": "string"},
                "since": {"type": "string"},
                "unread": {"type": "boolean"},
                "q": {"type": "string"},
                "limit": {"type": "integer"},
                "offset": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "mark_digest_read",
        "description": "Mark every digest entry read through now. Needs Allow MCP updates.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "digest_sources",
        "description": "List, add, or disable a digest source. action is list, add, or disable. add needs product, label, and url. disable needs source_id. Add and disable need Allow MCP updates.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "action": {"type": "string"},
                "product": {"type": "string"},
                "label": {"type": "string"},
                "url": {"type": "string"},
                "source_id": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "digest_check_now",
        "description": "Queue a digest fetch. It does not run inside this request. Needs Allow MCP updates.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "digest_compare",
        "description": "Entries between two dates or two versions. Pass from_date and to_date (YYYY-MM-DD), or from_version and to_version. product is cursor_ide, grok_bot, grok, or grok_build. A version compare needs a product. Dates can omit product to include every product.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "product": {"type": "string"},
                "from_date": {"type": "string"},
                "to_date": {"type": "string"},
                "from_version": {"type": "string"},
                "to_version": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
])

mark_alias_descriptions(TOOLS)
TOOLS[:] = order_canonical_then_aliases(TOOLS)


PAGE_LIST_CEILING = 2000
_PAGE_LIST_TOOLS = frozenset({"search_pages", "list_changed_pages", "pages_changed_since"})
_PAGE_LIST_FIELDS = ("id", "title", "folder", "updated_at")


def _page_list_limit(args: dict[str, Any]) -> int | None:
    if args.get("limit") is not None:
        return min(PAGE_LIST_CEILING, max(1, int(args["limit"])))
    if args.get("all") is True:
        return PAGE_LIST_CEILING
    return None


def _page_list_query(args: dict[str, Any], since_key: str) -> str:
    query: dict[str, Any] = {}
    if args.get("q"):
        query["q"] = args["q"]
    if "folder_id" in args and args["folder_id"] is not None:
        query["folder_id"] = int(args["folder_id"])
    elif "folder_id" in args and args["folder_id"] is None:
        query["folder_id"] = 0
    if args.get("folder"):
        query["folder"] = args["folder"]
    if args.get("include_archived") is True:
        query["include_archived"] = "true"
    since = args.get(since_key)
    if isinstance(since, str) and since.strip() != "":
        query["updated_since"] = since
    if isinstance(args.get("last_editor"), str) and args["last_editor"].strip() != "":
        query["last_editor"] = args["last_editor"].strip()
    limit = _page_list_limit(args)
    if limit is not None:
        query["limit"] = limit
    if args.get("offset") is not None:
        query["offset"] = int(args["offset"])
    if args.get("all") is True:
        query["all"] = "1"
    return ("?" + urlencode(query)) if query else ""


def _compact_page_list(name: str, payload: Any, args: dict[str, Any]) -> Any:
    """MCP list replies keep id, title, folder, and updated_at, and stop at 2000 rows."""
    if name not in _PAGE_LIST_TOOLS:
        return payload
    if isinstance(payload, str):
        try:
            payload = json.loads(payload)
        except json.JSONDecodeError:
            return payload
    if not isinstance(payload, dict) or not isinstance(payload.get("pages"), list):
        return payload
    pages = payload["pages"]
    kept = pages[:PAGE_LIST_CEILING]
    compact = []
    for row in kept:
        if isinstance(row, dict):
            compact.append({key: row.get(key) for key in _PAGE_LIST_FIELDS})
    offset = 0
    if args.get("offset") is not None:
        offset = max(0, int(args["offset"]))
    next_offset = payload.get("next_offset")
    truncated = len(pages) > PAGE_LIST_CEILING or (
        len(compact) >= PAGE_LIST_CEILING and next_offset is not None
    )
    if len(pages) > PAGE_LIST_CEILING:
        next_offset = offset + len(compact)
    out: dict[str, Any] = {
        "pages": compact,
        "total": payload.get("total"),
        "next_offset": next_offset,
        "truncated": truncated or bool(payload.get("truncated")),
    }
    if "total_is_estimate" in payload:
        out["total_is_estimate"] = payload["total_is_estimate"]
    if "folder" in payload:
        out["folder"] = payload["folder"]
    return out


def _folder_query(args: dict[str, Any]) -> str:
    query: dict[str, Any] = {}
    if "folder_id" in args and args["folder_id"] is not None:
        query["folder_id"] = int(args["folder_id"])
    elif "folder_id" in args and args["folder_id"] is None:
        query["folder_id"] = 0
    if args.get("folder"):
        query["folder"] = args["folder"]
    if args.get("include_archived") is True:
        query["include_archived"] = "true"
    return ("?" + urlencode(query)) if query else ""


def _read_page_query(args: dict[str, Any], *, identity: bool) -> dict[str, Any]:
    query: dict[str, Any] = {}
    if identity:
        if isinstance(args.get("title"), str) and args["title"].strip() != "":
            query["title"] = args["title"]
        if isinstance(args.get("slug"), str) and args["slug"].strip() != "":
            query["slug"] = args["slug"]
    if isinstance(args.get("heading"), str) and args["heading"].strip() != "":
        query["heading"] = args["heading"]
    if "tail_lines" in args and args["tail_lines"] not in (None, ""):
        count = args["tail_lines"]
        if isinstance(count, bool) or not isinstance(count, int) or count < 1 or count > 500:
            raise ValueError("tail_lines must be a line count from 1 to 500.")
        query["tail"] = count
    if "newest_sections" in args and args["newest_sections"] not in (None, ""):
        count = args["newest_sections"]
        if isinstance(count, bool) or not isinstance(count, int) or count < 1 or count > 50:
            raise ValueError("newest_sections must be from 1 to 50.")
        query["newest_sections"] = count
    if "max_bytes" in args and args["max_bytes"] not in (None, ""):
        count = args["max_bytes"]
        if isinstance(count, bool) or not isinstance(count, int) or count < 1:
            raise ValueError("max_bytes must be a positive byte count.")
        query["max_bytes"] = count
    if "offset" in args and args["offset"] not in (None, ""):
        count = args["offset"]
        if isinstance(count, bool) or not isinstance(count, int) or count < 0:
            raise ValueError("offset must be a byte offset.")
        query["offset"] = count
    for key in ("revisions", "links", "backlinks"):
        if key in args:
            query[key] = "true" if _strict_bool(args[key], key) else "false"
    full = args.get("full") is True
    sliced = any(key in query for key in ("heading", "tail", "newest_sections", "max_bytes", "offset"))
    if not full and not sliced:
        query["truncate"] = "true"
    return query


def _page_meta(args: dict[str, Any]) -> tuple[str, str, None]:
    query: dict[str, Any] = {}
    if args.get("page_id") not in (None, ""):
        page_id = args["page_id"]
        if isinstance(page_id, bool) or not isinstance(page_id, int) or page_id < 1:
            raise ValueError("page_id must be a positive id.")
        query["page_id"] = page_id
    if isinstance(args.get("title"), str) and args["title"].strip() != "":
        query["title"] = args["title"]
    if isinstance(args.get("slug"), str) and args["slug"].strip() != "":
        query["slug"] = args["slug"]
    if not query:
        raise ValueError("page_id, title, or slug is required.")
    return "GET", "/api/v1/pages/meta?" + urlencode(query), None


def _increment_datapoint(args: dict[str, Any]) -> tuple[str, str, dict[str, Any]]:
    unknown = set(args) - {"metric_id", "key", "amount", "date", "delta"}
    if unknown:
        raise ValueError("increment_datapoint accepts only metric_id, key, amount, and date.")
    body: dict[str, Any] = {}
    if args.get("metric_id") not in (None, ""):
        metric_id = args["metric_id"]
        if isinstance(metric_id, bool) or not isinstance(metric_id, int) or metric_id < 1:
            raise ValueError("metric_id must be a positive id.")
        body["metric_id"] = metric_id
    if args.get("key") not in (None, ""):
        if not isinstance(args["key"], str) or args["key"].strip() == "":
            raise ValueError("key must be text.")
        body["key"] = args["key"].strip()
    if "metric_id" not in body and "key" not in body:
        raise ValueError("Pass metric_id or key.")
    if args.get("amount") not in (None, ""):
        body["amount"] = _plain_number(args["amount"], "amount", nonzero=True)
    if args.get("date") not in (None, ""):
        body["date"] = _ymd(args["date"], "date")
    return "POST", "/api/v1/datapoints/increment", body


def _daily_briefing(args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None]:
    unknown = set(args) - {"shape"}
    if unknown:
        raise ValueError("get_daily_briefing accepts only shape.")
    shape = args.get("shape")
    if shape == "today":
        return "GET", "/api/v1/habits/today", None
    if shape == "context":
        return "GET", "/api/v1/habits/today-context", None
    if shape == "dashboard":
        return "GET", "/api/v1/money/dashboard", None
    if shape == "brief":
        return "POST", "/api/v1/brief", {}
    raise ValueError("shape must be today, context, dashboard, or brief.")


def _log_meal(args: dict[str, Any]) -> tuple[str, str, dict[str, Any]]:
    kind = args.get("kind") or "eaten"
    if kind == "health":
        body_args = {key: args[key] for key in args if key != "kind"}
        unknown = set(body_args) - {"note", "calories", "day"}
        if unknown:
            raise ValueError("health_log_meal does not accept " + ", ".join(sorted(unknown)) + ".")
        note = body_args.get("note")
        if not isinstance(note, str) or note.strip() == "":
            raise ValueError("note is required.")
        body: dict[str, Any] = {"note": note}
        if body_args.get("calories") not in (None, ""):
            calories = body_args["calories"]
            if isinstance(calories, bool) or not isinstance(calories, (int, float)) or calories < 0 or calories > 20000:
                raise ValueError("calories must be from 0 to 20000.")
            body["calories"] = calories
        if body_args.get("day") not in (None, ""):
            body["day"] = _day(body_args["day"], "day")
        return "POST", "/api/v1/health/meals", body
    if kind == "prep":
        body_args = {key: args[key] for key in args if key != "kind"}
        return "POST", "/api/v1/pantry/meals/prep", _prep_body(body_args)
    if kind != "eaten":
        raise ValueError("kind must be eaten, prep, or health.")
    body_args = {key: args[key] for key in args if key != "kind"}
    return "POST", "/api/v1/health/meal-log", _meal_log_body(body_args)


def _read_page(args: dict[str, Any]) -> tuple[str, str, None]:
    if args.get("page_id") not in (None, ""):
        query = _read_page_query(args, identity=False)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", f"/api/v1/pages/{int(args['page_id'])}{suffix}", None
    query = _read_page_query(args, identity=True)
    if "title" not in query and "slug" not in query:
        raise ValueError("page_id, title, or slug is required.")
    return "GET", "/api/v1/pages/lookup?" + urlencode(query), None


def _page_body(args: dict[str, Any]) -> dict[str, Any]:
    body: dict[str, Any] = {}
    if args.get("page_id") not in (None, ""):
        body["page_id"] = int(args["page_id"])
    if isinstance(args.get("title"), str) and args["title"].strip() != "":
        body["title"] = args["title"]
    if isinstance(args.get("slug"), str) and args["slug"].strip() != "":
        body["slug"] = args["slug"]
    if not body:
        raise ValueError("page_id, title, or slug is required.")
    return body


def _patch_body(args: dict[str, Any]) -> dict[str, Any]:
    mode = args.get("mode")
    if mode == "replace":
        return _replace_fields(args, _page_body(args))
    if mode not in ("append", "prepend", "replace_section", "insert_section", "prepend_section"):
        raise ValueError("mode must be append, prepend, replace_section, insert_section, prepend_section, or replace.")
    text = args.get("text")
    if not isinstance(text, str) or text.strip() == "":
        raise ValueError("text is required.")
    body = _page_body(args)
    body["mode"] = mode
    body["text"] = text
    if isinstance(args.get("heading"), str) and args["heading"].strip() != "":
        body["heading"] = args["heading"]
    if isinstance(args.get("position"), str) and args["position"].strip() != "":
        body["position"] = args["position"]
    if mode in ("replace_section", "insert_section", "prepend_section") and "heading" not in body:
        raise ValueError("heading is required for replace_section, insert_section, and prepend_section.")
    _copy_page_flags(args, body)
    if "expected_version" in args:
        version = args["expected_version"]
        if isinstance(version, bool) or not isinstance(version, int) or version < 1:
            raise ValueError("expected_version must be a positive integer.")
        body["expected_version"] = version
    return body


def _copy_page_flags(args: dict[str, Any], body: dict[str, Any]) -> None:
    for key in ("return_body", "allow_escaped_newlines", "newest_first"):
        if key in args:
            body[key] = _strict_bool(args[key], key)


def _strict_bool(value: Any, field: str) -> bool:
    if not isinstance(value, bool):
        raise ValueError(f"{field} must be true or false.")
    return value


def _replace_fields(args: dict[str, Any], body: dict[str, Any]) -> dict[str, Any]:
    find = args.get("find")
    if not isinstance(find, str) or find.strip() == "":
        raise ValueError("find is required.")
    if "replace" not in args or not isinstance(args.get("replace"), str):
        raise ValueError("replace is required. Use an empty string to delete the match.")
    body["mode"] = "replace"
    body["find"] = find
    body["replace"] = args["replace"]
    if "regex" in args:
        body["regex"] = _strict_bool(args["regex"], "regex")
    if "occurrence" in args and args["occurrence"] not in (None, ""):
        occurrence = args["occurrence"]
        if occurrence not in ("all", "first") and not (isinstance(occurrence, int) and not isinstance(occurrence, bool) and occurrence >= 1):
            raise ValueError("occurrence must be all, first, or a match number starting at 1.")
        body["occurrence"] = occurrence
    if "expect_count" in args and args["expect_count"] is not None:
        count = args["expect_count"]
        if isinstance(count, bool) or not isinstance(count, int) or count < 0:
            raise ValueError("expect_count must be an integer.")
        body["expect_count"] = count
    if isinstance(args.get("heading"), str) and args["heading"].strip() != "":
        body["heading"] = args["heading"]
    if "expected_version" in args and args["expected_version"] is not None:
        version = args["expected_version"]
        if isinstance(version, bool) or not isinstance(version, int) or version < 1:
            raise ValueError("expected_version must be a positive integer.")
        body["expected_version"] = version
    _copy_page_flags(args, body)
    return body


def _find_replace_body(args: dict[str, Any]) -> dict[str, Any]:
    scope = args.get("scope")
    if scope not in ("page", "folder", "vault"):
        raise ValueError("scope must be page, folder, or vault.")
    dry_run = True if "dry_run" not in args else _strict_bool(args["dry_run"], "dry_run")
    body: dict[str, Any] = {"scope": scope, "dry_run": dry_run}
    if scope == "page":
        page_id = args.get("page_id")
        if isinstance(page_id, bool) or not isinstance(page_id, int) or page_id < 1:
            raise ValueError("page_id is required for a page scope.")
        body["page_id"] = page_id
    elif scope == "folder":
        folder_id = args.get("folder_id")
        if isinstance(folder_id, bool) or not isinstance(folder_id, int) or folder_id < 1:
            raise ValueError("folder_id is required for a folder scope.")
        body["folder_id"] = folder_id
        if "include_subfolders" in args:
            body["include_subfolders"] = _strict_bool(args["include_subfolders"], "include_subfolders")
    fields = _replace_fields(args, {})
    for key in ("find", "replace", "regex", "occurrence", "expect_count", "heading", "expected_version"):
        if key in fields:
            body[key] = fields[key]
    if not dry_run and scope != "page":
        if args.get("confirm") is not True:
            raise ValueError("Applying a folder or vault replace needs confirm set to true.")
        token = args.get("plan_token")
        if not isinstance(token, str) or token.strip() == "":
            raise ValueError("plan_token from a dry run is required.")
        body["confirm"] = True
        body["plan_token"] = token
    elif "confirm" in args:
        body["confirm"] = _strict_bool(args["confirm"], "confirm")
    if dry_run and isinstance(args.get("plan_token"), str) and args["plan_token"].strip() != "":
        body["plan_token"] = args["plan_token"]
    return body


def _query(args: dict[str, Any], keys: tuple[str, ...]) -> str:
    query = {key: args[key] for key in keys if args.get(key) not in (None, "")}
    return ("?" + urlencode(query)) if query else ""


def _pick(args: dict[str, Any], keys: tuple[str, ...]) -> dict[str, Any]:
    return {key: args[key] for key in keys if key in args and args[key] is not None}


def _plain_number(value: Any, field: str, *, nonzero: bool = False) -> int | float:
    if isinstance(value, bool) or not isinstance(value, (int, float)):
        raise ValueError(f"{field} must be a number.")
    if value != value or value in (float("inf"), float("-inf")):
        raise ValueError(f"{field} must be a finite number.")
    if nonzero and value == 0:
        raise ValueError(f"{field} must be a non-zero number.")
    if abs(value) > 1e9:
        raise ValueError(f"{field} is out of range.")
    return value


def _ymd(value: Any, field: str) -> str:
    if not isinstance(value, str) or len(value) != 10 or value[4] != "-" or value[7] != "-":
        raise ValueError(f"{field} must be YYYY-MM-DD.")
    return value


_MEAL_CATEGORIES = ("protein", "base", "sauce", "side", "aromatic", "vegetable", "spice")
_MEAL_SOURCES = ("david", "past_meal", "research")


def _meal_category(value: Any) -> str:
    text = str(value).strip().lower()
    if text not in _MEAL_CATEGORIES:
        raise ValueError("Category must be protein, base, sauce, side, aromatic, vegetable, or spice.")
    return text


def _meal_source(value: Any) -> str:
    text = str(value).strip().lower()
    if text not in _MEAL_SOURCES:
        raise ValueError("Source must be david, past_meal, or research.")
    return text


def _meal_score(value: Any) -> Any:
    if value is None:
        return None
    if isinstance(value, bool) or not isinstance(value, int) or value < 1 or value > 5:
        raise ValueError("Score must be a whole number from 1 to 5, or empty.")
    return value


def _recipe_body(args: dict[str, Any], keys: tuple[str, ...]) -> dict[str, Any]:
    body = {key: args[key] for key in keys if key in args}
    if "meal_prep" in body and body["meal_prep"] is not None and not isinstance(body["meal_prep"], bool):
        raise ValueError("meal_prep must be true or false.")
    for key, label, lo, hi in (
        ("servings", "Servings", 1, 30),
        ("keeps_days", "Keeps days", 1, 30),
    ):
        if key not in body or body[key] is None:
            continue
        value = body[key]
        if isinstance(value, bool) or not isinstance(value, int) or value < lo or value > hi:
            raise ValueError(f"{label} must be a whole number from {lo} to {hi}.")
    if "protein_g" in body and body["protein_g"] is not None:
        value = body["protein_g"]
        if isinstance(value, bool) or not isinstance(value, (int, float)) or value < 0 or value > 999.9:
            raise ValueError("protein_g must be from 0 to 999.9, or empty.")
    return body


def _prep_body(args: dict[str, Any]) -> dict[str, Any]:
    unknown = set(args) - {"servings", "recipe_id", "picks", "name"}
    if unknown:
        raise ValueError("Meal prep accepts servings, recipe_id, picks, and name.")
    servings = args.get("servings")
    if isinstance(servings, bool) or not isinstance(servings, int) or servings < 1 or servings > 30:
        raise ValueError("Servings must be a whole number from 1 to 30.")
    body: dict[str, Any] = {"servings": servings}
    if args.get("recipe_id") not in (None, ""):
        recipe_id = args["recipe_id"]
        if isinstance(recipe_id, bool) or not isinstance(recipe_id, int) or recipe_id < 1:
            raise ValueError("recipe_id must be a recipe id.")
        body["recipe_id"] = recipe_id
    picks = args.get("picks") or []
    if picks:
        if not isinstance(picks, list) or any(isinstance(pick, bool) or not isinstance(pick, int) or pick < 1 for pick in picks):
            raise ValueError("picks must be a list of component ids.")
        body["picks"] = picks
    if not body.get("recipe_id") and not body.get("picks"):
        raise ValueError("Pass a recipe_id or picks.")
    if args.get("name") not in (None, ""):
        if not isinstance(args["name"], str):
            raise ValueError("name must be text.")
        body["name"] = args["name"]
    return body


def _meal_kept(args: dict[str, Any], keys: tuple[str, ...]) -> dict[str, Any]:
    body = {key: args[key] for key in keys if key in args}
    if "category" in body:
        body["category"] = _meal_category(body["category"])
    if "source" in body:
        body["source"] = _meal_source(body["source"])
    if "score" in body:
        body["score"] = _meal_score(body["score"])
    return body


def _call_body(args: dict[str, Any]) -> dict[str, Any]:
    """Every call field the caller sent, including null and false. call_id stays in the path."""
    body = {key: args[key] for key in _CALL_KEYS if key in args}
    debt = body.get("debt")
    if debt is not None and not isinstance(debt, dict):
        raise ValueError("debt must be an object.")
    return body


_LEGACY = ("bookmarks", "todos", "flights", "packages", "stocks", "clipboards")
_CLOSED = ("/favicon", "/capture", "/shares/link", "/files", "/storage", "/cloudpad", "/tokens", "/trade", "/order", "/system")


def _api_path(path: str, query: Any = None) -> str:
    """Map a tool path onto /api/v1 or an older JSON API. Closed areas stay closed."""
    raw = path.strip().split("?", 1)[0]
    if ".." in raw or "\\" in raw or raw.startswith("//"):
        raise ValueError("Path must stay inside the dashboard API.")
    if not raw.startswith("/"):
        raw = "/" + raw
    if raw.startswith("/api/v1/") or raw == "/api/v1":
        full = raw
    elif raw.startswith("/api/"):
        full = raw
    else:
        segment = raw.strip("/").split("/", 1)[0]
        full = ("/api" if segment in _LEGACY else "/api/v1") + raw
    if any(ch not in "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_./-" for ch in full):
        raise ValueError("Path has unsupported characters.")
    lowered = full.lower()
    if any(part in lowered for part in _CLOSED):
        raise ValueError("That path is not available to an agent.")
    if not full.startswith("/api/v1"):
        segment = full[len("/api/"):].split("/", 1)[0]
        if segment not in _LEGACY:
            raise ValueError("That path is not available to an agent.")
    suffix = ""
    if query:
        if not isinstance(query, dict):
            raise ValueError("query must be an object.")
        clean = {str(key): str(value) for key, value in query.items() if value is not None and str(value) != ""}
        if clean:
            suffix = "?" + urlencode(clean)
    return full + suffix


def _search_tools(args: dict[str, Any]) -> dict[str, Any]:
    query = args.get("query")
    if not isinstance(query, str) or query.strip() == "":
        raise ValueError("query is required.")
    limit = args.get("limit", 8)
    if isinstance(limit, bool) or not isinstance(limit, int) or limit < 1 or limit > 30:
        raise ValueError("limit must be from 1 to 30.")
    words = [part for part in re.split(r"\s+", query.strip().lower()) if part]
    ranked: list[tuple[int, str, str]] = []
    for tool in TOOLS:
        name = str(tool.get("name") or "")
        desc = str(tool.get("description") or "").split(". ")[0]
        hay = (name + " " + desc).lower()
        score = 0
        if query.strip().lower() == name.lower():
            score += 100
        if query.strip().lower() in name.lower():
            score += 40
        for word in words:
            if word in name.lower():
                score += 12
            elif word in hay:
                score += 4
        if score:
            ranked.append((score, name, desc[:160]))
    ranked.sort(key=lambda row: (-row[0], row[1]))
    return {"tools": [{"name": name, "description": desc} for _score, name, desc in ranked[:limit]]}


def resolve(name: str, arguments: dict[str, Any] | None) -> tuple[str, str, dict[str, Any] | None]:
    """Map a tool call to an /api/v1 method, path, and optional JSON body."""
    args = dict(arguments or {})
    if name in ALIASES:
        args = prepare_alias(name, args)
        name = ALIASES[name]
    # First, because some of the resolvers below refuse any other name with their prefix.
    mapped = resolve_parity(name, args)
    if mapped is not None:
        return mapped
    if name == "list_metrics":
        query = ("?" + urlencode({"kind": args["kind"]})) if args.get("kind") else ""
        return "GET", "/api/v1/metrics" + query, None
    if name == "create_metric":
        body = {k: args[k] for k in ("name", "kind", "unit", "key") if k in args}
        return "POST", "/api/v1/metrics", body
    if name == "log_metric":
        if args.get("delta") is True:
            return _increment_datapoint(args)
        body = {k: args[k] for k in ("value", "date", "ts", "note", "dedupe_key") if k in args}
        return "POST", f"/api/v1/metrics/{int(args['metric_id'])}/datapoints", body
    if name == "get_daily_briefing":
        return _daily_briefing(args)
    if name == "log_meal":
        return _log_meal(args)
    if name == "query_series":
        query = {k: args[k] for k in ("bucket", "agg", "from", "to") if k in args}
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", f"/api/v1/metrics/{int(args['metric_id'])}/series" + suffix, None
    if name == "list_habits":
        return "GET", "/api/v1/habits", None
    if name == "get_today_status":
        if args:
            raise ValueError("get_today_status takes no arguments.")
        return "GET", "/api/v1/habits/today", None
    if name == "today_context":
        if args:
            raise ValueError("today_context takes no arguments.")
        return "GET", "/api/v1/habits/today-context", None
    if name == "today_bundle":
        if args:
            raise ValueError("today_bundle takes no arguments.")
        return "GET", "/api/v1/habits/today-bundle", None
    if name == "set_habit":
        unknown = set(args) - {"habit_id", "date", "done"}
        if unknown:
            raise ValueError("set_habit accepts only habit_id, date, and done.")
        if not isinstance(args.get("done"), bool):
            raise ValueError("done must be true or false.")
        habit_id = args.get("habit_id")
        if isinstance(habit_id, bool) or not isinstance(habit_id, int) or habit_id < 1:
            raise ValueError("habit_id must be a positive integer.")
        body = {"done": args["done"]}
        if args.get("date") not in (None, ""):
            body["date"] = _ymd(args["date"], "date")
        return "POST", f"/api/v1/habits/{habit_id}/set", body
    if name == "set_habit_state":
        if args.get("state") == "toggle":
            unknown = set(args) - {"metric_id", "habit", "date", "state"}
            if unknown:
                raise ValueError("toggle_habit accepts only metric_id and date.")
            if "metric_id" in args:
                habit_id = args["metric_id"]
            elif "habit" in args:
                habit_id = args["habit"]
            else:
                raise KeyError("metric_id")
            body = {"date": args["date"]} if args.get("date") else {}
            return "POST", f"/api/v1/habits/{int(habit_id)}/toggle", body
        unknown = set(args) - {"metric_id", "habit", "date", "done", "state"}
        if unknown:
            raise ValueError("set_habit_state accepts only metric_id, habit, date, and done.")
        if args.get("state") not in (None, "", "set"):
            raise ValueError("state must be set or toggle.")
        if not isinstance(args.get("done"), bool):
            raise ValueError("done must be true or false.")
        habit_id = args.get("metric_id", args.get("habit"))
        if "metric_id" in args and "habit" in args and args["metric_id"] != args["habit"]:
            raise ValueError("metric_id and habit must match.")
        if isinstance(habit_id, bool) or not isinstance(habit_id, int) or habit_id < 1:
            raise ValueError("Pass the habit id as metric_id or habit.")
        body = {"done": args["done"]}
        if args.get("date") not in (None, ""):
            body["date"] = _ymd(args["date"], "date")
        return "POST", f"/api/v1/habits/{habit_id}/state", body
    if name == "create_habit":
        body = _pick(args, ("name", "key", "slug", "icon", "color", "frequency", "target", "sort_order", "goal_metric_id", "goal_threshold", "daily_target"))
        return "POST", "/api/v1/habits", body
    if name == "update_habit":
        body = _pick(args, ("name", "icon", "color", "frequency", "target", "sort_order", "goal_metric_id", "goal_threshold", "daily_target"))
        return "POST", f"/api/v1/habits/{int(args['metric_id'])}/update", body
    if name == "archive_habit":
        body = {"archived": bool(args["archived"])} if "archived" in args else {}
        return "POST", f"/api/v1/habits/{int(args['metric_id'])}/archive", body
    if name == "reorder_habits":
        ids = args.get("ids")
        if not isinstance(ids, list) or not ids:
            raise ValueError("ids must be a list of habit ids.")
        return "POST", "/api/v1/habits/reorder", {"ids": [int(i) for i in ids]}
    if name == "list_widgets":
        return "GET", "/api/v1/widgets", None
    if name == "widget_data":
        return "GET", f"/api/v1/widgets/{int(args['widget_id'])}/data", None
    if name == "get_widget":
        return "GET", f"/api/v1/widgets/{int(args['widget_id'])}", None
    if name == "list_widget_types":
        return "GET", "/api/v1/widget-types", None
    if name == "save_widget":
        body = _pick(args, ("title", "config"))
        if args.get("widget_id"):
            return "POST", f"/api/v1/widgets/{int(args['widget_id'])}/update", body
        body["type"] = args["type"]
        return "POST", "/api/v1/widgets", body
    if name == "life_today":
        return "GET", "/api/v1/life/today", None
    if name == "life_ingest":
        body = {k: args[k] for k in ("entries", "records") if k in args}
        return "POST", "/api/v1/life/ingest", body
    if name == "search_pages":
        return "GET", "/api/v1/pages" + _page_list_query(args, since_key="updated_since"), None
    if name == "list_changed_pages":
        since = args.get("since") or args.get("updated_since")
        if not isinstance(since, str) or since.strip() == "":
            raise ValueError("since is required, as YYYY-MM-DD or a timestamp.")
        return "GET", "/api/v1/pages" + _page_list_query(args, since_key="since"), None
    if name == "pages_changed_since":
        since = args.get("timestamp") or args.get("since") or args.get("updated_since")
        if not isinstance(since, str) or since.strip() == "":
            raise ValueError("timestamp is required, as YYYY-MM-DD or a timestamp.")
        query = {"timestamp": since.strip()}
        if args.get("include_archived") is True:
            query["include_archived"] = "1"
        if args.get("folder_id") not in (None, ""):
            query["folder_id"] = str(int(args["folder_id"]))
        if isinstance(args.get("folder"), str) and args["folder"].strip() != "":
            query["folder"] = args["folder"].strip()
        if isinstance(args.get("last_editor"), str) and args["last_editor"].strip() != "":
            query["last_editor"] = args["last_editor"].strip()
        limit = _page_list_limit(args)
        if limit is not None:
            query["limit"] = str(limit)
        if args.get("offset") not in (None, ""):
            query["offset"] = str(int(args["offset"]))
        if args.get("all") is True:
            query["all"] = "1"
        return "GET", "/api/v1/pages/changed?" + urlencode(query), None
    if name == "get_page":
        if args.get("include_body") is False:
            return _page_meta(args)
        return _read_page(args)
    if name == "page_version_diff":
        return "GET", f"/api/v1/pages/{int(args['page_id'])}/revisions/{int(args['version'])}", None
    if name == "write_page":
        body = {k: args[k] for k in ("title", "body", "kind", "folder_id", "folder", "expected_updated_at", "expected_version") if k in args}
        if "expected_version" in body and (isinstance(body["expected_version"], bool) or not isinstance(body["expected_version"], int) or body["expected_version"] < 1):
            raise ValueError("expected_version must be a positive integer.")
        if "expected_updated_at" in body and (not isinstance(body["expected_updated_at"], str) or body["expected_updated_at"].strip() == ""):
            raise ValueError("expected_updated_at must be the updated_at from the page you read.")
        if args.get("page_id"):
            return "POST", f"/api/v1/pages/{int(args['page_id'])}/update", body
        return "POST", "/api/v1/pages", body
    if name == "append_page":
        page_id = args.get("page_id")
        text = args.get("text")
        if isinstance(page_id, bool) or not isinstance(page_id, int) or page_id < 1:
            raise ValueError("page_id must be a positive id.")
        if not isinstance(text, str) or text.strip() == "":
            raise ValueError("text is required.")
        body = {"page_id": page_id, "text": text}
        if "under_heading" in args:
            heading = args["under_heading"]
            if not isinstance(heading, str) or heading.strip() == "":
                raise ValueError("under_heading must be the markdown heading text.")
            body["under_heading"] = heading.strip()
        if "under_subheading" in args:
            sub = args["under_subheading"]
            if not isinstance(sub, str) or sub.strip() == "":
                raise ValueError("under_subheading must be the markdown heading text.")
            body["under_subheading"] = sub.strip()
        if isinstance(args.get("position"), str) and args["position"].strip() != "":
            body["position"] = args["position"].strip()
        _copy_page_flags(args, body)
        for key in ("create_heading", "dedupe"):
            if key in args:
                body[key] = _strict_bool(args[key], key)
        if "expected_version" in args:
            version = args["expected_version"]
            if isinstance(version, bool) or not isinstance(version, int) or version < 1:
                raise ValueError("expected_version must be a positive integer.")
            body["expected_version"] = version
        return "POST", "/api/v1/pages/append", body
    if name == "changelog_add":
        bot = args.get("bot")
        folder = args.get("folder")
        text = args.get("text")
        if not isinstance(bot, str) or bot.strip() == "":
            raise ValueError("bot is required.")
        if not isinstance(folder, str) or folder.strip() == "":
            raise ValueError("folder is required.")
        if not isinstance(text, str) or text.strip() == "":
            raise ValueError("text is required.")
        body = {"bot": bot.strip(), "folder": folder.strip(), "text": text.strip()}
        if args.get("page_id") not in (None, ""):
            page_id = args["page_id"]
            if isinstance(page_id, bool) or not isinstance(page_id, int) or page_id < 1:
                raise ValueError("page_id must be a positive id.")
            body["page_id"] = page_id
        if "return_body" in args:
            body["return_body"] = _strict_bool(args["return_body"], "return_body")
        return "POST", "/api/v1/pages/changelog", body
    if name == "changelog_archive":
        body: dict[str, Any] = {}
        before = args.get("before")
        days = args.get("days")
        if isinstance(before, str) and before.strip() != "":
            if re.fullmatch(r"\d{4}-\d{2}-\d{2}", before.strip()) is None:
                raise ValueError("before must be YYYY-MM-DD.")
            body["before"] = before.strip()
        elif isinstance(days, int) and not isinstance(days, bool) and days >= 1:
            body["days"] = days
        else:
            raise ValueError("before must be YYYY-MM-DD, or days a positive day count.")
        if "confirm" in args:
            body["confirm"] = _strict_bool(args["confirm"], "confirm")
        if isinstance(args.get("plan_token"), str) and args["plan_token"].strip() != "":
            body["plan_token"] = args["plan_token"].strip()
        if args.get("page_id") not in (None, ""):
            page_id = args["page_id"]
            if isinstance(page_id, bool) or not isinstance(page_id, int) or page_id < 1:
                raise ValueError("page_id must be a positive id.")
            body["page_id"] = page_id
        return "POST", "/api/v1/pages/changelog-archive", body
    if name == "patch_page":
        body = _patch_body(args)
        if args.get("mode") == "replace" and "expected_version" in args:
            version = args["expected_version"]
            if isinstance(version, bool) or not isinstance(version, int) or version < 1:
                raise ValueError("expected_version must be a positive integer.")
            body["expected_version"] = version
        return "POST", "/api/v1/pages/patch", body
    if name == "search_tools":
        query = args.get("query")
        if not isinstance(query, str) or query.strip() == "":
            raise ValueError("query is required.")
        return "GET", "/api/v1/pages?limit=1", None
    if name == "get_section":
        heading = args.get("heading")
        if not isinstance(heading, str) or heading.strip() == "":
            raise ValueError("heading is required.")
        query = {"heading": heading.strip()}
        if args.get("page_id") not in (None, ""):
            query["page_id"] = int(args["page_id"])
        if isinstance(args.get("title"), str) and args["title"].strip() != "":
            query["title"] = args["title"].strip()
        if isinstance(args.get("slug"), str) and args["slug"].strip() != "":
            query["slug"] = args["slug"].strip()
        if "page_id" not in query and "title" not in query and "slug" not in query:
            raise ValueError("page_id, title, or slug is required.")
        return "GET", "/api/v1/pages/section?" + urlencode(query), None
    if name == "broken_links":
        query = ""
        if args.get("page_id") not in (None, ""):
            query = "?page_id=" + str(int(args["page_id"]))
        return "GET", "/api/v1/pages/broken-links" + query, None
    if name == "append_pages":
        items = args.get("items")
        if not isinstance(items, list) or items == []:
            raise ValueError("items must be a non-empty list.")
        return "POST", "/api/v1/pages/append-batch", {"items": items}
    if name == "log_and_changelog":
        body = {k: args[k] for k in ("page_id", "text", "under_heading", "bot", "folder", "changelog", "dedupe", "expected_version") if k in args}
        return "POST", "/api/v1/pages/log-changelog", body
    if name == "move_section":
        body = _page_body(args)
        heading = args.get("heading")
        if not isinstance(heading, str) or heading.strip() == "":
            raise ValueError("heading is required.")
        body["heading"] = heading.strip()
        if isinstance(args.get("before_heading"), str) and args["before_heading"].strip() != "":
            body["before_heading"] = args["before_heading"].strip()
        if "expected_version" in args:
            body["expected_version"] = args["expected_version"]
        _copy_page_flags(args, body)
        return "POST", "/api/v1/pages/move-section", body
    if name == "reorder_sections":
        body = _page_body(args)
        if "order" in args:
            if not isinstance(args["order"], list):
                raise ValueError("order must be a list of headings.")
            body["order"] = args["order"]
        if "reverse" in args:
            body["reverse"] = _strict_bool(args["reverse"], "reverse")
        if "expected_version" in args:
            body["expected_version"] = args["expected_version"]
        _copy_page_flags(args, body)
        return "POST", "/api/v1/pages/reorder-sections", body
    if name == "vault_find_replace":
        return "POST", "/api/v1/pages/find-replace", _find_replace_body(args)
    if name == "archive_page":
        return "POST", "/api/v1/pages/archive", _page_body(args)
    if name == "unarchive_page":
        return "POST", "/api/v1/pages/unarchive", _page_body(args)
    if name == "list_folders":
        return "GET", "/api/v1/pages/folders", None
    if name == "list_folder_contents":
        return "GET", "/api/v1/pages/folders/contents" + _folder_query(args), None
    if name == "create_folder":
        body = {"name": args["name"]}
        if "parent_id" in args:
            body["parent_id"] = args["parent_id"]
        return "POST", "/api/v1/pages/folders", body
    if name == "rename_folder":
        return "POST", f"/api/v1/pages/folders/{int(args['folder_id'])}", {"name": args["name"]}
    if name == "move_folder":
        return "POST", f"/api/v1/pages/folders/{int(args['folder_id'])}/move", {"parent_id": args.get("parent_id")}
    if name == "delete_folder":
        body = {"move_contents": bool(args["move_contents"])} if "move_contents" in args else {}
        return "POST", f"/api/v1/pages/folders/{int(args['folder_id'])}/delete", body
    if name == "move_page":
        body = {k: args[k] for k in ("folder_id", "folder") if k in args}
        return "POST", f"/api/v1/pages/{int(args['page_id'])}/move", body
    if name == "get_backlinks":
        return "GET", f"/api/v1/pages/{int(args['page_id'])}/backlinks", None
    if name == "list_child_pages":
        return "GET", f"/api/v1/pages/{int(args['page_id'])}/children", None
    if name == "set_page_parent":
        if "parent_id" not in args:
            raise ValueError("parent_id is required. Use null for the top level.")
        return "POST", f"/api/v1/pages/{int(args['page_id'])}/parent", {"parent_id": args.get("parent_id")}
    if name == "favorite_page":
        return "POST", f"/api/v1/pages/{int(args['page_id'])}/favorite", {"favorite": True}
    if name == "unfavorite_page":
        return "POST", f"/api/v1/pages/{int(args['page_id'])}/favorite", {"favorite": False}
    if name == "recent_pages":
        query = {}
        if args.get("limit") is not None:
            query["limit"] = int(args["limit"])
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/pages/recent" + suffix, None
    if name == "upload_page_image":
        filename = args.get("filename")
        encoded = args.get("content_base64")
        if not isinstance(filename, str) or filename.strip() == "":
            raise ValueError("filename is required.")
        if not isinstance(encoded, str) or encoded.strip() == "":
            raise ValueError("content_base64 is required.")
        body = {"filename": filename, "content_base64": encoded}
        if "alt" in args:
            body["alt"] = args["alt"]
        return "POST", "/api/v1/pages/images", body
    if name == "resolve_wikilink":
        link = args.get("link")
        if not isinstance(link, str) or link.strip() == "":
            raise ValueError("link is required, for example [[Page title]].")
        return "GET", "/api/v1/pages/resolve?" + urlencode({"q": link}), None
    if name == "get_money_summary":
        if args.get("range") is True or args.get("from") not in (None, "") or args.get("to") not in (None, ""):
            return "GET", "/api/v1/money/summary" + _query(args, ("from", "to")), None
        if args:
            raise ValueError("get_money_summary accepts from, to, and range.")
        return "GET", "/api/v1/money/overview", None
    if name == "refresh_accounts":
        if args.get("account_id"):
            return "POST", f"/api/v1/money/accounts/{int(args['account_id'])}/refresh", {}
        return "POST", "/api/v1/money/accounts/refresh", {}
    if name == "list_plaid_items":
        return "GET", "/api/v1/money/plaid/items", None
    if name == "get_sync_status":
        return "GET", "/api/v1/money/plaid/status", None
    if name == "set_debt_components":
        body = {}
        for key in ("principal", "unapplied_funds", "late_charges", "fees", "interest"):
            if key in args:
                body[key] = args[key]
        return "POST", f"/api/v1/money/debts/{int(args['debt_id'])}/components", body
    if name == "get_debt_components":
        return "GET", f"/api/v1/money/debts/{int(args['debt_id'])}/components", None
    if name == "add_payment":
        return "POST", "/api/v1/money/payments", _pick(args, ("bill_id", "debt_id", "amount", "status", "due_on", "note", "transaction_id"))
    if name == "update_payment":
        body = _pick(args, ("bill_id", "debt_id", "amount", "status", "due_on", "note", "transaction_id"))
        for key in ("bill_id", "debt_id", "due_on", "note", "transaction_id"):
            if key in args and args[key] is None:
                body[key] = None
        return "POST", f"/api/v1/money/payments/{int(args['payment_id'])}", body
    if name == "list_payments":
        return "GET", "/api/v1/money/payments" + _query(args, ("status", "bill_id", "debt_id")), None
    if name == "add_expected_inflow":
        return "POST", "/api/v1/money/inflows", _pick(args, ("kind", "source", "amount", "expected_on", "status", "note", "transaction_id"))
    if name == "update_expected_inflow":
        body = _pick(args, ("kind", "source", "amount", "expected_on", "status", "note", "transaction_id", "received_on"))
        for key in ("note", "transaction_id", "received_on"):
            if key in args and args[key] is None:
                body[key] = None
        return "POST", f"/api/v1/money/inflows/{int(args['inflow_id'])}", body
    if name == "list_expected_inflows":
        return "GET", "/api/v1/money/inflows" + _query(args, ("status",)), None
    if name == "mark_inflow_received":
        body = _pick(args, ("transaction_id", "received_on"))
        if "transaction_id" in args and args["transaction_id"] is None:
            body["transaction_id"] = None
        return "POST", f"/api/v1/money/inflows/{int(args['inflow_id'])}/received", body
    if name == "get_credit_utilization":
        return "GET", "/api/v1/money/utilization", None
    if name == "list_benefit_pots":
        return "GET", "/api/v1/money/benefit-pots", None
    if name == "save_benefit_pot":
        body = _pick(args, ("pot_id", "kind", "name", "balance", "plan_year", "deadline", "use_it_or_lose_it", "archived"))
        if "deadline" in args and args["deadline"] is None:
            body["deadline"] = None
        if "use_it_or_lose_it" in args and args["use_it_or_lose_it"] is None:
            body["use_it_or_lose_it"] = None
        return "POST", "/api/v1/money/benefit-pots", body
    if name == "set_transaction_category":
        body = {"category": args["category"], "sticky": bool(args.get("sticky", False))}
        return "POST", f"/api/v1/money/transactions/{int(args['transaction_id'])}/category", body
    if name == "revert_transaction_category":
        return "POST", f"/api/v1/money/transactions/{int(args['transaction_id'])}/category/revert", {
            "drop_rule": bool(args.get("drop_rule", False)),
        }
    if name == "set_eaten_on":
        if "eaten_on" not in args:
            raise ValueError("eaten_on is required. Use null to clear it.")
        return "POST", f"/api/v1/money/transactions/{int(args['transaction_id'])}/eaten-on", {"eaten_on": args["eaten_on"]}
    if name == "get_food_week_totals":
        return "GET", "/api/v1/money/food-week" + _query(args, ("week_start",)), None
    if name == "get_money_options":
        return "GET", "/api/v1/money/options", None
    if name == "save_money_options":
        return "POST", "/api/v1/money/options", _pick(args, ("stale_hours", "groceries_weekly", "eating_out_weekly", "floor_amount", "floor_account_id"))
    if name == "list_accounts":
        return "GET", "/api/v1/money/accounts", None
    if name == "save_account":
        body = {k: args[k] for k in ("name", "kind", "balance", "credit_limit", "available_credit", "last4") if k in args}
        if args.get("account_id"):
            return "POST", f"/api/v1/money/accounts/{int(args['account_id'])}/update", body
        return "POST", "/api/v1/money/accounts", body
    if name == "archive_account":
        return "POST", f"/api/v1/money/accounts/{int(args['account_id'])}/archive", {}
    if name == "add_transactions":
        if "transactions" in args:
            return "POST", "/api/v1/money/transactions/bulk", {"transactions": args["transactions"]}
        return "POST", "/api/v1/money/transactions", _pick(args, ("account_id", "amount", "date", "payee", "category", "note", "dedupe_key", "eaten_on"))
    if name == "list_transactions":
        query = {key: args[key] for key in ("from", "to", "category", "account", "limit") if args.get(key) not in (None, "")}
        if args.get("include_replaced"):
            query["include_replaced"] = "true"
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/money/transactions" + suffix, None
    if name == "replace_pending_transaction":
        return "POST", f"/api/v1/money/transactions/{int(args['pending_id'])}/replace", {"posted_id": int(args["posted_id"])}
    if name == "restore_pending_transaction":
        return "POST", f"/api/v1/money/transactions/{int(args['pending_id'])}/restore", {}
    if name == "import_money":
        return "POST", "/api/v1/money/import", {"csv": args["csv"]}
    if name == "get_budget":
        query = {}
        if args.get("year") is not None:
            query["year"] = int(args["year"])
        if args.get("month") is not None:
            query["month"] = int(args["month"])
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/money/budget" + suffix, None
    if name == "set_budget_line":
        body = {k: args[k] for k in ("year", "month", "category", "amount", "due_day") if k in args}
        return "POST", "/api/v1/money/budget", body
    if name == "get_debts":
        return "GET", "/api/v1/money/debts", None
    if name == "create_debt":
        body = {k: args[k] for k in (
            "name", "last4", "balance", "credit_limit", "apr_percent", "minimum_payment",
            "due_day", "payoff_order", "notes", "account_id",
        ) if k in args}
        return "POST", "/api/v1/money/debts", body
    if name == "update_debt":
        body = {k: args[k] for k in (
            "name", "last4", "balance", "credit_limit", "apr", "apr_percent", "minimum",
            "minimum_payment", "due_day", "payoff_order", "notes", "account_id",
        ) if k in args}
        return "POST", f"/api/v1/money/debts/{int(args['debt_id'])}", body
    if name == "archive_debt":
        return "POST", f"/api/v1/money/debts/{int(args['debt_id'])}/archive", {}
    if name == "delete_debt":
        return "POST", f"/api/v1/money/debts/{int(args['debt_id'])}/delete", {}
    if name == "get_sinking_funds":
        return "GET", "/api/v1/money/sinking-funds", None
    if name == "create_sinking_fund":
        body = {k: args[k] for k in ("name", "target_amount", "balance", "due_on", "notes") if k in args}
        return "POST", "/api/v1/money/sinking-funds", body
    if name == "update_sinking_fund":
        body = {k: args[k] for k in ("target", "balance", "due_on", "notes") if k in args}
        return "POST", f"/api/v1/money/sinking-funds/{int(args['sinking_fund_id'])}", body
    if name == "archive_sinking_fund":
        return "POST", f"/api/v1/money/sinking-funds/{int(args['sinking_fund_id'])}/archive", {}
    if name == "list_bills":
        return "GET", "/api/v1/money/bills", None
    if name == "get_bill":
        return "GET", f"/api/v1/money/bills/{int(args['bill_id'])}", None
    if name == "create_bill":
        body = {k: args[k] for k in (
            "name", "amount", "estimated", "cadence", "due_day", "due_month", "anchor_on",
            "pay_from_account_id", "pay_from_label", "autopay", "debt_id", "category_id",
            "statement_min", "default_notice", "cancelled_charging", "notes",
        ) if k in args}
        return "POST", "/api/v1/money/bills", body
    if name == "update_bill":
        body = {k: args[k] for k in (
            "name", "amount", "estimated", "cadence", "due_day", "due_month", "anchor_on",
            "pay_from_account_id", "pay_from_label", "autopay", "debt_id", "category_id",
            "statement_min", "default_notice", "cancelled_charging", "notes",
        ) if k in args}
        return "POST", f"/api/v1/money/bills/{int(args['bill_id'])}", body
    if name == "archive_bill":
        return "POST", f"/api/v1/money/bills/{int(args['bill_id'])}/archive", {}
    if name == "mark_bill_paid":
        body = {k: args[k] for k in ("status", "paid", "cycle_due_on", "paid_on", "amount", "note", "transaction_id") if k in args}
        return "POST", f"/api/v1/money/bills/{int(args['bill_id'])}/paid", body
    if name == "list_envelopes":
        return "GET", "/api/v1/money/envelopes", None
    if name == "get_envelope":
        return "GET", f"/api/v1/money/envelopes/{int(args['envelope_id'])}", None
    if name == "create_envelope":
        body = {k: args[k] for k in (
            "name", "job_type", "target_amount", "funded_amount", "target_on", "account_id", "notes",
        ) if k in args}
        return "POST", "/api/v1/money/envelopes", body
    if name == "update_envelope":
        body = {k: args[k] for k in (
            "name", "job_type", "target_amount", "funded_amount", "target_on", "account_id", "notes",
        ) if k in args}
        return "POST", f"/api/v1/money/envelopes/{int(args['envelope_id'])}", body
    if name == "update_envelope_funded":
        return "POST", f"/api/v1/money/envelopes/{int(args['envelope_id'])}/funded", {"funded_amount": args["funded_amount"]}
    if name == "archive_envelope":
        return "POST", f"/api/v1/money/envelopes/{int(args['envelope_id'])}/archive", {}
    if name == "get_payday_pressure":
        return "GET", "/api/v1/money/payday-pressure", None
    if name == "save_payday":
        body = {k: args[k] for k in ("cadence", "anchor_on", "next_on", "paycheck_amount", "living_float") if k in args}
        return "POST", "/api/v1/money/payday", body
    if name == "propose_envelope_assignment":
        body = {k: args[k] for k in ("envelope_id", "amount", "payday_on") if k in args}
        return "POST", "/api/v1/money/envelopes/propose", body
    if name == "set_category_cap":
        body = {k: args[k] for k in ("category", "weekly_cap", "monthly_cap", "effective_from") if k in args}
        return "POST", "/api/v1/money/category-caps", body
    if name == "add_net_worth_snapshot":
        body = {k: args[k] for k in ("date", "net_worth", "breakdown") if k in args}
        return "POST", "/api/v1/money/snapshots", body
    if name == "add_credit_score":
        body = {k: args[k] for k in ("date", "score", "utilization") if k in args}
        return "POST", "/api/v1/money/credit-scores", body
    if name == "weekly_review":
        write = bool(args["write_page"]) if "write_page" in args else False
        return "POST", "/api/v1/money/weekly-review", {"write_page": write}
    if name == "get_audit_log":
        query = {}
        for key in ("since", "until", "actor", "tool", "entity"):
            if args.get(key) not in (None, ""):
                query[key] = args[key]
        if args.get("source") and "actor" not in query:
            query["actor"] = args["source"]
        if args.get("entity_id") is not None:
            query["entity_id"] = int(args["entity_id"])
        if args.get("limit") is not None:
            query["limit"] = int(args["limit"])
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/audit/log" + suffix, None
    if name == "list_todos":
        return "GET", "/api/v1/todos/items" + _query(args, ("category", "status", "due_before", "due_after", "priority", "project", "tag", "overdue", "completed_within_days", "limit")), None
    if name == "create_todo":
        body = {k: args[k] for k in ("title", "category", "due_date", "notes", "priority", "project", "tags") if k in args}
        return "POST", "/api/v1/todos/items", body
    if name == "update_todo":
        body = {k: args[k] for k in ("title", "category", "due_date", "notes", "priority", "project", "tags") if k in args}
        return "POST", f"/api/v1/todos/items/{int(args['todo_id'])}", body
    if name == "complete_todo":
        body = {"reopen": bool(args["reopen"])} if "reopen" in args else {}
        return "POST", f"/api/v1/todos/items/{int(args['todo_id'])}/complete", body
    if name == "list_todo_categories":
        return "GET", "/api/v1/todos/categories", None
    if name == "create_todo_category":
        return "POST", "/api/v1/todos/categories", {"name": args["name"]}
    if name == "list_shopping_lists":
        return "GET", "/api/v1/shopping/lists", None
    if name == "create_shopping_list":
        return "POST", "/api/v1/shopping/lists", {"name": args["name"]}
    if name == "list_shopping_items":
        return "GET", "/api/v1/shopping/items" + _query(args, (
            "list_id", "include_bought", "clear_hours", "include_deferred",
            "order_wave", "needed_by", "needed_before", "needed_after",
        )), None
    if name == "add_shopping_items":
        return "POST", "/api/v1/shopping/items", {"list_id": int(args["list_id"]), "items": args["items"]}
    if name == "update_shopping_item":
        body = {
            key: args[key]
            for key in (
                "list_id", "name", "quantity", "unit", "store", "category", "notes",
                "source", "dedupe_key", "needed_by", "order_wave", "trip_id",
            )
            if key in args
        }
        return "POST", f"/api/v1/shopping/items/{int(args['item_id'])}", body
    if name == "check_shopping_item":
        body = {} if "bought" not in args else {"bought": bool(args["bought"])}
        return "POST", f"/api/v1/shopping/items/{int(args['item_id'])}/check", body
    if name == "remove_shopping_item":
        return "POST", f"/api/v1/shopping/items/{int(args['item_id'])}/delete", {}
    if name == "clear_bought":
        if args.get("list_id"):
            return "POST", f"/api/v1/shopping/lists/{int(args['list_id'])}/clear-bought", {}
        return "POST", "/api/v1/shopping/clear-bought", {}
    if name == "log_call":
        return "POST", "/api/v1/calls", _call_body(args)
    if name == "get_call":
        return "GET", f"/api/v1/calls/{int(args['call_id'])}", None
    if name == "update_call":
        return "POST", f"/api/v1/calls/{int(args['call_id'])}", _call_body(args)
    if name == "set_call_status":
        body = {"status": args["status"]}
        if "return_needed" in args:
            body["return_needed"] = bool(args["return_needed"])
        return "POST", f"/api/v1/calls/{int(args['call_id'])}/status", body
    if name == "link_call_todo":
        todo = args.get("todo_id")
        return "POST", f"/api/v1/calls/{int(args['call_id'])}/todo", {"todo_id": todo}
    if name == "list_calls":
        if args.get("search") is True or args.get("q") not in (None, ""):
            return "GET", "/api/v1/calls/query" + _query(args, ("q", "limit")), None
        return "GET", "/api/v1/calls" + _query(args, ("status", "category", "urgency", "return_needed", "from", "to", "phone", "handled_by", "placed_by", "outcome", "contact_id", "limit")), None
    if name == "call_stats":
        return "GET", "/api/v1/calls/stats", None
    if name == "lookup_caller":
        return "GET", "/api/v1/calls/lookup" + _query(args, ("phone",)), None
    if name == "list_contacts":
        q = args.get("q")
        if q not in (None, ""):
            if not isinstance(q, str) or len(q.strip()) < 2:
                raise ValueError("q must be text.")
            return "GET", "/api/v1/calls/contacts/find?" + urlencode({"q": q.strip()}), None
        return "GET", "/api/v1/calls/contacts", None
    if name == "upsert_contact":
        if args.get("insert_only") is True:
            insert = {key: args[key] for key in args if key != "insert_only"}
            return "POST", "/api/v1/calls/contacts/add", _contact(insert, creating=True)
        keys = tuple(_CONTACT_PROPS) + ("contact_id",)
        body = {key: args[key] for key in keys if key in args}
        if "contact_id" in body and "id" not in body:
            body["id"] = body.pop("contact_id")
        elif "contact_id" in body:
            body.pop("contact_id")
        return "POST", "/api/v1/calls/contacts", body
    if name == "list_vetted_agencies":
        return "GET", "/api/v1/calls/agencies", None
    if name == "upsert_vetted_agency":
        return "POST", "/api/v1/calls/agencies", _pick(args, tuple(_AGENCY_PROPS))
    if name == "get_dashboard_summary":
        return "GET", "/api/v1/money/dashboard", None
    if name == "invest_scorecard":
        return "GET", "/api/v1/invest/scorecard", None
    if name == "dashboard":
        method = str(args.get("method") or "").upper()
        if method not in ("GET", "POST"):
            raise ValueError("method must be GET or POST.")
        path = _api_path(str(args.get("path") or ""), args.get("query"))
        if method == "GET":
            return method, path, None
        raw_body = args.get("body")
        if raw_body is None:
            raw_body = {}
        if not isinstance(raw_body, dict):
            raise ValueError("body must be an object.")
        return method, path, raw_body
    if name == "list_tracked_subreddits":
        return "GET", "/api/v1/reddit/subs", None
    if name == "add_tracked_subreddit":
        body = {k: args[k] for k in ("name", "sort", "include", "exclude") if k in args}
        return "POST", "/api/v1/reddit/subs", body
    if name == "remove_tracked_subreddit":
        return "POST", "/api/v1/reddit/subs/remove", {"name": args["name"]}
    if name == "get_reddit_posts":
        query = {}
        for key in ("subreddit", "since", "keyword"):
            if args.get(key):
                query[key] = args[key]
        if "min_score" in args and args["min_score"] is not None:
            query["min_score"] = int(args["min_score"])
        if args.get("limit"):
            query["limit"] = int(args["limit"])
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/reddit/posts" + suffix, None
    if name == "get_reddit_post_comments":
        query = ("?limit=" + str(int(args["limit"]))) if args.get("limit") else ""
        return "GET", f"/api/v1/reddit/posts/{args['post_id']}/comments" + query, None
    if name == "get_food_preferences":
        if args:
            raise ValueError("get_food_preferences takes no arguments.")
        return "GET", "/api/v1/shopping/preferences", None
    if name == "list_pantry_units":
        if args:
            raise ValueError("list_pantry_units takes no arguments.")
        return "GET", "/api/v1/pantry/units", None
    if name == "list_pantry":
        return "GET", "/api/v1/pantry/lots" + _query(args, ("location", "category", "status", "search", "expiring_within_days", "soon_days")), None
    if name == "get_product_by_upc":
        external = "1" if args.get("external") is True else "0"
        return "GET", "/api/v1/pantry/products/upc/" + quote(str(args["upc"]), safe="") + "?external=" + external, None
    if name == "upsert_product":
        return "POST", "/api/v1/pantry/products", _pick(args, (
            "product_id", "upc", "name", "brand", "category", "default_size", "default_unit",
            "units_per_package", "piece_unit",
            "shelf_life_pantry_days", "shelf_life_fridge_days", "shelf_life_freezer_days",
            "opened_life_days", "min_on_hand", "image_url", "notes",
        ))
    if name == "list_products":
        return "GET", "/api/v1/pantry/products" + _query(args, ("search",)), None
    if name == "add_pantry_items":
        return "POST", "/api/v1/pantry/lots", {"items": args["items"]}
    if name == "consume_pantry_item":
        return "POST", "/api/v1/pantry/consume", _pick(args, ("name", "upc", "lot_id", "quantity"))
    if name == "split_or_move_lot":
        body = _pick(args, ("location", "quantity", "reset_use_by", "pieces"))
        return "POST", f"/api/v1/pantry/lots/{int(args['lot_id'])}/split", body
    if name == "open_lot":
        return "POST", f"/api/v1/pantry/lots/{int(args['lot_id'])}/open", {}
    if name == "dispose_lots":
        if args.get("disposition") == "tossed" and args.get("reason") in (None, "") and args.get("status") in (None, ""):
            if args.get("lot_id") and not args.get("lot_ids"):
                return "POST", f"/api/v1/pantry/lots/{int(args['lot_id'])}/toss", {}
            ids = args.get("lot_ids") or ([int(args["lot_id"])] if args.get("lot_id") else [])
            return "POST", "/api/v1/pantry/purge", {"lot_ids": ids}
        status = args.get("status") or args.get("disposition")
        if status not in ("tossed", "eaten"):
            raise ValueError("status must be tossed or eaten.")
        reason = args.get("reason")
        if not isinstance(reason, str) or reason.strip() == "":
            raise ValueError("reason is required.")
        ids = args.get("lot_ids")
        if not isinstance(ids, list) or not ids:
            raise ValueError("lot_ids must list at least one lot.")
        return "POST", "/api/v1/pantry/lots/disposition", {
            "lot_ids": [int(lot_id) for lot_id in ids],
            "status": status,
            "reason": reason.strip(),
        }
    if name == "adjust_lot":
        body = _pick(args, ("quantity", "location", "unit", "qty_level", "use_by", "best_by", "store", "purchased_at", "reset_use_by"))
        return "POST", f"/api/v1/pantry/lots/{int(args['lot_id'])}", body
    if name == "expiring_items":
        return "GET", "/api/v1/pantry/expiring" + _query(args, ("days",)), None
    if name == "past_shelf_life":
        return "GET", "/api/v1/pantry/past-shelf-life" + _query(args, ("days",)), None
    if name == "low_stock":
        if args.get("add_to_shopping_list") is True:
            body = {}
            if args.get("list_id"):
                body["list_id"] = int(args["list_id"])
            return "POST", "/api/v1/pantry/low-stock", body
        return "GET", "/api/v1/pantry/low-stock", None
    if name == "pantry_stats":
        return "GET", "/api/v1/pantry/stats" + _query(args, ("from", "to")), None
    if name == "import_order":
        return "POST", "/api/v1/pantry/import-order", _pick(args, ("store", "order_ref", "purchased_at", "items", "text", "csv", "json", "dry_run"))
    if name == "list_recipes":
        unknown = set(args) - {"meal_prep"}
        if unknown:
            raise ValueError("list_recipes accepts only meal_prep.")
        query = {}
        if "meal_prep" in args and args["meal_prep"] is not None:
            if not isinstance(args["meal_prep"], bool):
                raise ValueError("meal_prep must be true or false.")
            query["meal_prep"] = "1" if args["meal_prep"] else "0"
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/pantry/recipes" + suffix, None
    if name == "upsert_recipe":
        if args.get("recipe_id") not in (None, "") and args.get("_replace") is True:
            body = _recipe_body(args, ("name", "notes", "ingredients", "servings", "keeps_days", "meal_prep", "protein_g"))
            return "POST", f"/api/v1/pantry/recipes/{int(args['recipe_id'])}", body
        return "POST", "/api/v1/pantry/recipes", _recipe_body(args, ("recipe_id", "name", "notes", "ingredients", "servings", "keeps_days", "meal_prep", "protein_g"))
    if name == "update_pantry_category":
        body = {key: args[key] for key in ("category", "pantry_days", "fridge_days", "freezer_days", "opened_days") if key in args}
        return "POST", "/api/v1/pantry/categories", body
    if name == "update_pantry_product":
        body = {
            key: args[key]
            for key in ("shelf_life_pantry_days", "shelf_life_fridge_days", "shelf_life_freezer_days", "opened_life_days")
            if key in args
        }
        return "POST", f"/api/v1/pantry/products/{int(args['product_id'])}", body
    if name == "what_can_i_make":
        if args:
            raise ValueError("what_can_i_make takes no arguments.")
        return "GET", "/api/v1/pantry/what-can-i-make", None
    if name == "list_meal_components":
        query: dict[str, Any] = {}
        if args.get("category"):
            query["category"] = _meal_category(args["category"])
        if "on_hand" in args and args["on_hand"] is not None:
            if not isinstance(args["on_hand"], bool):
                raise ValueError("on_hand must be true or false.")
            query["on_hand"] = "1" if args["on_hand"] else "0"
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/pantry/meals/components" + suffix, None
    if name == "add_meal_component":
        return "POST", "/api/v1/pantry/meals/components", _meal_kept(args, ("name", "category", "product_id", "notes", "source"))
    if name == "update_meal_component":
        body = _meal_kept(args, ("name", "category", "product_id", "notes", "source"))
        return "POST", f"/api/v1/pantry/meals/components/{int(args['component_id'])}", body
    if name == "remove_meal_component":
        return "POST", f"/api/v1/pantry/meals/components/{int(args['component_id'])}/remove", {}
    if name == "add_meal_pairing":
        return "POST", "/api/v1/pantry/meals/pairings", _meal_kept(
            args, ("component_a_id", "component_a", "component_b_id", "component_b", "score", "note", "source")
        )
    if name == "remove_meal_pairing":
        return "POST", "/api/v1/pantry/meals/pairings/remove", _meal_kept(
            args, ("component_a_id", "component_a", "component_b_id", "component_b")
        )
    if name == "list_meal_pairings":
        return "GET", f"/api/v1/pantry/meals/components/{int(args['component_id'])}/pairings", None
    if name == "suggest_meal":
        query = {}
        picks = args.get("picks") or []
        if picks:
            if not isinstance(picks, list) or any(isinstance(pick, bool) or not isinstance(pick, int) or pick < 1 for pick in picks):
                raise ValueError("picks must be a list of component ids.")
            query["picks"] = ",".join(str(pick) for pick in picks)
        if "on_hand_only" in args and args["on_hand_only"] is not None:
            if not isinstance(args["on_hand_only"], bool):
                raise ValueError("on_hand_only must be true or false.")
            query["on_hand_only"] = "1" if args["on_hand_only"] else "0"
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/pantry/meals" + suffix, None
    if name == "plan_meal_prep":
        body = _prep_body(args)
        query = {}
        query["servings"] = body["servings"]
        if body.get("recipe_id"):
            query["recipe_id"] = body["recipe_id"]
        if body.get("picks"):
            query["picks"] = ",".join(str(pick) for pick in body["picks"])
        if body.get("name"):
            query["name"] = body["name"]
        return "GET", "/api/v1/pantry/meals/prep?" + urlencode(query), None
    if name == "deploy_status":
        if args:
            raise ValueError("deploy_status takes no arguments.")
        return "GET", "/api/v1/system/deploy/status", None
    if name == "deploy_log":
        unknown = set(args) - {"job_id"}
        if unknown:
            raise ValueError("deploy_log accepts only job_id.")
        job = args.get("job_id")
        if job not in (None, ""):
            if not isinstance(job, str) or re.fullmatch(r"[0-9a-f]{32}", job) is None:
                raise ValueError("job_id must be 32 lowercase hex characters.")
            return "GET", "/api/v1/system/deploy/log?job_id=" + job, None
        return "GET", "/api/v1/system/deploy/log", None
    if name == "deploy_update":
        unknown = set(args) - {"confirm_sha", "dry_run"}
        if unknown:
            raise ValueError("deploy_update accepts only confirm_sha and dry_run.")
        sha = args.get("confirm_sha")
        if not isinstance(sha, str) or re.fullmatch(r"[0-9a-f]{40}", sha) is None:
            raise ValueError("confirm_sha must be 40 lowercase hex characters.")
        body: dict[str, Any] = {"confirm_sha": sha}
        if "dry_run" in args:
            if not isinstance(args["dry_run"], bool):
                raise ValueError("dry_run must be true or false.")
            body["dry_run"] = args["dry_run"]
        return "POST", "/api/v1/system/deploy", body
    if name == "search":
        query = {"q": args["q"]}
        if args.get("include"):
            query["include"] = ",".join(str(name) for name in args["include"])
        if args.get("exclude"):
            query["exclude"] = ",".join(str(name) for name in args["exclude"])
        return "GET", "/api/v1/search?" + urlencode(query), None
    mapped = resolve_spotify(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_ollama(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_assist(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_fs(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_repo(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_agent(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_platform(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_handoff(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_project(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_board(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_stock_sheet(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_host(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_wakehub(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_homelab(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_fitness(name, args)
    if mapped is not None:
        return mapped
    mapped = resolve_gap(name, args)
    if mapped is not None:
        return mapped
    if name == "list_digest_items":
        query = {}
        if args.get("product"):
            query["product"] = args["product"]
        if args.get("since"):
            query["since"] = args["since"]
        if args.get("q"):
            query["q"] = args["q"]
        if args.get("unread") is True:
            query["unread"] = "1"
        if args.get("limit"):
            query["limit"] = int(args["limit"])
        if args.get("offset"):
            query["offset"] = int(args["offset"])
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/digest/items" + suffix, None
    if name == "mark_digest_read":
        if args:
            raise ValueError("mark_digest_read takes no arguments.")
        return "POST", "/api/v1/digest/read", {}
    if name == "digest_sources":
        action = str(args.get("action") or "list")
        if action == "list":
            return "GET", "/api/v1/digest/sources", None
        if action == "add":
            return "POST", "/api/v1/digest/sources", _pick(args, ("product", "label", "url"))
        if action == "disable":
            return "POST", f"/api/v1/digest/sources/{int(args['source_id'])}/disable", {}
        raise ValueError("action must be list, add, or disable.")
    if name == "digest_check_now":
        if args:
            raise ValueError("digest_check_now takes no arguments.")
        return "POST", "/api/v1/digest/check", {}
    if name == "digest_compare":
        return "GET", "/api/v1/digest/compare" + _query(args, ("product", "from_date", "to_date", "from_version", "to_version")), None
    raise ValueError(f"Unknown tool {name}")


def _result(text: str, is_error: bool = False) -> dict[str, Any]:
    return {"content": [{"type": "text", "text": text}], "isError": is_error}


def _picture(text: str) -> dict[str, Any] | None:
    """A camera's answer as a picture the model can see, in place of base64 text."""
    try:
        answer = json.loads(text)
        image = answer["image"]
        shown = {"type": "image", "data": str(image["data"]), "mimeType": str(image["type"])}
        return {"content": [{"type": "text", "text": str(answer["entity_id"])}, shown], "isError": False}
    except (KeyError, TypeError, ValueError):
        return None


class RateDecision:
    """One sliding-window check. retry_after is seconds until a slot frees."""

    def __init__(
        self,
        allowed: bool,
        retry_after: int,
        remaining: int,
        limit: int,
        reset_at: str = "",
        token_remaining: int = 0,
        token_limit: int = 0,
    ) -> None:
        self.allowed = allowed
        self.retry_after = retry_after
        self.remaining = remaining
        self.limit = limit
        self.reset_at = reset_at
        self.token_remaining = token_remaining
        self.token_limit = token_limit

    def payload(self) -> dict[str, Any]:
        return {
            "limit": self.limit,
            "remaining": self.remaining,
            "reset_at": self.reset_at,
            "token_limit": self.token_limit,
            "token_remaining": self.token_remaining,
        }


# Same clamps as ToolPrefs vault fields.
_CALLER_LIMIT = (10, 600, 60)
_TOKEN_LIMIT = (20, 2000, 240)
_WINDOW = (10, 3600, 60)
_LIMITER_KEYS = 4096


def _clamp_limit(value: Any, bounds: tuple[int, int, int]) -> int:
    low, high, default = bounds
    try:
        number = int(value)
    except (TypeError, ValueError):
        return default
    return max(low, min(high, number))


def limiter_identity(authorization: str, token_id: Any = None) -> str:
    """Stable bucket key: PHP token id when known, else the parsed bearer."""
    if isinstance(token_id, bool):
        token_id = None
    if isinstance(token_id, int) and token_id > 0:
        return "id:" + str(token_id)
    if isinstance(token_id, str) and token_id.isdigit() and int(token_id) > 0:
        return "id:" + token_id
    bearer = presented_bearer(authorization)
    if bearer:
        return "b:" + bearer
    return "raw:" + (authorization or "").strip()


class RequestLimiter:
    """Sliding window of tool calls, keyed by caller and by bearer token.

    The raw token is not stored and is not written to the log.
    A caller is the token plus the client name, so two bots sharing a token
    each have their own budget, and the token still has a ceiling.
    """

    def __init__(
        self,
        limit: int = 60,
        window: float = 60.0,
        token_limit: int | None = None,
        max_keys: int = _LIMITER_KEYS,
    ) -> None:
        self.limit = limit
        self.window = window
        self.token_limit = token_limit if token_limit is not None else max(limit * 4, limit)
        self.max_keys = max(2, max_keys)
        self._lock = threading.Lock()
        self._hits: OrderedDict[str, list[float]] = OrderedDict()

    def configure(self, caller_limit: Any = None, token_limit: Any = None, window: Any = None) -> None:
        if caller_limit is not None:
            self.limit = _clamp_limit(caller_limit, _CALLER_LIMIT)
        if token_limit is not None:
            self.token_limit = _clamp_limit(token_limit, _TOKEN_LIMIT)
        if window is not None:
            self.window = float(_clamp_limit(window, _WINDOW))

    def configure_from_payload(self, payload: Any) -> None:
        if not isinstance(payload, dict):
            return
        mcp = payload.get("mcp")
        if not isinstance(mcp, dict):
            return
        self.configure(mcp.get("caller_limit"), mcp.get("token_limit"), mcp.get("window"))

    def allow(
        self,
        authorization: str,
        now: float | None = None,
        caller: str = "",
        token_id: Any = None,
    ) -> RateDecision:
        identity = limiter_identity(authorization, token_id)
        token_key = "t:" + hashlib.sha256(identity.encode("utf-8")).hexdigest()
        caller_key = "c:" + hashlib.sha256((identity + "\n" + (caller or "")).encode("utf-8")).hexdigest()
        moment = time.monotonic() if now is None else now
        with self._lock:
            self._prune(moment)
            caller_hits = [stamp for stamp in self._hits.get(caller_key, []) if moment - stamp < self.window]
            token_hits = [stamp for stamp in self._hits.get(token_key, []) if moment - stamp < self.window]
            blocked = None
            if len(caller_hits) >= self.limit:
                blocked = (caller_hits, self.limit)
            elif len(token_hits) >= self.token_limit:
                blocked = (token_hits, self.token_limit)
            if blocked is not None:
                hits, limit = blocked
                self._remember(caller_key, caller_hits)
                self._remember(token_key, token_hits)
                oldest = hits[0] if hits else moment
                retry_after = max(1, math.ceil(self.window - (moment - oldest)))
                reset_at = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(time.time() + retry_after))
                return RateDecision(False, int(retry_after), 0, self.limit, reset_at, 0, self.token_limit)
            caller_hits.append(moment)
            token_hits.append(moment)
            self._remember(caller_key, caller_hits)
            self._remember(token_key, token_hits)
            oldest = caller_hits[0]
            reset_in = max(1, math.ceil(self.window - (moment - oldest)))
            reset_at = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(time.time() + reset_in))
            return RateDecision(
                True,
                0,
                self.limit - len(caller_hits),
                self.limit,
                reset_at,
                self.token_limit - len(token_hits),
                self.token_limit,
            )

    def _prune(self, moment: float) -> None:
        dead = []
        for key, stamps in self._hits.items():
            kept = [stamp for stamp in stamps if moment - stamp < self.window]
            if kept:
                self._hits[key] = kept
            else:
                dead.append(key)
        for key in dead:
            del self._hits[key]
        while len(self._hits) > self.max_keys:
            self._hits.popitem(last=False)

    def _remember(self, key: str, hits: list[float]) -> None:
        self._hits[key] = hits
        self._hits.move_to_end(key)
        while len(self._hits) > self.max_keys:
            self._hits.popitem(last=False)


# Same areas as PHP Scope::AREAS. The discovery document is served here so a
# connector can read it without a second hop. system:* stays explicit.
OAUTH_AREAS = (
    "metrics", "widgets", "life", "pages", "money", "invest", "search", "reddit",
    "bookmarks", "todos", "projects", "flights", "packages", "stocks", "clipboards", "audit",
    "shopping", "calls", "pantry", "spotify", "ollama", "digest", "agents", "handoffs", "assist",
    "trips", "videos", "findings", "wakehub", "timers", "alerts", "notifications",
    "calendar", "documents",
)
# Homelab scopes are explicit. read, write, and * do not grant them.
HOMELAB_AREAS = ("sonarr", "radarr", "prowlarr", "qbittorrent", "unraid", "jellyfin", "plex")
# health:write, fitness:write, Strava, location, and automations are explicit. read, write, and * still grant health:read and fitness:read.
GUARDED_AREAS = ("health", "strava", "fitness", "location", "automations", "phone")


class RpcReply(dict[str, Any]):
    """JSON-RPC object plus the HTTP status the MCP endpoint should send."""

    http_status: int = 200


def oauth_scopes() -> list[str]:
    scopes: list[str] = []
    for area in OAUTH_AREAS:
        scopes.append(f"{area}:read")
        scopes.append(f"{area}:write")
    scopes.append("spotify:playback")
    for area in HOMELAB_AREAS:
        scopes.append(f"{area}:read")
        scopes.append(f"{area}:write")
    for area in GUARDED_AREAS:
        scopes.append(f"{area}:read")
        scopes.append(f"{area}:write")
    scopes.extend(["system:read", "system:deploy", "pages:bulk"])
    return scopes


def metadata_url(mcp_public_url: str) -> str | None:
    raw = (mcp_public_url or "").strip()
    if not raw:
        return None
    parts = urlparse(raw)
    if parts.scheme not in ("https", "http") or not parts.hostname:
        return None
    origin = f"{parts.scheme}://{parts.hostname}"
    if parts.port:
        origin += f":{parts.port}"
    path = (parts.path or "").strip("/")
    if not path:
        return origin + "/.well-known/oauth-protected-resource"
    return origin + "/.well-known/oauth-protected-resource/" + path


def www_authenticate(mcp_public_url: str) -> str:
    url = metadata_url(mcp_public_url)
    if not url:
        return "Bearer"
    return f'Bearer resource_metadata="{url}"'


def protected_resource_document(resource: str, issuer: str) -> dict[str, Any]:
    return {
        "resource": resource.rstrip("/"),
        "authorization_servers": [issuer.rstrip("/")] if issuer else [],
        "scopes_supported": oauth_scopes(),
        "bearer_methods_supported": ["header"],
    }


def authorization_server_document(issuer: str) -> dict[str, Any]:
    base = issuer.rstrip("/")
    return {
        "issuer": base,
        "authorization_endpoint": base + "/oauth/authorize",
        "token_endpoint": base + "/oauth/token",
        "registration_endpoint": base + "/oauth/register",
        "revocation_endpoint": base + "/oauth/revoke",
        "response_types_supported": ["code"],
        "grant_types_supported": ["authorization_code", "refresh_token"],
        "code_challenge_methods_supported": ["S256"],
        "token_endpoint_auth_methods_supported": ["none"],
        "scopes_supported": oauth_scopes(),
    }


def current_transport() -> str:
    return _TRANSPORT.get()


def request_transport(peer: str, forwarded_proto: str | None, cf_visitor: str | None = None) -> str:
    """https only when cloudflared on loopback says so. A LAN header is http."""
    if peer not in ("127.0.0.1", "::1"):
        return "http"
    first = (forwarded_proto or "").split(",")[0].strip().lower()
    if first == "https":
        return "https"
    if '"scheme":"https"' in (cf_visitor or "").lower():
        return "https"
    return "http"


def effective_plain_http(stored: int | None, config_default: bool) -> bool:
    """A saved flag wins. None means the config default still applies."""
    if stored is None:
        return config_default
    return stored == 1


def plain_http_denied_message(public_url: str) -> str:
    url = (public_url or "").strip()
    if url:
        return f"Plain HTTP MCP access is disabled. Use {url}."
    return "Plain HTTP MCP access is disabled. MCP_PUBLIC_URL is not set."


def plain_http_error(msg_id: Any, public_url: str) -> dict[str, Any]:
    return {
        "jsonrpc": "2.0",
        "id": msg_id,
        "error": {"code": PLAIN_HTTP_CODE, "message": plain_http_denied_message(public_url)},
    }


class PlainHttpGate:
    """Live override from the settings registry.

    A failed read keeps the last value, or the config default when there is none.
    The cache is short so Settings → AI connections applies without a restart.
    The listen address does not follow this flag.
    """

    def __init__(self, config_default: bool, reader: Callable[[], int | None], ttl: float = 2.0) -> None:
        self._config = config_default
        self._reader = reader
        self._ttl = ttl
        self._lock = threading.Lock()
        self._stored: int | None = None
        self._have = False
        self._at = 0.0

    def allowed(self) -> bool:
        return effective_plain_http(self._lookup(), self._config)

    def _lookup(self) -> int | None:
        now = time.monotonic()
        with self._lock:
            if self._have and now - self._at < self._ttl:
                return self._stored
            try:
                stored = self._reader()
            except Exception:
                LOG.warning("Could not read settings_registry.%s; keeping the previous plain-HTTP decision", PLAIN_HTTP_FLAG)
                self._at = now
                if not self._have:
                    self._stored = None
                    self._have = True
                return self._stored
            if stored is not None:
                stored = 1 if int(stored) == 1 else 0
            self._stored = stored
            self._have = True
            self._at = now
            return stored


def read_plain_http_flag(config: Config) -> int | None:
    """1 or 0 when Agents has saved a value, else None."""
    from .db import connect

    conn = connect(config, "lifedash-mcp")
    try:
        from .settings_store import flag

        stored = flag(conn, PLAIN_HTTP_FLAG)
    finally:
        conn.close()
    return stored


def listen_host(requested: str | None, bind: str | None = None, plain_http: bool = True) -> str:
    """All IPv4 interfaces unless MCP_BIND=loopback.

    MCP_HOST is ignored so a leftover 127.0.0.1 cannot hide the public bind.
    Loopback from MCP_BIND is opt-in and still needs a process start.
    plain_http is ignored here. Closing 0.0.0.0 when the flag is off left
    deploy on 127.0.0.1 and a remote connector on a stale tool list.
    """
    del plain_http
    mode = (bind or "").strip().lower()
    if mode in ("loopback", "localhost"):
        return "127.0.0.1"
    if mode not in ("", "all", "0.0.0.0", "*"):
        LOG.warning("MCP_BIND=%s is not all or loopback; listening on 0.0.0.0", mode)
    host = (requested or "").strip()
    if host not in ("", "0.0.0.0", "*"):
        LOG.warning("MCP_HOST=%s is ignored; set MCP_BIND=loopback to listen on 127.0.0.1", host)
    return "0.0.0.0"


class PublicBind:
    """One listen socket on 0.0.0.0, or 127.0.0.1 when MCP_BIND=loopback.

    Plain HTTP off does not move this socket. The handler answers 403 instead.
    """

    def __init__(self, port: int, handler: type[BaseHTTPRequestHandler], *, loopback_only: bool, plain_http: bool) -> None:
        self.port = port
        self._handler = handler
        self._loopback_only = loopback_only
        self._host = self.address_for(plain_http)
        self._server: ThreadingHTTPServer | None = None
        self._thread: threading.Thread | None = None
        self._lock = threading.Lock()

    def host(self) -> str:
        return self._host

    def address_for(self, plain_http: bool) -> str:
        del plain_http
        if self._loopback_only:
            return "127.0.0.1"
        return "0.0.0.0"

    def start(self) -> None:
        with self._lock:
            if self._server is None:
                self._open(self._host)

    def apply(self, plain_http: bool) -> str:
        """Listen on the address this flag requires. Same address is a no-op."""
        want = self.address_for(plain_http)
        with self._lock:
            if self._server is not None and want == self._host:
                return self._host
            self._rebind(want)
            return self._host

    def close(self) -> None:
        with self._lock:
            self._stop()

    def _rebind(self, host: str) -> None:
        self._stop()
        self._open(host)
        LOG.info("lifedash-mcp listening on http://%s:%s/mcp", host, self.port)

    def _stop(self) -> None:
        old = self._server
        thread = self._thread
        self._server = None
        self._thread = None
        if old is not None:
            old.shutdown()
            old.server_close()
        if thread is not None:
            thread.join(timeout=5)

    def _open(self, host: str) -> None:
        server = ThreadingHTTPServer((host, self.port), self._handler)
        self.port = int(server.server_address[1])
        thread = threading.Thread(
            target=server.serve_forever,
            kwargs={"poll_interval": 0.2},
            name="lifedash-mcp-http",
            daemon=True,
        )
        thread.start()
        self._server = server
        self._thread = thread
        self._host = host


def watch_plain_http(
    bind: PublicBind,
    allowed: Callable[[], bool],
    stop: threading.Event,
    interval: float = 1.0,
) -> None:
    """Poll the plain-HTTP flag. The listen address stays put."""
    while not stop.is_set():
        try:
            bind.apply(allowed())
        except OSError:
            LOG.exception("lifedash-mcp did not move its listen address")
        if stop.wait(interval):
            return


def tools_page(cursor: Any) -> dict[str, Any]:
    """Every tool when the client did not ask for a page.

    A missing cursor is the whole registry and has no nextCursor, so a client
    that does not paginate still sees Hermes and the platform tools. A cursor
    is a decimal offset on TOOL_PAGE boundaries and is only honored when sent.
    """
    if cursor in (None, ""):
        return {"tools": list(TOOLS)}
    if not isinstance(cursor, str) or not cursor.isascii() or not cursor.isdigit():
        raise ValueError("This server does not recognize that tools/list cursor.")
    start = int(cursor)
    if start < 0 or start >= len(TOOLS) or start % TOOL_PAGE != 0:
        raise ValueError("This server does not recognize that tools/list cursor.")
    page = TOOLS[start:start + TOOL_PAGE]
    result: dict[str, Any] = {"tools": page}
    nxt = start + len(page)
    if nxt < len(TOOLS):
        result["nextCursor"] = str(nxt)
    return result


def negotiate_protocol(params: Any) -> str:
    requested = ""
    if isinstance(params, dict):
        requested = str(params.get("protocolVersion") or "")
    if requested in SUPPORTED_PROTOCOLS:
        return requested
    return PROTOCOL


# Same rule as PHP ApiRunner::bearerToken(): /^Bearer\s+(\S+)/i.
# "Bearer" and "Bearer " do not carry a token.
_BEARER_TOKEN = re.compile(r"^Bearer\s+(\S+)", re.IGNORECASE)

# PHP runs BearerTokens::resolve here and then skips the scope check, so a
# static API token and an OAuth access token are accepted or rejected the
# same way they would be on a real tools/call, including a narrow scope.
_TOKEN_CHECK_PATH = "/api/v1/agent-prompt"


def presented_bearer(authorization: str | None) -> str | None:
    if not authorization:
        return None
    match = _BEARER_TOKEN.match(authorization)
    if match is None:
        return None
    return match.group(1)


def check_bearer(
    authorization: str | None,
    fetch: Fetch,
    reply: Callable[..., RpcReply],
) -> tuple[RpcReply | None, Any]:
    """(None, payload) when PHP would accept this bearer. The reply is a refusal otherwise."""
    if not isinstance(authorization, str) or presented_bearer(authorization) is None:
        return reply(error={"code": -32001, "message": "Authorization: Bearer is required."}, http_status=401), None
    status, payload = fetch("GET", _TOKEN_CHECK_PATH, None, authorization, "auth")
    if status == 401:
        return reply(error={"code": -32001, "message": "Invalid or expired token."}, http_status=401), None
    if 200 <= status < 300:
        return None, payload
    # Anything else is not an accept. A 403 on this path is not a tool-scope
    # refusal, so it must not unlock the tool list.
    return reply(
        error={"code": -32002, "message": "Token check failed."},
        http_status=502 if status >= 500 else status,
    ), None


def reject_unless_accepted(authorization: str | None, fetch: Fetch, reply: Callable[..., RpcReply]) -> RpcReply | None:
    """None when PHP would accept this bearer. The reply is a refusal otherwise."""
    denied, _payload = check_bearer(authorization, fetch, reply)
    return denied


def handle_message(
    message: dict[str, Any],
    authorization: str | None,
    fetch: Fetch,
    limiter: RequestLimiter | None = None,
    caller: str = "",
) -> dict[str, Any] | None:
    """One JSON-RPC message. Notifications (no id) return None once the bearer is accepted."""
    method = message.get("method")
    msg_id = message.get("id")

    def reply(result: Any = None, error: dict[str, Any] | None = None, http_status: int = 200) -> RpcReply:
        payload = RpcReply(jsonrpc="2.0", id=msg_id)
        if error is not None:
            payload["error"] = error
        else:
            payload["result"] = result
        payload.http_status = http_status
        return payload

    if method == "tools/call":
        header = authorization if isinstance(authorization, str) else None
        if presented_bearer(header) is None or header is None:
            return reply(error={"code": -32001, "message": "Authorization: Bearer is required."}, http_status=401)
        denied, checked = check_bearer(header, fetch, reply)
        if denied is not None:
            return denied
        gate = limiter if limiter is not None else _PROCESS_LIMITER
        gate.configure_from_payload(checked)
        token_id = checked.get("token_id") if isinstance(checked, dict) else None
        decision = gate.allow(header, caller=caller, token_id=token_id)
        if not decision.allowed:
            blocked = reply(error={
                "code": -32029,
                "message": (
                    f"Rate limit: {decision.limit} requests per minute for this caller, "
                    f"{decision.token_limit} for this token. Retry after {decision.retry_after} seconds, at {decision.reset_at}."
                ),
                "data": {
                    "retry_after": decision.retry_after,
                    "limit": decision.limit,
                    "remaining": 0,
                    "reset_at": decision.reset_at,
                    "token_limit": decision.token_limit,
                    "token_remaining": 0,
                },
            })
            blocked.retry_after = decision.retry_after
            return blocked
        params = message.get("params") or {}
        name = str(params.get("name") or "")
        if name == "search_tools":
            try:
                text = json.dumps(_search_tools(params.get("arguments") or {}), ensure_ascii=False)
            except (TypeError, ValueError) as exc:
                failed = reply(_result(str(exc), is_error=True))
                failed["result"]["rate_limit"] = decision.payload()
                return failed
            result = _result(text, is_error=False)
            result["rate_limit"] = decision.payload()
            return reply(result)
        try:
            http_method, path, body = resolve(name, params.get("arguments") or {})
        except (KeyError, TypeError, ValueError) as exc:
            failed = reply(_result(str(exc), is_error=True))
            failed["result"]["rate_limit"] = decision.payload()
            return failed
        status, payload = fetch(http_method, path, body, header, name)
        if http_method == "GET" and status >= 500:
            status, payload = fetch(http_method, path, body, header, name)
        if payload in ("", None) and status < 400:
            status = 502
            payload = {"error": "The dashboard returned an empty response."}
        if status < 400:
            payload = _compact_page_list(name, payload, params.get("arguments") or {})
        text = payload if isinstance(payload, str) else json.dumps(payload, ensure_ascii=False)
        if text.strip() == "":
            status = 502
            text = json.dumps({"error": "The dashboard returned an empty response."})
        # PHP 401 is an auth failure. Claude's connector looks for HTTP 401,
        # not a JSON-RPC error inside HTTP 200.
        result = _result(text, is_error=status >= 400)
        if name == "ha_camera" and status < 400:
            result = _picture(text) or result
        result["rate_limit"] = decision.payload()
        return reply(result, http_status=401 if status == 401 else 200)

    denied = reject_unless_accepted(authorization, fetch, reply)
    if denied is not None:
        return denied
    if method == "notifications/initialized" or (method or "").startswith("notifications/"):
        return None
    if method == "initialize":
        return reply({
            "protocolVersion": negotiate_protocol(message.get("params")),
            "capabilities": {"tools": {"listChanged": False}},
            "serverInfo": {"name": "lifedash", "version": __version__},
        })
    if method == "ping":
        return reply({})
    if method == "tools/list":
        # The list is not filtered. The call still needs a bearer and the key's scopes.
        params = message.get("params") or {}
        cursor = params.get("cursor") if isinstance(params, dict) else None
        try:
            return reply(tools_page(cursor))
        except ValueError as exc:
            return reply(error={"code": -32602, "message": str(exc)})
    return reply(error={"code": -32601, "message": f"Method not found: {method}"})


def urllib_fetch(api_base: str) -> Fetch:
    def fetch(method: str, path: str, body: dict[str, Any] | None, authorization: str, tool: str) -> tuple[int, Any]:
        data = None if body is None else json.dumps(body).encode("utf-8")
        req = Request(
            api_base.rstrip("/") + path,
            data=data,
            method=method,
            headers={
                "Accept": "application/json",
                "Authorization": authorization,
                "X-Lifedash-Tool": tool,
                "X-Lifedash-Transport": current_transport(),
                **({"Content-Type": "application/json"} if data is not None else {}),
            },
        )
        try:
            with urlopen(req, timeout=30) as res:
                raw = res.read().decode("utf-8")
                status = res.status
        except HTTPError as exc:
            raw = exc.read().decode("utf-8", errors="replace")
            status = exc.code
        except URLError as exc:
            return 502, {"error": f"API unreachable: {exc.reason}"}
        try:
            if not raw:
                return 502, {"error": "The dashboard returned an empty response."}
            parsed = json.loads(raw)
        except json.JSONDecodeError:
            parsed = raw
        return status, parsed

    return fetch


_PROCESS_LIMITER = RequestLimiter()


def health_document(listen: str = "0.0.0.0", port: int = 8765) -> dict[str, Any]:
    """GET /healthz. Tool count is the in-process registry, not a cached session."""
    from .healthcheck import git_revision

    return {
        "ok": True,
        "service": "lifedash-mcp",
        "listen": f"{listen}:{port}",
        "tool_count": len(TOOLS),
        "version": __version__,
        "revision": git_revision(),
    }


def make_handler(
    fetch: Fetch,
    limiter: RequestLimiter | None = None,
    *,
    listen: str | Callable[[], str] = "0.0.0.0",
    port: int | Callable[[], int] = 8765,
    mcp_public_url: str = "",
    issuer: str = "",
    allow_plain_http: Callable[[], bool] | None = None,
) -> type[BaseHTTPRequestHandler]:
    gate = limiter or RequestLimiter()

    def current_public() -> str:
        value = mcp_public_url() if callable(mcp_public_url) else mcp_public_url
        return (value or "").strip()

    def current_issuer() -> str:
        value = issuer() if callable(issuer) else issuer
        return (value or "").strip()

    def current_listen() -> str:
        value = listen() if callable(listen) else listen
        return (value or "").strip() or "0.0.0.0"

    def current_port() -> int:
        value = port() if callable(port) else port
        return int(value)

    allows = allow_plain_http if allow_plain_http is not None else (lambda: True)

    def auth_headers() -> dict[str, str]:
        return {
            "WWW-Authenticate": www_authenticate(current_public()),
            "Cache-Control": "no-store",
        }

    class Handler(BaseHTTPRequestHandler):
        protocol_version = "HTTP/1.1"

        def _hop(self) -> str:
            peer = self.client_address[0] if self.client_address else ""
            return request_transport(
                peer,
                self.headers.get("X-Forwarded-Proto"),
                self.headers.get("CF-Visitor"),
            )

        def _plain_blocked(self) -> bool:
            return self._hop() != "https" and not allows()

        def do_POST(self) -> None:  # noqa: N802
            path = self.path.split("?", 1)[0]
            if path not in ("/mcp", "/mcp/", "/"):
                self._send(404, {"error": "not found"})
                return
            length = int(self.headers.get("Content-Length") or 0)
            raw = self.rfile.read(length) if length else b""
            try:
                message = json.loads(raw.decode("utf-8") or "{}")
            except json.JSONDecodeError:
                if self._plain_blocked():
                    self._send(403, plain_http_error(None, current_public()))
                    return
                self._send(400, {"jsonrpc": "2.0", "id": None, "error": {"code": -32700, "message": "Parse error"}})
                return
            if self._plain_blocked():
                msg_id = message.get("id") if isinstance(message, dict) else None
                self._send(403, plain_http_error(msg_id, current_public()))
                return
            # Stateless. A leftover Mcp-Session-Id is ignored; it does not select a tool list.
            auth = self.headers.get("Authorization")
            caller = (self.headers.get("User-Agent") or "") + " " + (self.headers.get("X-Lifedash-Caller") or "")
            token = _TRANSPORT.set(self._hop())
            try:
                if isinstance(message, list):
                    replies = [r for item in message if isinstance(item, dict) and (r := handle_message(item, auth, fetch, gate, caller)) is not None]
                    status = 401 if any(getattr(item, "http_status", 200) == 401 for item in replies) else 200
                    headers = auth_headers() if status == 401 else {}
                    for item in replies:
                        retry_after = getattr(item, "retry_after", None)
                        if retry_after:
                            headers = dict(headers)
                            headers["Retry-After"] = str(int(retry_after))
                            break
                    self._send(status, replies, headers or None)
                    return
                if not isinstance(message, dict):
                    self._send(400, {"jsonrpc": "2.0", "id": None, "error": {"code": -32600, "message": "Invalid request"}})
                    return
                reply = handle_message(message, auth, fetch, gate, caller)
                if reply is None:
                    self._send(202, None)
                    return
                status = getattr(reply, "http_status", 200)
                headers = auth_headers() if status == 401 else {}
                retry_after = getattr(reply, "retry_after", None)
                if retry_after:
                    headers = dict(headers)
                    headers["Retry-After"] = str(int(retry_after))
                self._send(status, reply, headers or None)
            finally:
                _TRANSPORT.reset(token)

        def do_GET(self) -> None:  # noqa: N802
            path = self.path.split("?", 1)[0]
            if path == "/healthz":
                self._send(200, health_document(current_listen(), current_port()))
                return
            if self._plain_blocked():
                self._send(403, plain_http_error(None, current_public()))
                return
            if path in ("/.well-known/oauth-protected-resource", "/.well-known/oauth-protected-resource/mcp"):
                public = current_public()
                origin = current_issuer()
                if not public or not origin:
                    self._send(503, {"error": "MCP_PUBLIC_URL and PUBLIC_BASE_URL (or APP_URL) must be set."})
                    return
                self._send(200, protected_resource_document(public, origin), {"Cache-Control": "no-store"})
                return
            if path == "/.well-known/oauth-authorization-server":
                origin = current_issuer()
                if not origin:
                    self._send(503, {"error": "PUBLIC_BASE_URL or APP_URL must be set."})
                    return
                self._send(200, authorization_server_document(origin), {"Cache-Control": "no-store"})
                return
            # Streamable HTTP clients GET the MCP path to open an SSE stream.
            # This server has no stream. 200 JSON here makes that probe look
            # successful and the client never finishes tools/list.
            if path in ("/mcp", "/mcp/"):
                self._send(
                    405,
                    {"error": "POST JSON-RPC to this path. No SSE stream."},
                    {"Allow": "POST"},
                )
                return
            self._send(404, {"error": "not found"})

        def log_message(self, fmt: str, *args: Any) -> None:
            LOG.info("%s - " + fmt, self.address_string(), *args)

        def _send(self, status: int, payload: Any, headers: dict[str, str] | None = None) -> None:
            body = b"" if payload is None else json.dumps(payload).encode("utf-8")
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            for key, value in (headers or {}).items():
                self.send_header(key, value)
            self.end_headers()
            if body:
                self.wfile.write(body)

    return Handler


def main() -> None:
    from .runtime_config import RuntimeSettings, read_setup

    config = Config.load()
    setup_logging(config.get("LOG_LEVEL", "INFO"))
    runtime = RuntimeSettings(config, lambda: read_setup(config))
    # MCP_BIND is read once. Settings → Setup queues a restart after that changes.
    # Plain HTTP is polled for the 403, and does not move this socket.
    port = int(config.get("MCP_PORT", "8765"))
    api_base = config.get("MCP_API_BASE", "http://127.0.0.1")
    loopback_only = listen_host(config.maybe("MCP_HOST"), runtime.maybe("MCP_BIND")) == "127.0.0.1"

    def mcp_public() -> str:
        return runtime.maybe("MCP_PUBLIC_URL") or ""

    def issuer() -> str:
        return runtime.maybe("PUBLIC_BASE_URL") or config.maybe("APP_URL") or ""

    plain = PlainHttpGate(config.bool("MCP_ALLOW_PLAIN_HTTP", True), lambda: read_plain_http_flag(config))
    running: dict[str, PublicBind] = {}
    handler = make_handler(
        urllib_fetch(api_base),
        listen=lambda: running["bind"].host(),
        port=port,
        mcp_public_url=mcp_public,
        issuer=issuer,
        allow_plain_http=plain.allowed,
    )
    bind = PublicBind(port, handler, loopback_only=loopback_only, plain_http=plain.allowed())
    running["bind"] = bind
    bind.start()
    LOG.info(
        "lifedash-mcp listening on http://%s:%s/mcp → %s (%s tools)",
        bind.host(),
        bind.port,
        api_base,
        len(TOOLS),
    )
    stop = threading.Event()
    watcher = threading.Thread(
        target=watch_plain_http,
        args=(bind, plain.allowed, stop),
        name="lifedash-mcp-bind",
        daemon=True,
    )
    watcher.start()
    try:
        stop.wait()
    except KeyboardInterrupt:
        pass
    finally:
        stop.set()
        watcher.join(timeout=2)
        bind.close()


if __name__ == "__main__":
    main()
