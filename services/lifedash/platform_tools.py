"""MCP tools for the morning brief, the link graph, and health.

Health device data is read from Open Wearables. These tools do not call Samsung.
Money tools stay proposal-only. This module does not add a transfer.
A valid key can call every tool here. The act is still written to the audit log.
"""

from __future__ import annotations

from typing import Any
from urllib.parse import urlencode

_EMPTY = {"type": "object", "properties": {}, "additionalProperties": False}
_DAY = {"type": "string"}

PLATFORM_TOOLS: list[dict[str, Any]] = [
    {
        "name": "brief_me",
        "description": (
            "Write a short morning brief from stored digests, payday pressure, Home Assistant when it is connected, "
            "Spotify when connected, and health readiness when health data is stored. "
            "When a stock sheet is connected, it adds benchmarks and the largest movers from that sheet. "
            "It does not invent portfolio profit. "
            "Calendar is included only when a calendar is connected. Missing facts are named, not invented. "
            "Nothing is transferred. When the key has handoffs:read, the response also lists open handoffs addressed to that key."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "brief_history",
        "description": "The last morning briefs stored on this server, newest first.",
        "inputSchema": _EMPTY,
    },
    {
        "name": "graph_query",
        "description": (
            "Search the Postgres link graph. q matches a label. "
            "Nodes are pages, bills, envelopes, digests, health days, and briefs. "
            "There is no Neo4j."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"q": {"type": "string"}, "limit": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "graph_neighbors",
        "description": (
            "One hop from a graph node. kind is page, bill, envelope, digest, health, or brief. ref is that row's id."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"kind": {"type": "string"}, "ref": {"type": "integer"}},
            "required": ["kind", "ref"],
            "additionalProperties": False,
        },
    },
    {
        "name": "graph_link",
        "description": "Add a manual edge between two graph nodes. Does not move money or write a vital.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "from_kind": {"type": "string"},
                "from_ref": {"type": "integer"},
                "to_kind": {"type": "string"},
                "to_ref": {"type": "integer"},
            },
            "required": ["from_kind", "from_ref", "to_kind", "to_ref"],
            "additionalProperties": False,
        },
    },
    {
        "name": "health_status",
        "description": (
            "Open Wearables connection (URL and user id, never the API key), last sync, and the latest stored day. "
            "Samsung stays behind Open Wearables."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "health_readiness",
        "description": (
            "Readiness score and confidence for one day, or the latest stored day. "
            "Score uses only stored sleep, HRV with a baseline, and steps. Missing inputs are not treated as zero."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"day": _DAY},
            "additionalProperties": False,
        },
    },
    {
        "name": "health_sleep",
        "description": "Stored sleep points between from and to (YYYY-MM-DD), with authority and provenance. limit, offset, and cursor page the list; next_cursor is the next page.",
        "inputSchema": {
            "type": "object",
            "properties": {"from": _DAY, "to": _DAY, "limit": {"type": "integer"}, "offset": {"type": "integer"}, "cursor": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "health_workouts",
        "description": "Stored workouts between from and to, including manual logs. Superseded copies are left out unless include_superseded is true. limit, offset, and cursor page the list; next_cursor is the next page.",
        "inputSchema": {
            "type": "object",
            "properties": {"from": _DAY, "to": _DAY, "include_superseded": {"type": "boolean"}, "limit": {"type": "integer"}, "offset": {"type": "integer"}, "cursor": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "health_metrics",
        "description": (
            "Stored points for sleep, hrv, resting_hr, steps, body, meal, and Health Connect "
            "metrics such as body_fat, glucose, bp_sys, bp_dia, oxygen_sat, hydration, "
            "nutrition_kcal, distance, exercise_min, snore_min, and apnea_ahi. Each point has authority, provenance, origin_pkg, "
            "and a previous value when a source revised it. Hidden points stay out unless include_hidden is true. "
            "limit, offset, and cursor page the list; next_cursor is the next page."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "metric": {"type": "string"}, "from": _DAY, "to": _DAY,
                "limit": {"type": "integer"}, "offset": {"type": "integer"}, "cursor": {"type": "string"},
                "include_hidden": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "health_sync",
        "description": (
            "Pull the last 7 days from Open Wearables into stored points. "
            "Samsung Health and Health Connect outrank Garmin, WHOOP, and Oura when a day has more than one source. "
            "Does not call Samsung."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "health_log_workout",
        "description": (
            "Store a workout. title and minutes are required. day, start, end, type, distance_m, calories, notes, "
            "source, origin_pkg, and external_id are optional. source defaults to manual. A re-import with the same "
            "source and external_id or start updates the same row. The minutes feed exercise_min the same way a synced workout does. "
            "Does not call Samsung."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "title": {"type": "string"},
                "minutes": {"type": "number"},
                "day": _DAY,
                "note": {"type": "string"},
                "notes": {"type": "string"},
                "start": {"type": "string"},
                "end": {"type": "string"},
                "type": {"type": "string"},
                "distance_m": {"type": "number"},
                "calories": {"type": "number"},
                "source": {"type": "string"},
                "origin_pkg": {"type": "string"},
                "external_id": {"type": "string"},
            },
            "required": ["title", "minutes"],
            "additionalProperties": False,
        },
    },
    {
        "name": "health_log_meal",
        "description": "Store a meal note. calories is optional. source defaults to manual. Does not call Samsung.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "note": {"type": "string"},
                "calories": {"type": "number"},
                "day": _DAY,
                "source": {"type": "string"},
            },
            "required": ["note"],
            "additionalProperties": False,
        },
    },
    {
        "name": "health_log_body",
        "description": "Store a body weight in pounds. source defaults to manual. origin_pkg is the app or device. Does not call Samsung.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "weight_lb": {"type": "number"},
                "day": _DAY,
                "note": {"type": "string"},
                "source": {"type": "string"},
                "origin_pkg": {"type": "string"},
            },
            "required": ["weight_lb"],
            "additionalProperties": False,
        },
    },
    {
        "name": "log_meal",
        "description": (
            "Store what was eaten. eaten_at is when (now by default, and a time with no offset is the person's local time). date alone is for a day whose time is not known. "
            "meal_type is breakfast, lunch, dinner, snack, or other, and comes from the time when it is left out. "
            "nutrition is kcal, protein_g, carb_g, fat_g, and fiber_g for what was eaten. Your numbers are an estimate and count toward the day only after the person agrees "
            "(update_meal with confirmed). Set nutrition.estimated to false only for numbers the person gave you or read from a label. "
            "repeat_id logs an earlier meal again. recipe_id with servings takes the name and protein of a Pantry recipe. "
            "items is an optional list of names or {name, quantity}. eaten_out defaults to false. "
            "place and cost are optional. A matching meal habit is checked, and an eat-at-home habit "
            "is checked only when eaten_out is false. Does not change the pantry. Uses health:write. "
            "kind is eaten (default), health, or prep. health stores a manual meal note and uses health:write. "
            "prep logs a make-ahead pantry prep and uses pantry:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "kind": {"type": "string"},
                "date": _DAY,
                "eaten_at": {"type": "string"},
                "nutrition": {
                    "type": "object",
                    "properties": {**{key: {"type": "number"} for key in ("kcal", "protein_g", "carb_g", "fat_g", "fiber_g")}, "estimated": {"type": "boolean"}},
                },
                "repeat_id": {"type": "integer"},
                "meal_type": {"type": "string"},
                "description": {"type": "string"},
                "items": {"type": "array"},
                "eaten_out": {"type": "boolean"},
                "place": {"type": "string"},
                "cost": {"type": "number"},
                "note": {"type": "string"},
                "calories": {"type": "number"},
                "day": _DAY,
                "servings": {"type": "integer"},
                "recipe_id": {"type": "integer"},
                "picks": {"type": "array", "items": {"type": "integer"}},
                "name": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "list_meals",
        "description": "Meals logged between from and to (YYYY-MM-DD), each with its time, nutrition, and the glucose readings of the 4 hours after it, and days, what each day adds up to beside the protein target. estimated in a day is what still waits for the person to agree. Omit both for the last 14 days. limit, offset, and cursor page the list. Uses health:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"from": _DAY, "to": _DAY, "limit": {"type": "integer"}, "offset": {"type": "integer"}, "cursor": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "log_blood_pressure",
        "description": (
            "Store a blood pressure reading. systolic and diastolic are required whole numbers, systolic higher. "
            "pulse, taken_at, arm (left or right), position (sitting, standing, or lying), notes, source, origin_pkg, and external_id are optional. "
            "source defaults to manual. taken_at defaults to now. Uses health:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "systolic": {"type": "integer"},
                "diastolic": {"type": "integer"},
                "pulse": {"type": "integer"},
                "taken_at": {"type": "string"},
                "arm": {"type": "string"},
                "position": {"type": "string"},
                "notes": {"type": "string"},
                "source": {"type": "string"},
                "origin_pkg": {"type": "string"},
                "external_id": {"type": "string"},
            },
            "required": ["systolic", "diastolic"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_blood_pressure",
        "description": (
            "Blood pressure readings from the health store between from and to, including Health Connect and manual logs, "
            "plus average systolic, diastolic, and pulse. Manual entries still win the daily value. "
            "Hidden readings stay out unless include_hidden is true. Omit both dates for the last 30 days. "
            "limit, offset, and cursor page the list. Uses health:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "from": _DAY, "to": _DAY, "limit": {"type": "integer"}, "offset": {"type": "integer"},
                "cursor": {"type": "string"}, "include_hidden": {"type": "boolean"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "add_medication",
        "description": (
            "Add a medication. name is required. dose, schedule, active (default true), "
            "started_on, stopped_on, and notes are optional. Uses health:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "dose": {"type": "string"},
                "schedule": {"type": "string"},
                "active": {"type": "boolean"},
                "started_on": _DAY,
                "stopped_on": _DAY,
                "notes": {"type": "string"},
            },
            "required": ["name"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_medication",
        "description": "Change a medication. Omitted fields stay. active false stops it from the active list. Uses health:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "medication_id": {"type": "integer"},
                "name": {"type": "string"},
                "dose": {"type": "string"},
                "schedule": {"type": "string"},
                "active": {"type": "boolean"},
                "started_on": _DAY,
                "stopped_on": _DAY,
                "notes": {"type": "string"},
            },
            "required": ["medication_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_medications",
        "description": "Medications for this user. active true returns only current ones. Omit active for all. limit, offset, and cursor page the list. Uses health:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"active": {"type": "boolean"}, "limit": {"type": "integer"}, "offset": {"type": "integer"}, "cursor": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "log_medication_dose",
        "description": "Record that a dose was taken. taken_at defaults to now. The medication must belong to this user. Uses health:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "medication_id": {"type": "integer"},
                "taken_at": {"type": "string"},
                "notes": {"type": "string"},
            },
            "required": ["medication_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "add_appointment",
        "description": (
            "Add an appointment. provider and starts_at (or datetime) are required. "
            "specialty, location, reason, status (scheduled, completed, cancelled, missed), and follow_up are optional. "
            "Uses health:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "provider": {"type": "string"},
                "specialty": {"type": "string"},
                "starts_at": {"type": "string"},
                "datetime": {"type": "string"},
                "location": {"type": "string"},
                "reason": {"type": "string"},
                "status": {"type": "string"},
                "follow_up": {"type": "string"},
            },
            "required": ["provider"],
            "additionalProperties": False,
        },
    },
    {
        "name": "update_appointment",
        "description": "Change an appointment. Omitted fields stay. status can be scheduled, completed, cancelled, or missed. Uses health:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "appointment_id": {"type": "integer"},
                "provider": {"type": "string"},
                "specialty": {"type": "string"},
                "starts_at": {"type": "string"},
                "datetime": {"type": "string"},
                "location": {"type": "string"},
                "reason": {"type": "string"},
                "status": {"type": "string"},
                "follow_up": {"type": "string"},
            },
            "required": ["appointment_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "list_appointments",
        "description": (
            "Appointments. upcoming true returns scheduled visits from now on. "
            "Otherwise from and to limit the day range. limit, offset, and cursor page the list. Uses health:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "upcoming": {"type": "boolean"},
                "from": _DAY,
                "to": _DAY,
                "limit": {"type": "integer"},
                "offset": {"type": "integer"},
                "cursor": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "health_summary",
        "description": (
            "Steps, sleep with stages, resting heart rate, weight, Health Connect metrics, "
            "exercise and mindfulness sessions, recent Strava activities, "
            "and weekly totals. days is 7, 30, or 90. limit, offset, and cursor page the exercise, mindfulness, and activity lists; "
            "exercise_next_cursor, mindfulness_next_cursor, and activities_next_cursor are the next pages. Uses health:read. "
            "When a series is empty, empty_reason says why: no bridge token, no bridge data received yet, "
            "the last sync time, or a missing Health Connect permission. checklist is the same setup steps. "
            "health:read is included in read, write, and *. health:write is not, and neither are the Strava scopes."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "days": {"type": "integer"},
                "limit": {"type": "integer"},
                "offset": {"type": "integer"},
                "cursor": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "health_setup",
        "description": (
            "Health Connect bridge checklist: token, whether the phone has posted, last sync, "
            "and permission. Read from the saved token and ingest row. Uses health:read."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "health_trends",
        "description": (
            "The same stored series as health_summary for a 7, 30, or 90 day range. Uses health:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "days": {"type": "integer"},
                "limit": {"type": "integer"},
                "offset": {"type": "integer"},
                "cursor": {"type": "string"},
            },
            "required": ["days"],
            "additionalProperties": False,
        },
    },
    {
        "name": "health_latest",
        "description": (
            "Latest known value for each stored health metric, with the day it was recorded. "
            "Uses health:read."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "health_days",
        "description": (
            "Days that have stored health data, newest first. limit defaults to 30. "
            "before is YYYY-MM-DD for the next page. Uses health:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "limit": {"type": "integer"},
                "before": _DAY,
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "health_day",
        "description": (
            "Every metric recorded on one day, plus workouts and mindfulness. "
            "as_of true also returns last-known values for metrics not recorded that day. "
            "Superseded workout copies are left out unless include_superseded is true. "
            "Uses health:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "date": _DAY,
                "as_of": {"type": "boolean"},
                "include_superseded": {"type": "boolean"},
            },
            "required": ["date"],
            "additionalProperties": False,
        },
    },
    {
        "name": "health_status_summary",
        "description": (
            "Latest value, status, cited range source, and as-of day for each Health page metric. "
            "Speed is converted to mph or km/h from the saved units. Uses health:read."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "health_display_get",
        "description": (
            "Health page units, the unit water shows in everywhere (water_unit), ranges source, step/sleep/water goals, whether stale readings stay visible, "
            "and preferred_sources, the origin package each daily metric uses when that origin wrote that day. "
            "Uses health:read."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "health_display_set",
        "description": (
            "Save Health page units, water_unit, ranges source, goals, show_stale, and preferred_sources. "
            "water_unit (oz, ml, or l) is how water shows on the dashboard, its widgets, and the phone app; "
            "water is always stored in ml. ag1_ml and coffee_ml are the serving sizes used for drinks logged from now on. Uses health:write. "
            "health:write is not granted by read, write, or *."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "units": {"type": "string"},
                "ranges_source": {"type": "string"},
                "goal_steps": {"type": "integer"},
                "goal_sleep_hours": {"type": "number"},
                "goal_water_ml": {"type": "integer"},
                "goal_water_l": {"type": "number"},
                "water_unit": {"type": "string", "enum": ["oz", "ml", "l"]},
                "ag1_ml": {"type": "integer"},
                "coffee_ml": {"type": "integer"},
                "show_stale": {"type": "boolean"},
                "preferred_sources": {"type": "object"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "health_ingest_status",
        "description": (
            "Last Health Connect ingest time and per-type counts. Values are not included. Uses health:read."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "strava_status",
        "description": (
            "Whether Strava is connected, the athlete id, last sync, and webhook id. "
            "The client secret and tokens are not returned. Uses strava:read. "
            "strava:read and strava:write are not granted by read, write, or *."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "list_strava_activities",
        "description": (
            "Stored Strava rides, runs, walks, hikes, and other activities, plus this week's totals. "
            "days is 7, 30, 90, 365, or 0 for everything. limit, offset, and cursor page the list; next_cursor is the next page. Uses strava:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "days": {"type": "integer"},
                "limit": {"type": "integer"},
                "offset": {"type": "integer"},
                "cursor": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "strava_sync",
        "description": (
            "Pull Strava activities since the last sync. The first connect backfills 90 days. "
            "Uses strava:write. Stops when Strava's rate limit is close."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "strava_import_history",
        "description": (
            "Import older Strava activities, up to 200 at a time, the newest first. Leave before out to start, then call "
            "again with the before from the answer until done is true. held true means Strava's read limit is close: wait "
            "15 minutes and go on from the same before. Importing again counts nothing twice. Uses strava:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"before": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "strava_disconnect",
        "description": (
            "Deauthorize Strava and forget the tokens. Stored activities stay. "
            "Refused unless confirm is true. Uses strava:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"confirm": {"type": "boolean"}},
            "required": ["confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "strava_webhook_delete",
        "description": (
            "Delete the Strava webhook subscription. Refused unless confirm is true. Uses strava:write. "
            "A scheduled poll still runs."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"confirm": {"type": "boolean"}},
            "required": ["confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "home_status",
        "description": "Read Home Assistant when a URL and token are saved. Does not invent states.",
        "inputSchema": _EMPTY,
    },
    {
        "name": "home_briefing",
        "description": (
            "Home briefing from stored habits, todos, health, money, trips, servers, and playback. "
            "Missing sources are omitted. take true asks the assistant for a short summary that cites those sources."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"take": {"type": "boolean"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "mail_status",
        "description": "Mail is not connected on this server. This reports that fact.",
        "inputSchema": _EMPTY,
    },
]


def resolve_platform(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name == "brief_me":
        _empty(name, args)
        return "POST", "/api/v1/brief", {}
    if name == "brief_history":
        _empty(name, args)
        return "GET", "/api/v1/brief/history", None
    if name == "graph_query":
        unknown = set(args) - {"q", "limit"}
        if unknown:
            raise ValueError("graph_query accepts only q and limit.")
        query: dict[str, Any] = {}
        if args.get("q") not in (None, ""):
            if not isinstance(args["q"], str):
                raise ValueError("q must be text.")
            query["q"] = args["q"]
        if args.get("limit") not in (None, ""):
            limit = args["limit"]
            if isinstance(limit, bool) or not isinstance(limit, int) or limit < 1 or limit > 50:
                raise ValueError("limit must be from 1 to 50.")
            query["limit"] = limit
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/graph" + suffix, None
    if name == "graph_neighbors":
        if set(args) - {"kind", "ref"}:
            raise ValueError("graph_neighbors accepts only kind and ref.")
        kind = _kind(args.get("kind"))
        ref = _ref(args.get("ref"))
        return "GET", "/api/v1/graph/neighbors?" + urlencode({"kind": kind, "ref": ref}), None
    if name == "graph_link":
        if set(args) != {"from_kind", "from_ref", "to_kind", "to_ref"}:
            raise ValueError("graph_link accepts only from_kind, from_ref, to_kind, and to_ref.")
        return "POST", "/api/v1/graph/edges", {
            "from_kind": _kind(args.get("from_kind")),
            "from_ref": _ref(args.get("from_ref")),
            "to_kind": _kind(args.get("to_kind")),
            "to_ref": _ref(args.get("to_ref")),
        }
    if name == "health_status":
        _empty(name, args)
        return "GET", "/api/v1/health/status", None
    if name == "health_readiness":
        _only(name, args, {"day"})
        return "GET", "/api/v1/health/readiness" + _days(args, ("day",)), None
    if name == "health_sleep":
        _only(name, args, {"from", "to", "limit", "offset", "cursor"})
        query = {}
        for key in ("from", "to"):
            if args.get(key) not in (None, ""):
                query[key] = _day(args[key], key)
        _page(args, query)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/health/sleep" + suffix, None
    if name == "health_workouts":
        _only(name, args, {"from", "to", "include_superseded", "limit", "offset", "cursor"})
        query = {}
        for key in ("from", "to"):
            if args.get(key) not in (None, ""):
                query[key] = _day(args[key], key)
        if args.get("include_superseded") is True:
            query["include_superseded"] = "1"
        elif args.get("include_superseded") not in (None, False):
            raise ValueError("include_superseded must be true or false.")
        _page(args, query)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/health/workouts" + suffix, None
    if name == "health_metrics":
        _only(name, args, {"metric", "from", "to", "limit", "offset", "cursor", "include_hidden"})
        metric = args.get("metric") or ""
        allowed = (
            "", "sleep", "hrv", "resting_hr", "steps", "body", "meal",
            "body_fat", "lean_mass", "bone_mass", "body_water", "bmr", "height",
            "oxygen_sat", "resp_rate", "bp_sys", "bp_dia", "body_temp", "skin_temp",
            "basal_temp", "vo2_max", "active_kcal", "total_kcal", "distance", "floors",
            "hydration", "glucose", "nutrition_kcal", "protein_g", "carb_g", "fat_g",
            "fiber_g", "sugar_g", "sodium_g", "elevation", "speed", "power", "cycle_rpm",
            "steps_cadence", "wheelchair", "mindful_min", "exercise_min", "snore_min", "apnea_ahi",
        )
        if metric not in allowed:
            names = ", ".join(name for name in allowed if name)
            raise ValueError("metric must be a stored health metric: " + names + ".")
        query = {}
        if metric:
            query["metric"] = metric
        for key in ("from", "to"):
            if args.get(key) not in (None, ""):
                query[key] = _day(args[key], key)
        if args.get("include_hidden") is True:
            query["include_hidden"] = "1"
        elif args.get("include_hidden") not in (None, False):
            raise ValueError("include_hidden must be true or false.")
        _page(args, query)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/health/metrics" + suffix, None
    if name == "health_sync":
        _empty(name, args)
        return "POST", "/api/v1/health/sync", {}
    if name == "health_log_workout":
        _only(name, args, {"title", "minutes", "day", "note", "notes", "start", "end", "type", "distance_m", "calories", "source", "origin_pkg", "external_id"})
        title = args.get("title")
        if not isinstance(title, str) or title.strip() == "":
            raise ValueError("title is required.")
        minutes = args.get("minutes")
        if isinstance(minutes, bool) or not isinstance(minutes, (int, float)) or minutes <= 0 or minutes > 1440:
            raise ValueError("minutes must be greater than 0 and at most 1440.")
        body: dict[str, Any] = {"title": title, "minutes": minutes}
        if args.get("day") not in (None, ""):
            body["day"] = _day(args["day"], "day")
        for key in ("note", "notes", "start", "end", "type", "source", "origin_pkg", "external_id"):
            if args.get(key) not in (None, ""):
                if not isinstance(args[key], str):
                    raise ValueError(f"{key} must be text.")
                body[key] = args[key]
        for key in ("distance_m", "calories"):
            if args.get(key) not in (None, ""):
                if isinstance(args[key], bool) or not isinstance(args[key], (int, float)):
                    raise ValueError(f"{key} must be a number.")
                body[key] = args[key]
        return "POST", "/api/v1/health/workouts", body
    if name == "health_log_meal":
        _only(name, args, {"note", "calories", "day", "source"})
        note = args.get("note")
        if not isinstance(note, str) or note.strip() == "":
            raise ValueError("note is required.")
        body = {"note": note}
        if args.get("calories") not in (None, ""):
            calories = args["calories"]
            if isinstance(calories, bool) or not isinstance(calories, (int, float)) or calories < 0 or calories > 20000:
                raise ValueError("calories must be from 0 to 20000.")
            body["calories"] = calories
        if args.get("day") not in (None, ""):
            body["day"] = _day(args["day"], "day")
        if args.get("source") not in (None, ""):
            if not isinstance(args["source"], str):
                raise ValueError("source must be text.")
            body["source"] = args["source"]
        return "POST", "/api/v1/health/meals", body
    if name == "health_log_body":
        _only(name, args, {"weight_lb", "day", "note", "source", "origin_pkg"})
        weight = args.get("weight_lb")
        if isinstance(weight, bool) or not isinstance(weight, (int, float)) or weight <= 0 or weight > 1500:
            raise ValueError("weight_lb must be a number of pounds.")
        body = {"weight_lb": weight}
        if args.get("day") not in (None, ""):
            body["day"] = _day(args["day"], "day")
        if args.get("note") not in (None, ""):
            if not isinstance(args["note"], str):
                raise ValueError("note must be text.")
            body["note"] = args["note"]
        for key in ("source", "origin_pkg"):
            if args.get(key) not in (None, ""):
                if not isinstance(args[key], str):
                    raise ValueError(f"{key} must be text.")
                body[key] = args[key]
        return "POST", "/api/v1/health/body", body
    if name == "log_meal":
        return "POST", "/api/v1/health/meal-log", _meal_log_body(args)
    if name == "list_meals":
        _only(name, args, {"from", "to", "limit", "offset", "cursor"})
        query = {}
        for key in ("from", "to"):
            if args.get(key) not in (None, ""):
                query[key] = _day(args[key], key)
        _page(args, query)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/health/meal-log" + suffix, None
    if name == "log_blood_pressure":
        return "POST", "/api/v1/health/blood-pressure", _pressure_body(args)
    if name == "list_blood_pressure":
        _only(name, args, {"from", "to", "limit", "offset", "cursor", "include_hidden"})
        query = {}
        for key in ("from", "to"):
            if args.get(key) not in (None, ""):
                query[key] = _day(args[key], key)
        if args.get("include_hidden") is True:
            query["include_hidden"] = "1"
        elif args.get("include_hidden") not in (None, False):
            raise ValueError("include_hidden must be true or false.")
        _page(args, query)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/health/blood-pressure" + suffix, None
    if name == "add_medication":
        return "POST", "/api/v1/health/medications", _medication_body(args, False)
    if name == "update_medication":
        med_id = _positive(args.get("medication_id"), "medication_id")
        return "POST", f"/api/v1/health/medications/{med_id}/update", _medication_body(args, True)
    if name == "list_medications":
        _only(name, args, {"active", "limit", "offset", "cursor"})
        query: dict[str, Any] = {}
        if "active" in args and args["active"] is not None:
            if not isinstance(args["active"], bool):
                raise ValueError("active must be true or false.")
            query["active"] = "1" if args["active"] else "0"
        _page(args, query)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/health/medications" + suffix, None
    if name == "log_medication_dose":
        _only(name, args, {"medication_id", "taken_at", "notes"})
        med_id = _positive(args.get("medication_id"), "medication_id")
        body: dict[str, Any] = {}
        if args.get("taken_at") not in (None, ""):
            if not isinstance(args["taken_at"], str):
                raise ValueError("taken_at must be a date and time.")
            body["taken_at"] = args["taken_at"]
        if args.get("notes") not in (None, ""):
            if not isinstance(args["notes"], str):
                raise ValueError("notes must be text.")
            body["notes"] = args["notes"]
        return "POST", f"/api/v1/health/medications/{med_id}/doses", body
    if name == "add_appointment":
        return "POST", "/api/v1/health/appointments", _appointment_body(args, False)
    if name == "update_appointment":
        appt_id = _positive(args.get("appointment_id"), "appointment_id")
        return "POST", f"/api/v1/health/appointments/{appt_id}/update", _appointment_body(args, True)
    if name == "list_appointments":
        _only(name, args, {"upcoming", "from", "to", "limit", "offset", "cursor"})
        query: dict[str, Any] = {}
        if "upcoming" in args and args["upcoming"] is not None:
            if not isinstance(args["upcoming"], bool):
                raise ValueError("upcoming must be true or false.")
            if args["upcoming"]:
                query["upcoming"] = "1"
        for key in ("from", "to"):
            if args.get(key) not in (None, ""):
                query[key] = _day(args[key], key)
        _page(args, query)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/health/appointments" + suffix, None
    if name == "health_summary":
        return _health_range(args, "summary")
    if name == "health_setup":
        _empty(name, args)
        return "GET", "/api/v1/health/setup", None
    if name == "health_latest":
        _empty(name, args)
        return "GET", "/api/v1/health/latest", None
    if name == "health_days":
        _only(name, args, {"limit", "before"})
        query = {}
        if "limit" in args and args["limit"] is not None:
            if isinstance(args["limit"], bool) or not isinstance(args["limit"], int) or not 1 <= args["limit"] <= 90:
                raise ValueError("limit must be from 1 to 90.")
            query["limit"] = args["limit"]
        if args.get("before") not in (None, ""):
            query["before"] = _day(args["before"], "before")
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/health/days" + suffix, None
    if name == "health_status_summary":
        _empty(name, args)
        return "GET", "/api/v1/health/status-summary", None
    if name == "health_display_get":
        _empty(name, args)
        return "GET", "/api/v1/health/display", None
    if name == "health_display_set":
        _only(name, args, {"units", "ranges_source", "goal_steps", "goal_sleep_hours", "goal_water_ml", "goal_water_l", "water_unit", "ag1_ml", "coffee_ml", "show_stale", "preferred_sources"})
        body = {}
        for key in ("units", "ranges_source", "goal_steps", "goal_sleep_hours", "goal_water_ml", "goal_water_l", "water_unit", "ag1_ml", "coffee_ml", "show_stale", "preferred_sources"):
            if key in args and args[key] is not None:
                body[key] = args[key]
        return "POST", "/api/v1/health/display", body
    if name == "health_day":
        _only(name, args, {"date", "as_of", "include_superseded"})
        if "date" not in args:
            raise ValueError("health_day requires date.")
        day = _day(args["date"], "date")
        query = {}
        if "as_of" in args and args["as_of"] is not None:
            if not isinstance(args["as_of"], bool):
                raise ValueError("as_of must be true or false.")
            if args["as_of"]:
                query["as_of"] = "1"
        if args.get("include_superseded") is True:
            query["include_superseded"] = "1"
        elif args.get("include_superseded") not in (None, False):
            raise ValueError("include_superseded must be true or false.")
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", f"/api/v1/health/day/{day}" + suffix, None
    if name == "health_ingest_status":
        _empty(name, args)
        return "GET", "/api/v1/health/ingest", None
    if name == "strava_status":
        _empty(name, args)
        return "GET", "/api/v1/strava/status", None
    if name == "list_strava_activities":
        _only(name, args, {"days", "limit", "offset", "cursor"})
        query: dict[str, Any] = {}
        if "days" in args and args["days"] is not None:
            query["days"] = args["days"] if args["days"] in (365, 0) and not isinstance(args["days"], bool) else _range_days(args["days"])
        if "limit" in args and args["limit"] is not None:
            if not isinstance(args["limit"], int) or isinstance(args["limit"], bool) or not 1 <= args["limit"] <= 50:
                raise ValueError("limit must be from 1 to 50.")
            query["limit"] = args["limit"]
        _page(args, query)
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/strava/activities" + suffix, None
    if name == "strava_sync":
        _empty(name, args)
        return "POST", "/api/v1/strava/sync", {}
    if name == "strava_import_history":
        _only(name, args, {"before"})
        return "POST", "/api/v1/strava/history", dict(args)
    if name == "strava_disconnect":
        return _confirmed(args, "strava_disconnect", "/api/v1/strava/disconnect", "Disconnecting Strava deauthorizes the account.")
    if name == "strava_webhook_delete":
        return _confirmed(args, "strava_webhook_delete", "/api/v1/strava/subscription/delete", "Deleting the webhook stops push updates.")
    if name == "home_status":
        _empty(name, args)
        return "GET", "/api/v1/home/status", None
    if name == "home_briefing":
        _only(name, args, {"take"})
        take = args.get("take", False)
        if not isinstance(take, bool):
            raise ValueError("take must be true or false.")
        suffix = "?take=1" if take else ""
        return "GET", "/api/v1/home/briefing" + suffix, None
    if name == "mail_status":
        _empty(name, args)
        return "GET", "/api/v1/mail/status", None
    if name.startswith(("brief_", "graph_", "health_", "home_", "mail_")):
        raise ValueError(f"Unknown tool {name}")
    return None


def _positive(value: Any, field: str) -> int:
    if isinstance(value, bool) or not isinstance(value, int) or value < 1:
        raise ValueError(f"{field} must be a positive id.")
    return value


def _meal_log_body(args: dict[str, Any]) -> dict[str, Any]:
    _only("log_meal", args, {"date", "meal_type", "description", "items", "eaten_out", "place", "cost", "eaten_at", "nutrition", "repeat_id", "recipe_id", "servings"})
    body: dict[str, Any] = {}
    for key in ("repeat_id", "recipe_id"):
        if args.get(key) not in (None, ""):
            body[key] = _positive(args[key], key)
    meal_type = args.get("meal_type")
    if meal_type not in (None, ""):
        if not isinstance(meal_type, str) or meal_type.strip().lower() not in ("breakfast", "lunch", "dinner", "snack", "other"):
            raise ValueError("meal_type must be breakfast, lunch, dinner, snack, or other.")
        body["meal_type"] = meal_type.strip().lower()
    description = args.get("description")
    if isinstance(description, str) and description.strip() != "":
        body["description"] = description
    elif not body.get("repeat_id") and not body.get("recipe_id"):
        raise ValueError("description is required.")
    if args.get("eaten_at") not in (None, ""):
        if not isinstance(args["eaten_at"], str):
            raise ValueError("eaten_at must be a time.")
        body["eaten_at"] = args["eaten_at"]
    if args.get("nutrition") not in (None, {}):
        if not isinstance(args["nutrition"], dict):
            raise ValueError("nutrition must be an object.")
        body["nutrition"] = args["nutrition"]
    if args.get("servings") not in (None, ""):
        body["servings"] = args["servings"]
    if args.get("date") not in (None, ""):
        body["date"] = _day(args["date"], "date")
    if "items" in args and args["items"] is not None:
        if not isinstance(args["items"], list):
            raise ValueError("items must be a list.")
        body["items"] = args["items"]
    if "eaten_out" in args and args["eaten_out"] is not None:
        if not isinstance(args["eaten_out"], bool):
            raise ValueError("eaten_out must be true or false.")
        body["eaten_out"] = args["eaten_out"]
    if args.get("place") not in (None, ""):
        if not isinstance(args["place"], str):
            raise ValueError("place must be text.")
        body["place"] = args["place"]
    if args.get("cost") not in (None, ""):
        cost = args["cost"]
        if isinstance(cost, bool) or not isinstance(cost, (int, float)) or cost < 0 or cost > 100000:
            raise ValueError("cost must be from 0 to 100000.")
        body["cost"] = cost
    return body


def _pressure_body(args: dict[str, Any]) -> dict[str, Any]:
    _only("log_blood_pressure", args, {"systolic", "diastolic", "pulse", "taken_at", "arm", "position", "notes", "source", "origin_pkg", "external_id"})
    systolic = _whole(args.get("systolic"), "systolic", 50, 300)
    diastolic = _whole(args.get("diastolic"), "diastolic", 30, 200)
    if systolic <= diastolic:
        raise ValueError("systolic must be higher than diastolic.")
    body: dict[str, Any] = {"systolic": systolic, "diastolic": diastolic}
    if args.get("pulse") not in (None, ""):
        body["pulse"] = _whole(args.get("pulse"), "pulse", 20, 250)
    if args.get("taken_at") not in (None, ""):
        if not isinstance(args["taken_at"], str):
            raise ValueError("taken_at must be a date and time.")
        body["taken_at"] = args["taken_at"]
    if args.get("arm") not in (None, ""):
        if args["arm"] not in ("left", "right"):
            raise ValueError("arm must be left or right.")
        body["arm"] = args["arm"]
    if args.get("position") not in (None, ""):
        if args["position"] not in ("sitting", "standing", "lying"):
            raise ValueError("position must be sitting, standing, or lying.")
        body["position"] = args["position"]
    if args.get("notes") not in (None, ""):
        if not isinstance(args["notes"], str):
            raise ValueError("notes must be text.")
        body["notes"] = args["notes"]
    for key in ("source", "origin_pkg", "external_id"):
        if args.get(key) not in (None, ""):
            if not isinstance(args[key], str):
                raise ValueError(f"{key} must be text.")
            body[key] = args[key]
    return body


def _medication_body(args: dict[str, Any], updating: bool) -> dict[str, Any]:
    allowed = {"name", "dose", "schedule", "active", "started_on", "stopped_on", "notes"}
    if updating:
        allowed.add("medication_id")
    _only("update_medication" if updating else "add_medication", args, allowed)
    body: dict[str, Any] = {}
    if not updating or "name" in args:
        name = args.get("name")
        if not isinstance(name, str) or name.strip() == "":
            raise ValueError("name is required.")
        body["name"] = name
    for key in ("dose", "schedule", "notes"):
        if key in args and args[key] is not None:
            if not isinstance(args[key], str):
                raise ValueError(f"{key} must be text.")
            body[key] = args[key]
    if "active" in args and args["active"] is not None:
        if not isinstance(args["active"], bool):
            raise ValueError("active must be true or false.")
        body["active"] = args["active"]
    for key in ("started_on", "stopped_on"):
        if args.get(key) not in (None, ""):
            body[key] = _day(args[key], key)
    return body


def _appointment_body(args: dict[str, Any], updating: bool) -> dict[str, Any]:
    allowed = {"provider", "specialty", "starts_at", "datetime", "location", "reason", "status", "follow_up"}
    if updating:
        allowed.add("appointment_id")
    _only("update_appointment" if updating else "add_appointment", args, allowed)
    body: dict[str, Any] = {}
    if not updating or "provider" in args:
        provider = args.get("provider")
        if not isinstance(provider, str) or provider.strip() == "":
            raise ValueError("provider is required.")
        body["provider"] = provider
    when = args.get("starts_at", args.get("datetime"))
    if not updating and when in (None, ""):
        raise ValueError("starts_at is required.")
    if when not in (None, ""):
        if not isinstance(when, str):
            raise ValueError("starts_at must be a date and time.")
        body["starts_at"] = when
    for key in ("specialty", "location", "reason", "follow_up"):
        if key in args and args[key] is not None:
            if not isinstance(args[key], str):
                raise ValueError(f"{key} must be text.")
            body[key] = args[key]
    if args.get("status") not in (None, ""):
        if args["status"] not in ("scheduled", "completed", "cancelled", "missed"):
            raise ValueError("status must be scheduled, completed, cancelled, or missed.")
        body["status"] = args["status"]
    return body


def _whole(value: Any, field: str, low: int, high: int) -> int:
    if isinstance(value, bool) or not isinstance(value, int) or value < low or value > high:
        raise ValueError(f"{field} must be a whole number from {low} to {high}.")
    return value


def _empty(name: str, args: dict[str, Any]) -> None:
    if args:
        raise ValueError(f"{name} takes no arguments.")


def _only(name: str, args: dict[str, Any], allowed: set[str]) -> None:
    unknown = set(args) - allowed
    if unknown:
        raise ValueError(f"{name} does not accept {', '.join(sorted(unknown))}.")


def _kind(value: Any) -> str:
    if value not in ("page", "bill", "envelope", "digest", "health", "brief"):
        raise ValueError("kind must be page, bill, envelope, digest, health, or brief.")
    return str(value)


def _ref(value: Any) -> int:
    if isinstance(value, bool) or not isinstance(value, int) or value < 1:
        raise ValueError("ref must be a positive id.")
    return value


def _day(value: Any, field: str) -> str:
    if not isinstance(value, str) or len(value) != 10 or value[4] != "-" or value[7] != "-":
        raise ValueError(f"{field} must be YYYY-MM-DD.")
    return value


def _days(args: dict[str, Any], keys: tuple[str, ...]) -> str:
    query = {}
    for key in keys:
        if args.get(key) not in (None, ""):
            query[key] = _day(args[key], key)
    return ("?" + urlencode(query)) if query else ""


def _page(args: dict[str, Any], query: dict[str, Any]) -> None:
    for key in ("limit", "offset"):
        if args.get(key) not in (None, ""):
            if isinstance(args[key], bool) or not isinstance(args[key], int):
                raise ValueError(f"{key} must be a whole number.")
            query[key] = args[key]
    if args.get("cursor") not in (None, ""):
        if not isinstance(args["cursor"], str):
            raise ValueError("cursor must be text.")
        query["cursor"] = args["cursor"]


def _range_days(value: Any) -> int:
    if isinstance(value, bool) or not isinstance(value, int) or value not in (7, 30, 90):
        raise ValueError("days must be 7, 30, or 90.")
    return value


def _health_range(args: dict[str, Any], path: str) -> tuple[str, str, None]:
    _only("health_" + path, args, {"days", "limit", "offset", "cursor"})
    if path == "trends" and "days" not in args:
        raise ValueError("health_trends requires days.")
    query: dict[str, Any] = {}
    if "days" in args and args["days"] is not None:
        query["days"] = _range_days(args["days"])
    _page(args, query)
    suffix = ("?" + urlencode(query)) if query else ""
    return "GET", f"/api/v1/health/{path}{suffix}", None


def _confirmed(args: dict[str, Any], name: str, path: str, why: str) -> tuple[str, str, dict[str, Any]]:
    _only(name, args, {"confirm"})
    if not isinstance(args.get("confirm"), bool):
        raise ValueError("confirm must be true or false.")
    if args["confirm"] is not True:
        raise ValueError(why + " Set confirm to true.")
    return "POST", path, {"confirm": True}
