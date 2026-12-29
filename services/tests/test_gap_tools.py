from lifedash.mcp_server import TOOLS, resolve


def test_gap_tools_are_registered_and_resolve():
    names = {tool["name"] for tool in TOOLS}
    for name in (
        "save_invest_position", "delete_invest_position", "import_invest_activity",
        "save_invest_wallet", "refresh_invest_polymarket", "save_invest_cash",
        "list_flights", "create_flight", "update_flight", "delete_flight",
        "list_packages", "create_package", "update_package", "delete_package",
        "list_bookmarks", "create_bookmark", "update_bookmark", "delete_bookmark",
        "create_bookmark_folder", "update_bookmark_folder", "delete_bookmark_folder",
        "list_clipboards", "get_clipboard", "create_clipboard", "save_clipboard",
        "update_clipboard", "delete_clipboard",
        "list_cloudpad", "get_cloudpad", "create_cloudpad", "save_cloudpad",
        "update_cloudpad", "delete_cloudpad",
        "get_weather", "list_pings", "create_ping", "update_ping", "delete_ping",
        "get_clock", "save_clock", "list_clock_alarm_sounds", "get_time",
    ):
        assert name in names

    assert resolve("save_invest_position", {"symbol": "VOO", "quantity": 1}) == (
        "POST", "/api/v1/invest/positions", {"symbol": "VOO", "quantity": 1},
    )
    assert resolve("list_flights", {"all": True}) == ("GET", "/api/flights?all=1", None)
    assert resolve("create_package", {"tracking_number": "1Z"})[1] == "/api/packages/create"
    assert resolve("list_bookmarks", {}) == ("GET", "/api/bookmarks", None)
    assert resolve("save_clipboard", {"clipboard_id": 2, "content": "hi", "version": 1})[1] == "/api/clipboards/2/save"
    assert resolve("list_cloudpad", {}) == ("GET", "/api/cloudpad", None)
    assert resolve("get_weather", {"lat": 34.7, "lon": -86.6})[1].startswith("/api/weather?")
    assert resolve("list_pings", {}) == ("GET", "/api/pings", None)
    assert resolve("get_clock", {}) == ("GET", "/api/v1/clock", None)
    assert resolve("get_time", {}) == ("GET", "/api/time", None)
    assert "invest_scorecard" in names
