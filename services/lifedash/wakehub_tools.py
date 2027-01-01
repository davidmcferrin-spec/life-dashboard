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
_METHODS = ("auto", "wol", "pdu", "amt", "jetkvm", "plug", "ups", "roku", "samsung", "android_tv")
_TV_READ = (
    "wake_hub_tv_apps",
    "wake_hub_tv_active_app",
    "wake_hub_tv_icon",
    "wake_hub_tv_media",
    "wake_hub_tv_channels",
    "wake_hub_tv_device_info",
    "wake_hub_tv_volume",
)
_TV_WRITE = (
    "wake_hub_tv_key",
    "wake_hub_tv_text",
    "wake_hub_tv_launch",
    "wake_hub_tv_install",
    "wake_hub_tv_input",
    "wake_hub_tv_search",
    "wake_hub_tv_tune_channel",
    "wake_hub_tv_set_volume",
    "wake_hub_tv_pair",
    "wake_hub_tv_remote_pair",
)
_OFF_KEYS = frozenset({"PowerOff", "Power", "Sleep", "KEY_POWER", "KEY_POWEROFF"})

WAKEHUB_TOOLS: list[dict[str, Any]] = [
    {
        "name": "wake_hub_list_devices",
        "description": (
            "Everything Wake Hub can control: Wake-on-LAN devices, AMT, PDUs and their outlets, plugs, JetKVM, UPS, Roku, Samsung, and Android TV. "
            "Each row has type, hub_id, and id. id is a composite such as amt:4, roku:5, samsung:2, android_tv:3, or pdu:1:3 so ids from different collections do not collide. "
            "A bare number is still the Wake-on-LAN device with that id. "
            "Requires wakehub:read. The error text is Wake Hub's own message when the hub answers. The token is not returned."
        ),
        "inputSchema": _EMPTY,
    },
    {
        "name": "wake_hub_device_status",
        "description": (
            "Read status for one Wake Hub target. device_id may be a number (a Wake-on-LAN device) or a composite id "
            "such as amt:4, pdu:1, pdu:1:3, plug:2, jetkvm:1, ups:1, roku:5, samsung:2, or android_tv:3. "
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
            "device_id is a number for a Wake-on-LAN device, or a composite id: amt:4, pdu:1:3, plug:2, jetkvm:1, ups:1, roku:5, samsung:2, android_tv:3. "
            "method (wol, pdu, amt, jetkvm, plug, ups, roku, samsung, android_tv, or auto) applies to a device. Other types use their own hub endpoint. "
            "A Roku, Samsung TV, or Android TV accepts on and off. A plug or PDU outlet accepts on, off, and cycle. "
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
        "name": "wake_hub_membership",
        "description": (
            "Which devices belong to a salvo or a tag, and which salvos and tags a device is in. "
            "Pass device_id, salvo, or tag to narrow it. With none of those, every tag and salvo is listed. "
            "Requires wakehub:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "salvo": {"type": "string"},
                "tag": {"type": "string"},
            },
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_volume",
        "description": (
            "Read volume and mute for a Roku, Samsung, or Android TV when the device reports them. "
            "device_id is roku:5, samsung:2, or android_tv:3. Requires wakehub:read."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"device_id": {"type": "string"}},
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_set_volume",
        "description": (
            "Set volume, step it up or down, or mute or unmute a Roku, Samsung, or Android TV. "
            "action is set, up, down, mute, or unmute. set needs volume 0 to 100 and a TV that reports its current volume. "
            "Requires wakehub:write."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "action": {"type": "string", "enum": ["set", "up", "down", "mute", "unmute"]},
                "volume": {"type": "integer"},
            },
            "required": ["device_id", "action"],
            "additionalProperties": False,
        },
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
    {
        "name": "wake_hub_tv_apps",
        "description": (
            "List apps on a Roku or Android TV. device_id is roku:5 or android_tv:3. "
            "Requires wakehub:read. An older Wake Hub answers Update Wake Hub to use this."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"device_id": {"type": "string"}},
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_active_app",
        "description": (
            "Read the app a Roku has open. device_id is roku:5. "
            "Requires wakehub:read. An older Wake Hub answers Update Wake Hub to use this."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"device_id": {"type": "string"}},
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_icon",
        "description": (
            "Read one Roku app icon through the dashboard. device_id is roku:5. app_id is digits or dev. "
            "The icon is size-capped and returned as data_base64. It is never a LAN address. "
            "Requires wakehub:read. An older Wake Hub answers Update Wake Hub to use this."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "app_id": {"type": "string"},
            },
            "required": ["device_id", "app_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_media",
        "description": (
            "Read what a Roku is playing. device_id is roku:5. "
            "Requires wakehub:read. An older Wake Hub answers Update Wake Hub to use this."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"device_id": {"type": "string"}},
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_channels",
        "description": (
            "List a Roku TV's channels. device_id is roku:5. "
            "Requires wakehub:read. An older Wake Hub answers Update Wake Hub to use this."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"device_id": {"type": "string"}},
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_device_info",
        "description": (
            "Read device info for a Roku or Android TV. device_id is roku:5 or android_tv:3. "
            "Requires wakehub:read. An older Wake Hub answers Update Wake Hub to use this."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"device_id": {"type": "string"}},
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_key",
        "description": (
            "Send a remote key or key sequence to a Roku, Samsung TV, or Android TV. "
            "device_id is roku:5, samsung:2, or android_tv:3. Send key or keys. "
            "PowerOff, Power, Sleep, KEY_POWER, and KEY_POWEROFF are refused unless confirm is true. "
            "Requires wakehub:write. The call is written to the audit log."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "key": {"type": "string"},
                "keys": {"type": "array", "items": {"type": "string"}},
                "event": {"type": "string", "enum": ["press", "down", "up"]},
                "delay_ms": {"type": "integer", "minimum": 0, "maximum": 400},
                "confirm": {"type": "boolean"},
            },
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_text",
        "description": (
            "Type text on a Roku or Android TV. device_id is roku:5 or android_tv:3. text is at most 200 characters. "
            "Requires wakehub:write. The call is written to the audit log."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "text": {"type": "string"},
                "delay_ms": {"type": "integer", "minimum": 0, "maximum": 100},
            },
            "required": ["device_id", "text"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_launch",
        "description": (
            "Launch an app on a Roku or Android TV. device_id is roku:5 or android_tv:3. "
            "A Roku takes app_id. An Android TV takes app, a package name or a deep link. "
            "Either may be an app name: an exact match first, then a unique prefix. Several matches list the candidates. "
            "Requires wakehub:write. The call is written to the audit log."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "app_id": {"type": "string"},
                "app": {"type": "string"},
                "content_id": {"type": "string"},
                "media_type": {"type": "string"},
            },
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_install",
        "description": (
            "Open a Roku channel's install page. device_id is roku:5. app_id is digits or dev. "
            "Requires wakehub:write. The call is written to the audit log."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "app_id": {"type": "string"},
            },
            "required": ["device_id", "app_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_input",
        "description": (
            "Send named input parameters to the open Roku app. device_id is roku:5. params is an object of short names and values. "
            "Requires wakehub:write. The call is written to the audit log."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "params": {"type": "object"},
            },
            "required": ["device_id", "params"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_search",
        "description": (
            "Search on a Roku. device_id is roku:5. keyword is required. type, title, and season are optional. "
            "Requires wakehub:write. The call is written to the audit log."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "keyword": {"type": "string"},
                "type": {"type": "string"},
                "title": {"type": "string"},
                "season": {"type": "string"},
            },
            "required": ["device_id", "keyword"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_tune_channel",
        "description": (
            "Tune a Roku, Android TV, or Samsung TV to a channel. device_id is roku:6, android_tv:3, or samsung:2. "
            "channel is digits with an optional subchannel, such as 5, 5.1, or 205. "
            "A Roku is sent to Wake Hub's tune call, which launches the live TV input. "
            "An Android TV sends digit keys, then Enter, and a subchannel as text then Enter. "
            "A Samsung TV sends KEY_0 to KEY_9, KEY_MINUS for a subchannel, then KEY_ENTER. "
            "app is optional and opens that app first. A Roku without a tuner answers This device cannot tune channels. "
            "An older Wake Hub that cannot tune a Roku answers Update Wake Hub to tune channels on Roku. "
            "Any other device that cannot tune answers This device cannot tune channels. "
            "Requires wakehub:write. The call is written to the audit log."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "channel": {"type": "string"},
                "app": {"type": "string"},
            },
            "required": ["device_id", "channel"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_pair",
        "description": (
            "Pair a Samsung TV, or start ADB pairing on an Android TV. device_id is samsung:2 or android_tv:3. "
            "Requires wakehub:write. The call is written to the audit log."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {"device_id": {"type": "string"}},
            "required": ["device_id"],
            "additionalProperties": False,
        },
    },
    {
        "name": "wake_hub_tv_remote_pair",
        "description": (
            "Start or finish Google TV remote pairing on an Android TV. device_id is android_tv:3. "
            "Omit code to start. Send the 6-character code from the TV to finish. "
            "Requires wakehub:write. The call is written to the audit log."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "string"},
                "code": {"type": "string"},
            },
            "required": ["device_id"],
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
                raise ValueError("method must be auto, wol, pdu, amt, jetkvm, plug, ups, roku, samsung, or android_tv.")
            body["method"] = method
        body.update({key: args[key] for key in _LIGHT if key in args})
        return "POST", "/api/v1/wakehub/devices/" + _target_path(device_id) + "/power", body
    if name == "wake_hub_plug_power_log":
        return _plug_power_log(args)
    if name == "wake_hub_list_salvos":
        _empty(name, args)
        return "GET", "/api/v1/wakehub/salvos", None
    if name == "wake_hub_membership":
        _only(name, args, {"device_id", "salvo", "tag"})
        query = {}
        for key in ("device_id", "salvo", "tag"):
            if key in args and args[key] not in (None, ""):
                if not isinstance(args[key], str) or args[key].strip() != args[key] or "/" in args[key]:
                    raise ValueError(f"{key} must be text.")
                query[key] = args[key]
        suffix = ("?" + urlencode(query)) if query else ""
        return "GET", "/api/v1/wakehub/membership" + suffix, None
    if name == "wake_hub_run_salvo":
        return _run_salvo(args)
    if name in _TV_READ or name in _TV_WRITE:
        return _tv(name, args)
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


def _tv(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None]:
    device_id = args.get("device_id")
    if not isinstance(device_id, str) or device_id.strip() != device_id or "/" in device_id or " " in device_id:
        raise ValueError("device_id must be a target such as roku:5, samsung:2, or android_tv:3.")
    path = "/api/v1/wakehub/devices/" + _target_path(device_id)
    if name == "wake_hub_tv_apps":
        _only(name, args, {"device_id"})
        return "GET", path + "/apps", None
    if name == "wake_hub_tv_active_app":
        _only(name, args, {"device_id"})
        return "GET", path + "/active-app", None
    if name == "wake_hub_tv_icon":
        _only(name, args, {"device_id", "app_id"})
        app_id = args.get("app_id")
        if not isinstance(app_id, str) or re.fullmatch(r"(?:dev|[0-9]{1,16})", app_id.strip()) is None:
            raise ValueError("app_id must be digits or dev.")
        return "GET", path + "/icon?" + urlencode({"app_id": app_id.strip()}), None
    if name == "wake_hub_tv_media":
        _only(name, args, {"device_id"})
        return "GET", path + "/media", None
    if name == "wake_hub_tv_channels":
        _only(name, args, {"device_id"})
        return "GET", path + "/channels", None
    if name == "wake_hub_tv_device_info":
        _only(name, args, {"device_id"})
        return "GET", path + "/device-info", None
    if name == "wake_hub_tv_volume":
        _only(name, args, {"device_id"})
        return "GET", path + "/volume", None
    if name == "wake_hub_tv_set_volume":
        _only(name, args, {"device_id", "action", "volume"})
        action = args.get("action")
        if action not in ("set", "up", "down", "mute", "unmute"):
            raise ValueError("action must be set, up, down, mute, or unmute.")
        body: dict[str, Any] = {"action": action}
        if action == "set":
            volume = args.get("volume")
            if isinstance(volume, bool) or not isinstance(volume, int) or volume < 0 or volume > 100:
                raise ValueError("volume must be 0 to 100.")
            body["volume"] = volume
        elif "volume" in args:
            raise ValueError("volume is only for action set.")
        return "POST", path + "/volume", body
    if name == "wake_hub_tv_key":
        _only(name, args, {"device_id", "key", "keys", "event", "delay_ms", "confirm"})
        body: dict[str, Any] = {}
        keys: list[str] = []
        if "keys" in args:
            if not isinstance(args["keys"], list) or not args["keys"]:
                raise ValueError("keys must be a list.")
            keys.extend(str(one) for one in args["keys"])
            body["keys"] = args["keys"]
        if "key" in args and args["key"] not in (None, ""):
            if not isinstance(args["key"], str):
                raise ValueError("key must be text.")
            keys.append(args["key"])
            body["key"] = args["key"]
        if not keys:
            raise ValueError("Send key or keys.")
        confirm = args.get("confirm", False)
        if confirm is not True and confirm is not False:
            raise ValueError("confirm must be true or false.")
        if any(one in _OFF_KEYS for one in keys) and confirm is not True:
            raise ValueError("That key can turn the TV off. Set confirm to true to send it.")
        body["confirm"] = confirm is True
        if "event" in args:
            body["event"] = args["event"]
        if "delay_ms" in args:
            body["delay_ms"] = args["delay_ms"]
        return "POST", path + "/key", body
    if name == "wake_hub_tv_text":
        _only(name, args, {"device_id", "text", "delay_ms"})
        text = args.get("text")
        if not isinstance(text, str) or text == "":
            raise ValueError("text cannot be empty.")
        if len(text) > 200:
            raise ValueError("text is limited to 200 characters.")
        body = {"text": text}
        if "delay_ms" in args:
            body["delay_ms"] = args["delay_ms"]
        return "POST", path + "/text", body
    if name == "wake_hub_tv_launch":
        _only(name, args, {"device_id", "app_id", "app", "content_id", "media_type"})
        body = {key: args[key] for key in ("app_id", "app", "content_id", "media_type") if key in args}
        if "app_id" not in body and "app" not in body:
            raise ValueError("launch needs app_id or app.")
        for key in ("app_id", "app"):
            if key in body and (not isinstance(body[key], str) or body[key].strip() == ""):
                raise ValueError("launch needs an app id, package, or name.")
        return "POST", path + "/launch", body
    if name == "wake_hub_tv_install":
        _only(name, args, {"device_id", "app_id"})
        app_id = args.get("app_id")
        if not isinstance(app_id, str) or app_id.strip() == "":
            raise ValueError("app_id must be digits or dev.")
        return "POST", path + "/install", {"app_id": app_id}
    if name == "wake_hub_tv_input":
        _only(name, args, {"device_id", "params"})
        params = args.get("params")
        if not isinstance(params, dict) or not params:
            raise ValueError("input needs at least one named parameter.")
        return "POST", path + "/input", {"params": params}
    if name == "wake_hub_tv_search":
        _only(name, args, {"device_id", "keyword", "type", "title", "season"})
        keyword = args.get("keyword")
        if not isinstance(keyword, str) or keyword.strip() == "":
            raise ValueError("search needs a short keyword.")
        body = {"keyword": keyword}
        for key in ("type", "title", "season"):
            if key in args and args[key] not in (None, ""):
                body[key] = args[key]
        return "POST", path + "/search", body
    if name == "wake_hub_tv_tune_channel":
        _only(name, args, {"device_id", "channel", "app"})
        channel = args.get("channel")
        if not isinstance(channel, str) or re.fullmatch(r"[0-9]{1,4}(?:\.[0-9]{1,2})?", channel.strip()) is None:
            raise ValueError("channel must be digits, with an optional subchannel such as 5.1.")
        body = {"channel": channel.strip()}
        if "app" in args and args["app"] not in (None, ""):
            if not isinstance(args["app"], str):
                raise ValueError("app must be text.")
            body["app"] = args["app"]
        return "POST", path + "/tune", body
    if name == "wake_hub_tv_pair":
        _only(name, args, {"device_id"})
        return "POST", path + "/pair", {}
    if name == "wake_hub_tv_remote_pair":
        _only(name, args, {"device_id", "code"})
        body = {}
        if "code" in args and args["code"] not in (None, ""):
            body["code"] = args["code"]
        return "POST", path + "/remote-pair", body
    raise ValueError(name)


def _only(name: str, args: dict[str, Any], allowed: set[str]) -> None:
    unknown = set(args) - allowed
    if unknown:
        raise ValueError(f"{name} accepts only {', '.join(sorted(allowed))}.")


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
