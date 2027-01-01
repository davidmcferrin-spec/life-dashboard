"""Each alias keeps the REST call, result shape, and error type it had on base."""

import pytest

from lifedash.mcp_server import resolve


# Resolve tuples recorded from main at 716c4b23 and from head 44ef8a01 before this pass.
BASE_CALLS = {
    "record_datapoint": (
        {"metric_id": 4, "value": 3, "dedupe_key": "day:2026-10-06"},
        ("POST", "/api/v1/metrics/4/datapoints", {"value": 3, "dedupe_key": "day:2026-10-06"}),
    ),
    "increment_datapoint": (
        {"key": "water_glasses", "amount": 1},
        ("POST", "/api/v1/datapoints/increment", {"key": "water_glasses", "amount": 1}),
    ),
    "read_page": (
        {"page_id": 4},
        ("GET", "/api/v1/pages/4?truncate=true", None),
    ),
    "get_page_meta": (
        {"page_id": 91},
        ("GET", "/api/v1/pages/meta?page_id=91", None),
    ),
    "health_log_meal": (
        {"note": "eggs"},
        ("POST", "/api/v1/health/meals", {"note": "eggs"}),
    ),
    "log_meal_prep": (
        {"servings": 3, "picks": [1, 2], "name": "Week jars"},
        ("POST", "/api/v1/pantry/meals/prep", {"servings": 3, "picks": [1, 2], "name": "Week jars"}),
    ),
    "get_today_status": ({}, ("GET", "/api/v1/habits/today", None)),
    "today_context": ({}, ("GET", "/api/v1/habits/today-context", None)),
    "get_dashboard_summary": ({}, ("GET", "/api/v1/money/dashboard", None)),
    "brief_me": ({}, ("POST", "/api/v1/brief", {})),
    "add_contact": (
        {"name": "Front desk", "phones": ["2565550199"], "emails": ["desk@example.com"], "org": "Hotel", "tags": ["travel"]},
        ("POST", "/api/v1/calls/contacts/add", {"name": "Front desk", "phones": ["2565550199"], "emails": ["desk@example.com"], "org": "Hotel", "tags": ["travel"]}),
    ),
    "add_transaction": (
        {"account_id": 2, "amount": -12.5, "payee": "Cafe", "dedupe_key": "cafe-1"},
        ("POST", "/api/v1/money/transactions", {"account_id": 2, "amount": -12.5, "payee": "Cafe", "dedupe_key": "cafe-1"}),
    ),
    "toggle_habit": (
        {"metric_id": 4},
        ("POST", "/api/v1/habits/4/toggle", {}),
    ),
    "toss_lot": (
        {"lot_id": 4},
        ("POST", "/api/v1/pantry/lots/4/toss", {}),
    ),
    "money_summary": (
        {},
        ("GET", "/api/v1/money/summary", None),
    ),
    "update_recipe": (
        {"recipe_id": 3, "name": "Soup", "notes": None, "ingredients": []},
        ("POST", "/api/v1/pantry/recipes/3", {"name": "Soup", "notes": None, "ingredients": []}),
    ),
    "search_calls": (
        {"q": "Northwind"},
        ("GET", "/api/v1/calls/query?q=Northwind", None),
    ),
    "save_clipboard": (
        {"clipboard_id": 2, "content": "hi", "version": 1},
        ("POST", "/api/clipboards/2/save", {"content": "hi", "version": 1}),
    ),
    "save_cloudpad": (
        {"canvas_id": 2, "content": "{}", "version": 1},
        ("POST", "/api/cloudpad/2/save", {"content": "{}", "version": 1}),
    ),
}

BASE_ERRORS = {
    "increment_datapoint": ({}, ValueError),
    "get_page_meta": ({}, ValueError),
    "health_log_meal": ({"note": "eggs", "provider": "samsung"}, ValueError),
    "log_meal_prep": ({"servings": 3}, ValueError),
    "get_today_status": ({"date": "2026-11-22"}, ValueError),
    "today_context": ({"date": "2026-11-22"}, ValueError),
    "brief_me": ({"balance": 10}, ValueError),
    "add_contact": ({"name": "Front desk", "vip": True}, ValueError),
    "toggle_habit": ({}, KeyError),
    "toss_lot": ({"lot_ids": [4, 5]}, None),
}


def test_each_alias_keeps_the_base_rest_call():
    for name, (args, expected) in BASE_CALLS.items():
        assert resolve(name, args) == expected, name


def test_toss_lot_batch_keeps_the_purge_call():
    assert resolve("toss_lot", {"lot_ids": [4, 5]}) == ("POST", "/api/v1/pantry/purge", {"lot_ids": [4, 5]})


def test_each_alias_keeps_the_base_error_type():
    for name, (args, error) in BASE_ERRORS.items():
        if error is None:
            continue
        with pytest.raises(error):
            resolve(name, args)


def test_get_weather_missing_coordinates_is_a_value_error():
    with pytest.raises(ValueError, match="lat and lon"):
        resolve("get_weather", {})
    with pytest.raises(ValueError, match="lat and lon"):
        resolve("get_weather", {"lat": 34.7})
