"""dedupe_trips must accept confirm so MCP can apply a dry run."""

from lifedash.mcp_server import resolve
from lifedash.parity_tools import PARITY_TOOLS


def test_dedupe_trips_schema_has_confirm():
    tool = next(row for row in PARITY_TOOLS if row["name"] == "dedupe_trips")
    assert "confirm" in tool["inputSchema"]["properties"]
    method, path, body = resolve("dedupe_trips", {"dry_run": False, "confirm": True, "skip": ["QZ20LM"]})
    assert (method, path) == ("POST", "/api/v1/trips/dedupe")
    assert body["confirm"] is True
    assert body["dry_run"] is False
    assert body["skip"] == ["QZ20LM"]


def test_delete_trip_schema_has_confirm_name():
    tool = next(row for row in PARITY_TOOLS if row["name"] == "delete_trip")
    assert "confirm_name" in tool["inputSchema"]["properties"]
    method, path, body = resolve("delete_trip", {"trip_id": 4, "purge": True, "confirm": True, "confirm_name": "Denver, March"})
    assert (method, path) == ("POST", "/api/v1/trips/4/delete")
    assert body["confirm_name"] == "Denver, March"
    assert body["purge"] is True
