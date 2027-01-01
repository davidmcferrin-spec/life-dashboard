from lifedash.mcp_server import TOOLS, oauth_scopes, resolve
from lifedash.wakehub_tools import resolve_wakehub


def test_wakehub_tools_are_registered():
    names = [tool["name"] for tool in TOOLS]
    expected = [
        "wake_hub_list_devices",
        "wake_hub_device_status",
        "wake_hub_wake",
        "wake_hub_power_action",
        "wake_hub_plug_power_log",
        "wake_hub_list_salvos",
        "wake_hub_run_salvo",
        "wake_hub_membership",
        "wake_hub_tv_volume",
        "wake_hub_tv_set_volume",
    ]
    for name in expected:
        assert name in names
    described = {tool["name"]: tool["description"] for tool in TOOLS if tool["name"] in expected}
    assert "wakehub:read" in described["wake_hub_list_devices"]
    assert "wakehub:read" in described["wake_hub_device_status"]
    assert "wakehub:write" in described["wake_hub_wake"]
    assert "confirm is true" in described["wake_hub_power_action"]
    assert "power_w" in described["wake_hub_device_status"]
    assert "since" in described["wake_hub_plug_power_log"]
    assert "30000" in described["wake_hub_plug_power_log"]
    assert "does not keep a copy" in described["wake_hub_plug_power_log"]
    assert "wakehub:read" in described["wake_hub_list_salvos"]
    assert "confirm is true" in described["wake_hub_run_salvo"]
    assert "wakehub:write" in described["wake_hub_run_salvo"]
    described = {tool["name"]: tool["description"] for tool in TOOLS}
    assert "wakehub:read" in described["wake_hub_membership"]
    assert "wakehub:read" in described["wake_hub_tv_volume"]
    assert "wakehub:write" in described["wake_hub_tv_set_volume"]
    assert "wakehub:read" in oauth_scopes()
    assert "wakehub:write" in oauth_scopes()


def test_wakehub_tools_resolve_to_rest():
    assert resolve("wake_hub_list_devices", {}) == ("GET", "/api/v1/wakehub/devices", None)
    assert resolve("wake_hub_device_status", {"device_id": 4}) == ("GET", "/api/v1/wakehub/devices/4/status", None)
    assert resolve("wake_hub_wake", {"device_id": 4}) == ("POST", "/api/v1/wakehub/devices/4/wake", {})
    method, path, body = resolve("wake_hub_power_action", {"device_id": 4, "action": "on", "confirm": False, "method": "plug"})
    assert (method, path, body) == ("POST", "/api/v1/wakehub/devices/4/power", {"action": "on", "confirm": False, "method": "plug"})


def test_composite_ids_keep_numeric_device_ids():
    assert resolve("wake_hub_device_status", {"device_id": "amt:4"}) == ("GET", "/api/v1/wakehub/devices/amt%3A4/status", None)
    assert resolve("wake_hub_device_status", {"device_id": 2}) == ("GET", "/api/v1/wakehub/devices/2/status", None)
    method, path, body = resolve("wake_hub_power_action", {"device_id": "pdu:1:3", "action": "off", "confirm": True})
    assert (method, path) == ("POST", "/api/v1/wakehub/devices/pdu%3A1%3A3/power")
    assert body["confirm"] is True
    method, path, body = resolve("wake_hub_power_action", {"device_id": "roku:6", "action": "on", "confirm": False})
    assert path == "/api/v1/wakehub/devices/roku%3A6/power"
    assert body["action"] == "on"


def test_destructive_power_is_refused_without_confirm():
    for action in ("off", "cycle", "reboot", "shutdown"):
        try:
            resolve_wakehub("wake_hub_power_action", {"device_id": 4, "action": action, "confirm": False})
        except ValueError as exc:
            assert "confirm" in str(exc)
        else:
            raise AssertionError(f"{action} was sent without confirm")
    try:
        resolve("wake_hub_power_action", {"device_id": 4, "action": "reboot", "confirm": False})
    except ValueError as exc:
        assert "confirm" in str(exc)
    else:
        raise AssertionError("reboot was sent")
    method, path, body = resolve("wake_hub_power_action", {"device_id": 4, "action": "shutdown", "confirm": True})
    assert path == "/api/v1/wakehub/devices/4/power"
    assert body["confirm"] is True
    assert body["action"] == "shutdown"


def test_plug_power_log_uses_the_hub_window():
    method, path, body = resolve("wake_hub_plug_power_log", {
        "device_id": "plug:2",
        "since": "2026-11-29T00:00:00Z",
        "until": "2026-11-30T00:00:00Z",
        "limit": 500,
        "offset": 4,
        "newest": True,
    })
    assert method == "GET"
    assert body is None
    assert path.startswith("/api/v1/wakehub/devices/plug%3A2/power-log?")
    assert "since=2026-11-29T00%3A00%3A00Z" in path
    assert "until=2026-11-30T00%3A00%3A00Z" in path
    assert "limit=500" in path
    assert "offset=4" in path
    assert "newest=true" in path
    assert "newest=1" not in path
    assert "newest=True" not in path
    bare = resolve("wake_hub_plug_power_log", {"device_id": "plug:2"})
    assert "limit=2000" in bare[1]
    assert "offset=0" in bare[1]
    for args in (
        {"device_id": 2},
        {"device_id": "device:2"},
        {"device_id": "plug:2", "limit": 30001},
        {"device_id": "plug:2", "offset": -1},
        {"device_id": "plug:2", "extra": 1},
        {"device_id": "plug:2", "newest": "true"},
    ):
        try:
            resolve("wake_hub_plug_power_log", args)
        except ValueError:
            continue
        raise AssertionError(args)


def test_salvo_tools_list_and_run():
    assert resolve("wake_hub_list_salvos", {}) == ("GET", "/api/v1/wakehub/salvos", None)
    assert resolve("wake_hub_run_salvo", {"salvo": "evening", "confirm": True}) == (
        "POST",
        "/api/v1/wakehub/salvos/evening/run",
        {"confirm": True},
    )
    for args in (
        {"salvo": "evening", "confirm": False},
        {"salvo": "evening"},
        {"salvo": "../evening", "confirm": True},
        {"salvo": "-evening", "confirm": True},
        {"salvo": "evening", "confirm": True, "dry_run": True},
        {},
    ):
        try:
            resolve("wake_hub_run_salvo", args)
        except ValueError:
            continue
        raise AssertionError(args)


def test_tv_remote_tools_resolve_to_rest():
    names = [tool["name"] for tool in TOOLS]
    expected = [
        "wake_hub_tv_apps",
        "wake_hub_tv_active_app",
        "wake_hub_tv_icon",
        "wake_hub_tv_media",
        "wake_hub_tv_channels",
        "wake_hub_tv_device_info",
        "wake_hub_tv_key",
        "wake_hub_tv_text",
        "wake_hub_tv_launch",
        "wake_hub_tv_install",
        "wake_hub_tv_input",
        "wake_hub_tv_search",
        "wake_hub_tv_tune_channel",
        "wake_hub_tv_pair",
        "wake_hub_tv_remote_pair",
    ]
    for name in expected:
        assert name in names
    described = {tool["name"]: tool["description"] for tool in TOOLS if tool["name"] in expected}
    assert "wakehub:read" in described["wake_hub_tv_apps"]
    assert "wakehub:write" in described["wake_hub_tv_key"]
    assert "wakehub:write" in described["wake_hub_tv_tune_channel"]
    assert "roku:6" in described["wake_hub_tv_tune_channel"]
    assert "This device cannot tune channels" in described["wake_hub_tv_tune_channel"]
    assert "Update Wake Hub to tune channels on Roku" in described["wake_hub_tv_tune_channel"]
    assert "Requires metrics:read or wakehub:read." in next(tool["description"] for tool in TOOLS if tool["name"] == "wake_hub_device_metrics")
    assert "confirm is true" in described["wake_hub_tv_key"]
    assert resolve("wake_hub_tv_apps", {"device_id": "roku:6"}) == ("GET", "/api/v1/wakehub/devices/roku%3A6/apps", None)
    assert resolve("wake_hub_tv_icon", {"device_id": "roku:6", "app_id": "12"})[1].startswith("/api/v1/wakehub/devices/roku%3A6/icon?")
    method, path, body = resolve("wake_hub_tv_key", {"device_id": "roku:6", "key": "Home"})
    assert (method, path) == ("POST", "/api/v1/wakehub/devices/roku%3A6/key")
    assert body["confirm"] is False
    method, path, body = resolve("wake_hub_tv_key", {"device_id": "samsung:2", "key": "KEY_POWER", "confirm": True})
    assert body["confirm"] is True
    assert resolve("wake_hub_tv_launch", {"device_id": "roku:6", "app_id": "News"})[2] == {"app_id": "News"}
    assert resolve("wake_hub_tv_tune_channel", {"device_id": "roku:6", "channel": "5.1"}) == (
        "POST", "/api/v1/wakehub/devices/roku%3A6/tune", {"channel": "5.1"},
    )
    assert resolve("wake_hub_tv_pair", {"device_id": "android_tv:3"}) == ("POST", "/api/v1/wakehub/devices/android_tv%3A3/pair", {})
    assert resolve("wake_hub_tv_remote_pair", {"device_id": "android_tv:3"})[2] == {}
    assert resolve("wake_hub_tv_remote_pair", {"device_id": "android_tv:3", "code": "A1B2C3"})[2] == {"code": "A1B2C3"}
    for args in (
        {"device_id": "roku:6", "key": "PowerOff"},
        {"device_id": "roku:6", "key": "Power", "confirm": False},
        {"device_id": "android_tv:3", "key": "Sleep"},
        {"device_id": "samsung:2", "key": "KEY_POWER", "confirm": False},
        {"device_id": "roku:6", "text": "x" * 201},
        {"device_id": "roku:6", "app_id": "nope"},
    ):
        name = "wake_hub_tv_text" if "text" in args else ("wake_hub_tv_icon" if args.get("app_id") == "nope" else "wake_hub_tv_key")
        try:
            resolve(name, args)
        except ValueError:
            continue
        raise AssertionError(args)
    method, path, _ = resolve("wake_hub_power_action", {"device_id": "samsung:2", "action": "on", "confirm": False})
    assert path == "/api/v1/wakehub/devices/samsung%3A2/power"
    method, path, _ = resolve("wake_hub_device_status", {"device_id": "android_tv:3"})
    assert path == "/api/v1/wakehub/devices/android_tv%3A3/status"


def test_wake_hub_device_metrics_uses_wakehub_read():
    from lifedash.tool_scopes import scope_for_path, tool_scope

    assert scope_for_path("/api/v1/wakehub/devices/1/metrics", False) == ["metrics:read", "wakehub:read"]
    assert tool_scope("wake_hub_device_metrics", resolve) == ["metrics:read", "wakehub:read"]
    assert scope_for_path("/api/v1/metrics/1", False) == "metrics:read"
    assert scope_for_path("/api/v1/wakehub/salvos/metrics/run", True) == "wakehub:write"


def test_membership_and_volume_resolve_to_rest():
    assert resolve("wake_hub_membership", {}) == ("GET", "/api/v1/wakehub/membership", None)
    method, path, body = resolve("wake_hub_membership", {"tag": "office"})
    assert (method, path, body) == ("GET", "/api/v1/wakehub/membership?tag=office", None)
    method, path, body = resolve("wake_hub_membership", {"device_id": "roku:6", "salvo": "office-on"})
    assert path.startswith("/api/v1/wakehub/membership?")
    assert "device_id=roku%3A6" in path
    assert "salvo=office-on" in path
    assert resolve("wake_hub_tv_volume", {"device_id": "roku:6"}) == (
        "GET",
        "/api/v1/wakehub/devices/roku%3A6/volume",
        None,
    )
    method, path, body = resolve("wake_hub_tv_set_volume", {"device_id": "roku:6", "action": "set", "volume": 12})
    assert (method, path, body) == ("POST", "/api/v1/wakehub/devices/roku%3A6/volume", {"action": "set", "volume": 12})
    method, path, body = resolve("wake_hub_tv_set_volume", {"device_id": "samsung:2", "action": "mute"})
    assert body == {"action": "mute"}
    try:
        resolve("wake_hub_tv_set_volume", {"device_id": "roku:6", "action": "set"})
    except ValueError as exc:
        assert "volume" in str(exc)
    else:
        raise AssertionError("set without volume was sent")


def test_light_settings_are_passed_on():
    _, path, body = resolve("wake_hub_power_action", {"device_id": "plug:3", "action": "set", "confirm": False, "component": "rgb", "channel": 0, "rgb": [1, 2, 3]})
    assert path == "/api/v1/wakehub/devices/plug%3A3/power"
    assert body == {"action": "set", "confirm": False, "component": "rgb", "channel": 0, "rgb": [1, 2, 3]}
