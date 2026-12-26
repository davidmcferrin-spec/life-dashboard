import pytest

from lifedash.fitness_tools import resolve_fitness
from lifedash.mcp_server import TOOLS, oauth_scopes, resolve


NAMES = [
    "fitness_profile_get",
    "fitness_profile_set",
    "fitness_program_get",
    "fitness_program_set",
    "fitness_program_change",
    "fitness_program_new_cycle",
    "fitness_log_day",
    "fitness_days",
    "fitness_grid",
    "fitness_benchmark_set",
    "fitness_benchmarks",
    "fitness_trends",
    "fitness_today",
    "fitness_flag_add",
    "fitness_flags",
    "fitness_workout_seen",
]


def test_fitness_tools_are_registered_once_with_scopes():
    names = [tool["name"] for tool in TOOLS]
    described = {tool["name"]: tool["description"] for tool in TOOLS if tool["name"] in NAMES}
    for name in NAMES:
        assert names.count(name) == 1
        assert name in described
    assert "fitness:read" in described["fitness_profile_get"]
    assert "fitness:write" in described["fitness_profile_set"]
    assert "fitness:write" in described["fitness_program_set"]
    assert "fitness:write" in described["fitness_log_day"]
    assert "fitness:read" in described["fitness_today"]
    assert "fitness:read" in oauth_scopes()
    assert "fitness:write" in oauth_scopes()


def test_fitness_tools_resolve_onto_the_fitness_api():
    assert resolve("fitness_profile_get", {}) == ("GET", "/api/v1/fitness/profile", None)
    assert resolve("fitness_today", {})[:2] == ("GET", "/api/v1/fitness/today")
    assert resolve("fitness_grid", {})[:2] == ("GET", "/api/v1/fitness/grid")
    method, path, body = resolve("fitness_log_day", {"date": "2026-12-08", "move": "yes"})
    assert method == "POST" and path == "/api/v1/fitness/log"
    assert body["move"] == "yes"
    assert resolve("fitness_days", {"from": "2026-12-01", "to": "2026-12-08"})[1].startswith("/api/v1/fitness/days?")
    assert resolve("fitness_program_change", {"days": [{"day": 2}], "reason": "low readiness"})[1] == "/api/v1/fitness/program/change"
    assert resolve("fitness_flags", {"recent_topic": "sleep", "days": 3})[1].startswith("/api/v1/fitness/flags?")
    assert resolve("fitness_workout_seen", {"workout_id": "abc"})[0] == "GET"
    assert resolve("fitness_workout_seen", {"workout_id": "abc", "mark": True}) == (
        "POST",
        "/api/v1/fitness/workouts/seen",
        {"workout_id": "abc"},
    )
    assert resolve_fitness("list_projects", {}) is None


def test_fitness_tools_reject_bad_arguments():
    with pytest.raises(ValueError, match="which"):
        resolve("fitness_benchmark_set", {"which": "day2"})
    with pytest.raises(ValueError, match="reason"):
        resolve("fitness_program_change", {"days": [{"day": 1}]})
    with pytest.raises(ValueError, match="workout_id"):
        resolve("fitness_workout_seen", {"workout_id": ""})
