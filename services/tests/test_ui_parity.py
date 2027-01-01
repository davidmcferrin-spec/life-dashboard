"""If a person can see it or do it on a page, it has an MCP tool.

Every PHP API route must be reached by a named tool, or be listed below with the reason it is not.
"""
import re
from pathlib import Path

import pytest

from lifedash.mcp_server import TOOLS, resolve
from lifedash.parity_tools import ENTRIES, resolve_parity
from lifedash.tool_scopes import sample_args, tool_scope

ROOT = Path(__file__).resolve().parents[2]

# Tools that reach more than one route. The sample arguments cover only the first.
VARIANTS = [
    ("digest_sources", {"action": "add", "product": "x", "label": "x", "url": "https://example.com/feed"}),
    ("digest_sources", {"action": "disable", "source_id": 1}),
    ("save_account", {"account_id": 1, "name": "x"}),
    ("refresh_accounts", {"account_id": 1}),
    ("clear_bought", {"list_id": 1}),
    ("discard_playlist_changes", {"playlist_id": 1}),
    ("clear_failed_playlist_changes", {}),
]

BROWSER = "needs this browser: a sign-in, a camera or microphone, a player, or a live connection"
SECRET = "hands out or stores a secret, or changes who has access"
HOOK = "called by another system and not by a person"
PHONE = "the phone app reports its own position; a person or an assistant has none to give"
COVERED = "the same information or action is behind another tool"
SETUP = "first-run setup"
# The rule is not met for these. They need a new token scope first.
GAP = "GAP: the route takes a browser session only"

EXEMPT = {
    r"GET /api/v1/": COVERED,
    r"POST /api/v1/": COVERED,
    r"GET /api/v1/agent-prompt": COVERED,
    r"GET /api/v1/agents/opencode/models": COVERED,
    r"GET /api/v1/audit(/presence)?": COVERED,
    r"GET /api/v1/fitness/widget": COVERED,
    r"GET /api/v1/health/(board.*|brief|trends)": COVERED,
    r"GET /api/v1/health/bowel/latest": COVERED,
    r"POST /api/v1/health/(bowel|water/drinks)/undo": COVERED,
    r"GET /api/v1/metrics/\{id\}": COVERED,
    r"GET /api/v1/projects/slug/\{slug\}": COVERED,
    r"GET /api/v1/pantry/lookup": COVERED,
    r"GET /api/v1/spotify/(library/notes|tracks/catalog|playlists/by-spotify/\{spotify_id\})": COVERED,
    r"GET /api/v1/stocks/sheet": COVERED,
    r"GET /api/v1/money/plaid/settings": COVERED,
    r"GET /api/v1/pages/(images/\{id\}|lookup)": COVERED,
    r"POST /api/v1/pages/\{id\}/(open|embedding|update|archive|unarchive)": COVERED,
    r"POST /api/v1/widgets/\{id\}/update": COVERED,
    r"POST /api/v1/fitness/workouts/seen": COVERED,
    r"POST /api/v1/pantry/(purge|low-stock)": COVERED,
    r"GET /api/v1/hermes/(runs/\{id\}|thread)": COVERED,
    r"POST /api/v1/hermes/(chat|reset)": COVERED,
    r"GET /api/v1/settings/filesystem/browse": COVERED,
    r"(GET|POST) /api/v1/qbittorrent/torrents/\{hash\}/?": COVERED,
    r"POST /api/v1/unraid/(docker|vms)/\{id\}/": COVERED,
    r"POST /api/v1/spotify/playback/": COVERED,
    r"(GET|POST) /api/todos(/widget|/create|/\{id\}/items|/\{id\}/items/create|/items/\{id\}/update)?": COVERED,
    r"GET /api/clock/alarm-sounds?(/.*)?": COVERED,
    r"POST /api/v1/assist/(speak|transcribe)|GET /api/v1/assist/voice|POST /api/v1/speech/transcribe": BROWSER,
    r"GET /api/v1/(realtime/token|spotify/playback/token|spotify/player-config)": BROWSER,
    r"POST /api/v1/money/plaid/(exchange|link-token|items/\{id\}/(link-token|relinked))": BROWSER,
    r"(GET|POST) /api/cloudpad/\{id\}/control(/.*)?": BROWSER,
    r"(GET|POST) /api/bookmarks/capture-.*": BROWSER,
    r"POST /api/clock/alarm-sound(/delete)?": BROWSER,
    r"POST /api/v1/money/plaid/settings|POST /api/v1/stocks/sheet/settings": SECRET,
    r"(GET|POST) /api/v1/tokens.*|POST /api/v1/oauth/clients/\{id\}/update": SECRET,
    r"(GET|POST) /api/v1/life/hooks.*": SECRET,
    r"POST /api/v1/system/deploy/mcp-updates": SECRET,
    r"POST /api/v1/alerts/push": SECRET,
    r"(GET|POST) /api/v1/phone(/tap)?": COVERED,
    r"POST /api/v1/phone/location": PHONE,
    r"GET /api/v1/phone/live": BROWSER,
    r"POST /api/v1/phone/(ask/\{id\}|run)": COVERED,
    r"(GET|POST) /api/share/.*|POST /api/\w+/\{id\}/shares/link.*": SECRET,
    r"(GET|POST) /api/admin/cloud-storage|(GET|POST) /api/storage/(connect|disconnect|dismiss|dropbox-app|migrate|oauth).*": SECRET,
    r"POST /api/v1/life/hook/\{token\}|POST /api/v1/health/ingest|(GET|POST) /api/v1/strava/webhook": HOOK,
    r"POST /api/setup.*|POST /api/jarvis/.*": SETUP,
    r"(GET|POST) /api/files.*|(GET|POST) /api/storage/.*": GAP,
    r"(GET|POST) /api/notifications.*": COVERED,
    r"(GET|POST) /api/preferences": GAP,
    r"(GET|POST) /api/settings/tunnel": GAP,
    r"GET /api/feeds": GAP,
    r"(GET|POST) /api/bookmarks/\{id\}/favicon.*": GAP,
}


def _routes() -> set[tuple[str, str]]:
    out = set()
    for file in [*sorted((ROOT / "src/Api/V1").glob("*.php")), ROOT / "public/index.php"]:
        for method, path in re.findall(r"->(get|post)\(\s*'(/api/[^']*)'", file.read_text(encoding="utf-8")):
            out.add((method.upper(), path))
    return out


def _reached() -> set[tuple[str, str]]:
    calls = [(tool["name"], sample_args(tool["name"])) for tool in TOOLS] + VARIANTS
    return {(method, path.split("?")[0]) for method, path, _ in (resolve(name, dict(args)) for name, args in calls)}


def _uncovered() -> list[str]:
    reached = _reached()
    out = []
    for method, path in sorted(_routes(), key=lambda row: row[1]):
        pattern = re.compile("^" + re.sub(r"\\\{\w+\\\}", "[^/]+", re.escape(path)) + "$")
        if not any(m == method and pattern.match(p) for m, p in reached):
            out.append(f"{method} {path}")
    return out


def test_every_ui_route_has_a_tool_or_a_reason():
    assert len(_routes()) > 400
    missing = [route for route in _uncovered() if not any(re.fullmatch(rule, route) for rule in EXEMPT)]
    assert missing == [], "Add a tool in parity_tools.py, or a reason in EXEMPT."


def test_no_exemption_is_left_over():
    uncovered = _uncovered()
    assert [rule for rule in EXEMPT if not any(re.fullmatch(rule, route) for route in uncovered)] == []


def test_names_are_unique_and_the_new_tools_reach_real_routes():
    names = [tool["name"] for tool in TOOLS]
    assert len(names) == len(set(names))
    routes = {(m, re.sub(r"\{\w+\}", "{}", p)) for m, p in _routes()}
    for entry in ENTRIES:
        assert (entry.method, re.sub(r"\{\w+\}", "{}", entry.path)) in routes, entry.name


@pytest.mark.parametrize("entry", ENTRIES, ids=lambda entry: entry.name)
def test_description_names_the_scope_that_is_checked(entry):
    scope = tool_scope(entry.name, resolve)
    if entry.name in ("ollama_test", "wake_hub_test"):
        # These POST routes only read, and the PHP route asks for the read scope.
        scope = scope.replace(":write", ":read")
    assert any(f"Requires {one}" in entry.about for one in ([scope] if isinstance(scope, str) else scope)), scope


def test_travel_and_packing():
    assert resolve("get_travel_board", {}) == ("GET", "/api/v1/trips/travel", None)
    assert resolve("get_packing_list", {"trip_id": 4}) == ("GET", "/api/v1/trips/4/packing", None)
    assert resolve("add_packing_items", {"trip_id": 4, "items": [" Boots ", "", "Rain\ncoat"]}) == (
        "POST", "/api/v1/trips/4/packing", {"add": "Boots\nRain coat"},
    )
    assert resolve("check_packing_item", {"trip_id": 4, "text": "Boots"}) == (
        "POST", "/api/v1/trips/4/packing", {"text": "Boots", "done": True},
    )
    assert resolve("check_packing_item", {"trip_id": 4, "text": "Boots", "done": False, "line": 9})[2] == {
        "text": "Boots", "done": False, "line": 9,
    }


@pytest.mark.parametrize(("name", "args", "text"), [
    ("get_packing_list", {}, "needs trip_id"),
    ("get_packing_list", {"trip_id": "4/../5"}, "positive integer"),
    ("get_packing_list", {"trip_id": True}, "positive integer"),
    ("add_packing_items", {"trip_id": 1, "items": " "}, "list of text"),
    ("add_packing_items", {"trip_id": 1, "items": [" "]}, "at least one"),
    ("delete_todo", {"todo_id": 1}, "confirm true"),
    ("delete_todo", {"todo_id": 1, "confirm": "true"}, "confirm true"),
    ("get_travel_board", {"trip": 1}, "does not accept trip"),
])
def test_bad_arguments_are_refused(name, args, text):
    with pytest.raises(ValueError, match=text):
        resolve(name, args)


def test_ids_queries_and_confirm():
    assert resolve("delete_datapoint", {"datapoint_id": -7, "confirm": True}) == ("POST", "/api/v1/datapoints/-7/delete", {"confirm": True})
    # The dashboard refuses a delete whose body does not say so.
    assert resolve("delete_timer", {"timer_id": 3, "confirm": True})[2] == {"confirm": True}
    assert resolve("list_datapoints", {"metric_id": 2, "from": "2026-01-01", "to": ""})[1] == "/api/v1/metrics/2/datapoints?from=2026-01-01"
    assert resolve_parity("list_trips", {}) is None


def test_a_camera_answers_with_a_picture():
    import json

    from lifedash.mcp_server import _picture

    shown = _picture(json.dumps({"entity_id": "camera.door", "image": {"type": "image/png", "data": "aGk="}}))
    assert shown["content"][1] == {"type": "image", "data": "aGk=", "mimeType": "image/png"}
    assert _picture('{"error": "no"}') is None


# Pairing is interactive, so it stays off automations. Every other Wake Hub route needs a tool and an action.
# Saving the hub address stays on the Settings page: save keeps the stored token when none is given,
# so an automation could point Wake Hub at another host and that host would receive the bearer token.
WAKE_PAIR = {
    "POST /api/v1/wakehub/devices/{id}/pair",
    "POST /api/v1/wakehub/devices/{id}/remote-pair",
    "POST /api/v1/wakehub/settings",
}
WAKE_ACTION = {
    "GET /api/v1/wakehub/settings": "wake_read",
    "POST /api/v1/wakehub/test": "wake_read",
    "GET /api/v1/wakehub/devices": "wake_read",
    "GET /api/v1/wakehub/salvos": "wake_read",
    "POST /api/v1/wakehub/salvos/{slug}/run": "salvo",
    "GET /api/v1/wakehub/devices/{id}/status": "wake_read",
    "GET /api/v1/wakehub/devices/{id}/power-log": "wake_read",
    "GET /api/v1/wakehub/devices/{id}/metrics": "wake_read",
    "POST /api/v1/wakehub/devices/{id}/wake": "wake",
    "POST /api/v1/wakehub/devices/{id}/power": "wake",
    "GET /api/v1/wakehub/devices/{id}/apps": "wake_read",
    "GET /api/v1/wakehub/devices/{id}/active-app": "wake_read",
    "GET /api/v1/wakehub/devices/{id}/icon": "wake_read",
    "GET /api/v1/wakehub/devices/{id}/media": "wake_read",
    "GET /api/v1/wakehub/devices/{id}/channels": "wake_read",
    "GET /api/v1/wakehub/devices/{id}/device-info": "wake_read",
    "GET /api/v1/wakehub/membership": "wake_read",
    "GET /api/v1/wakehub/devices/{id}/volume": "wake_read",
    "POST /api/v1/wakehub/devices/{id}/volume": "tv_volume",
    "POST /api/v1/wakehub/devices/{id}/key": "tv_key",
    "POST /api/v1/wakehub/devices/{id}/text": "tv_text",
    "POST /api/v1/wakehub/devices/{id}/launch": "tv_launch",
    "POST /api/v1/wakehub/devices/{id}/install": "tv_install",
    "POST /api/v1/wakehub/devices/{id}/input": "tv_input",
    "POST /api/v1/wakehub/devices/{id}/search": "tv_search",
    "POST /api/v1/wakehub/devices/{id}/tune": "tv_tune",
}


def test_wakehub_routes_have_a_tool_and_an_automation_action():
    routes = {f"{method} {path}" for method, path in _routes() if "/wakehub" in path}
    kinds = set(re.findall(r"'([a-z_]+)' => \['label'", (ROOT / "src/Automation/Actions.php").read_text(encoding="utf-8")))
    missing = []
    for route in sorted(routes):
        if route in WAKE_PAIR:
            continue
        if route not in WAKE_ACTION:
            missing.append(route + " has no automation mapping")
            continue
        if WAKE_ACTION[route] not in kinds:
            missing.append(route + " action " + WAKE_ACTION[route])
        method, path = route.split(" ", 1)
        pattern = re.compile("^" + re.sub(r"\\\{\w+\\\}", "[^/]+", re.escape(path)) + "$")
        if not any(m == method and pattern.match(p) for m, p in _reached()):
            missing.append(route + " has no MCP tool")
    assert missing == []
    assert WAKE_PAIR <= routes


def test_home_assistant_calls_keep_confirm():
    call = {"domain": "lock", "service": "unlock", "data": {"entity_id": "lock.front"}}
    # Whether a call needs a yes is decided by the dashboard, so both forms are sent on.
    assert resolve("ha_call_service", call) == ("POST", "/api/v1/homeassistant/call", call)
    assert resolve("ha_call_service", {**call, "confirm": True})[2]["confirm"] is True
