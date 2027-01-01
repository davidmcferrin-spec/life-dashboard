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
