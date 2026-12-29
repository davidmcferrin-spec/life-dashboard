"""Deprecated MCP names that still call a canonical tool.

Old bots keep the alias. The alias maps its arguments onto the canonical
tool and returns that tool's result.
"""
from __future__ import annotations

from typing import Any

# alias -> canonical. Canonical names follow the existing snake_case registry.
ALIASES: dict[str, str] = {
    "record_datapoint": "log_metric",
    "read_page": "get_page",
    "create_call": "log_call",
    "list_devices": "list_spotify_devices",
    "health_trends": "health_summary",
    "find_contacts": "list_contacts",
    "update_contact": "upsert_contact",
    "resume": "play",
}


def canonical_name(name: str) -> str:
    return ALIASES.get(name, name)


def prepare_alias(name: str, args: dict[str, Any]) -> dict[str, Any]:
    """Keep the alias contract, then hand the canonical tool its own names."""
    mapped = dict(args)
    if name == "health_trends":
        if "days" not in mapped or mapped.get("days") in (None, ""):
            raise ValueError("health_trends requires days.")
        return mapped
    if name == "find_contacts":
        if set(mapped) != {"q"}:
            raise ValueError("find_contacts accepts q.")
        q = mapped.get("q")
        if not isinstance(q, str) or len(q.strip()) < 2:
            raise ValueError("q must be text.")
        return {"q": q.strip()}
    if name == "update_contact":
        allowed = {"contact_id", "name", "phones", "emails", "org", "notes", "tags"}
        unknown = set(mapped) - allowed
        if unknown:
            raise ValueError("Unexpected contact field.")
        if "contact_id" not in mapped:
            raise ValueError("contact_id is required.")
        mapped["id"] = mapped.pop("contact_id")
        return mapped
    if name == "resume":
        unknown = set(mapped) - {"device_id"}
        if unknown:
            raise ValueError("resume accepts only device_id.")
        return mapped
    return mapped


def mark_alias_descriptions(tools: list[dict[str, Any]]) -> None:
    for tool in tools:
        canonical = ALIASES.get(tool["name"])
        if canonical is None:
            continue
        desc = str(tool.get("description") or "")
        prefix = f"Deprecated alias of {canonical}. "
        if not desc.startswith(prefix):
            tool["description"] = prefix + desc


def order_canonical_then_aliases(tools: list[dict[str, Any]]) -> list[dict[str, Any]]:
    canonical = [tool for tool in tools if tool["name"] not in ALIASES]
    aliases = [tool for tool in tools if tool["name"] in ALIASES]
    return canonical + aliases
