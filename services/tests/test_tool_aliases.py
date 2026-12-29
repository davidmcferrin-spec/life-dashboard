from lifedash.mcp_server import TOOLS, resolve
from lifedash.tool_aliases import ALIASES, canonical_name
from lifedash.tool_scopes import sample_args, tool_scope


ALIAS_CASES = {
    "record_datapoint": {"metric_id": 4, "value": 3, "dedupe_key": "day:2026-10-06"},
    "increment_datapoint": {"metric_id": 4, "date": "2026-11-22"},
    "read_page": {"page_id": 4},
    "get_page_meta": {"page_id": 91},
    "create_call": {"summary": "Desk"},
    "list_devices": {},
    "health_trends": {"days": 7},
    "find_contacts": {"q": "desk"},
    "update_contact": {"contact_id": 3, "org": "Resort"},
    "add_contact": {"name": "Front desk", "phones": ["2565550199"]},
    "resume": {"device_id": "desk"},
    "health_log_meal": {"note": "eggs"},
    "log_meal_prep": {"servings": 3, "picks": [1, 2], "name": "Week jars"},
    "get_today_status": {},
    "today_context": {},
    "get_dashboard_summary": {},
    "brief_me": {},
    "add_transaction": {"account_id": 2, "amount": -12.5, "payee": "Cafe", "dedupe_key": "cafe-1"},
    "toggle_habit": {"metric_id": 4},
    "toss_lot": {"lot_id": 4},
    "money_summary": {"from": "2026-11-01", "to": "2026-11-22"},
    "update_recipe": {"recipe_id": 3, "name": "Soup", "notes": None, "ingredients": []},
    "search_calls": {"q": "Northwind"},
    "save_clipboard": {"clipboard_id": 2, "content": "hi", "version": 1},
    "save_cloudpad": {"canvas_id": 2, "content": "{}", "version": 1},
}

# Scope the old tool used on base. An alias must keep that scope.
BASE_SCOPES = {
    "record_datapoint": "metrics:write",
    "increment_datapoint": "metrics:write",
    "read_page": "pages:read",
    "get_page_meta": "pages:read",
    "create_call": "calls:write",
    "list_devices": "spotify:read",
    "health_trends": "health:read",
    "find_contacts": "calls:read",
    "update_contact": "calls:write",
    "add_contact": "calls:write",
    "resume": "spotify:playback",
    "health_log_meal": "health:write",
    "log_meal_prep": "pantry:write",
    "get_today_status": "metrics:read",
    "today_context": "metrics:read",
    "get_dashboard_summary": "money:read",
    "brief_me": "digest:write",
    "add_transaction": "money:write",
    "toggle_habit": "metrics:write",
    "toss_lot": "pantry:write",
    "money_summary": "money:read",
    "update_recipe": "pantry:write",
    "search_calls": "calls:read",
    "save_clipboard": "clipboards:write",
    "save_cloudpad": "clipboards:write",
}


def test_every_alias_resolves_to_its_canonical_tool():
    names = {tool["name"] for tool in TOOLS}
    for alias, canonical in ALIASES.items():
        assert alias in names
        assert canonical in names
        assert canonical_name(alias) == canonical
        args = ALIAS_CASES[alias]
        assert resolve(alias, args) == resolve(canonical, _canonical_args(alias, args))
        described = next(tool["description"] for tool in TOOLS if tool["name"] == alias)
        assert described.startswith(f"Deprecated alias of {canonical}.")
        assert tool_scope(alias, resolve) == BASE_SCOPES[alias]


def test_canonical_tools_are_listed_before_aliases():
    names = [tool["name"] for tool in TOOLS]
    first_alias = next(i for i, name in enumerate(names) if name in ALIASES)
    assert all(name not in ALIASES for name in names[:first_alias])
    assert all(name in ALIASES for name in names[first_alias:])


def test_every_tool_has_a_scope():
    missing = []
    for tool in TOOLS:
        name = tool["name"]
        try:
            scope = tool_scope(name, resolve)
        except Exception as exc:  # noqa: BLE001 — the assertion names the tool
            missing.append(f"{name}: {exc}")
            continue
        if not scope:
            missing.append(name)
    assert missing == []


def test_non_alias_tools_do_not_share_an_implementation():
    seen: dict[str, str] = {}
    clashes = []
    unresolved = []
    for tool in TOOLS:
        name = tool["name"]
        # dashboard is a generic path caller, so its sample can land on a named tool's route.
        if name in ALIASES or name == "dashboard":
            continue
        try:
            mapped = resolve(name, sample_args(name) or _fallback(name))
        except Exception as exc:  # noqa: BLE001 — the assertion names the tool
            unresolved.append(f"{name}: {exc}")
            continue
        key = repr(mapped)
        previous = seen.get(key)
        if previous is not None:
            clashes.append((previous, name, mapped))
        else:
            seen[key] = name
    assert unresolved == []
    assert clashes == []


def _canonical_args(alias: str, args: dict) -> dict:
    if alias == "update_contact":
        mapped = dict(args)
        mapped["id"] = mapped.pop("contact_id")
        return mapped
    if alias == "add_contact":
        mapped = dict(args)
        mapped["insert_only"] = True
        return mapped
    if alias == "increment_datapoint":
        mapped = dict(args)
        mapped["delta"] = True
        return mapped
    if alias == "get_page_meta":
        mapped = dict(args)
        mapped["include_body"] = False
        return mapped
    if alias == "health_log_meal":
        mapped = dict(args)
        mapped["kind"] = "health"
        return mapped
    if alias == "log_meal_prep":
        mapped = dict(args)
        mapped["kind"] = "prep"
        return mapped
    if alias == "get_today_status":
        return {"shape": "today"}
    if alias == "today_context":
        return {"shape": "context"}
    if alias == "get_dashboard_summary":
        return {"shape": "dashboard"}
    if alias == "brief_me":
        return {"shape": "brief"}
    if alias == "toggle_habit":
        mapped = dict(args)
        mapped["state"] = "toggle"
        return mapped
    if alias == "toss_lot":
        mapped = dict(args)
        mapped["disposition"] = "tossed"
        return mapped
    if alias == "money_summary":
        mapped = dict(args)
        mapped["range"] = True
        return mapped
    if alias == "update_recipe":
        mapped = dict(args)
        mapped["_replace"] = True
        return mapped
    if alias == "search_calls":
        mapped = dict(args)
        mapped["search"] = True
        return mapped
    return args


def _fallback(name: str) -> dict:
    tool = next(item for item in TOOLS if item["name"] == name)
    required = tool.get("inputSchema", {}).get("required") or []
    props = tool.get("inputSchema", {}).get("properties") or {}
    args = {}
    for key in required:
        kind = (props.get(key) or {}).get("type")
        if kind == "integer":
            args[key] = 1
        elif kind == "number":
            args[key] = 1
        elif kind == "boolean":
            args[key] = True
        elif kind == "array":
            args[key] = []
        elif kind == "object":
            args[key] = {}
        else:
            args[key] = "x"
    return args
