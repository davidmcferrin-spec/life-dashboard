"""Named MCP tools for features that previously had only a generic dashboard path."""
from __future__ import annotations

from typing import Any
from urllib.parse import urlencode


def _tool(
    name: str,
    description: str,
    properties: dict[str, Any] | None = None,
    required: list[str] | None = None,
) -> dict[str, Any]:
    schema: dict[str, Any] = {
        "type": "object",
        "properties": properties or {},
        "additionalProperties": False,
    }
    if required:
        schema["required"] = required
    return {"name": name, "description": description, "inputSchema": schema}


GAP_TOOLS: list[dict[str, Any]] = [
    _tool(
        "save_invest_position",
        "Create or update a manual holding. id updates that row. Does not place a trade. Requires invest:write.",
        {
            "id": {"type": "integer"},
            "symbol": {"type": "string"},
            "name": {"type": "string"},
            "quantity": {"type": "number"},
            "avg_cost": {"type": "number"},
            "mark": {"type": "number"},
        },
        ["symbol", "quantity"],
    ),
    _tool(
        "delete_invest_position",
        "Delete a manual holding. Does not place a trade. Requires invest:write.",
        {"position_id": {"type": "integer"}},
        ["position_id"],
    ),
    _tool(
        "import_invest_activity",
        "Import a Robinhood activity CSV. Does not place a trade. Requires invest:write.",
        {"csv": {"type": "string"}},
        ["csv"],
    ),
    _tool(
        "save_invest_wallet",
        "Save a public wallet address. Requires invest:write.",
        {"address": {"type": "string"}},
        ["address"],
    ),
    _tool("refresh_invest_polymarket", "Refresh public Polymarket data. Does not place a trade. Requires invest:write."),
    _tool(
        "save_invest_cash",
        "Record buying power for today. Null clears it. Does not move money. Requires invest:write.",
        {"cash": {"type": ["number", "null"]}},
    ),
    _tool(
        "list_flights",
        "Flight watches. all true includes flights that have left the dashboard. Say departs_text and arrives_text: the time at that airport, with the dashboard's own time in brackets when it differs. departs_at and arrives_at are the same moments with the airport's offset. departure_at and arrival_at are the dashboard's time. A null departs_zone or arrives_zone means that airport is not known. Requires flights:read.",
        {"all": {"type": "boolean"}},
    ),
    _tool(
        "create_flight",
        "Watch a flight. ident and departure_local are required. Give departure_local and arrival_local exactly as on the ticket (2027-01-04 15:10), and do not convert them: each is read in the time zone of its airport, so origin_icao and dest_icao go with them. A code can be SFO or KSFO. departure_at and arrival_at are for a time in the dashboard's zone, or one with an offset (2027-01-04T15:10:00-08:00). The airport offsets are stored and returned as departs_offset and arrives_offset. The same confirmation, ident, and departure updates that watch. Requires flights:write.",
        {
            "ident": {"type": "string"},
            "departure_at": {"type": "string"},
            "arrival_at": {"type": "string"},
            "departure_local": {"type": "string"},
            "arrival_local": {"type": "string"},
            "origin_icao": {"type": "string"},
            "dest_icao": {"type": "string"},
            "confirmation": {"type": "string"},
            "confirmation_number": {"type": "string"},
        },
        ["ident"],
    ),
    _tool(
        "update_flight",
        "Change a flight watch. Omitted fields stay. departure_local and arrival_local are as on the ticket, as in create_flight, and an empty arrival_local removes the arrival. Changing only an airport does not move the time. Requires flights:write.",
        {
            "flight_id": {"type": "integer"},
            "ident": {"type": "string"},
            "departure_at": {"type": "string"},
            "arrival_at": {"type": ["string", "null"]},
            "departure_local": {"type": "string"},
            "arrival_local": {"type": ["string", "null"]},
            "origin_icao": {"type": ["string", "null"]},
            "dest_icao": {"type": ["string", "null"]},
            "confirmation": {"type": ["string", "null"]},
            "confirmation_number": {"type": ["string", "null"]},
        },
        ["flight_id"],
    ),
    _tool(
        "delete_flight",
        "Delete a flight watch. Requires flights:write.",
        {"flight_id": {"type": "integer"}},
        ["flight_id"],
    ),
    _tool(
        "list_packages",
        "Package watches. all true includes delivered packages. Requires packages:read.",
        {"all": {"type": "boolean"}},
    ),
    _tool(
        "create_package",
        "Watch a package. tracking_number is required. carrier defaults to auto. Requires packages:write.",
        {
            "tracking_number": {"type": "string"},
            "carrier": {"type": "string"},
            "label": {"type": "string"},
            "external_url": {"type": "string"},
        },
        ["tracking_number"],
    ),
    _tool(
        "update_package",
        "Change a package watch. Requires packages:write.",
        {
            "package_id": {"type": "integer"},
            "tracking_number": {"type": "string"},
            "carrier": {"type": "string"},
            "label": {"type": ["string", "null"]},
            "external_url": {"type": ["string", "null"]},
        },
        ["package_id"],
    ),
    _tool(
        "delete_package",
        "Delete a package watch. Requires packages:write.",
        {"package_id": {"type": "integer"}},
        ["package_id"],
    ),
    _tool("list_bookmarks", "Bookmark folders and unfiled bookmarks. Requires bookmarks:read."),
    _tool(
        "create_bookmark",
        "Add a bookmark. title and url are required. Requires bookmarks:write.",
        {
            "title": {"type": "string"},
            "url": {"type": "string"},
            "folder_id": {"type": ["integer", "null"]},
            "favicon_url": {"type": "string"},
            "fetch_favicon": {"type": "boolean"},
        },
        ["title", "url"],
    ),
    _tool(
        "update_bookmark",
        "Change a bookmark. Requires bookmarks:write.",
        {
            "bookmark_id": {"type": "integer"},
            "title": {"type": "string"},
            "url": {"type": "string"},
            "folder_id": {"type": ["integer", "null"]},
            "favicon_url": {"type": ["string", "null"]},
        },
        ["bookmark_id", "title", "url"],
    ),
    _tool(
        "delete_bookmark",
        "Delete a bookmark. Requires bookmarks:write.",
        {"bookmark_id": {"type": "integer"}},
        ["bookmark_id"],
    ),
    _tool(
        "create_bookmark_folder",
        "Create a bookmark folder. Requires bookmarks:write.",
        {"name": {"type": "string"}, "icon": {"type": "string"}},
        ["name"],
    ),
    _tool(
        "update_bookmark_folder",
        "Rename a bookmark folder. Requires bookmarks:write.",
        {"folder_id": {"type": "integer"}, "name": {"type": "string"}, "icon": {"type": ["string", "null"]}},
        ["folder_id", "name"],
    ),
    _tool(
        "delete_bookmark_folder",
        "Delete a bookmark folder. Requires bookmarks:write.",
        {"folder_id": {"type": "integer"}},
        ["folder_id"],
    ),
    _tool(
        "list_clipboards",
        "Cloud clipboards. pinned true keeps only boards pinned to the dashboard. Requires clipboards:read.",
        {"pinned": {"type": "boolean"}},
    ),
    _tool(
        "get_clipboard",
        "One clipboard and its text. since_version returns the board only when it is newer. Requires clipboards:read.",
        {"clipboard_id": {"type": "integer"}, "since_version": {"type": "integer"}},
        ["clipboard_id"],
    ),
    _tool(
        "create_clipboard",
        "Create a clipboard. Requires clipboards:write.",
        {"name": {"type": "string"}, "pin_to_dashboard": {"type": "boolean"}},
    ),
    _tool(
        "save_clipboard",
        "Save clipboard text. version is the board version being replaced. Requires clipboards:write.",
        {"clipboard_id": {"type": "integer"}, "content": {"type": "string"}, "version": {"type": "integer"}},
        ["clipboard_id", "content", "version"],
    ),
    _tool(
        "update_clipboard",
        "Change a clipboard name, pin, or auto-save, or save its text. "
        "content and version save the text. name, pin_to_dashboard, and auto_save change settings. "
        "Requires clipboards:write.",
        {
            "clipboard_id": {"type": "integer"},
            "name": {"type": "string"},
            "pin_to_dashboard": {"type": "boolean"},
            "auto_save": {"type": "boolean"},
            "content": {"type": "string"},
            "version": {"type": "integer"},
        },
        ["clipboard_id"],
    ),
    _tool(
        "delete_clipboard",
        "Delete a clipboard. Requires clipboards:write.",
        {"clipboard_id": {"type": "integer"}},
        ["clipboard_id"],
    ),
    _tool("list_cloudpad", "CloudPad canvases. Requires clipboards:read."),
    _tool(
        "get_cloudpad",
        "One CloudPad canvas. since_version returns the canvas only when it is newer. Requires clipboards:read.",
        {"canvas_id": {"type": "integer"}, "since_version": {"type": "integer"}},
        ["canvas_id"],
    ),
    _tool(
        "create_cloudpad",
        "Create a CloudPad canvas. Requires clipboards:write.",
        {"name": {"type": "string"}},
    ),
    _tool(
        "save_cloudpad",
        "Save CloudPad canvas content. version is the canvas version being replaced. Requires clipboards:write.",
        {"canvas_id": {"type": "integer"}, "content": {"type": "string"}, "version": {"type": "integer"}},
        ["canvas_id", "content", "version"],
    ),
    _tool(
        "update_cloudpad",
        "Rename a CloudPad canvas, or save its content. content and version save the canvas. name renames it. Requires clipboards:write.",
        {
            "canvas_id": {"type": "integer"},
            "name": {"type": "string"},
            "content": {"type": "string"},
            "version": {"type": "integer"},
        },
        ["canvas_id"],
    ),
    _tool(
        "delete_cloudpad",
        "Delete a CloudPad canvas. Requires clipboards:write.",
        {"canvas_id": {"type": "integer"}},
        ["canvas_id"],
    ),
    _tool(
        "get_weather",
        "Current weather for lat and lon. Uses the OpenWeatherMap key saved in Setup. Requires widgets:read.",
        {"lat": {"type": "number"}, "lon": {"type": "number"}},
        ["lat", "lon"],
    ),
    _tool("list_pings", "Ping targets and their last result. Requires widgets:read."),
    _tool(
        "create_ping",
        "Add a ping target. label and target are required. Requires widgets:write.",
        {"label": {"type": "string"}, "target": {"type": "string"}},
        ["label", "target"],
    ),
    _tool(
        "update_ping",
        "Change a ping target. Requires widgets:write.",
        {"ping_id": {"type": "integer"}, "label": {"type": "string"}, "target": {"type": "string"}},
        ["ping_id"],
    ),
    _tool(
        "delete_ping",
        "Delete a ping target. Requires widgets:write.",
        {"ping_id": {"type": "integer"}},
        ["ping_id"],
    ),
    _tool("get_clock", "Clock page settings, including the alarm. Requires widgets:read."),
    _tool(
        "save_clock",
        "Save Clock page settings and the alarm. Omitted fields stay. Requires widgets:write.",
        {
            "timezone_auto": {"type": "boolean"},
            "timezone": {"type": "string"},
            "format": {"type": "string"},
            "show_seconds": {"type": "boolean"},
            "font": {"type": "string"},
            "colon_blink": {"type": "boolean"},
            "date_position": {"type": "string"},
            "background": {"type": "string", "enum": ["theme", "black", "stars"]},
            "show_broadcast_week": {"type": "boolean"},
            "time_color": {"type": "string"},
            "date_color": {"type": "string"},
            "scale_percent": {"type": "integer"},
            "alarm": {"type": "object"},
        },
    ),
    _tool("list_clock_alarm_sounds", "Alarm sounds available for the Clock page. Requires widgets:read."),
    _tool("get_time", "Server time used by the clock page. Requires widgets:read."),
]


def resolve_gap(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name == "save_invest_position":
        return "POST", "/api/v1/invest/positions", _pick(args, ("id", "symbol", "name", "quantity", "avg_cost", "mark"))
    if name == "delete_invest_position":
        return "POST", f"/api/v1/invest/positions/{_id(args, 'position_id')}/delete", {}
    if name == "import_invest_activity":
        csv = args.get("csv")
        if not isinstance(csv, str) or csv.strip() == "":
            raise ValueError("csv is required.")
        return "POST", "/api/v1/invest/import", {"csv": csv}
    if name == "save_invest_wallet":
        address = args.get("address")
        if not isinstance(address, str) or address.strip() == "":
            raise ValueError("address is required.")
        return "POST", "/api/v1/invest/wallet", {"address": address}
    if name == "refresh_invest_polymarket":
        _empty(name, args)
        return "POST", "/api/v1/invest/polymarket/refresh", {}
    if name == "save_invest_cash":
        if "cash" not in args:
            raise ValueError("cash is required.")
        return "POST", "/api/v1/invest/cash", {"cash": args.get("cash")}
    if name == "list_flights":
        return "GET", "/api/flights" + _flag(args, "all"), None
    if name == "create_flight":
        body = _pick(args, ("ident", "departure_at", "arrival_at", "departure_local", "arrival_local", "origin_icao", "dest_icao", "confirmation", "confirmation_number"))
        if "confirmation_number" in body and "confirmation" not in body:
            body["confirmation"] = body.pop("confirmation_number")
        return "POST", "/api/flights/create", body
    if name == "update_flight":
        body = _pick(args, ("ident", "departure_at", "arrival_at", "departure_local", "arrival_local", "origin_icao", "dest_icao", "confirmation", "confirmation_number"))
        if "confirmation_number" in body and "confirmation" not in body:
            body["confirmation"] = body.pop("confirmation_number")
        return "POST", f"/api/flights/{_id(args, 'flight_id')}/update", body
    if name == "delete_flight":
        return "POST", f"/api/flights/{_id(args, 'flight_id')}/delete", {}
    if name == "list_packages":
        return "GET", "/api/packages" + _flag(args, "all"), None
    if name == "create_package":
        return "POST", "/api/packages/create", _pick(args, ("tracking_number", "carrier", "label", "external_url"))
    if name == "update_package":
        return "POST", f"/api/packages/{_id(args, 'package_id')}/update", _pick(args, ("tracking_number", "carrier", "label", "external_url"))
    if name == "delete_package":
        return "POST", f"/api/packages/{_id(args, 'package_id')}/delete", {}
    if name == "list_bookmarks":
        _empty(name, args)
        return "GET", "/api/bookmarks", None
    if name == "create_bookmark":
        return "POST", "/api/bookmarks/create", _pick(args, ("title", "url", "folder_id", "favicon_url", "fetch_favicon"))
    if name == "update_bookmark":
        return "POST", f"/api/bookmarks/{_id(args, 'bookmark_id')}/update", _pick(args, ("title", "url", "folder_id", "favicon_url"))
    if name == "delete_bookmark":
        return "POST", f"/api/bookmarks/{_id(args, 'bookmark_id')}/delete", {}
    if name == "create_bookmark_folder":
        return "POST", "/api/bookmarks/folders/create", _pick(args, ("name", "icon"))
    if name == "update_bookmark_folder":
        return "POST", f"/api/bookmarks/folders/{_id(args, 'folder_id')}/update", _pick(args, ("name", "icon"))
    if name == "delete_bookmark_folder":
        return "POST", f"/api/bookmarks/folders/{_id(args, 'folder_id')}/delete", {}
    if name == "list_clipboards":
        return "GET", "/api/clipboards" + _flag(args, "pinned"), None
    if name == "get_clipboard":
        query = ""
        if args.get("since_version") not in (None, ""):
            query = "?" + urlencode({"since_version": int(args["since_version"])})
        return "GET", f"/api/clipboards/{_id(args, 'clipboard_id')}" + query, None
    if name == "create_clipboard":
        return "POST", "/api/clipboards/create", _pick(args, ("name", "pin_to_dashboard"))
    if name == "save_clipboard":
        return "POST", f"/api/clipboards/{_id(args, 'clipboard_id')}/save", _pick(args, ("content", "version"))
    if name == "update_clipboard":
        if "content" in args or "version" in args:
            return "POST", f"/api/clipboards/{_id(args, 'clipboard_id')}/save", _pick(args, ("content", "version"))
        return "POST", f"/api/clipboards/{_id(args, 'clipboard_id')}/settings", _pick(args, ("name", "pin_to_dashboard", "auto_save"))
    if name == "delete_clipboard":
        return "POST", f"/api/clipboards/{_id(args, 'clipboard_id')}/delete", {}
    if name == "list_cloudpad":
        _empty(name, args)
        return "GET", "/api/cloudpad", None
    if name == "get_cloudpad":
        query = ""
        if args.get("since_version") not in (None, ""):
            query = "?" + urlencode({"since_version": int(args["since_version"])})
        return "GET", f"/api/cloudpad/{_id(args, 'canvas_id')}" + query, None
    if name == "create_cloudpad":
        return "POST", "/api/cloudpad/create", _pick(args, ("name",))
    if name == "save_cloudpad":
        return "POST", f"/api/cloudpad/{_id(args, 'canvas_id')}/save", _pick(args, ("content", "version"))
    if name == "update_cloudpad":
        if "content" in args or "version" in args:
            return "POST", f"/api/cloudpad/{_id(args, 'canvas_id')}/save", _pick(args, ("content", "version"))
        return "POST", f"/api/cloudpad/{_id(args, 'canvas_id')}/update", _pick(args, ("name",))
    if name == "delete_cloudpad":
        return "POST", f"/api/cloudpad/{_id(args, 'canvas_id')}/delete", {}
    if name == "get_weather":
        if args.get("lat") in (None, "") or args.get("lon") in (None, ""):
            raise ValueError("lat and lon are required.")
        return "GET", "/api/weather?" + urlencode({"lat": args["lat"], "lon": args["lon"]}), None
    if name == "list_pings":
        _empty(name, args)
        return "GET", "/api/pings", None
    if name == "create_ping":
        return "POST", "/api/pings/create", _pick(args, ("label", "target"))
    if name == "update_ping":
        return "POST", f"/api/pings/{_id(args, 'ping_id')}/update", _pick(args, ("label", "target"))
    if name == "delete_ping":
        return "POST", f"/api/pings/{_id(args, 'ping_id')}/delete", {}
    if name == "get_clock":
        _empty(name, args)
        return "GET", "/api/v1/clock", None
    if name == "save_clock":
        return "POST", "/api/v1/clock", dict(args)
    if name == "list_clock_alarm_sounds":
        _empty(name, args)
        return "GET", "/api/v1/clock/alarm-sounds", None
    if name == "get_time":
        _empty(name, args)
        return "GET", "/api/time", None
    return None


def _empty(name: str, args: dict[str, Any]) -> None:
    if args:
        raise ValueError(f"{name} takes no arguments.")


def _id(args: dict[str, Any], key: str) -> int:
    value = args.get(key)
    if isinstance(value, bool) or not isinstance(value, int) or value < 1:
        raise ValueError(f"{key} must be a positive id.")
    return value


def _pick(args: dict[str, Any], keys: tuple[str, ...]) -> dict[str, Any]:
    return {key: args[key] for key in keys if key in args}


def _flag(args: dict[str, Any], key: str) -> str:
    if args.get(key) is True:
        return "?" + urlencode({key: "1"})
    if args and set(args) - {key}:
        raise ValueError(f"Unexpected argument for this tool.")
    if key in args and args[key] not in (True, False, None):
        raise ValueError(f"{key} must be true or false.")
    return ""
