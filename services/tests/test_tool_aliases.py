from lifedash.mcp_server import TOOLS, resolve
from lifedash.tool_aliases import ALIASES, canonical_name
from lifedash.tool_scopes import sample_args, tool_scope


ALIAS_CASES = {
    "record_datapoint": {"metric_id": 4, "value": 3, "dedupe_key": "day:2026-10-06"},
    "read_page": {"page_id": 4},
    "create_call": {"summary": "Desk"},
    "list_devices": {},
    "health_trends": {"days": 7},
    "find_contacts": {"q": "desk"},
    "update_contact": {"contact_id": 3, "org": "Resort"},
    "resume": {"device_id": "desk"},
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
        assert tool_scope(alias, resolve) == tool_scope(canonical, resolve)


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
