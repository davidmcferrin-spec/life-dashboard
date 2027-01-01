"""Health batch 2 tools stay on the one list and reach the new routes."""

from lifedash.mcp_server import TOOLS, resolve


def test_health_batch2_tools_are_registered_once():
    names = [tool["name"] for tool in TOOLS]
    for name in (
        "health_import",
        "health_samples",
        "health_hide_reading",
        "health_restore_reading",
        "health_log_glucose",
        "health_glucose",
        "health_log_sleep_night",
        "health_sleep_nights",
    ):
        assert names.count(name) == 1


def test_health_batch2_tools_resolve_onto_health_routes():
    assert resolve("health_import", {
        "source": "withings",
        "records": [{"type": "weight", "id": "w1", "start": "2026-12-18T08:00:00Z", "kg": 80}],
    })[1] == "/api/v1/health/import"
    assert resolve("health_samples", {"kind": "weight"})[1].startswith("/api/v1/health/samples")
    assert resolve("health_hide_reading", {"kind": "weight", "day": "2026-12-18"})[1] == "/api/v1/health/readings/hide"
    assert resolve("health_restore_reading", {"id": 4})[1] == "/api/v1/health/readings/restore"
    assert resolve("health_log_glucose", {"mg_dl": 95, "context": "fasting"})[1] == "/api/v1/health/glucose"
    assert resolve("health_glucose", {"from": "2026-12-01"})[1].startswith("/api/v1/health/glucose")
    assert resolve("health_log_sleep_night", {"day": "2026-12-30", "snore_min": 12})[1] == "/api/v1/health/sleep-nights"
    method, path, _ = resolve("list_blood_pressure", {"from": "2026-12-28", "to": "2026-12-31", "limit": 20})
    assert (method, path) == ("GET", "/api/v1/health/blood-pressure?from=2026-12-28&to=2026-12-31&limit=20")
    method, path, body = resolve("health_log_workout", {
        "title": "Walk",
        "minutes": 30,
        "start": "2026-12-29T18:00:00Z",
        "type": "walking",
        "source": "manual",
    })
    assert (method, path) == ("POST", "/api/v1/health/workouts")
    assert body["type"] == "walking"
