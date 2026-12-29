"""MCP tools for Wake Hub.

The dashboard calls Wake Hub's REST API. The bearer token stays in Settings
and is not an argument of these tools.
"""

from __future__ import annotations

import re
from typing import Any
from urllib.parse import quote, urlencode

_EMPTY = {"type": "object", "properties": {}, "additionalProperties": False}
_ACTIONS = ("on", "off", "cycle", "reboot", "shutdown")
_LIGHT = ("channel", "component", "brightness", "rgb", "white", "ct")
_DESTRUCTIVE = frozenset({"off", "cycle", "reboot", "shutdown"})
_METHODS = ("auto", "wol", "pdu", "amt", "jetkvm", "plug", "ups", "roku")

WAKEHUB_TOOLS: list[dict[str, Any]] = [
    {
        "name": "wake_hub_list_devices",
        "description": (
            "Everything Wake Hub can control: Wake-on-LAN devices, AMT, PDUs and their outlets, plugs, JetKVM, UPS, and Roku. "
            "Each row has type, hub_id, and id. id is a composite such as amt:4 or pdu:1:3 so ids from different collections do not collide. "
            "A bare number is still the Wake-on-LAN device with that id. "
            "Requires wakehub:read. The error text is Wake Hub's own message when the hub answers. The token is not returned."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "wake_hub_device_status",
        "description": (
            "Read status for one Wake Hub target. device_id may be a number (a Wake-on-LAN device) or a composite id "
            "such as amt:4, pdu:1, pdu:1:3, plug:2, jetkvm:1, ups:1, or roku:5. "
            "Requires wakehub:read. The result includes sent, reachable, and elapsed_s when the hub sends them. "
            "A plug's result.power_w is the live watts when the plug reports them, and result.power_w_at is the UTC time of that reading. "
            "A Shelly also returns firmware, firmware_id, and firmware_status."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"device_id": {"type": ["integer", "string"]}},
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_wake",
        "description": (
            "Send Wake-on-LAN for one device and wait until it answers or the device timeout ends. "
            "device_id is a number or device:2. Other types use wake_hub_power_action with action on. "
            "The result includes sent, reachable, and elapsed_s. A client timeout after the request was sent says the packet may already have been sent. "
            "Requires wakehub:write. The call is written to the audit log with this key, the device, and the action."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"device_id": {"type": ["integer", "string"]}},
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_power_action",
        "description": (
            "Power one Wake Hub target: on, off, cycle, reboot, or shutdown. "
            "device_id is a number for a Wake-on-LAN device, or a composite id: amt:4, pdu:1:3, plug:2, jetkvm:1, ups:1, roku:5. "
            "method (wol, pdu, amt, jetkvm, plug, ups, roku, or auto) applies to a device. Other types use their own hub endpoint. "
            "A Roku accepts on and off. A plug or PDU outlet accepts on, off, and cycle. "
            "set is for a Shelly light controller, which is a plug: send brightness (0 to 100), rgb ([red, green, blue]), white (0 to 255), or ct in Kelvin. "
            "channel and component pick one output, and wake_hub_device_status lists them in result.channels. "
            "off, cycle, reboot, and shutdown are refused unless confirm is true. "
            "The result includes sent, reachable, and elapsed_s when the hub sends them. "
            "Requires wakehub:write. The call is written to the audit log with this key, the device, and the action."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": ["integer", "string"]},
                "action": {"type": "string", "enum": [*_ACTIONS, "set"]},
                "confirm": {"type": "boolean"},
                "method": {"type": "string", "enum": list(_METHODS)},
                "channel": {"type": "integer", "minimum": 0},
                "component": {"type": "string", "enum": ["light", "rgb", "rgbw", "cct", "switch"]},
                "brightness": {"type": "integer", "minimum": 0, "maximum": 100},
                "rgb": {"type": "array", "items": {"type": "integer"}, "minItems": 3, "maxItems": 3},
                "white": {"type": "integer", "minimum": 0, "maximum": 255},
                "ct": {"type": "integer"},
            },
            "required": ["device_id", "action", "confirm"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_plug_power_log",
        "description": (
            "Read one plug's power history from Wake Hub. The dashboard does not keep a copy. "
            "device_id is plug:2. Stamps are UTC. since is inclusive and until is exclusive. "
            "limit pages each series, default 2000, maximum 30000. "
            "newest=true returns the newest page of that window; offset then walks older. "
            "A bounded query without newest starts at the oldest row. "
            "A page of 2000 rows is not the whole log; pass since, until, limit, offset, and newest for the range you want. "
            "points are 5-minute rows with mean_w and high_w. rollups are longer windows with mean_w, high_w, and hours. "
            "When Wake Hub sends them, points_total and rollups_total count that window and has_more is true while either series still has rows past this page. "
            "The payload timezone is UTC. Requires wakehub:read. The token is not returned."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "since": {"type": "string"},
                "until": {"type": "string"},
                "limit": {"type": "integer", "minimum": 1, "maximum": 30000},
                "offset": {"type": "integer", "minimum": 0},
                "newest": {"type": "boolean"},
            },
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_list_salvos",
        "description": (
            "List Wake Hub salvos. Each row has id, name, slug, on_error, and steps. "
            "A step's action is wake, on, off, cycle, or shutdown. "
            "Requires wakehub:read. Creating and editing salvos stays in Wake Hub. The token is not returned."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "wake_hub_run_salvo",
        "description": (
            "Run one Wake Hub salvo and return each step's result. salvo is the slug from wake_hub_list_salvos. "
            "Wake Hub refuses a real run unless confirm is true, including a salvo that only wakes machines. "
            "Requires wakehub:write. The call is written to the audit log. Hub errors keep the hub's message."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "salvo": {"type": "string"},
                "confirm": {"type": "boolean"},
            },
            "required": ["salvo", "confirm"],
            "additionalProperties": False,
        },
    },
]


def resolve_wakehub(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name == "wake_hub_list_devices":
        _empty(name, args)
        return "GET", "/api/v1/wakehub/devices", None
    if name == "wake_hub_device_status":
        device_id = _device_id(args, name)
        return "GET", "/api/v1/wakehub/devices/" + _target_path(device_id) + "/status", None
    if name == "wake_hub_wake":
        device_id = _device_id(args, name)
        return "POST", "/api/v1/wakehub/devices/" + _target_path(device_id) + "/wake", {}
    if name == "wake_hub_power_action":
        unknown = set(args) - {"device_id", "action", "confirm", "method", *_LIGHT}
        if unknown:
            raise ValueError("wake_hub_power_action accepts only device_id, action, confirm, method, channel, component, brightness, rgb, white, and ct.")
        device_id = _device_id(args, name)
        action = args.get("action")
        if not isinstance(action, str) or action not in (*_ACTIONS, "set"):
            raise ValueError("action must be on, off, cycle, reboot, shutdown, or set.")
        if not isinstance(args.get("confirm"), bool):
            raise ValueError("confirm must be true or false.")
        if action in _DESTRUCTIVE and args["confirm"] is not True:
            raise ValueError(f"{action} can turn a machine off or cycle its power. Set confirm to true to send it.")
        body: dict[str, Any] = {"action": action, "confirm": args["confirm"]}
        if "method" in args:
            method = args["method"]
            if not isinstance(method, str) or method not in _METHODS:
                raise ValueError("method must be auto, wol, pdu, amt, jetkvm, plug, or ups.")
            body["method"] = method
        body.update({key: args[key] for key in _LIGHT if key in args})
        return "POST", "/api/v1/wakehub/devices/" + _target_path(device_id) + "/power", body
    if name == "wake_hub_plug_power_log":
        return _plug_power_log(args)
    if name == "wake_hub_list_salvos":
        _empty(name, args)
        return "GET", "/api/v1/wakehub/salvos", None
    if name == "wake_hub_run_salvo":
        return _run_salvo(args)
    return None


def _run_salvo(args: dict[str, Any]) -> tuple[str, str, dict[str, Any]]:
    unknown = set(args) - {"salvo", "confirm"}
    if unknown:
        raise ValueError("wake_hub_run_salvo accepts only salvo and confirm.")
    slug = args.get("salvo")
    if not isinstance(slug, str) or re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9-]{0,80}", slug) is None:
        raise ValueError("salvo must be the slug from wake_hub_list_salvos.")
    if args.get("confirm") is not True:
        raise ValueError("Running a salvo needs confirm set to true.")
    return "POST", "/api/v1/wakehub/salvos/" + quote(slug, safe="") + "/run", {"confirm": True}


def _plug_power_log(args: dict[str, Any]) -> tuple[str, str, None]:
    unknown = set(args) - {"device_id", "since", "until", "limit", "offset", "newest"}
    if unknown:
        raise ValueError("wake_hub_plug_power_log accepts only device_id, since, until, limit, offset, and newest.")
    device_id = args.get("device_id")
    if not isinstance(device_id, str) or not device_id.startswith("plug:") or "/" in device_id or " " in device_id:
        raise ValueError("device_id must be a plug such as plug:2.")
    target = device_id.strip()
    if target != device_id or not target[5:].isdigit() or target[5:].startswith("0"):
        raise ValueError("device_id must be a plug such as plug:2.")
    query: dict[str, Any] = {}
    for key in ("since", "until"):
        if key not in args or args[key] in (None, ""):
            continue
        if not isinstance(args[key], str):
            raise ValueError(f"{key} must be a UTC time.")
        query[key] = args[key]
    query["limit"] = _page_count(args.get("limit", 2000), "limit", 1, 30000)
    query["offset"] = _page_count(args.get("offset", 0), "offset", 0, 1000000)
    if "newest" in args and args["newest"] is not None:
        if not isinstance(args["newest"], bool):
            raise ValueError("newest must be true or false.")
        if args["newest"]:
            query["newest"] = "true"
    path = "/api/v1/wakehub/devices/" + _target_path(target) + "/power-log?" + urlencode(query)
    return "GET", path, None


def _page_count(value: Any, name: str, low: int, high: int) -> int:
    if isinstance(value, bool) or not isinstance(value, int):
        raise ValueError(f"{name} must be a whole number.")
    if value < low or value > high:
        if name == "limit":
            raise ValueError("limit must be from 1 to 30000.")
        raise ValueError("offset must be from 0 to 1000000.")
    return value


def _target_path(device_id: str) -> str:
    # A colon in amt:2 makes PHP parse_url() reject the path, so the segment is encoded.
    return quote(device_id, safe="")


def _empty(name: str, args: dict[str, Any]) -> None:
    if args:
        raise ValueError(f"{name} takes no arguments.")


def _device_id(args: dict[str, Any], name: str) -> str:
    if name != "wake_hub_power_action":
        unknown = set(args) - {"device_id"}
        if unknown:
            raise ValueError(f"{name} accepts only device_id.")
    device_id = args.get("device_id")
    if isinstance(device_id, bool):
        raise ValueError("device_id must be a positive id or a target such as amt:4.")
    if isinstance(device_id, int) and device_id >= 1:
        return str(device_id)
    if isinstance(device_id, str):
        target = device_id.strip()
        if target != "" and "/" not in target and " " not in target:
            return target
    raise ValueError("device_id must be a positive id or a target such as amt:4 or pdu:1:3.")
