"""Health bridge and Strava tools stay on the one tool list."""

from lifedash.mcp_server import TOOLS, oauth_scopes, resolve


def test_health_and_strava_tools_are_registered_once():
    names = [tool["name"] for tool in TOOLS]
    expected = (
        "health_summary",
        "health_setup",
        "health_trends",
        "health_latest",
        "health_days",
        "health_day",
        "health_status_summary",
        "health_display_get",
        "health_display_set",
        "health_ingest_status",
        "strava_status",
        "list_strava_activities",
        "strava_sync",
        "strava_import_history",
        "strava_disconnect",
        "strava_webhook_delete",
    )
    for name in expected:
        assert names.count(name) == 1
    described = {tool["name"]: tool["description"] for tool in TOOLS}
    assert "health:read" in described["health_summary"]
    assert "health:read" in described["health_latest"]
    assert "health:read" in described["health_days"]
    assert "health:read" in described["health_day"]
    assert "health:read" in described["health_status_summary"]
    assert "health:read" in described["health_display_get"]
    assert "health:write" in described["health_display_set"]
    assert "empty_reason" in described["health_summary"]
    assert "health:read" in described["health_setup"]
    assert "strava:read" in described["strava_status"]
    assert "confirm" in described["strava_disconnect"]
    assert "confirm" in described["strava_webhook_delete"]
    assert "health:read" in oauth_scopes()
    assert "health:write" in oauth_scopes()
    assert "strava:read" in oauth_scopes()
    assert "strava:write" in oauth_scopes()


def test_health_and_strava_routes():
    assert resolve("health_summary", {"days": 30})[:2] == ("GET", "/api/v1/health/summary?days=30")
    assert resolve("health_setup", {})[:2] == ("GET", "/api/v1/health/setup")
    assert resolve("health_trends", {"days": 7})[:2] == ("GET", "/api/v1/health/summary?days=7")
    assert resolve("health_trends", {"days": 7}) == resolve("health_summary", {"days": 7})
    assert resolve("health_latest", {})[:2] == ("GET", "/api/v1/health/latest")
    assert resolve("health_days", {"limit": 30})[:2] == ("GET", "/api/v1/health/days?limit=30")
    assert resolve("health_day", {"date": "2026-12-08", "as_of": True})[:2] == ("GET", "/api/v1/health/day/2026-12-08?as_of=1")
    assert resolve("health_status_summary", {})[:2] == ("GET", "/api/v1/health/status-summary")
    assert resolve("health_display_get", {})[:2] == ("GET", "/api/v1/health/display")
    method, path, body = resolve("health_display_set", {"units": "imperial", "goal_steps": 10000})
    assert (method, path, body) == ("POST", "/api/v1/health/display", {"units": "imperial", "goal_steps": 10000})
    assert resolve("health_ingest_status", {})[:2] == ("GET", "/api/v1/health/ingest")
    assert resolve("strava_status", {})[:2] == ("GET", "/api/v1/strava/status")
    assert resolve("list_strava_activities", {"days": 90, "limit": 5})[0] == "GET"
    assert resolve("list_strava_activities", {"days": 0})[1] == "/api/v1/strava/activities?days=0"
    assert resolve("strava_sync", {})[:2] == ("POST", "/api/v1/strava/sync")
    assert resolve("strava_import_history", {}) == ("POST", "/api/v1/strava/history", {})
    assert resolve("strava_import_history", {"before": 1577836800})[2] == {"before": 1577836800}
    method, path, body = resolve("strava_disconnect", {"confirm": True})
    assert (method, path, body) == ("POST", "/api/v1/strava/disconnect", {"confirm": True})
    method, path, body = resolve("strava_webhook_delete", {"confirm": True})
    assert (method, path, body) == ("POST", "/api/v1/strava/subscription/delete", {"confirm": True})


def test_destructive_strava_calls_require_confirm():
    for name in ("strava_disconnect", "strava_webhook_delete"):
        try:
            resolve(name, {"confirm": False})
        except ValueError as exc:
            assert "confirm" in str(exc)
        else:
            raise AssertionError(name)
