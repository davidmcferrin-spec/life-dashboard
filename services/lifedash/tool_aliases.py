"""Deprecated MCP names that still call a canonical tool.

Old bots keep the alias. The alias maps its arguments onto the canonical
tool and returns that tool's result. Each alias keeps the old input,
the old REST path, and a scope no looser than the old tool.
"""
from __future__ import annotations

from typing import Any

# alias -> canonical. Canonical names follow the existing snake_case registry.
ALIASES: dict[str, str] = {
    "record_datapoint": "log_metric",
    "increment_datapoint": "log_metric",
    "read_page": "get_page",
    "get_page_meta": "get_page",
    "create_call": "log_call",
    "list_devices": "list_spotify_devices",
    "health_trends": "health_summary",
    "find_contacts": "list_contacts",
    "update_contact": "upsert_contact",
    "add_contact": "upsert_contact",
    "resume": "play",
    "health_log_meal": "log_meal",
    "log_meal_prep": "log_meal",
    "get_today_status": "get_daily_briefing",
    "today_context": "get_daily_briefing",
    "get_dashboard_summary": "get_daily_briefing",
    "brief_me": "get_daily_briefing",
    "add_transaction": "add_transactions",
    "toggle_habit": "set_habit_state",
    "toss_lot": "dispose_lots",
    "money_summary": "get_money_summary",
    "update_recipe": "upsert_recipe",
    "search_calls": "list_calls",
    "save_clipboard": "update_clipboard",
    "save_cloudpad": "update_cloudpad",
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
    if name == "add_contact":
        mapped["insert_only"] = True
        return mapped
    if name == "resume":
        unknown = set(mapped) - {"device_id"}
        if unknown:
            raise ValueError("resume accepts only device_id.")
        return mapped
    if name == "increment_datapoint":
        unknown = set(mapped) - {"metric_id", "key", "amount", "date"}
        if unknown:
            raise ValueError("increment_datapoint accepts only metric_id, key, amount, and date.")
        mapped["delta"] = True
        return mapped
    if name == "get_page_meta":
        unknown = set(mapped) - {"page_id", "title", "slug"}
        if unknown:
            raise ValueError("get_page_meta accepts only page_id, title, and slug.")
        mapped["include_body"] = False
        return mapped
    if name == "health_log_meal":
        unknown = set(mapped) - {"note", "calories", "day"}
        if unknown:
            raise ValueError("health_log_meal does not accept " + ", ".join(sorted(unknown)) + ".")
        mapped["kind"] = "health"
        return mapped
    if name == "log_meal_prep":
        mapped["kind"] = "prep"
        return mapped
    if name == "get_today_status":
        if mapped:
            raise ValueError("get_today_status takes no arguments.")
        return {"shape": "today"}
    if name == "today_context":
        if mapped:
            raise ValueError("today_context takes no arguments.")
        return {"shape": "context"}
    if name == "get_dashboard_summary":
        return {"shape": "dashboard"}
    if name == "brief_me":
        if mapped:
            raise ValueError("brief_me takes no arguments.")
        return {"shape": "brief"}
    if name == "toggle_habit":
        mapped["state"] = "toggle"
        return mapped
    if name == "toss_lot":
        mapped["disposition"] = "tossed"
        return mapped
    if name == "money_summary":
        mapped["range"] = True
        return mapped
    if name == "search_calls":
        mapped["search"] = True
        return mapped
    if name == "update_recipe":
        mapped["_replace"] = True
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
