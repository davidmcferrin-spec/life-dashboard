"""Required scope for each MCP tool, inferred from the REST path it calls."""
from __future__ import annotations

import re
from typing import Any
from urllib.parse import urlparse

from .parity_tools import PARITY_SAMPLES
from .tool_aliases import ALIASES, canonical_name

AREAS = (
    "metrics", "widgets", "life", "pages", "money", "invest", "search", "reddit",
    "bookmarks", "todos", "projects", "flights", "packages", "stocks", "clipboards", "audit",
    "shopping", "calls", "pantry", "spotify", "ollama", "digest", "home", "mail", "handoffs",
    "assist", "trips", "videos", "findings", "wakehub", "timers", "alerts", "notifications",
    "calendar", "documents",
)
HOMELAB = ("sonarr", "radarr", "prowlarr", "qbittorrent", "unraid", "jellyfin", "plex")
GUARDED = ("health", "strava", "fitness", "location", "automations", "phone")
PRIVILEGED = ("agents", "fs", "repos", "homeassistant")

# Minimal arguments so resolve() can name the REST path.
SAMPLES: dict[str, dict[str, Any]] = {
    "record_datapoint": {"metric_id": 1, "value": 1},
    "log_metric": {"metric_id": 1, "value": 1},
    "query_series": {"metric_id": 1},
    "increment_datapoint": {"metric_id": 1},
    "get_daily_briefing": {"shape": "today"},
    "set_habit_state": {"done": True, "metric_id": 1},
    "set_habit": {"habit_id": 1, "done": True},
    "toggle_habit": {"metric_id": 1},
    "create_habit": {"name": "Walk"},
    "update_habit": {"metric_id": 1},
    "archive_habit": {"metric_id": 1},
    "reorder_habits": {"ids": [1]},
    "widget_data": {"widget_id": 1},
    "get_widget": {"widget_id": 1},
    "save_widget": {"type": "note", "title": "Note"},
    "life_ingest": {"entries": []},
    "list_changed_pages": {"since": "2026-01-01"},
    "pages_changed_since": {"timestamp": "2026-01-01"},
    "search_tools": {"query": "page"},
    "get_section": {"page_id": 1, "heading": "Log"},
    "broken_links": {},
    "append_pages": {"items": [{"page_id": 1, "text": "Hi"}]},
    "log_and_changelog": {"page_id": 1, "text": "Hi", "bot": "Desk", "folder": "Inbox"},
    "move_section": {"page_id": 1, "heading": "Log"},
    "reorder_sections": {"page_id": 1, "reverse": True},
    "get_page": {"page_id": 1},
    "read_page": {"page_id": 1},
    "get_page_meta": {"page_id": 1},
    "page_version_diff": {"page_id": 1, "version": 1},
    "write_page": {"title": "Note", "body": "Hi"},
    "append_page": {"page_id": 1, "text": "Hi"},
    "changelog_add": {"bot": "Desk", "folder": "Inbox", "text": "Note"},
    "changelog_archive": {"before": "2026-01-01"},
    "patch_page": {"page_id": 1, "mode": "append", "text": "Hi"},
    "vault_find_replace": {"scope": "page", "page_id": 1, "find": "a", "replace": "b"},
    "archive_page": {"page_id": 1},
    "unarchive_page": {"page_id": 1},
    "list_folder_contents": {"folder_id": 1},
    "create_folder": {"name": "Inbox"},
    "rename_folder": {"folder_id": 1, "name": "Inbox"},
    "move_folder": {"folder_id": 1},
    "delete_folder": {"folder_id": 1},
    "move_page": {"page_id": 1},
    "get_backlinks": {"page_id": 1},
    "list_child_pages": {"page_id": 1},
    "set_page_parent": {"page_id": 1, "parent_id": None},
    "favorite_page": {"page_id": 1},
    "unfavorite_page": {"page_id": 1},
    "upload_page_image": {"page_id": 1, "content_base64": "aa", "filename": "a.png"},
    "resolve_wikilink": {"link": "[[Home]]"},
    "set_debt_components": {"debt_id": 1},
    "get_debt_components": {"debt_id": 1},
    "add_payment": {"amount": 1},
    "update_payment": {"payment_id": 1},
    "add_expected_inflow": {"amount": 1, "expected_on": "2026-01-01"},
    "update_expected_inflow": {"inflow_id": 1},
    "mark_inflow_received": {"inflow_id": 1},
    "save_benefit_pot": {"kind": "hsa", "name": "HSA"},
    "set_transaction_category": {"transaction_id": 1, "category": "Food"},
    "revert_transaction_category": {"transaction_id": 1},
    "set_eaten_on": {"transaction_id": 1, "eaten_on": "2026-01-01"},
    "save_account": {"name": "Checking", "kind": "checking"},
    "archive_account": {"account_id": 1},
    "add_transactions": {"transactions": []},
    "add_transaction": {"account_id": 1, "amount": -1, "description": "Coffee"},
    "replace_pending_transaction": {"pending_id": 1, "posted_id": 2},
    "restore_pending_transaction": {"pending_id": 1},
    "import_money": {"csv": "Date,Amount,Merchant,Category,Account\n"},
    "get_budget": {"year": 2026, "month": 1},
    "set_budget_line": {"year": 2026, "month": 1, "category": "Food", "amount": 1},
    "create_debt": {"name": "Card", "last4": "1234", "balance": 1},
    "update_debt": {"debt_id": 1},
    "archive_debt": {"debt_id": 1},
    "delete_debt": {"debt_id": 1},
    "create_sinking_fund": {"name": "Tires", "target": 1},
    "update_sinking_fund": {"sinking_fund_id": 1},
    "archive_sinking_fund": {"sinking_fund_id": 1},
    "get_bill": {"bill_id": 1},
    "create_bill": {"name": "Rent", "amount": 1, "cadence": "monthly", "due_day": 1},
    "update_bill": {"bill_id": 1},
    "archive_bill": {"bill_id": 1},
    "mark_bill_paid": {"bill_id": 1},
    "get_envelope": {"envelope_id": 1},
    "create_envelope": {"name": "Food", "job_type": "other"},
    "update_envelope": {"envelope_id": 1},
    "update_envelope_funded": {"envelope_id": 1, "funded_amount": 1},
    "archive_envelope": {"envelope_id": 1},
    "save_payday": {"cadence": "biweekly"},
    "propose_envelope_assignment": {"envelope_id": 1, "amount": 1},
    "set_category_cap": {"category": "Food", "effective_from": "2026-01-01"},
    "add_net_worth_snapshot": {"amount": 1},
    "add_credit_score": {"score": 700, "date": "2026-01-01"},
    "create_todo": {"title": "Task"},
    "update_todo": {"todo_id": 1},
    "complete_todo": {"todo_id": 1},
    "create_todo_category": {"name": "Home"},
    "create_shopping_list": {"name": "Costco"},
    "list_shopping_items": {"list_id": 1},
    "add_shopping_items": {"list_id": 1, "items": ["milk"]},
    "update_shopping_item": {"item_id": 1},
    "check_shopping_item": {"item_id": 1},
    "remove_shopping_item": {"item_id": 1},
    "log_call": {"summary": "Call"},
    "create_call": {"summary": "Call"},
    "get_call": {"call_id": 1},
    "update_call": {"call_id": 1},
    "set_call_status": {"call_id": 1, "status": "resolved"},
    "link_call_todo": {"call_id": 1},
    "search_calls": {"q": "ab"},
    "lookup_caller": {"phone": "555"},
    "upsert_contact": {"name": "Pat"},
    "upsert_vetted_agency": {"name": "Agency"},
    "search": {"q": "ab"},
    "dashboard": {"method": "GET", "path": "/metrics"},
    "add_tracked_subreddit": {"name": "selfhosted"},
    "remove_tracked_subreddit": {"name": "selfhosted"},
    "get_reddit_posts": {},
    "get_reddit_post_comments": {"post_id": 1},
    "get_product_by_upc": {"upc": "012345678905"},
    "upsert_product": {"name": "Milk"},
    "add_pantry_items": {"items": [{"name": "Milk"}]},
    "consume_pantry_item": {"name": "Milk"},
    "split_or_move_lot": {"lot_id": 1, "location": "fridge"},
    "open_lot": {"lot_id": 1},
    "toss_lot": {"lot_id": 1},
    "dispose_lots": {"lot_ids": [1], "status": "tossed", "reason": "spoil"},
    "adjust_lot": {"lot_id": 1},
    "import_order": {"items": [{"name": "Milk"}]},
    "upsert_recipe": {"name": "Soup"},
    "update_recipe": {"recipe_id": 1, "name": "Soup"},
    "update_pantry_category": {"category": "Dairy"},
    "update_pantry_product": {"product_id": 1},
    "add_meal_component": {"name": "Rice", "category": "base"},
    "update_meal_component": {"component_id": 1},
    "remove_meal_component": {"component_id": 1},
    "add_meal_pairing": {"component_a_id": 1, "component_b_id": 2},
    "remove_meal_pairing": {"component_a_id": 1, "component_b_id": 2},
    "list_meal_pairings": {"component_id": 1},
    "suggest_meal": {"picks": [1]},
    "plan_meal_prep": {"servings": 2, "picks": [1]},
    "log_meal_prep": {"servings": 2, "picks": [1]},
    "deploy_update": {"confirm_sha": "a" * 40},
    "get_spotify_playlist": {"playlist_id": 1},
    "search_spotify": {"q": "ab"},
    "get_spotify_track": {"track_id": "abc"},
    "list_playlist_changes": {"playlist_id": 1},
    "get_spotify_prompt": {"prompt_id": 1},
    "create_spotify_playlist": {"name": "Mix"},
    "update_spotify_playlist": {"playlist_id": 1},
    "set_spotify_playlist_privacy": {"playlist_id": 1, "public": False},
    "add_playlist_tracks": {"playlist_id": 1, "uris": ["spotify:track:abc"]},
    "remove_playlist_tracks": {"playlist_id": 1, "uris": ["spotify:track:abc"]},
    "reorder_playlist_tracks": {"playlist_id": 1, "range_start": 0, "insert_before": 1},
    "replace_playlist_tracks": {"playlist_id": 1, "uris": ["spotify:track:abc"]},
    "add_spotify_prompt": {"name": "Focus", "prompt": "calm"},
    "update_spotify_prompt": {"prompt_id": 1},
    "set_track_metadata": {"tracks": [{"uri": "spotify:track:abc"}]},
    "get_track_metadata": {"uris": ["spotify:track:abc"]},
    "plan_mixtape": {"uris": ["spotify:track:abc"]},
    "remove_spotify_prompt": {"prompt_id": 1},
    "mark_prompt_run": {"prompt_id": 1},
    "update_taste_profile": {"profile": "calm"},
    "set_taste_dislikes": {"titles": ["Christmas Shoes"]},
    "play": {},
    "resume": {},
    "seek": {"position_ms": 0},
    "set_volume": {"volume_percent": 10},
    "set_shuffle": {"state": False},
    "set_repeat": {"state": "off"},
    "add_to_queue": {"uri": "spotify:track:abc"},
    "transfer_playback": {"device_id": "dev"},
    "save_tracks": {"uris": ["spotify:track:abc"]},
    "remove_saved_tracks": {"uris": ["spotify:track:abc"]},
    "delete_spotify_playlist": {"playlist_id": 1},
    "set_player_enabled": {"enabled": True},
    "ollama_generate": {"prompt": "hi"},
    "ollama_pull": {"model": "tiny"},
    "ollama_remove": {"model": "tiny"},
    "palette_search": {"q": "ab"},
    "tool_settings_get": {"tool": "clock"},
    "palette_act": {"id": "open_todos"},
    "tool_settings_save": {"tool": "clock", "values": {}},
    "command_route": {"text": "todos"},
    "assist_ask": {"text": "todos"},
    "assist_configure": {"local_concurrency": 1},
    "fs_list_dir": {"path": "/"},
    "fs_stat": {"path": "/"},
    "fs_read_file": {"path": "/tmp/x"},
    "fs_write_file": {"path": "/tmp/x", "content": "a"},
    "fs_mkdir": {"path": "/tmp/x"},
    "fs_delete": {"path": "/tmp/x", "confirm": True},
    "repo_status": {"name": "life-dashboard"},
    "repo_clone": {"owner": "davidmcferrin-spec", "repo": "life-dashboard"},
    "repo_delete": {"name": "life-dashboard", "confirm": True},
    "repo_move": {"name": "life-dashboard", "confirm": True, "new_name": "life-dashboard-old"},
    "repo_fetch": {"name": "life-dashboard"},
    "repo_pull": {"name": "life-dashboard"},
    "repo_checkout": {"name": "life-dashboard", "branch": "main"},
    "repo_create_branch": {"name": "life-dashboard", "branch": "topic"},
    "repo_diff": {"name": "life-dashboard"},
    "repo_commit": {"name": "life-dashboard", "message": "msg"},
    "repo_push": {"name": "life-dashboard", "confirm": True},
    "repo_save_settings": {"owners": ["davidmcferrin-spec"]},
    "hermes_send": {"message": "hi"},
    "hermes_poll": {"run_id": "1"},
    "hermes_stop": {"run_id": "1"},
    "agent_activity_record": {"source": "mcp", "kind": "chat", "status": "completed"},
    "opencode_get_job": {"job_id": 1},
    "opencode_queue_job": {"kind": "quick", "prompt": "hi", "repo": "life-dashboard"},
    "opencode_approve_job": {"job_id": 1, "confirm": True},
    "opencode_pump_jobs": {"confirm": True},
    "opencode_save_settings": {},
    "opencode_reject_job": {"job_id": 1},
    "openclaw_ask": {"prompt": "hi"},
    "graph_neighbors": {"kind": "page", "ref": 1},
    "graph_link": {"from_kind": "page", "from_ref": 1, "to_kind": "page", "to_ref": 2},
    "health_log_workout": {"title": "Walk", "minutes": 10},
    "health_workouts_dedupe": {"dry_run": True},
    "health_workouts_restore": {"id": 1},
    "health_workouts_dedupe_settings": {},
    "set_health_workouts_dedupe_settings": {"auto": False},
    "health_log_meal": {"note": "eggs"},
    "health_log_body": {"weight_lb": 180},
    "log_meal": {"meal_type": "lunch", "description": "Soup"},
    "log_blood_pressure": {"systolic": 120, "diastolic": 80},
    "add_medication": {"name": "Med"},
    "update_medication": {"medication_id": 1},
    "log_medication_dose": {"medication_id": 1},
    "add_appointment": {"provider": "Dr", "starts_at": "2026-01-01T10:00:00"},
    "update_appointment": {"appointment_id": 1},
    "health_day": {"date": "2026-01-01"},
    "health_trends": {"days": 7},
    "health_display_set": {},
    "strava_disconnect": {"confirm": True},
    "strava_webhook_delete": {"confirm": True},
    "create_handoff": {"title": "Task", "body": "Do it"},
    "get_handoff": {"handoff_id": 1},
    "claim_handoff": {"handoff_id": 1},
    "update_handoff_status": {"handoff_id": 1, "status": "done"},
    "comment_handoff": {"handoff_id": 1, "body": "ok"},
    "close_handoff": {"handoff_id": 1},
    "get_project": {"project_id": 1},
    "create_project": {"name": "Hub"},
    "update_project": {"project_id": 1, "name": "Hub"},
    "delete_project": {"project_id": 1, "confirm": True},
    "add_project_link": {"project_id": 1, "kind": "link", "target": "https://example.com"},
    "update_project_link": {"project_id": 1, "link_id": 1},
    "remove_project_link": {"project_id": 1, "link_id": 1, "confirm": True},
    "move_todo": {"todo_id": 1, "status": "completed"},
    "publish_digest": {"source": "Desk", "title": "Note", "date": "2026-01-01", "items": ["a"]},
    "create_trip": {"name": "Trip"},
    "update_trip": {"trip_id": 1},
    "get_trip": {"trip_id": 1},
    "add_contact": {"name": "Pat"},
    "update_contact": {"contact_id": 1},
    "find_contacts": {"q": "pa"},
    "add_video": {"channel": "Disney", "title": "Clip"},
    "update_video": {"video_id": 1},
    "log_finding": {"topic": "Radar", "title": "Note"},
    "get_stock_history": {"symbol": "VOO"},
    "get_host_history": {"metric": "cpu"},
    "wake_hub_device_status": {"device_id": 1},
    "wake_hub_wake": {"device_id": 1},
    "wake_hub_power_action": {"device_id": 1, "action": "on", "confirm": False},
    "wake_hub_plug_power_log": {"device_id": "plug:2"},
    "wake_hub_run_salvo": {"salvo": "night", "confirm": True},
    "wake_hub_tv_apps": {"device_id": "roku:1"},
    "wake_hub_tv_active_app": {"device_id": "roku:1"},
    "wake_hub_tv_icon": {"device_id": "roku:1", "app_id": "12"},
    "wake_hub_tv_media": {"device_id": "roku:1"},
    "wake_hub_tv_channels": {"device_id": "roku:1"},
    "wake_hub_tv_device_info": {"device_id": "roku:1"},
    "wake_hub_membership": {},
    "wake_hub_tv_volume": {"device_id": "roku:1"},
    "wake_hub_tv_set_volume": {"device_id": "roku:1", "action": "up"},
    "wake_hub_tv_key": {"device_id": "roku:1", "key": "Home"},
    "wake_hub_tv_text": {"device_id": "roku:1", "text": "hi"},
    "wake_hub_tv_launch": {"device_id": "roku:1", "app_id": "12"},
    "wake_hub_tv_install": {"device_id": "roku:1", "app_id": "12"},
    "wake_hub_tv_input": {"device_id": "roku:1", "params": {"contentId": "x"}},
    "wake_hub_tv_search": {"device_id": "roku:1", "keyword": "news"},
    "wake_hub_tv_tune_channel": {"device_id": "samsung:1", "channel": "5"},
    "wake_hub_tv_pair": {"device_id": "samsung:1"},
    "wake_hub_tv_remote_pair": {"device_id": "android_tv:1"},
    "sonarr_lookup": {"term": "show"},
    "sonarr_add": {"title": "Show", "tvdb_id": 1, "quality_profile_id": 1, "root_folder": "/tv"},
    "sonarr_search": {"id": 1},
    "sonarr_delete": {"id": 1, "confirm": True},
    "radarr_lookup": {"term": "film"},
    "radarr_add": {"title": "Film", "tmdb_id": 1, "quality_profile_id": 1, "root_folder": "/movies"},
    "radarr_search": {"id": 1},
    "radarr_delete": {"id": 1, "confirm": True},
    "prowlarr_search": {"query": "linux"},
    "qbittorrent_pause": {"hash": "abc"},
    "qbittorrent_resume": {"hash": "abc"},
    "qbittorrent_recheck": {"hash": "abc"},
    "qbittorrent_add": {"urls": "magnet:?xt=urn:btih:abc"},
    "qbittorrent_delete": {"hash": "abc", "confirm": True},
    "unraid_docker_action": {"id": "plex", "action": "start", "confirm": False},
    "unraid_vm_action": {"id": "win", "action": "start", "confirm": False},
    "unraid_array": {"state": "START", "confirm": False},
    "jellyfin_search": {"term": "show"},
    "plex_search": {"query": "show"},
    "plex_refresh": {"key": "1"},
    "fitness_program_get": {},
    "fitness_program_set": {"days": []},
    "fitness_program_change": {"days": [], "reason": "rest"},
    "fitness_log_day": {"date": "2026-01-01"},
    "fitness_days": {"from": "2026-01-01", "to": "2026-01-02"},
    "fitness_benchmark_set": {"which": "day1"},
    "fitness_flag_add": {"date": "2026-01-01", "slot": "AM", "topic": "sleep", "status": "sent"},
    "fitness_workout_seen": {"workout_id": "1"},
    "digest_sources": {"action": "list"},
    "digest_compare": {"from_date": "2026-01-01", "to_date": "2026-01-02"},
    "save_invest_position": {"symbol": "VOO", "quantity": 1},
    "delete_invest_position": {"position_id": 1},
    "import_invest_activity": {"csv": "a"},
    "save_invest_wallet": {"address": "0xabc"},
    "save_invest_cash": {"cash": 1},
    "create_flight": {"ident": "UA1", "departure_local": "2026-01-01 10:00", "origin_icao": "ORD"},
    "update_flight": {"flight_id": 1},
    "delete_flight": {"flight_id": 1},
    "create_package": {"tracking_number": "1Z"},
    "update_package": {"package_id": 1},
    "delete_package": {"package_id": 1},
    "create_bookmark": {"title": "Notes", "url": "https://example.com"},
    "update_bookmark": {"bookmark_id": 1, "title": "Notes", "url": "https://example.com"},
    "delete_bookmark": {"bookmark_id": 1},
    "create_bookmark_folder": {"name": "Work"},
    "update_bookmark_folder": {"folder_id": 1, "name": "Work"},
    "delete_bookmark_folder": {"folder_id": 1},
    "get_clipboard": {"clipboard_id": 1},
    "save_clipboard": {"clipboard_id": 1, "content": "hi", "version": 1},
    "update_clipboard": {"clipboard_id": 1},
    "delete_clipboard": {"clipboard_id": 1},
    "get_cloudpad": {"canvas_id": 1},
    "save_cloudpad": {"canvas_id": 1, "content": "{}", "version": 1},
    "update_cloudpad": {"canvas_id": 1, "name": "Board"},
    "delete_cloudpad": {"canvas_id": 1},
    "get_weather": {"lat": 34.7, "lon": -86.6},
    "create_ping": {"label": "Router", "target": "192.168.1.1"},
    "update_ping": {"ping_id": 1},
    "delete_ping": {"ping_id": 1},
}

SAMPLES.update(PARITY_SAMPLES)


def sample_args(name: str) -> dict[str, Any]:
    return dict(SAMPLES.get(name, {}))


def scope_for_path(path: str, write: bool) -> str | list[str]:
    full = path.split("?", 1)[0]
    if full == "/api/v1/fs" or full.startswith("/api/v1/fs/"):
        return "fs" + (":write" if write else ":read")
    # Existing metrics:read tokens already called this path, and wakehub:read covers it too.
    if not write and re.fullmatch(r"/api/v1/wakehub/devices/[^/]+/metrics", full):
        return ["metrics:read", "wakehub:read"]
    if full == "/api/v1/wakehub" or full.startswith("/api/v1/wakehub/"):
        return "wakehub" + (":write" if write else ":read")
    if full == "/api/v1/repos" or full.startswith("/api/v1/repos/"):
        return "repos" + (":write" if write else ":read")
    if full.startswith("/api/v1/homeassistant/"):
        return "homeassistant" + (":write" if write else ":read")
    if full == "/api/v1/phone" or full.startswith("/api/v1/phone/"):
        return "phone" + (":write" if write else ":read")
    if full == "/api/v1/opencode" or full.startswith("/api/v1/opencode/"):
        return "agents" + (":write" if write else ":read")
    if full.startswith("/api/v1/system/"):
        return "system:deploy" if write else "system:read"
    if full.startswith("/api/v1/settings/tool"):
        tool = full.rsplit("/", 1)[-1]
        return _tool_settings_scope(tool, write)
    for area in HOMELAB + GUARDED + PRIVILEGED:
        if area in ("fs", "repos", "phone"):
            continue
        if "/" + area in full:
            return area + (":write" if write else ":read")
    if "/spotify/playback" in full:
        return "spotify:playback"
    if "/api/v1/graph" in full:
        return "pages:" + ("write" if write else "read")
    if "/api/v1/brief" in full:
        return "digest:" + ("write" if write else "read")
    if full in ("/api/weather", "/api/time", "/api/pings", "/api/clock") or full.startswith("/api/pings/") or full.startswith("/api/v1/clock") or full.startswith("/api/clock/"):
        return "widgets:" + ("write" if write else "read")
    if full == "/api/cloudpad" or full.startswith("/api/cloudpad/"):
        return "clipboards:" + ("write" if write else "read")
    area = "metrics"
    for candidate in AREAS:
        if "/" + candidate in full:
            area = candidate
            break
    if "/datapoints" in full or "/habits" in full:
        area = "metrics"
    if "/widget" in full or "/layout" in full or "/realtime" in full:
        area = "widgets"
    if "/speech" in full or "/features" in full:
        area = "widgets"
    return area + (":write" if write else ":read")


def tool_scope(name: str, resolve) -> str | list[str]:
    args = sample_args(name)
    method, path, _body = resolve(name, args)
    return scope_for_path(path, method != "GET")


def _tool_settings_scope(tool: str, write: bool) -> str | list[str]:
    verb = "write" if write else "read"
    tool = tool.lower().strip()
    if tool == "homelab":
        return [service + ":" + verb for service in HOMELAB]
    area = {
        "health": "health",
        "fitness": "fitness",
        "spotify": "spotify",
        "wake": "wakehub",
        "house": "homeassistant",
        "money": "money",
        "todos": "todos",
        "pantry": "pantry",
        "meals": "pantry",
        "home": "home",
        "clock": "widgets",
        "feeds": "widgets",
        "settings": "widgets",
        "vault": "pages",
        "investing": "invest",
        "stocks": "stocks",
        "trips": "trips",
        "flights": "flights",
        "packages": "packages",
        "clipboards": "clipboards",
        "cloudpad": "clipboards",
        "reddit": "reddit",
        "digest": "digest",
        "brief": "digest",
        "projects": "projects",
        "handoffs": "handoffs",
        "calls": "calls",
        "videos": "videos",
        "agents": "agents",
        "hermes": "agents",
        "repos": "repos",
        "location": "location",
    }.get(tool, tool if tool in AREAS else "")
    if area == "":
        return "system:read"
    return area + ":" + verb
