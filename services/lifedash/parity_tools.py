"""MCP tools for things the web UI does that had no named tool.

The project rule is that anything a person can see or do on a page has a tool.
tests/test_ui_parity.py compares the PHP routes with the tools and fails when a
new route has neither a tool nor a written reason.

Each entry is one route. A {name} in the path is a required positive id. The rest of the arguments become the query of a
GET or the body of a POST.
"""
from __future__ import annotations

import re
from dataclasses import dataclass, field
from typing import Any
from urllib.parse import urlencode

INT = {"type": "integer"}
STR = {"type": "string"}
BOOL = {"type": "boolean"}
NUM = {"type": "number"}
OBJ = {"type": "object"}
INTS = {"type": "array", "items": INT}
STRS = {"type": "array", "items": STR}
OBJS = {"type": "array", "items": OBJ}
TIMER = {
    "name": STR, "mode": {"type": "string", "enum": ["down", "up", "until"]}, "duration_seconds": INT, "until_time": STR, "timezone": STR,
    "sound": STR, "ring_seconds": INT, "snooze_minutes": INT, "notify": BOOL, "ring_pod": BOOL, "ring_phone": BOOL, "keep": BOOL,
}

CALENDAR = {
    "name": STR, "url": STR, "color": {"type": "string", "enum": ["blue", "green", "amber", "red", "purple", "gray"]}, "show_home": BOOL, "enabled": BOOL,
}
DOCUMENT = {
    "name": STR, "owner": STR, "issued_on": STR, "expires_on": STR, "remind_days": INT, "place": STR, "link": STR, "notes": STR,
    "kind": {"type": "string", "enum": ["id", "license", "insurance", "vehicle", "warranty", "receipt", "contract", "medical", "membership", "other"]},
}
PLACE = {"name": STR, "kind": {"type": "string", "enum": ["home", "office", "other"]}, "where": STR, "here": BOOL, "radius_m": INT}
STAY = {"name": STR, "property": STR, "chain": STR, "confirmation": STR, "address": STR, "city": STR, "airport": STR, "check_in": STR, "check_out": STR, "where": STR, "notes": STR, "paid_amount": NUM, "points_used": INT, "trip_id": INT}
AUTOMATION = {"name": STR, "enabled": BOOL, "triggers": OBJS, "only_if": OBJ, "steps": OBJS, "again": {"type": "string", "enum": ["skip", "restart"]}, "cooldown_minutes": INT, "ask_minutes": INT, "new_hook": BOOL, "on_phone": BOOL}
ALERT = {
    "name": STR, "reading": STR, "test": {"type": "string", "enum": ["above", "below", "is", "silent"]}, "threshold": NUM, "want": STR, "unit": STR,
    "for_minutes": INT, "repeat_minutes": INT, "urgent": BOOL, "web": BOOL, "phone": BOOL, "pod": BOOL, "tell_clear": BOOL, "enabled": BOOL,
}


TAGS = {"type": "array", "items": {"type": "string", "enum": ["strained", "urgent", "incomplete", "smelly", "blood"]}}
BRISTOL = {"type": "integer", "minimum": 1, "maximum": 7}
PEE = {"logged_at": STR, "color": INT, "amount": {"type": "string", "enum": ["small", "medium", "large"]},
       "tags": {"type": "array", "items": {"type": "string", "enum": ["urgent", "pain", "blood"]}}, "notes": STR}
MEAL_TYPE = {"type": "string", "enum": ["breakfast", "lunch", "dinner", "snack", "other"]}
NUTRITION = {"type": "object", "properties": {"kcal": NUM, "protein_g": NUM, "carb_g": NUM, "fat_g": NUM, "fiber_g": NUM, "estimated": BOOL}}
BOWEL = {"logged_at": STR, "bristol_type": BRISTOL, "tags": TAGS, "notes": STR}


@dataclass(frozen=True)
class Entry:
    name: str
    method: str
    path: str
    about: str
    props: dict[str, dict[str, Any]] = field(default_factory=dict)
    need: tuple[str, ...] = ()
    confirm: bool = False
    sample: dict[str, Any] = field(default_factory=dict)

    @property
    def slots(self) -> tuple[str, ...]:
        return tuple(re.findall(r"\{(\w+)\}", self.path))


ENTRIES: tuple[Entry, ...] = (
    # Travel
    Entry("delete_trip", "POST", "/api/v1/trips/{trip_id}/delete",
          "Hide a trip. The row stays. purge true and confirm true delete it for good, and confirm_name must match the trip name exactly. confirm must be true. Requires trips:write.",
          {"trip_id": INT, "purge": BOOL, "confirm_name": STR}, ("trip_id",), confirm=True, sample={"trip_id": 1}),
    Entry("dedupe_trips", "POST", "/api/v1/trips/dedupe",
          "Find trips and flight legs that share a confirmation number. A shared confirmation is a duplicate even when destination or dates differ. dry_run true (the default) lists them, including fields that differ, and changes nothing. dry_run false copies empty lodging, stays, and tags onto the kept trip, hides the extra trips, hides extra flight watches, and needs confirm true. skip is confirmation numbers to leave unchanged. Applying flight changes also needs flights:write. Requires trips:write.",
          {"dry_run": BOOL, "confirm": BOOL, "skip": STRS}, sample={"dry_run": True}),
    Entry("list_pantry_orders", "GET", "/api/v1/pantry/orders",
          "Imported grocery orders, with lines, prices, and substitutions. store keeps one store. days keeps orders purchased in that many days, or all when omitted. Requires pantry:read.",
          {"store": STR, "days": INT}, sample={"store": "Walmart"}),
    Entry("get_travel_board", "GET", "/api/v1/trips/travel",
          "The Travel page: the next trip with its days until, flights, leave-by times and packing list, then later trips, ideas and past trips. "
          "Flights are left out without flights:read. Requires trips:read."),
    Entry("get_packing_list", "GET", "/api/v1/trips/{trip_id}/packing",
          "One trip's packing list, with how many are left. It is the # Packing section of the trip's vault page. Requires trips:read.",
          {"trip_id": INT}, sample={"trip_id": 1}),
    Entry("add_packing_items", "POST", "/api/v1/trips/{trip_id}/packing",
          "Add items to a trip's packing list. A trip with no vault page gets one first. Requires trips:write.",
          {"trip_id": INT, "items": STRS}, ("items",), sample={"trip_id": 1, "items": ["Charger"]}),
    Entry("check_packing_item", "POST", "/api/v1/trips/{trip_id}/packing",
          "Check a packing item, or uncheck it with done false. text is the item as listed. Send line too when two items share the text. Requires trips:write.",
          {"trip_id": INT, "text": STR, "done": BOOL, "line": INT}, ("text",), sample={"trip_id": 1, "text": "Charger"}),
    Entry("apply_trip_template", "POST", "/api/v1/trips/{trip_id}/template",
          "Give a trip its vault page from the trip template, with the usual packing list. Requires trips:write.", {"trip_id": INT}, sample={"trip_id": 1}),
    # Trackers
    Entry("list_datapoints", "GET", "/api/v1/metrics/{metric_id}/datapoints",
          "Raw entries for one metric, newest first, with the ids delete_datapoint takes. from and to are YYYY-MM-DD. Requires metrics:read.",
          {"metric_id": INT, "from": STR, "to": STR, "limit": INT}, sample={"metric_id": 1}),
    Entry("delete_datapoint", "POST", "/api/v1/datapoints/{datapoint_id}/delete",
          "Delete one logged entry. datapoint_id is the id from list_datapoints and can be negative. confirm must be true. Requires metrics:write.",
          {"datapoint_id": INT}, confirm=True, sample={"datapoint_id": 1}),
    Entry("update_metric", "POST", "/api/v1/metrics/{metric_id}/update",
          "Rename a metric or change its unit or config. Kind and key stay. Requires metrics:write.",
          {"metric_id": INT, "name": STR, "unit": {"type": ["string", "null"]}, "config": OBJ}, sample={"metric_id": 1, "name": "Steps"}),
    Entry("archive_metric", "POST", "/api/v1/metrics/{metric_id}/archive",
          "Archive a metric, or bring it back with archived false. Its entries stay. Requires metrics:write.",
          {"metric_id": INT, "archived": BOOL}, sample={"metric_id": 1}),
    Entry("reorder_metrics", "POST", "/api/v1/metrics/reorder",
          "Set the order metrics are shown in. Requires metrics:write.", {"ids": INTS}, ("ids",), sample={"ids": [1]}),
    # Widgets
    Entry("delete_widget", "POST", "/api/v1/widgets/{widget_id}/delete",
          "Remove a widget from the board. confirm must be true. Requires widgets:write.", {"widget_id": INT}, confirm=True, sample={"widget_id": 1}),
    Entry("adjust_goal_widget", "POST", "/api/v1/widgets/{widget_id}/goal-log",
          "Add to, or take from, a goal widget's metric. delta can be negative. Requires widgets:write.",
          {"widget_id": INT, "delta": NUM, "metric_id": INT}, ("delta",), sample={"widget_id": 1, "delta": 1}),
    Entry("list_widget_revisions", "GET", "/api/v1/widgets/{widget_id}/revisions",
          "Saved versions of one widget. Requires widgets:read.", {"widget_id": INT}, sample={"widget_id": 1}),
    Entry("rollback_widget", "POST", "/api/v1/widgets/{widget_id}/rollback",
          "Put a widget back to a saved version. Requires widgets:write.", {"widget_id": INT, "version": INT}, ("version",), sample={"widget_id": 1, "version": 1}),
    Entry("arrange_widgets", "POST", "/api/v1/layout",
          "Save widget positions. items are {id, x, y, w, h}. pack true closes the gaps. Requires widgets:write.",
          {"items": OBJS, "pack": BOOL}, ("items",), sample={"items": []}),
    Entry("list_features", "GET", "/api/v1/features", "Optional dashboard features and whether each is on. Requires widgets:read."),
    Entry("set_feature", "POST", "/api/v1/features", "Turn an optional dashboard feature on or off. Requires widgets:write.",
          {"key": STR, "enabled": BOOL}, ("key", "enabled"), sample={"key": "x", "enabled": True}),
    # Todos and stock symbols
    Entry("delete_todo", "POST", "/api/todos/items/{todo_id}/delete",
          "Delete a todo. confirm must be true. To finish one, use complete_todo. Requires todos:write.", {"todo_id": INT}, confirm=True, sample={"todo_id": 1}),
    Entry("rename_todo_list", "POST", "/api/todos/{list_id}/update", "Rename a todo list. Requires todos:write.",
          {"list_id": INT, "name": STR}, ("name",), sample={"list_id": 1, "name": "Home"}),
    Entry("delete_todo_list", "POST", "/api/todos/{list_id}/delete",
          "Delete a todo list and the todos in it. confirm must be true. Requires todos:write.", {"list_id": INT}, confirm=True, sample={"list_id": 1}),
    Entry("archive_completed_todos", "POST", "/api/todos/{list_id}/archive-completed",
          "Archive the finished todos in one list. Requires todos:write.", {"list_id": INT}, sample={"list_id": 1}),
    Entry("list_assigned_todos", "GET", "/api/todos/assigned", "Todos in shared lists that are assigned to this user. Requires todos:read."),
    Entry("list_todo_list_shares", "GET", "/api/todos/{list_id}/shares", "Who a todo list is shared with. Requires todos:read.", {"list_id": INT}, sample={"list_id": 1}),
    Entry("share_todo_list", "POST", "/api/todos/{list_id}/shares/user",
          "Share a todo list with another user of this dashboard. identifier is a username or email. permission is read or write. confirm must be true. Requires todos:write.",
          {"list_id": INT, "identifier": STR, "permission": STR}, ("identifier",), confirm=True, sample={"list_id": 1, "identifier": "sam"}),
    Entry("unshare_todo_list", "POST", "/api/todos/{list_id}/shares/user/{share_id}/remove",
          "Stop sharing a todo list with one user. share_id is from list_todo_list_shares. Requires todos:write.",
          {"list_id": INT, "share_id": INT}, sample={"list_id": 1, "share_id": 1}),
    Entry("list_stock_symbols", "GET", "/api/stocks", "The Stocks page: the saved symbols, or the Google Sheet when it is connected. Requires stocks:read."),
    Entry("add_stock_symbol", "POST", "/api/stocks/create", "Add a symbol to the Stocks page. Does not place a trade. Requires stocks:write.",
          {"symbol": STR}, ("symbol",), sample={"symbol": "VOO"}),
    Entry("pin_stock_symbol", "POST", "/api/stocks/{symbol_id}/update", "Show a symbol on the dashboard, or hide it with pin_to_dashboard false. Requires stocks:write.",
          {"symbol_id": INT, "pin_to_dashboard": BOOL}, ("pin_to_dashboard",), sample={"symbol_id": 1, "pin_to_dashboard": True}),
    Entry("remove_stock_symbol", "POST", "/api/stocks/{symbol_id}/delete", "Remove a symbol from the Stocks page. Does not place a trade. Requires stocks:write.",
          {"symbol_id": INT}, sample={"symbol_id": 1}),
    Entry("get_stock_sheet_settings", "GET", "/api/v1/stocks/sheet/settings", "Google Sheet connection for Stocks. The key is masked. Requires stocks:read."),
    # Sharing with another user of this dashboard
    Entry("list_clipboard_shares", "GET", "/api/clipboards/{clipboard_id}/shares", "Who a clipboard is shared with. Requires clipboards:read.", {"clipboard_id": INT}, sample={"clipboard_id": 1}),
    Entry("share_clipboard", "POST", "/api/clipboards/{clipboard_id}/shares/user",
          "Share a clipboard with another user of this dashboard. identifier is a username or email. permission is read or write. confirm must be true. Requires clipboards:write.",
          {"clipboard_id": INT, "identifier": STR, "permission": STR}, ("identifier",), confirm=True, sample={"clipboard_id": 1, "identifier": "sam"}),
    Entry("unshare_clipboard", "POST", "/api/clipboards/{clipboard_id}/shares/user/{share_id}/remove",
          "Stop sharing a clipboard with one user. Requires clipboards:write.", {"clipboard_id": INT, "share_id": INT}, sample={"clipboard_id": 1, "share_id": 1}),
    Entry("list_cloudpad_shares", "GET", "/api/cloudpad/{pad_id}/shares", "Who a cloudpad is shared with. Requires clipboards:read.", {"pad_id": INT}, sample={"pad_id": 1}),
    Entry("share_cloudpad", "POST", "/api/cloudpad/{pad_id}/shares/user",
          "Share a cloudpad with another user of this dashboard. identifier is a username or email. permission is read or write. confirm must be true. Requires clipboards:write.",
          {"pad_id": INT, "identifier": STR, "permission": STR}, ("identifier",), confirm=True, sample={"pad_id": 1, "identifier": "sam"}),
    Entry("unshare_cloudpad", "POST", "/api/cloudpad/{pad_id}/shares/user/{share_id}/remove",
          "Stop sharing a cloudpad with one user. Requires clipboards:write.", {"pad_id": INT, "share_id": INT}, sample={"pad_id": 1, "share_id": 1}),
    # Money
    Entry("get_payday", "GET", "/api/v1/money/payday", "Saved payday, cadence, paycheck, and living float. Requires money:read."),
    Entry("set_baby_step", "POST", "/api/v1/money/baby-step", "Set the current Baby Step, 1 to 7. Requires money:write.",
          {"step": INT, "note": STR}, ("step",), sample={"step": 2}),
    Entry("map_plaid_account", "POST", "/api/v1/money/plaid/accounts/{plaid_account_id}/map",
          "Match a Plaid account to a dashboard account_id, or pass create true for a new one. Requires money:write.",
          {"plaid_account_id": INT, "account_id": INT, "create": BOOL}, sample={"plaid_account_id": 1, "account_id": 1}),
    Entry("disconnect_plaid_item", "POST", "/api/v1/money/plaid/items/{plaid_item_id}/disconnect",
          "Disconnect a bank. Connecting it again needs the browser. confirm must be true. Requires money:write.",
          {"plaid_item_id": INT}, confirm=True, sample={"plaid_item_id": 1}),
    # Vault
    Entry("list_favorite_pages", "GET", "/api/v1/pages/favorites", "Favorite vault pages. Requires pages:read."),
    Entry("get_vault_graph", "GET", "/api/v1/pages/graph", "Every vault page and the links between them, as the graph view shows. Requires pages:read."),
    Entry("get_brain_activity", "GET", "/api/v1/pages/graph/access",
          "Brain activity: recent page reads and writes, with no titles. today true keeps only today's page events. "
          "limit is how many events to return. Requires pages:read.",
          {"today": BOOL, "limit": INT}),
    Entry("get_page_mentions", "GET", "/api/v1/pages/{page_id}/mentions",
          "Pages that name this one without linking to it. Requires pages:read.", {"page_id": INT}, sample={"page_id": 1}),
    Entry("restore_page_version", "POST", "/api/v1/pages/{page_id}/restore",
          "Put a vault page back to an earlier version. The current text stays in its history. Requires pages:write.",
          {"page_id": INT, "version": INT}, ("version",), sample={"page_id": 1, "version": 1}),
    # Pantry and meals
    Entry("pantry_summary", "GET", "/api/v1/pantry/summary", "Pantry counts by location, with what expires within soon_days. Requires pantry:read.", {"soon_days": INT}),
    Entry("list_pantry_categories", "GET", "/api/v1/pantry/categories", "Pantry categories and their shelf lives. Requires pantry:read."),
    Entry("get_meal_plan", "GET", "/api/v1/pantry/meals/days", "Lunch and dinner planned for Monday to Friday. week is any date in that week. Requires pantry:read.", {"week": STR}),
    Entry("set_meal_plan_day", "POST", "/api/v1/pantry/meals/days",
          "Plan one weekday meal. slot is lunch or dinner. Give a title or a recipe_id. Requires pantry:write.",
          {"plan_date": STR, "slot": STR, "title": STR, "detail": STR, "recipe_id": INT}, ("plan_date", "slot"), sample={"plan_date": "2026-01-05", "slot": "dinner"}),
    Entry("clear_meal_plan_day", "POST", "/api/v1/pantry/meals/days/remove", "Clear one planned meal. Requires pantry:write.",
          {"plan_date": STR, "slot": STR}, ("plan_date", "slot"), sample={"plan_date": "2026-01-05", "slot": "dinner"}),
    Entry("add_meal_groceries", "POST", "/api/v1/pantry/meals/groceries",
          "Put the picked meal components that are not on hand on the shopping list. picks are component ids. Requires pantry:write.", {"picks": INTS}, ("picks",), sample={"picks": [1]}),
    Entry("save_meal_as_recipe", "POST", "/api/v1/pantry/meals/recipe",
          "Save picked meal components as a recipe. picks are component ids. Requires pantry:write.", {"name": STR, "picks": INTS}, ("name", "picks"), sample={"name": "Bowl", "picks": [1]}),
    Entry("set_meal_view", "POST", "/api/v1/pantry/meals/view", "Show only what is on hand on Meals, or everything. Requires pantry:write.",
          {"on_hand_only": BOOL}, ("on_hand_only",), sample={"on_hand_only": True}),
    # Brief, digest, handoffs, graph
    Entry("get_brief_schedule", "GET", "/api/v1/brief/schedule", "When the morning brief runs. Requires digest:read."),
    Entry("save_brief_schedule", "POST", "/api/v1/brief/schedule", "Turn the morning brief on or off and set its time. local_time is HH:MM, 24-hour. Requires digest:write.",
          {"enabled": BOOL, "local_time": STR}, ("enabled", "local_time"), sample={"enabled": True, "local_time": "07:00"}),
    Entry("tag_digest_item", "POST", "/api/v1/digest/items/{item_id}/topics", "Add a topic to a digest item. Requires digest:write.",
          {"item_id": INT, "name": STR}, ("name",), sample={"item_id": 1, "name": "Space"}),
    Entry("untag_digest_item", "POST", "/api/v1/digest/items/{item_id}/topics/{topic_id}/remove", "Take a topic off a digest item. Requires digest:write.",
          {"item_id": INT, "topic_id": INT}, sample={"item_id": 1, "topic_id": 1}),
    Entry("list_digest_versions", "GET", "/api/v1/digest/versions", "Versions seen for one product. Requires digest:read.", {"product": STR}, ("product",), sample={"product": "x"}),
    Entry("get_digest_snapshot", "GET", "/api/v1/digest/snapshot", "What changed on one source between two dates. Requires digest:read.",
          {"source_id": INT, "from": STR, "to": STR}, ("source_id", "from", "to"), sample={"source_id": 1, "from": "2026-01-01", "to": "2026-01-02"}),
    Entry("set_digest_retention", "POST", "/api/v1/digest/retention", "Days of digest items to keep. Requires digest:write.", {"days": INT}, ("days",), sample={"days": 90}),
    Entry("enable_digest_source", "POST", "/api/v1/digest/sources/{source_id}/enable", "Turn a digest source back on. Requires digest:write.", {"source_id": INT}, sample={"source_id": 1}),
    Entry("remove_digest_source", "POST", "/api/v1/digest/sources/{source_id}/remove", "Remove a digest source. confirm must be true. Requires digest:write.",
          {"source_id": INT}, confirm=True, sample={"source_id": 1}),
    Entry("reassign_handoff", "POST", "/api/v1/handoffs/{handoff_id}/reassign", "Give a handoff to another agent. to_agent null leaves it open to any. Requires handoffs:write.",
          {"handoff_id": INT, "to_agent": {"type": ["string", "null"]}, "note": STR}, ("to_agent",), sample={"handoff_id": 1, "to_agent": "Desk"}),
    Entry("graph_sync", "POST", "/api/v1/graph/sync", "Rebuild the links between todos, pages, contacts and the rest. Requires pages:write."),
    # Spotify
    Entry("rate_spotify_track", "POST", "/api/v1/spotify/playlists/{playlist_id}/rate",
          "Thumbs up or down for a track in a playlist. rating is up or down. save_liked also saves it to Liked Songs. Requires spotify:write.",
          {"playlist_id": INT, "uri": STR, "rating": STR, "name": STR, "artists": STRS, "save_liked": BOOL}, ("uri", "rating"), sample={"playlist_id": 1, "uri": "spotify:track:1", "rating": "up"}),
    Entry("rate_song", "POST", "/api/v1/spotify/rate",
          "Thumbs up or down for any song, such as the one playing. rating is up or down. A thumbs down keeps it out of new playlists. With playlist_id, get_now_playing gives the one it plays from, it is also taken off that playlist when it is your own. Requires spotify:write.",
          {"uri": STR, "rating": STR, "name": STR, "artists": STRS, "playlist_id": INT, "save_liked": BOOL}, ("uri", "rating"), sample={"uri": "spotify:track:1", "rating": "up"}),
    Entry("set_spotify_like_on_thumbs_up", "POST", "/api/v1/spotify/likes", "Whether a thumbs up also saves to Liked Songs. Requires spotify:write.",
          {"enabled": BOOL}, ("enabled",), sample={"enabled": True}),
    Entry("get_library_track", "GET", "/api/v1/spotify/library/drawer", "One track's genres, season, playlists and notes, as the library drawer shows. Requires spotify:read.",
          {"uri": STR}, ("uri",), sample={"uri": "spotify:track:1"}),
    Entry("list_library_activity", "GET", "/api/v1/spotify/library/activity", "Recent library edits, with the id undo_library_edit takes. Requires spotify:read."),
    Entry("undo_library_edit", "POST", "/api/v1/spotify/library/undo", "Undo one library edit. Requires spotify:write.", {"id": INT}, ("id",), sample={"id": 1}),
    Entry("add_track_genre", "POST", "/api/v1/spotify/library/genres", "Add a genre to a track. Requires spotify:write.",
          {"uri": STR, "genre": STR}, ("uri", "genre"), sample={"uri": "spotify:track:1", "genre": "jazz"}),
    Entry("set_track_season", "POST", "/api/v1/spotify/library/season", "Set the season on tracks. A blank season clears it. Requires spotify:write.",
          {"uris": STRS, "season": STR}, ("uris", "season"), sample={"uris": ["spotify:track:1"], "season": ""}),
    Entry("add_library_tracks_to_playlist", "POST", "/api/v1/spotify/library/playlist", "Stage library tracks for a playlist. Requires spotify:write.",
          {"uris": STRS, "playlist_id": INT}, ("uris", "playlist_id"), sample={"uris": ["spotify:track:1"], "playlist_id": 1}),
    Entry("reanalyze_tracks", "POST", "/api/v1/spotify/library/reanalyze", "Work out mood and energy again for tracks. Requires spotify:write.",
          {"uris": STRS}, ("uris",), sample={"uris": ["spotify:track:1"]}),
    Entry("refresh_track_catalog", "POST", "/api/v1/spotify/tracks/catalog", "Fetch missing album, length and release details for library tracks. Requires spotify:write."),
    Entry("list_playlist_facets", "GET", "/api/v1/spotify/playlists/facets", "The filters on the playlist page and how many match each. Requires spotify:read."),
    Entry("set_playlist_season", "POST", "/api/v1/spotify/playlists/{playlist_id}/season",
          "Set a playlist's season on this dashboard. Blank follows its tracks and none means no season. The tracks keep their own tags. Requires spotify:write.",
          {"playlist_id": INT, "season": STR}, ("season",), sample={"playlist_id": 1, "season": "none"}),
    Entry("list_seasons", "GET", "/api/v1/spotify/seasons", "Season windows for seasonal music. Requires spotify:read."),
    Entry("save_season", "POST", "/api/v1/spotify/seasons", "Set when a season's music is allowed. start_anchor is blank or thanksgiving. Requires spotify:write.",
          {"season": STR, "start_anchor": STR, "start_month": INT, "start_day": INT, "end_month": INT, "end_day": INT, "allow_outside": BOOL},
          ("season", "end_month", "end_day"), sample={"season": "christmas", "end_month": 1, "end_day": 1}),
    Entry("get_mixtape_locks", "GET", "/api/v1/spotify/mixtape/locks", "Tracks pinned to a place in the mixtape. Requires spotify:read."),
    Entry("save_mixtape_locks", "POST", "/api/v1/spotify/mixtape/locks", "Replace the mixtape pins. locks are {uri, position}, and position starts at 0. Requires spotify:write.",
          {"locks": OBJS}, ("locks",), sample={"locks": []}),
    # Timers
    Entry("list_timers", "GET", "/api/v1/timers",
          "Every timer on the Clock page with its state, what is left, and whether it is ringing. Moments are epoch milliseconds, and server_now is the server's clock. Requires timers:read."),
    Entry("list_timer_sounds", "GET", "/api/v1/timers/sounds", "The sounds a timer can use: the built-in tones and uploads. Requires timers:read."),
    Entry("create_timer", "POST", "/api/v1/timers",
          "Add a timer. mode is down (duration_seconds), until (until_time as HH:MM, today or tomorrow), or up (a stopwatch, or up to duration_seconds). start true starts it now. "
          "keep false removes it once it is stopped. sound is chime, bell, builtin, none, or an upload. notify, ring_pod, and ring_phone choose where it alerts. Requires timers:write.",
          {**TIMER, "start": BOOL, "origin": STR, "external_id": STR}, ("mode",), sample={"mode": "down", "duration_seconds": 300}),
    Entry("update_timer", "POST", "/api/v1/timers/{timer_id}", "Change a timer's name, length, or alarm. Omitted fields stay. The length cannot change while it runs. Requires timers:write.",
          {"timer_id": INT, **TIMER}, sample={"timer_id": 1, "name": "Tea"}),
    Entry("start_timer", "POST", "/api/v1/timers/{timer_id}/start", "Start a timer, or go on after a pause. Requires timers:write.", {"timer_id": INT}, sample={"timer_id": 1}),
    Entry("pause_timer", "POST", "/api/v1/timers/{timer_id}/pause", "Pause a running timer. One that runs until a time of day cannot pause. Requires timers:write.", {"timer_id": INT}, sample={"timer_id": 1}),
    Entry("stop_timer", "POST", "/api/v1/timers/{timer_id}/stop", "Stop a timer and set it back to the start, or dismiss one that is ringing. It goes quiet on every device. A timer another device already dismissed answers already_gone. Requires timers:write.", {"timer_id": INT}, sample={"timer_id": 1}),
    Entry("snooze_timer", "POST", "/api/v1/timers/{timer_id}/snooze", "Ring a finished timer again after its snooze minutes. Requires timers:write.", {"timer_id": INT}, sample={"timer_id": 1}),
    Entry("extend_timer", "POST", "/api/v1/timers/{timer_id}/extend", "Add seconds to a running or paused countdown, or take them off with a negative number. Requires timers:write.",
          {"timer_id": INT, "seconds": INT}, ("seconds",), sample={"timer_id": 1, "seconds": 60}),
    Entry("delete_timer", "POST", "/api/v1/timers/{timer_id}/delete", "Delete a timer. confirm must be true. Requires timers:write.", {"timer_id": INT}, confirm=True, sample={"timer_id": 1}),
    # Alerts and notifications
    Entry("list_alerts", "GET", "/api/v1/alerts",
          "Every alert rule with its condition, its state (new, ok, pending, firing), the reading at the last check, and whether that reading could be read. Requires alerts:read."),
    Entry("list_alert_readings", "GET", "/api/v1/alerts/readings",
          "Everything an alert can watch: Wake Hub watts, volts, amps, temperature, battery, and on or off, plus uptime checks. "
          "Readings of this server and of Home Assistant need an admin's key with system:read. Each row has the key create_alert takes, its unit, and its choices when it is a state. Requires alerts:read."),
    Entry("get_alert_reading", "GET", "/api/v1/alerts/reading", "One reading as it is now. key comes from list_alert_readings. Requires alerts:read.",
          {"key": STR}, ("key",), sample={"key": "wake|plug:1|power_w"}),
    Entry("create_alert", "POST", "/api/v1/alerts",
          "Watch a reading and send a notification. test is above or below with threshold, is with want for a state, or silent for a reading that stops answering. "
          "Rules are checked every 5 minutes. for_minutes is how long it has to last first, repeat_minutes sends it again while it lasts (0 sends it once), "
          "tell_clear sends one more when it is over, and web, phone, and pod choose where it goes: the dashboard's list, the phone app, and out loud on the voice pod (off unless asked). unit can be °F for a temperature. A blank name is written from the rule. Requires alerts:write.",
          ALERT, ("reading", "test"), sample={"reading": "wake|plug:1|power_w", "test": "above", "threshold": 100}),
    Entry("update_alert", "POST", "/api/v1/alerts/{alert_id}", "Change an alert, or turn it off with enabled false. Omitted fields stay. Requires alerts:write.",
          {"alert_id": INT, **ALERT}, sample={"alert_id": 1, "enabled": False}),
    Entry("delete_alert", "POST", "/api/v1/alerts/{alert_id}/delete", "Delete an alert. confirm must be true. Requires alerts:write.", {"alert_id": INT}, confirm=True, sample={"alert_id": 1}),
    Entry("check_alerts", "POST", "/api/v1/alerts/check",
          "Check your alerts now instead of at the next 5 minute check, and read Wake Hub's own temperature alerts. One that fires sends its notification. Requires alerts:write."),
    Entry("list_phone_alerts", "GET", "/api/v1/alerts/phone",
          "Where each alert goes. web is the dashboard's own list, pod is out loud on the voice pod, and level is the phone: off, notify, or popup. It covers each alert rule, each Wake Hub probe (too warm, too cold, stopped reporting), "
          "Wake Hub itself, the todo reminder, the tunnel, and messages. active is true while it is happening. alerts_on false keeps all alerts off the phone. Requires alerts:read."),
    Entry("set_phone_alert", "POST", "/api/v1/alerts/phone",
          "Choose where one thing goes. key comes from list_phone_alerts. Send any of web, pod, and level (the phone: off, notify, or popup). Omitted ones stay. All off means nobody is told. alerts_on turns all alerts on the phone on or off. "
          "Requires alerts:write.",
          {"key": STR, "level": {"type": "string", "enum": ["off", "notify", "popup"]}, "web": BOOL, "pod": BOOL, "alerts_on": BOOL}, sample={"key": "kind:reminder", "level": "off"}),
    Entry("get_push_relay", "GET", "/api/v1/alerts/push", "Where urgent phone alerts are pushed at once: the ntfy server and topic, and whether it is on. The token is masked. Needs an admin's key. Requires alerts:read."),
    Entry("test_push_relay", "POST", "/api/v1/alerts/push/test", "Send a test push through the saved ntfy server. Needs an admin's key. Requires alerts:write."),
    Entry("list_job_states", "GET", "/api/v1/system/jobs",
          "The nightly backup and every scheduled job: ok, failed, late, local (a backup with no copy off this server), or unknown (never run here), with the last run. Needs an admin's key. Requires system:read."),
    Entry("get_backup_settings", "GET", "/api/v1/system/backup",
          "Where the nightly backup is copied (dropbox, s3, here for this server only, or blank when nothing was picked), how the last one went, and whether one is running. No secret is shown. The recovery key is only on Settings, Backups. Needs an admin's key. Requires system:read."),
    Entry("save_backup_settings", "POST", "/api/v1/system/backup",
          "Pick where the nightly backup is copied. where is dropbox (the one already connected), s3, or here. s3 also needs s3_endpoint, s3_bucket, s3_key_id, and s3_secret. keep_days is how long the copies on this server stay. Omitted fields stay. Then use run_backup to try it, and tell the person to save the recovery key from Settings, Backups. Needs an admin's key. Requires system:deploy.",
          {"where": {"type": "string", "enum": ["dropbox", "s3", "here"]}, "folder": STR, "keep_days": INT, "s3_endpoint": STR, "s3_bucket": STR, "s3_key_id": STR, "s3_secret": STR}, sample={"where": "dropbox"}),
    Entry("run_backup", "POST", "/api/v1/system/backup/run", "Start a backup now. get_backup_settings says how it went. Needs an admin's key. Requires system:deploy."),
    # Calendar and documents
    Entry("list_calendar_events", "GET", "/api/v1/calendar/events",
          "What is on the person's calendars, all of them at once. from and to are YYYY-MM-DD and default to today and 30 days on. starts_at is their local time, and null for an all day event. "
          "problems names a calendar that could not be read. Read only: events are changed in the calendar itself. Requires calendar:read.", {"from": STR, "to": STR}),
    Entry("list_calendars", "GET", "/api/v1/calendar/sources", "The saved calendars, when each was last read, and why one was not. The address is never shown. Requires calendar:read."),
    Entry("add_calendar", "POST", "/api/v1/calendar/sources",
          "Add a calendar by its iCal (ICS) address, from Google, Outlook, iCloud, or another public https host. Any number up to 20. A secret address is a password, so do not repeat it. Requires calendar:write.",
          CALENDAR, ("name", "url"), sample={"name": "Work", "url": "https://calendar.example/work.ics"}),
    Entry("update_calendar", "POST", "/api/v1/calendar/sources/{calendar_id}", "Rename a calendar, change its color or address, hide it from Home, or turn it off with enabled false. Omitted fields stay. Requires calendar:write.",
          {"calendar_id": INT, **CALENDAR}, sample={"calendar_id": 1, "show_home": False}),
    Entry("remove_calendar", "POST", "/api/v1/calendar/sources/{calendar_id}/delete", "Remove a calendar from the dashboard. The calendar itself is not changed. confirm must be true. Requires calendar:write.",
          {"calendar_id": INT}, confirm=True, sample={"calendar_id": 1}),
    Entry("sync_calendars", "POST", "/api/v1/calendar/sync", "Read every calendar now instead of at the next 15 minute check. Requires calendar:write."),
    Entry("list_documents", "GET", "/api/v1/documents",
          "Passports, insurance, warranties, receipts, and other papers with when each expires and where it is kept. state is expired, soon, ok, or none. within_days keeps those that expire within that many days, and the expired ones. Requires documents:read.",
          {"kind": DOCUMENT["kind"], "within_days": INT}, sample={"within_days": 60}),
    Entry("add_document", "POST", "/api/v1/documents",
          "Log a paper and when it expires. Dates are YYYY-MM-DD. remind_days is how many days before to say so first (default 30), then again at 7 days and that day. "
          "link points at the file where it already is. Never store a document number or a password in it. Requires documents:write.",
          DOCUMENT, ("name",), sample={"name": "Passport", "kind": "id", "expires_on": "2030-05-01"}),
    Entry("update_document", "POST", "/api/v1/documents/{document_id}", "Change a logged paper, such as its new expiry date. Omitted fields stay, and a blank date clears it. Requires documents:write.",
          {"document_id": INT, **DOCUMENT}, sample={"document_id": 1, "expires_on": "2031-05-01"}),
    Entry("delete_document", "POST", "/api/v1/documents/{document_id}/delete", "Delete a paper from the log. confirm must be true. Requires documents:write.", {"document_id": INT}, confirm=True, sample={"document_id": 1}),
    # Location, the travel map, and rules
    Entry("where_now", "GET", "/api/v1/location/now",
          "Where the person (me), the other person (them), and the car are now: a saved place or Away, arrived_at for the current place, tracking_started_at for when tracking began, the last point, and the city it is near. Also the saved places and the location settings. Private: do not pass it on. Requires location:read."),
    Entry("save_location_settings", "POST", "/api/v1/location/settings",
          "Set which Home Assistant person, other person, and car tracker to read (an admin's key only, blank to stop), and keep_days, how long points are kept (0 is always). Omitted fields stay. Requires location:write.",
          {"person_entity": STR, "partner_entity": STR, "car_entity": STR, "keep_days": INT}, sample={"keep_days": 365}),
    Entry("list_location_entities", "GET", "/api/v1/location/entities", "The people and device trackers Home Assistant has, for save_location_settings. Needs an admin's key. Requires location:read."),
    Entry("forget_location", "POST", "/api/v1/location/forget",
          "Delete location history for good: all of it, or what is before a YYYY-MM-DD date. Places, flights, and hotels stay. confirm must be true. Requires location:write.", {"before": STR}, confirm=True, sample={"before": "2026-01-01"}),
    Entry("find_city", "GET", "/api/v1/location/cities", "Look up a city by the start of its name, with its state or country if wanted. radius_m is about its size. Requires location:read.", {"q": STR}, ("q",), sample={"q": "Nashville, TN"}),
    Entry("find_airport", "GET", "/api/v1/location/airports", "Look up an airport by code, city, or name. Requires location:read.", {"q": STR}, ("q",), sample={"q": "Nashville"}),
    Entry("list_places", "GET", "/api/v1/location/places", "The saved places, such as Home and the office, that rules use. Requires location:read."),
    Entry("add_place", "POST", "/api/v1/location/places",
          "Save a place, from one building to a whole city or 100 miles. where is a city such as \"Nashville, TN\", \"latitude, longitude\", or a long map link, or send here true for the phone's last point. radius_m is how near counts as there, 50 to 160934 (a mile is 1609). Left out, it is about the city's size, or 200. Places can overlap: someone at home is also in the city around it. There is one home. Requires location:write.",
          PLACE, ("name",), sample={"name": "Office", "kind": "office", "where": "40.0, -100.0"}),
    Entry("update_place", "POST", "/api/v1/location/places/{place_id}", "Change a saved place. Omitted fields stay. Requires location:write.", {"place_id": INT, **PLACE}, sample={"place_id": 1, "radius_m": 300}),
    Entry("delete_place", "POST", "/api/v1/location/places/{place_id}/delete", "Delete a place that no rule uses. confirm must be true. Requires location:write.", {"place_id": INT}, confirm=True, sample={"place_id": 1}),
    Entry("get_travel_map", "GET", "/api/v1/location/map",
          "The Travel map: past flights with miles, airports, hotel stays, areas the phone was in with days, and totals. year keeps one year. Requires location:read.", {"year": INT}, sample={"year": 2026}),
    Entry("add_past_flight", "POST", "/api/v1/location/flown",
          "Put a flight already flown on the travel map. origin and dest are airport codes and flown_on is YYYY-MM-DD. One tracked with create_flight is added by itself after it lands. Requires location:write.",
          {"origin": STR, "dest": STR, "flown_on": STR, "ident": STR}, ("origin", "dest", "flown_on"), sample={"origin": "HSV", "dest": "BNA", "flown_on": "2026-01-01"}),
    Entry("delete_past_flight", "POST", "/api/v1/location/flown/{flight_id}/delete", "Take a flight off the travel map. confirm must be true. Requires location:write.", {"flight_id": INT}, confirm=True, sample={"flight_id": 1}),
    Entry("list_hotel_stays", "GET", "/api/v1/location/stays",
          "Hotel stays: chain, property, confirmation, dates, nights, paid amount or points, and the trip. Filter by trip_id or chain. Requires location:read.",
          {"trip_id": INT, "chain": STR}, sample={"chain": "Hilton"}),
    Entry("hotel_loyalty", "GET", "/api/v1/location/stays/loyalty",
          "Nights per hotel chain per year. A stay over New Year counts each night in the year it fell. year keeps one year. Requires location:read.",
          {"year": INT}, sample={"year": 2026}),
    Entry("add_hotel_stay", "POST", "/api/v1/location/stays",
          "Log a hotel stay. Dates are YYYY-MM-DD. name or property is the hotel. chain, confirmation, address, paid_amount or points_used, and trip_id may be set. The same confirmation updates that stay. where is optional coordinates or a long map link. Without it the stay goes where the phone slept, or at airport, a nearby airport's code. Requires location:write.",
          STAY, ("check_in", "check_out"), sample={"name": "Hotel", "airport": "BNA", "check_in": "2026-01-01", "check_out": "2026-01-03"}),
    Entry("update_hotel_stay", "POST", "/api/v1/location/stays/{stay_id}", "Change a hotel stay. Omitted fields stay, and a blank where clears the spot. Requires location:write.", {"stay_id": INT, **STAY}, sample={"stay_id": 1, "city": "Nashville"}),
    Entry("delete_hotel_stay", "POST", "/api/v1/location/stays/{stay_id}/delete", "Delete a hotel stay. confirm must be true. Requires location:write.", {"stay_id": INT}, confirm=True, sample={"stay_id": 1}),
    # Home Assistant
    Entry("ha_config", "GET", "/api/v1/homeassistant/config", "Home Assistant's version, units, time zone, and state. "
          "Every ha_ tool needs an admin's key. Requires homeassistant:read."),
    Entry("ha_summary", "GET", "/api/v1/homeassistant/summary",
          "People and presence, zones, Travel Mode input_booleans, and how many entities answered. Nothing is invented. Requires homeassistant:read."),
    Entry("ha_components", "GET", "/api/v1/homeassistant/components", "The integrations loaded in Home Assistant. Requires homeassistant:read."),
    Entry("ha_list_areas", "GET", "/api/v1/homeassistant/areas", "The rooms in Home Assistant, with the entities in each. Requires homeassistant:read."),
    Entry("ha_list_states", "GET", "/api/v1/homeassistant/states",
          "Every Home Assistant entity in short: id, name, state, unit, and when it changed. Narrow it with domain (light, or light,switch), q (part of a name or id), or area. total counts every match, and limit is 200 unless given. Requires homeassistant:read.",
          {"domain": STR, "q": STR, "area": STR, "limit": INT, "offset": INT}, sample={"domain": "lock"}),
    Entry("ha_get_state", "GET", "/api/v1/homeassistant/state", "One entity with every attribute, or up to 50 separated by commas. Requires homeassistant:read.", {"entity_id": STR}, ("entity_id",), sample={"entity_id": "light.kitchen"}),
    Entry("ha_history", "GET", "/api/v1/homeassistant/history",
          "The states of up to 20 entities over time, the newest 1000 of each. start and end are local times and default to the last 24 hours. Home Assistant keeps about 10 days. For longer, use ha_command recorder/statistics_during_period. Requires homeassistant:read.",
          {"entity_id": STR, "start": STR, "end": STR, "attributes": BOOL}, ("entity_id",), sample={"entity_id": "sensor.office"}),
    Entry("ha_logbook", "GET", "/api/v1/homeassistant/logbook", "What happened in Home Assistant, in the last 24 hours unless start and end say otherwise. Requires homeassistant:read.", {"entity_id": STR, "start": STR, "end": STR}, sample={"entity_id": "lock.front"}),
    Entry("ha_error_log", "GET", "/api/v1/homeassistant/error-log", "The end of Home Assistant's log, 100 lines unless given. An install that keeps no log file has ha_command system_log/list instead. Requires homeassistant:read.", {"lines": INT}, sample={"lines": 50}),
    Entry("ha_list_services", "GET", "/api/v1/homeassistant/services", "The services Home Assistant has, by domain. With domain, each one's fields and whether it needs confirm. Requires homeassistant:read.", {"domain": STR}, sample={"domain": "lock"}),
    Entry("ha_list_events", "GET", "/api/v1/homeassistant/events", "The event types Home Assistant is listening for. Requires homeassistant:read."),
    Entry("ha_list_calendars", "GET", "/api/v1/homeassistant/calendars", "The calendars in Home Assistant. The person's own are in list_calendar_events. Requires homeassistant:read."),
    Entry("ha_calendar_events", "GET", "/api/v1/homeassistant/calendar-events", "The events of one Home Assistant calendar, for the next 30 days unless start and end say otherwise. Requires homeassistant:read.", {"entity_id": STR, "start": STR, "end": STR}, ("entity_id",), sample={"entity_id": "calendar.home"}),
    Entry("ha_camera", "GET", "/api/v1/homeassistant/camera", "A still picture from a camera, now. width is 960 unless given. Requires homeassistant:read.", {"entity_id": STR, "width": INT}, ("entity_id",), sample={"entity_id": "camera.door"}),
    Entry("ha_call_service", "POST", "/api/v1/homeassistant/call",
          "Do something in Home Assistant: domain, service, and data with entity_id and what the service takes, such as {domain: light, service: turn_on, data: {entity_id: light.kitchen, brightness_pct: 40}}. "
          "Lights, fans, media, climate, vacuums, helpers, and locking or closing run at once. Everything else needs confirm true: unlocking or opening, alarms, switches, scenes, scripts, and any call with no entity_id or with an area. Ask the person before you set it. "
          "A lock's code goes in data.code. return_response is for a service that answers. Requires homeassistant:write.",
          {"domain": STR, "service": STR, "data": OBJ, "return_response": BOOL, "confirm": BOOL}, ("domain", "service"),
          sample={"domain": "lock", "service": "unlock", "data": {"entity_id": "lock.front"}, "confirm": True}),
    Entry("ha_set_state", "POST", "/api/v1/homeassistant/state", "Change what Home Assistant shows for an entity, or add one. The device itself is not touched; use ha_call_service for that. confirm must be true. Requires homeassistant:write.",
          {"entity_id": STR, "state": STR, "attributes": OBJ}, ("entity_id", "state"), confirm=True, sample={"entity_id": "sensor.note", "state": "ok"}),
    Entry("ha_delete_state", "POST", "/api/v1/homeassistant/state/delete", "Remove an entity's state from Home Assistant. confirm must be true. Requires homeassistant:write.", {"entity_id": STR}, ("entity_id",), confirm=True, sample={"entity_id": "sensor.note"}),
    Entry("ha_fire_event", "POST", "/api/v1/homeassistant/event", "Fire an event in Home Assistant. Automations there may act on it. confirm must be true. Requires homeassistant:write.", {"event_type": STR, "data": OBJ}, ("event_type",), confirm=True, sample={"event_type": "test_event"}),
    Entry("ha_render_template", "POST", "/api/v1/homeassistant/template", "Render a Home Assistant template and return its text. Changes nothing. Requires homeassistant:write.", {"template": STR, "variables": OBJ}, ("template",), sample={"template": "{{ states('sun.sun') }}"}),
    Entry("ha_check_config", "POST", "/api/v1/homeassistant/check-config", "Check Home Assistant's configuration files, before a restart. Changes nothing. Requires homeassistant:write."),
    Entry("ha_handle_intent", "POST", "/api/v1/homeassistant/intent", "Run one of Home Assistant's intents by name, such as HassTurnOn. confirm must be true. Requires homeassistant:write.", {"name": STR, "data": OBJ}, ("name",), confirm=True, sample={"name": "HassTurnOn", "data": {"name": "Kitchen"}}),
    Entry("ha_request", "POST", "/api/v1/homeassistant/request",
          "Any other address in Home Assistant's REST API: method, path starting with /api/, and body. Use it for what has no ha_ tool, such as /api/config/automation/config/{id} to read or save an automation. Anything but GET needs confirm true, so ask the person first. Requires homeassistant:write.",
          {"method": {"type": "string", "enum": ["GET", "POST", "PUT", "PATCH", "DELETE"]}, "path": STR, "body": OBJ, "confirm": BOOL}, ("path",), sample={"method": "GET", "path": "/api/config"}),
    Entry("ha_command", "POST", "/api/v1/homeassistant/command",
          "Any command in Home Assistant's WebSocket API: type and data. It covers what REST does not: config/device_registry/list, config/entity_registry/list, config/area_registry/create, lovelace/config, system_log/list, recorder/statistics_during_period, repairs/list_issues, trace/list. "
          "A subscribe command is listened to for seconds (5 unless given, at most 20) and answers with events. A command that may change something needs confirm true, so ask the person first. Requires homeassistant:write.",
          {"type": STR, "data": OBJ, "seconds": INT, "confirm": BOOL}, ("type",), sample={"type": "config/device_registry/list"}),
    Entry("list_automations", "GET", "/api/v1/automations",
          "The automations, each with when, only, and does in words and its last run, the blocks, asks (what waits for the person's yes), and live: whether Home Assistant is heard at once. Requires automations:read."),
    Entry("get_automation", "GET", "/api/v1/automations/{automation_id}", "One automation. Requires automations:read.", {"automation_id": INT}, sample={"automation_id": 1}),
    Entry("list_automation_options", "GET", "/api/v1/automations/options",
          "What an automation can use: actions with their fields and whether this key may use them, places, alerts, blocks, readings, Home Assistant entities (100 at most, so narrow with q) with what each can say, and services, Wake Hub salvos and targets, and Unraid containers and VMs. "
          "Each source also needs its own read scope. Requires automations:read.", {"q": STR}, sample={"q": "office"}),
    Entry("create_automation", "POST", "/api/v1/automations",
          "Make an automation. Read it back to the person and try it with test_automation first. "
          "triggers, any of which starts it, and none for one run by hand: {kind: arrive or leave, who: me, them, or car, place_id, for_minutes}, {kind: both_home or both_away, for_minutes}, {kind: reading, key, op: is, is_not, over, under, or changes, value, for_minutes}, {kind: alert, alert_id, on, for_minutes}, {kind: time, at: \"17:30\", days}, "
          "{kind: sun, is: rise or set, offset_minutes, days}, {kind: every, minutes}, {kind: calendar, match, before_minutes}, {kind: timer, match}, {kind: webhook}, {kind: event, type, data} for a Home Assistant event. days are 1 Monday to 7 Sunday, and empty is every day. "
          "A key is ha|sensor.office|state (or an attribute's name in place of state), wake|plug:2|power_w, or health|steps|today; list_automation_options has them. "
          "only_if is one condition or null: {kind: all, any, or not, of: [conditions]}, {kind: place, who, place_id, there, for_minutes}, {kind: both_home or both_away, for_minutes}, {kind: reading, key, op, value}, {kind: alert, alert_id, on}, {kind: between, after, before}, {kind: days, days}, {kind: sun, is: up (sunrise to sunset) or down (sunset to sunrise), sunrise_offset, sunset_offset} with offsets in minutes where minus is before, {kind: compare, left: trigger.value or ai.text, op, value}, where op may also be contains. "
          "steps run in order: {do: if, cases: [{when: condition, steps}], else: steps}, {do: wait, seconds}, {do: until, when, seconds, then: stop or go_on}, {do: repeat, times, when, steps}, {do: block, block_id, with}, {do: stop}, "
          "{do: notify, title, body, web, phone, urgent, pod}, {do: home, service: light.turn_on, entity_id, data}, {do: ha_event, event_type, data}, {do: ha_set_state, entity_id, state, data}, {do: ha_delete_state, entity_id}, {do: ha_template, template, save_as}, {do: ha_intent, name, data}, {do: ha_request, method, path, data}, {do: ha_command, type, data}, {do: ha_check_config}, {do: salvo, slug}, {do: wake, target, action}, {do: wake_read, what, target, salvo, tag, save_as}, {do: tv_key, target, key, keys}, {do: tv_text, target, text}, {do: tv_launch, target, app}, {do: tv_install, target, app_id}, {do: tv_input, target, params}, {do: tv_search, target, keyword}, {do: tv_tune, target, channel, app}, {do: tv_volume, target, action, volume}, {do: music, command, uri, volume, device}, {do: timer, name, minutes}, {do: todo, title}, {do: shopping, title}, {do: note, page, text}, "
          "{do: water, ml}, {do: ai, ask, save_as}, {do: docker or vm, id, action}, {do: api, method, path, data, save_as} for another dashboard address. "
          "A step that changes something asks the person first and waits ask_minutes. just_do true skips that, so set it only when the person said so. A text can hold {trigger.value}, {trigger.name}, {now.time}, {ai.text}, {with.name}, or {a key}. "
          "A webhook's address is in hook, once: give it to the person. again is what to do when it is set off while it still runs. on_phone true lists it in the phone app, where the person can run it by hand or put it on a widget. Each step also needs its own scope. Requires automations:write.",
          AUTOMATION, ("steps",),
          sample={"triggers": [{"kind": "leave", "who": "car", "place_id": 1}], "steps": [{"do": "notify", "title": "The car left"}]}),
    Entry("update_automation", "POST", "/api/v1/automations/{automation_id}", "Change an automation, or turn it off with enabled false. Omitted fields stay. triggers, only_if, and steps are replaced whole. new_hook true makes a new web address and ends the old one. Requires automations:write.",
          {"automation_id": INT, **AUTOMATION}, sample={"automation_id": 1, "enabled": False}),
    Entry("delete_automation", "POST", "/api/v1/automations/{automation_id}/delete", "Delete an automation and its history. confirm must be true. Requires automations:write.", {"automation_id": INT}, confirm=True, sample={"automation_id": 1}),
    Entry("test_automation", "POST", "/api/v1/automations/test",
          "A dry run: whether each trigger and only_if is so now, which way each if goes, and what would be done, with nothing done. Give id for a saved one, or the fields of create_automation for one that is not saved. fire true with confirm true runs a saved one once, and only when that saved automation would run. Fire refuses triggers, only_if, or steps in the body. Requires automations:write.",
          {"id": INT, "triggers": OBJS, "only_if": OBJ, "steps": OBJS, "fire": BOOL, "confirm": BOOL}, sample={"id": 1}),
    Entry("today_bundle", "GET", "/api/v1/habits/today-bundle",
          "One read for today: life, habits and metrics due today, the today context, upcoming and overdue todos, and the current place. Todos and place are included only when the key also has those scopes. Requires metrics:read."),
    Entry("run_automation", "POST", "/api/v1/automations/{automation_id}/run", "Start an automation's steps now without checking only_if. Steps that ask the person still ask. confirm must be true. Requires automations:write.", {"automation_id": INT}, confirm=True, sample={"automation_id": 1}),
    Entry("list_automation_runs", "GET", "/api/v1/automations/runs", "What the automations did, newest first, step by step, with any error. id narrows it to one. Requires automations:read.", {"limit": INT, "id": INT}, sample={"limit": 20}),
    Entry("stop_automation_run", "POST", "/api/v1/automations/runs/{run_id}/stop", "Stop a run that waits or asks. Requires automations:write.", {"run_id": INT}, sample={"run_id": 1}),
    Entry("list_automation_blocks", "GET", "/api/v1/automations/blocks", "The blocks, which are steps under one name, and what uses each. Requires automations:read."),
    Entry("create_automation_block", "POST", "/api/v1/automations/blocks", "Save steps as a block that any automation can use. The steps are those of create_automation. {with.name} reads a value that the step using it gives. Requires automations:write.",
          {"name": STR, "about": STR, "steps": OBJS}, ("name", "steps"), sample={"name": "Goodnight", "steps": [{"do": "salvo", "slug": "lights-off"}]}),
    Entry("update_automation_block", "POST", "/api/v1/automations/blocks/{block_id}", "Change a block. It changes everywhere it is used, except in a run that already started. Omitted fields stay. Requires automations:write.",
          {"block_id": INT, "name": STR, "about": STR, "steps": OBJS}, sample={"block_id": 1, "name": "Good night"}),
    Entry("delete_automation_block", "POST", "/api/v1/automations/blocks/{block_id}/delete", "Delete a block that nothing uses. confirm must be true. Requires automations:write.", {"block_id": INT}, confirm=True, sample={"block_id": 1}),
    Entry("list_automation_asks", "GET", "/api/v1/automations/asks", "What automations wait to be allowed to do, and until when. Requires automations:read."),
    Entry("answer_automation_ask", "POST", "/api/v1/automations/asks/{ask_id}", "Pass on the person's yes or no. Never decide it yourself: it is asked because the person wants to be the one. Requires automations:write.",
          {"ask_id": INT, "yes": BOOL}, ("ask_id", "yes"), sample={"ask_id": 1, "yes": False}),
    Entry("list_notifications", "GET", "/api/v1/notifications", "The latest 30 dashboard notifications and how many are unread. Requires notifications:read."),
    Entry("send_notification", "POST", "/api/v1/notifications",
          "Send the person a notification on the dashboard and in the phone app, which shows it within seconds when Alerts at once is on in the app, and otherwise within about 10 minutes. urgent also pops up on the phone's screen. phone false keeps it on the dashboard. "
          "href is a path on this dashboard, such as /todos. Requires notifications:write.",
          {"title": STR, "body": STR, "href": STR, "urgent": BOOL, "phone": BOOL}, ("title",), sample={"title": "Backup finished"}),
    Entry("mark_notification_read", "POST", "/api/v1/notifications/{notification_id}/read", "Mark one notification read. It leaves the phone too. Requires notifications:write.",
          {"notification_id": INT}, sample={"notification_id": 1}),
    Entry("mark_all_notifications_read", "POST", "/api/v1/notifications/read", "Mark every notification in the dashboard's list read. Requires notifications:write."),
    Entry("health_workouts_dedupe", "POST", "/api/v1/health/workouts/dedupe",
          "Preview or apply workout dedupe. dry_run defaults to true and writes nothing. A live apply needs dry_run false and confirm true. "
          "since and until are YYYY-MM-DD. The answer lists kept and superseded ids for each cluster, and per day and in total: "
          "workouts_before, workouts_after, superseded_count, minutes_recorded, minutes_unique, exercise_min_before, exercise_min_after. "
          "The caller must be an admin. Requires health:write.",
          {"dry_run": BOOL, "since": STR, "until": STR, "confirm": BOOL, "skip": INTS}, sample={"dry_run": True}),
    Entry("health_workouts_restore", "POST", "/api/v1/health/workouts/restore",
          "Clear superseded on one workout id, on a list of ids, or on every workout marked in one dedupe run. The caller must be an admin. Requires health:write.",
          {"id": INT, "ids": INTS, "run": STR}, sample={"id": 1}),
    Entry("list_hidden_workouts", "GET", "/api/v1/health/workouts/hidden",
          "Workouts hidden by dedupe, newest first, with the workout kept instead and the run that hid them. source and run narrow the list. The caller must be an admin. Requires health:read.",
          {"source": STR, "run": STR}),
    Entry("health_workouts_dedupe_settings", "GET", "/api/v1/health/workouts/dedupe-settings",
          "Whether a Health Connect sync may supersede overlapping workouts on its own. auto is false until it is turned on. "
          "The caller must be an admin. Requires health:read."),
    Entry("set_health_workouts_dedupe_settings", "POST", "/api/v1/health/workouts/dedupe-settings",
          "Turn auto workout dedupe on or off. auto false is the default: a sync upserts by record id and stores origin_pkg, and supersedes nothing. "
          "The caller must be an admin. Requires health:write.",
          {"auto": BOOL}, ("auto",), sample={"auto": False}),
    Entry("health_history", "GET", "/api/v1/health/history",
          "One health metric over time, up to everything stored, with an average for each week or month, for each year, and for the same length of "
          "time before. days is 7, 30, 90, 365, or 0 for everything. metric is steps, sleep, workouts, body (weight), bp, heart_rate, resting_hr, hrv, "
          "oxygen_sat, distance, floors, active_kcal, total_kcal, exercise_min, hydration, body_fat, lean_mass, body_water, bmr, glucose, skin_temp, "
          "resp_rate, vo2_max, snore_min, or apnea_ahi. The answer's metrics lists the ones with something stored. Requires health:read.",
          {"metric": STR, "days": {"type": "integer", "enum": [7, 30, 90, 365, 0]}}, ("metric",), sample={"metric": "steps", "days": 365}),
    Entry("get_water", "GET", "/api/v1/health/water", "Today's water and the goal, in ml, water_unit, the unit the person sees, and today's AG1 and coffees. Requires health:read."),
    Entry("log_water", "POST", "/api/v1/health/water",
          "Add water in ml to the water_ml tracker, or take some back with a negative amount. The same client_id is counted once. date is YYYY-MM-DD within the last 7 days. Requires health:write.",
          {"ml": INT, "client_id": STR, "date": STR}, ("ml",), sample={"ml": 250}),
    Entry("list_drinks", "GET", "/api/v1/health/water/drinks",
          "AG1 and coffee over the last days (1 to 365, default 30), with today's water. ag1 has days_taken, streak in days, and usual_time. "
          "water_ml is what a drink added to the day's water. Requires health:read.",
          {"days": INT}, sample={"days": 30}),
    Entry("log_drink", "POST", "/api/v1/health/water/drinks",
          "Log AG1 or a coffee. AG1 is once a day, and logging it again returns the first with repeated true. AG1 and the first two coffees of a day are added "
          "to that day's water here, so do not also call log_water. A later coffee is logged and adds no water. logged_at defaults to now, and a time with no offset is "
          "the person's local time, within the last 7 days. ml defaults to the serving size in their settings. Requires health:write.",
          {"kind": {"type": "string", "enum": ["ag1", "coffee"]}, "logged_at": STR, "ml": INT}, ("kind",), sample={"kind": "ag1"}),
    Entry("update_drink", "POST", "/api/v1/health/water/drinks/{drink_id}/update",
          "Change when a drink was had, or its size in ml. The day's water follows. Requires health:write.",
          {"drink_id": INT, "logged_at": STR, "ml": INT}, sample={"drink_id": 1, "ml": 240}),
    Entry("delete_drink", "POST", "/api/v1/health/water/drinks/{drink_id}/delete",
          "Remove an AG1 or a coffee, and take back the water it added. Requires health:write.", {"drink_id": INT}, sample={"drink_id": 1}),
    Entry("log_bowel_movement", "POST", "/api/v1/health/bowel",
          "Log a bowel movement. bristol_type: 1 hard lumps, 2 lumpy, 3 cracked, 4 smooth and soft, 5 soft pieces, 6 mushy, 7 watery. Ask which it was if the person did not say. "
          "logged_at defaults to now, and a time with no offset is the person's local time. Requires health:write.",
          BOWEL, ("bristol_type",), sample={"bristol_type": 4}),
    Entry("list_bowel_movements", "GET", "/api/v1/health/bowel",
          "Bowel movements between two local days (YYYY-MM-DD), newest first, and gaps, the runs of 3 or more whole days with none. The default is the last 30 days. Requires health:read.",
          {"from": STR, "to": STR}, sample={"from": "2026-01-01"}),
    Entry("bowel_summary", "GET", "/api/v1/health/bowel/summary",
          "Days since the last bowel movement, and the count and average Bristol type over the last days (1 to 365, default 7). flags holds a gentle note when it has been "
          "more than 3 days, or when blood was tagged in the last week. Pass a note on calmly and do not diagnose. Requires health:read.",
          {"days": INT}, sample={"days": 7}),
    Entry("update_bowel_movement", "POST", "/api/v1/health/bowel/{entry_id}/update",
          "Change one bowel movement. Fields left out stay. tags replaces the whole list. Requires health:write.",
          {"entry_id": INT, **BOWEL}, sample={"entry_id": 1, "tags": ["strained"]}),
    Entry("delete_bowel_movement", "POST", "/api/v1/health/bowel/{entry_id}/delete",
          "Remove one bowel movement logged by mistake. Requires health:write.", {"entry_id": INT}, sample={"entry_id": 1}),
    Entry("log_pee", "POST", "/api/v1/health/pee",
          "Log a trip to pee. Only the time matters, and it defaults to now. A time with no offset is the person's local time. color: 1 clear, 2 pale yellow, 3 yellow, 4 dark yellow, "
          "5 brown, 6 pink or red. Leave out what the person did not say. Requires health:write.",
          PEE, sample={"color": 3}),
    Entry("list_pees", "GET", "/api/v1/health/pee",
          "Trips to pee between two local days (YYYY-MM-DD), newest first, and a row for each day with the count, trips at night, the longest wait in hours, and water in ml. "
          "The default is the last 30 days. Requires health:read.",
          {"from": STR, "to": STR}, sample={"from": "2026-01-01"}),
    Entry("pee_summary", "GET", "/api/v1/health/pee/summary",
          "Hours since the last trip to pee, today's count, last night's, the average for a full day and night, and the longest wait over the last days (1 to 365, default 7). "
          "flags holds a note when blood, pain, or three dark ones in a row were logged. Pass a note on calmly and do not diagnose. Requires health:read.",
          {"days": INT}, sample={"days": 7}),
    Entry("update_pee", "POST", "/api/v1/health/pee/{entry_id}/update",
          "Change one trip to pee. Fields left out stay. tags replaces the whole list. Requires health:write.",
          {"entry_id": INT, **PEE}, sample={"entry_id": 1, "tags": ["urgent"]}),
    Entry("delete_pee", "POST", "/api/v1/health/pee/{entry_id}/delete",
          "Remove one trip to pee logged by mistake. Requires health:write.", {"entry_id": INT}, sample={"entry_id": 1}),
    Entry("update_meal", "POST", "/api/v1/health/meal-log/{meal_id}/update",
          "Change one logged meal. Fields left out stay. nutrition replaces all of its numbers. confirmed true says the person agreed with the estimate, and only then does it count "
          "toward the day, so never send it on your own. Requires health:write.",
          {"meal_id": INT, "description": STR, "eaten_at": STR, "meal_type": MEAL_TYPE, "items": {"type": "array"}, "eaten_out": BOOL, "place": STR, "cost": NUM, "nutrition": NUTRITION, "confirmed": BOOL},
          sample={"meal_id": 1, "confirmed": True}),
    Entry("delete_meal", "POST", "/api/v1/health/meal-log/{meal_id}/delete",
          "Remove one meal logged by mistake. A habit it checked stays checked. Requires health:write.", {"meal_id": INT}, sample={"meal_id": 1}),
    Entry("recent_meals", "GET", "/api/v1/health/meal-log/recent",
          "Meals eaten most in the last 90 days, each once, with the numbers they had. Log one again with log_meal and repeat_id. Requires health:read.",
          {"limit": INT}, sample={"limit": 5}),
    Entry("estimate_meal", "POST", "/api/v1/health/meal-log/estimate",
          "Ask the model on the dashboard's own server for the nutrition of a described meal. It stores nothing. Requires health:write.",
          {"description": STR}, ("description",), sample={"description": "Two eggs and toast"}),
    Entry("rename_shopping_list", "POST", "/api/v1/shopping/lists/{list_id}", "Rename a shopping list. Requires shopping:write.",
          {"list_id": INT, "name": STR}, ("list_id", "name"), sample={"list_id": 3, "name": "Costco"}),
    Entry("delete_shopping_list", "POST", "/api/v1/shopping/lists/{list_id}/delete",
          "Delete a shopping list and every item on it. Needs confirm true. Requires shopping:write.",
          {"list_id": INT, "confirm": BOOL}, ("list_id", "confirm"), sample={"list_id": 3, "confirm": True}),
    # Wake Hub and Ollama
    Entry("wake_hub_settings", "GET", "/api/v1/wakehub/settings", "Wake Hub address. The token is masked. Requires wakehub:read."),
    Entry("wake_hub_save_settings", "POST", "/api/v1/wakehub/settings", "Save the Wake Hub address, token, or power-on retries. A blank token keeps the saved one. retry_attempts is 1 to 8, retry_backoff_ms is 0 to 10000, and retry_budget_s is 1 to 120. Requires wakehub:write.",
          {"base_url": STR, "token": STR, "retry_attempts": INT, "retry_backoff_ms": INT, "retry_budget_s": INT}, sample={"base_url": "http://wake.local:8000"}),
    Entry("wake_hub_test", "POST", "/api/v1/wakehub/test", "Ask Wake Hub for its devices to check the connection. Requires wakehub:read."),
    Entry("wake_hub_device_metrics", "GET", "/api/v1/wakehub/devices/{device_id}/metrics", "Readings Wake Hub has for one device. Requires metrics:read or wakehub:read.",
          {"device_id": INT}, sample={"device_id": 1}),
    Entry("tool_usage", "GET", "/api/v1/audit/usage",
          "How many times each key called each tool, how many of those calls failed, and when it was last used. "
          "tokens is one row per key and tools is one row per tool and key, most used first. "
          "days is 1 to 365 and defaults to 30. tool narrows it to one tool. "
          "A client that sends no tool name counts as api: and the part of the API it called. Requires audit:read.",
          {"days": INT, "tool": STR}, sample={"days": 7}),
    Entry("ollama_save_settings", "POST", "/api/v1/ollama/settings", "Save the Ollama address and models. Needs an admin's key. Requires ollama:write.",
          {"base_url": STR, "chat_model": STR, "embed_model": STR}, ("base_url", "chat_model"), sample={"base_url": "http://127.0.0.1:11434", "chat_model": "x"}),
    Entry("ollama_test", "POST", "/api/v1/ollama/test", "Check that Ollama answers. Needs an admin's key. Requires ollama:read."),
    Entry("health_import", "POST", "/api/v1/health/import",
          "Import a batch of health records from a named device source. source is required and cannot be manual. Records dedupe by source plus external id, or by source plus start time when there is no id, so a re-import updates instead of duplicating. Import keys are namespaced so they cannot revise a manual row. "
          "The batch uses the same record shape as Health Connect ingest and does not change the phone last-sync. Requires health:write.",
          {"source": STR, "records": OBJS, "zone_offset_minutes": INT, "replace": OBJS}, ("source", "records"),
          sample={"source": "withings", "records": [{"type": "weight", "id": "w1", "start": "2026-12-18T08:00:00Z", "kg": 80}]}),
    Entry("update_blood_pressure", "POST", "/api/v1/health/blood-pressure/{id}/update",
          "Set or clear the pulse on one blood pressure reading, and optionally arm, position, and notes. "
          "pulse null clears it. Fields left out stay. dry_run defaults to true and writes nothing. "
          "A live apply needs dry_run false. Previous pulse, arm, position, and notes are kept. Requires health:write.",
          {"id": INT, "pulse": {"type": ["integer", "null"]}, "arm": {"type": ["string", "null"]}, "position": {"type": ["string", "null"]}, "notes": {"type": ["string", "null"]}, "dry_run": BOOL},
          ("id",), sample={"id": 1, "pulse": 74, "dry_run": True}),
    Entry("health_samples", "GET", "/api/v1/health/samples",
          "Stored health samples, including origin_pkg, previous values, and hidden readings when include_hidden is true. "
          "kind, from, to, limit, offset, and cursor narrow the list. Requires health:read.",
          {"kind": STR, "from": STR, "to": STR, "limit": INT, "offset": INT, "cursor": STR, "include_hidden": BOOL},
          sample={"kind": "weight", "from": "2026-12-18", "to": "2026-12-18"}),
    Entry("health_hide_reading", "POST", "/api/v1/health/readings/hide",
          "Exclude a bad reading from daily values without deleting it. Give id, or kind and day, and optionally origin_pkg, value, and reason. Requires health:write.",
          {"id": INT, "kind": STR, "day": STR, "origin_pkg": STR, "value": NUM, "reason": STR},
          sample={"kind": "weight", "day": "2026-12-18", "value": 285.2}),
    Entry("health_restore_reading", "POST", "/api/v1/health/readings/restore",
          "Put a hidden reading back into daily values. Give id, or kind and day. Requires health:write.",
          {"id": INT, "kind": STR, "day": STR, "origin_pkg": STR, "value": NUM},
          sample={"kind": "weight", "day": "2026-12-18"}),
    Entry("health_log_glucose", "POST", "/api/v1/health/glucose",
          "Store a glucose reading in mg/dL. context is fasting, pre_meal, post_meal, bedtime, or random. source defaults to manual. Requires health:write.",
          {"mg_dl": NUM, "context": STR, "taken_at": STR, "source": STR, "origin_pkg": STR, "external_id": STR}, ("mg_dl",),
          sample={"mg_dl": 95, "context": "fasting"}),
    Entry("health_glucose", "GET", "/api/v1/health/glucose",
          "Glucose readings with their context. Hidden readings stay out unless include_hidden is true. limit, offset, and cursor page the list. Requires health:read.",
          {"from": STR, "to": STR, "limit": INT, "offset": INT, "cursor": STR, "include_hidden": BOOL}),
    Entry("health_log_sleep_night", "POST", "/api/v1/health/sleep-nights",
          "Store snoring minutes, apnea events per hour, or both for one night. day is the morning the night ended. source defaults to manual. Requires health:write.",
          {"day": STR, "snore_min": NUM, "apnea_ahi": NUM, "source": STR, "origin_pkg": STR}, ("day",),
          sample={"day": "2026-12-30", "snore_min": 12, "apnea_ahi": 4.5}),
    Entry("health_sleep_nights", "GET", "/api/v1/health/sleep-nights",
          "Snoring and sleep-apnea readings per night, with source. Hidden readings stay out unless include_hidden is true. Requires health:read.",
          {"from": STR, "to": STR, "limit": INT, "offset": INT, "cursor": STR, "include_hidden": BOOL}),
    Entry("mark_bills_paid", "POST", "/api/v1/money/bills/paid-bulk",
          "Mark several bill cycles paid or skipped. dry_run defaults to true and writes nothing. Each item needs bill_id, and may set cycle_due_on, status, paid_on, amount, note, and transaction_id. Does not move money. Applying a row is audited. Requires money:write.",
          {"items": OBJS, "dry_run": BOOL}, ("items",), sample={"items": [{"bill_id": 1}], "dry_run": True}),
    Entry("set_account_balances", "POST", "/api/v1/money/accounts/balances",
          "Set several account balances with as-of times. dry_run defaults to true. The same account, balance, and as-of is a no-op. An older as-of does not replace a newer confirmation. A fresh as-of clears stale on that account. Applying a row is audited. Requires money:write.",
          {"items": OBJS, "dry_run": BOOL}, ("items",), sample={"items": [{"account_id": 1, "balance": 100, "as_of": "2026-11-22 18:00:00"}], "dry_run": True}),
)

_BY_NAME = {entry.name: entry for entry in ENTRIES}


def _schema(entry: Entry) -> dict[str, Any]:
    props = dict(entry.props)
    need = list(entry.slots) + [key for key in entry.need if key not in entry.slots]
    if entry.confirm:
        props["confirm"] = BOOL
        need.append("confirm")
    schema: dict[str, Any] = {"type": "object", "properties": props, "additionalProperties": False}
    if need:
        schema["required"] = need
    return schema


PARITY_TOOLS: list[dict[str, Any]] = [
    {"name": entry.name, "description": entry.about, "inputSchema": _schema(entry)} for entry in ENTRIES
]
PARITY_SAMPLES: dict[str, dict[str, Any]] = {
    entry.name: {**entry.sample, **({"confirm": True} if entry.confirm else {})} for entry in ENTRIES
}


def resolve_parity(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    entry = _BY_NAME.get(name)
    if entry is None:
        return None
    schema = _schema(entry)
    unknown = sorted(set(args) - set(schema["properties"]))
    if unknown:
        raise ValueError(f"{name} does not accept {', '.join(unknown)}.")
    if entry.confirm and args.get("confirm") is not True:
        raise ValueError(f"{name} needs confirm true.")
    for key in schema.get("required", []):
        if key not in args:
            raise ValueError(f"{name} needs {key}.")
    path = entry.path
    for slot in entry.slots:
        path = path.replace("{" + slot + "}", _slot(slot, args[slot]))
    rest = {key: value for key, value in args.items() if key not in entry.slots}
    # A POST sends confirm on, since the page's route checks it too.
    if entry.method == "GET":
        query = {key: value for key, value in rest.items() if key != "confirm" and value is not None and value != ""}
        return "GET", path + ("?" + urlencode(query) if query else ""), None
    if name == "add_packing_items":
        return "POST", path, {"add": _packing(rest["items"])}
    if name == "check_packing_item":
        rest.setdefault("done", True)
    return "POST", path, rest


def _slot(slot: str, value: Any) -> str:
    if isinstance(value, bool) or not isinstance(value, int) or value == 0 or (value < 0 and slot != "datapoint_id"):
        raise ValueError(f"{slot} must be a positive integer.")
    return str(value)


def _packing(items: Any) -> str:
    if not isinstance(items, list) or not all(isinstance(item, str) for item in items):
        raise ValueError("items must be a list of text.")
    # A line break would split one item into two.
    names = [" ".join(item.split()) for item in items if item.strip() != ""]
    if not names:
        raise ValueError("Give at least one item to pack.")
    return "\n".join(names)
