"""MCP tools for the fitness profile, 30-day cycle, and challenge log."""

from __future__ import annotations

from typing import Any
from urllib.parse import urlencode

FITNESS_TOOLS: list[dict[str, Any]] = [
    {
        "name": "fitness_profile_get",
        "description": "Fitness profile for this user: goals, schedule, food prefs, and safety_screen (clear or needs_clearance only). Uses fitness:read.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "fitness_profile_set",
        "description": (
            "Save the fitness profile. safety_screen is only clear or needs_clearance. "
            "Do not send which safety question was answered. Uses fitness:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "goals": {"type": "array", "items": {"type": "string"}},
                "experience": {"type": ["string", "null"]},
                "equipment": {"type": "array", "items": {"type": "string"}},
                "days_per_week": {"type": ["integer", "null"]},
                "session_min": {"type": ["integer", "null"]},
                "preferred_time": {"type": ["string", "null"]},
                "units": {"type": "string"},
                "height": {"type": ["number", "null"]},
                "weight": {"type": ["number", "null"]},
                "food": {"type": "object"},
                "budget": {"type": "object"},
                "wearable": {"type": ["string", "null"]},
                "bedtime": {"type": ["string", "null"]},
                "wake": {"type": ["string", "null"]},
                "morning_messages": {"type": "string"},
                "start_date": {"type": ["string", "null"]},
                "limits": {"type": "array", "items": {"type": "string"}},
                "safety_screen": {"type": ["string", "null"]},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_program_get",
        "description": "Current 30-day cycle, or cycle_id for an older cycle. Includes the read-only change log. Uses fitness:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"cycle_id": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_program_set",
        "description": "Replace the whole current cycle with 30 days. Optional cycle_id and reason. Uses fitness:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "days": {"type": "array"},
                "cycle_id": {"type": "integer"},
                "reason": {"type": "string"},
            },
            "required": ["days"],
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_program_change",
        "description": "Edit one or more program days and append a dated change-log reason. Uses fitness:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "days": {"type": "array"},
                "reason": {"type": "string"},
                "cycle_id": {"type": "integer"},
            },
            "required": ["days", "reason"],
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_program_new_cycle",
        "description": "Start a new 30-day cycle with its own start_date. Older cycles stay readable. Uses fitness:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "start_date": {"type": "string"},
                "days": {"type": "array"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_log_day",
        "description": (
            "Upsert one challenge day. Empty sleep, HRV, resting HR, steps, weight, and workouts "
            "prefill from stored health data, with provenance. Missing numbers stay empty. Uses fitness:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "date": {"type": "string"},
                "move": {"type": "string"},
                "fuel": {"type": "string"},
                "recover": {"type": "string"},
                "session_type": {"type": ["string", "null"]},
                "session_done": {"type": ["string", "null"]},
                "floor_day": {"type": ["string", "null"]},
                "top_set": {"type": ["string", "null"]},
                "zone2_min": {"type": ["number", "null"]},
                "mobility_min": {"type": ["number", "null"]},
                "bedtime_hit": {"type": ["string", "null"]},
                "protein_g": {"type": ["number", "null"]},
                "steps": {"type": ["number", "null"]},
                "sleep_hours": {"type": ["number", "null"]},
                "readiness_1to5": {"type": ["integer", "null"]},
                "recovery_pct": {"type": ["number", "null"]},
                "hrv_ms": {"type": ["number", "null"]},
                "rhr_bpm": {"type": ["number", "null"]},
                "weight": {"type": ["number", "null"]},
                "notes": {"type": ["string", "null"]},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_days",
        "description": "Challenge log rows from from through to (YYYY-MM-DD). Uses fitness:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"from": {"type": "string"}, "to": {"type": "string"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_grid",
        "description": "Challenge grid, 6 squares per row, plus streak. One blank is a warning. Two blanks reset. Uses fitness:read.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "fitness_benchmark_set",
        "description": "Save Day 1 or Day 29 benchmarks for the current cycle. which is day1 or day29. Uses fitness:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "which": {"type": "string"},
                "date": {"type": ["string", "null"]},
                "pushups": {"type": ["integer", "null"]},
                "pushup_version": {"type": ["string", "null"]},
                "sit_to_stand": {"type": ["integer", "null"]},
                "plank_sec": {"type": ["integer", "null"]},
                "mile_time": {"type": ["string", "null"]},
                "mile_avg_hr": {"type": ["integer", "null"]},
                "lift_name": {"type": ["string", "null"]},
                "lift_load": {"type": ["number", "null"]},
                "lift_reps": {"type": ["integer", "null"]},
                "cycle_id": {"type": "integer"},
            },
            "required": ["which"],
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_benchmarks",
        "description": "Day 1 and Day 29 benchmarks and the comparison. Uses fitness:read.",
        "inputSchema": {
            "type": "object",
            "properties": {"cycle_id": {"type": "integer"}},
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_trends",
        "description": "7-day and 28-day averages and direction from health data plus the challenge log. Weight is 7-day only. Uses fitness:read.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "fitness_today",
        "description": "Today's challenge day, session, floor, focus, Daily 3 so far, readiness, and milestone flag. Uses fitness:read.",
        "inputSchema": {"type": "object", "properties": {}, "additionalProperties": False},
    },
    {
        "name": "fitness_flag_add",
        "description": "Append a coach flag: date, slot AM|midday|PM|recap, topic, sent or held, gist. Uses fitness:write.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "date": {"type": "string"},
                "slot": {"type": "string"},
                "topic": {"type": "string"},
                "status": {"type": "string"},
                "gist": {"type": "string"},
            },
            "required": ["slot", "topic", "status", "gist"],
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_flags",
        "description": (
            "Coach flags since a date, optionally filtered by topic. "
            "recent_topic checks whether that topic was sent in the last N days (default 3). Uses fitness:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "since": {"type": "string"},
                "topic": {"type": "string"},
                "recent_topic": {"type": "string"},
                "days": {"type": "integer"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "fitness_workout_seen",
        "description": (
            "Check whether a workout id was already handled. Pass mark true to record it. "
            "The daytime watch uses this so the same workout is not answered twice. "
            "Check uses fitness:read. Mark uses fitness:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "workout_id": {"type": "string"},
                "mark": {"type": "boolean"},
            },
            "required": ["workout_id"],
            "additionalProperties": False,
        },
    },
]


def resolve_fitness(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name == "fitness_profile_get":
        if args:
            raise ValueError("fitness_profile_get takes no arguments.")
        return "GET", "/api/v1/fitness/profile", None
    if name == "fitness_profile_set":
        return "POST", "/api/v1/fitness/profile", dict(args)
    if name == "fitness_program_get":
        query = {}
        if args.get("cycle_id") is not None:
            query["cycle_id"] = int(args["cycle_id"])
        path = "/api/v1/fitness/program"
        if query:
            path += "?" + urlencode(query)
        return "GET", path, None
    if name == "fitness_program_set":
        if not isinstance(args.get("days"), list):
            raise ValueError("days must be a list of 30 program days.")
        return "POST", "/api/v1/fitness/program", dict(args)
    if name == "fitness_program_change":
        if not isinstance(args.get("days"), list) or not str(args.get("reason") or "").strip():
            raise ValueError("days and reason are required.")
        return "POST", "/api/v1/fitness/program/change", dict(args)
    if name == "fitness_program_new_cycle":
        return "POST", "/api/v1/fitness/program/cycle", dict(args)
    if name == "fitness_log_day":
        return "POST", "/api/v1/fitness/log", dict(args)
    if name == "fitness_days":
        query = {}
        if args.get("from"):
            query["from"] = str(args["from"])
        if args.get("to"):
            query["to"] = str(args["to"])
        path = "/api/v1/fitness/days"
        if query:
            path += "?" + urlencode(query)
        return "GET", path, None
    if name == "fitness_grid":
        if args:
            raise ValueError("fitness_grid takes no arguments.")
        return "GET", "/api/v1/fitness/grid", None
    if name == "fitness_benchmark_set":
        if args.get("which") not in ("day1", "day29"):
            raise ValueError("which must be day1 or day29.")
        return "POST", "/api/v1/fitness/benchmarks", dict(args)
    if name == "fitness_benchmarks":
        query = {}
        if args.get("cycle_id") is not None:
            query["cycle_id"] = int(args["cycle_id"])
        path = "/api/v1/fitness/benchmarks"
        if query:
            path += "?" + urlencode(query)
        return "GET", path, None
    if name == "fitness_trends":
        if args:
            raise ValueError("fitness_trends takes no arguments.")
        return "GET", "/api/v1/fitness/trends", None
    if name == "fitness_today":
        if args:
            raise ValueError("fitness_today takes no arguments.")
        return "GET", "/api/v1/fitness/today", None
    if name == "fitness_flag_add":
        return "POST", "/api/v1/fitness/flags", dict(args)
    if name == "fitness_flags":
        query = {}
        for key in ("since", "topic", "recent_topic"):
            if args.get(key):
                query[key] = str(args[key])
        if args.get("days") is not None:
            query["days"] = int(args["days"])
        path = "/api/v1/fitness/flags"
        if query:
            path += "?" + urlencode(query)
        return "GET", path, None
    if name == "fitness_workout_seen":
        workout_id = str(args.get("workout_id") or "").strip()
        if not workout_id:
            raise ValueError("workout_id is required.")
        if args.get("mark") is True:
            return "POST", "/api/v1/fitness/workouts/seen", {"workout_id": workout_id}
        return "GET", "/api/v1/fitness/workouts/seen?" + urlencode({"workout_id": workout_id}), None
    return None
