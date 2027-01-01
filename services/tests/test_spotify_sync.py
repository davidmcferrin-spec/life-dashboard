"""Spotify sync decisions. No network and no credentials."""

from datetime import datetime, timezone

import pytest

from lifedash.spotify_crypto import key_bytes, open_blob, seal
from lifedash.spotify_http import SpotifyHttp, SpotifyHttpError, error_message, scrub, with_length
from lifedash.spotify_plan import (
    ITEM_FORBIDDEN,
    ITEM_UNREADABLE,
    NOT_CREATED,
    READ_ONLY,
    REORDER_CONFLICT,
    backoff_seconds,
    SCOPE_ERROR,
    can_push_playlist,
    create_body,
    is_playlist_delete,
    item_sync_result,
    missing_private_scope,
    needs_refresh,
    READ_BACK_DELAYS,
    STILL_PUBLIC,
    granted_scopes,
    privacy_corrections,
    privacy_verdict,
    resolved_public,
    new_plays,
    page_items,
    page_next,
    partition_playlists,
    plan_push,
    playlist_item_object,
    playlist_needs_pull,
    playlist_total,
)

GOLDEN = "AQEBAQEBAQEBAQEBCyhX8rybhPwLN74AdYWqtnK9ClT0kQmK7cpgu1lGd8AzDe4xlA=="
PLAIN = "refresh-token-example"


def test_partition_refreshes_changed_and_new_playlists_only():
    local = {"aaa": "snap-1", "bbb": "snap-1"}
    remote = [
        {"id": "aaa", "snapshot_id": "snap-1"},
        {"id": "bbb", "snapshot_id": "snap-2"},
        {"id": "ccc", "snapshot_id": "snap-9"},
        {"id": "ccc", "snapshot_id": "snap-9"},
        {"id": "", "snapshot_id": "nope"},
    ]
    result = partition_playlists(local, remote)
    assert result["refresh"] == ["bbb", "ccc"]
    assert result["removed"] == []


def test_partition_marks_missing_remote_playlists():
    result = partition_playlists({"aaa": "snap-1"}, [{"id": "zzz", "snapshot_id": "s"}])
    assert result == {"refresh": ["zzz"], "removed": ["aaa"]}


def test_partition_refreshes_a_matching_snapshot_when_the_track_count_differs():
    local = {"aaa": "snap-1"}
    remote = [{"id": "aaa", "snapshot_id": "snap-1", "items": {"total": 35}}]
    assert partition_playlists(local, remote)["refresh"] == []
    assert partition_playlists(local, remote, {"aaa": 35})["refresh"] == []
    assert partition_playlists(local, remote, {"aaa": 0})["refresh"] == ["aaa"]
    assert playlist_needs_pull("snap-1", remote[0], 0) is True
    assert playlist_needs_pull("snap-1", remote[0], 35) is False
    assert playlist_needs_pull("snap-0", remote[0], 35) is True


def test_token_refresh_window():
    now = int(datetime(2026, 10, 22, 12, 0, tzinfo=timezone.utc).timestamp())
    assert needs_refresh(None, now) is True
    assert needs_refresh("", now) is True
    assert needs_refresh("not-a-date", now) is True
    assert needs_refresh(datetime(2026, 10, 22, 12, 0, 30), now) is True
    assert needs_refresh(datetime(2026, 10, 22, 12, 0, 30, tzinfo=timezone.utc), now) is True
    assert needs_refresh("2026-10-22 12:02:00", now) is False
    assert needs_refresh(now + 30, now) is True
    assert needs_refresh(now + 120, now) is False


def test_backoff_matches_php():
    assert backoff_seconds(429, 90, 1) == 60
    assert backoff_seconds(429, None, 1) == 2
    assert backoff_seconds(503, None, 2) == 4
    assert backoff_seconds(500, None, 3) == 8
    assert backoff_seconds(500, None, 4) is None
    assert backoff_seconds(401, 5, 1) is None
    assert backoff_seconds(403, None, 1) is None
    assert backoff_seconds(404, None, 1) is None


def test_new_plays_keep_the_first_sighting():
    existing = {("track", "2026-10-22 12:00:00")}
    incoming = [
        ("track", "2026-10-22 12:00:00"),
        ("track", "2026-10-22 12:05:00"),
        ("track", "2026-10-22 12:05:00"),
    ]
    assert new_plays(existing, incoming) == [("track", "2026-10-22 12:05:00")]


def test_create_stops_so_the_caller_can_store_the_new_id():
    actions = plan_push(None, [], [
        {"id": 1, "op": "rename", "payload": {"name": "Later"}},
        {"id": 2, "op": "create", "payload": {"name": "Night drive", "description": "demo", "public": False}},
    ])
    assert actions[0] == {"change_id": 1, "kind": "fail", "error": NOT_CREATED}
    assert actions[1]["kind"] == "request"
    assert actions[1]["method"] == "POST"
    assert actions[1]["path"] == "/me/playlists"
    assert actions[1]["body"]["name"] == "Night drive"
    assert actions[1]["body"]["public"] is False
    assert actions[1]["body"]["collaborative"] is False
    assert len(actions) == 2


def test_private_playlist_stays_public_when_spotify_ignores_the_flag():
    """Vintage Christmas Classics stayed public after a private create and sync.

    Spotify defaults a new playlist to public and often ignores public false.
    The create body has to send collaborative false, and a read-back that is
    still public is a failed write, not a success. A later pull must not copy
    that public flag over a pending private write.
    """
    actions = plan_push(None, [], [{
        "id": 2,
        "op": "create",
        "payload": {"name": "Vintage Christmas Classics", "description": "", "public": False},
    }])
    body = actions[0]["body"]
    assert body == create_body({"name": "Vintage Christmas Classics", "description": "", "public": False})
    assert body["public"] is False
    assert body["collaborative"] is False
    remote = {"id": "2r2xtc9oago3zC1GkeYRoq", "public": True, "collaborative": False}
    assert privacy_corrections(False, remote) == [{"public": False}]
    assert privacy_corrections(False, {"public": True, "collaborative": True}) == [
        {"collaborative": False},
        {"public": False},
    ]
    refused = privacy_verdict(False, remote)
    assert refused["ok"] is False
    assert refused["verified"] is False
    assert refused["spotify_public"] is True
    assert "playlist-modify-private" in refused["error"]
    held = privacy_verdict(False, {"id": "2r2xtc9oago3zC1GkeYRoq", "public": False})
    assert held["ok"] is True
    assert held["spotify_public"] is False
    assert privacy_corrections(False, {"public": False}) == []
    assert granted_scopes({}, "playlist-modify-public") == "playlist-modify-public"
    assert granted_scopes({"scope": "playlist-modify-public"}, "playlist-modify-private playlist-modify-public") == "playlist-modify-public"
    assert "playlist-modify-private" not in granted_scopes({}, "").split()
    assert resolved_public([{"op": "create", "payload": {"public": False}}], True) == 0
    assert resolved_public([], True) == 1
    assert missing_private_scope("playlist-modify-public", False) == SCOPE_ERROR
    assert missing_private_scope("playlist-read-private playlist-modify-private", False) is None


def test_create_without_public_is_private_and_a_public_request_stays_explicit():
    private = plan_push(None, [], [{"id": 1, "op": "create", "payload": {"name": "Night"}}])
    assert private[0]["body"]["public"] is False
    assert private[0]["body"]["collaborative"] is False
    public = plan_push(None, [], [{"id": 1, "op": "create", "payload": {"name": "Share", "public": True}}])
    assert public[0]["body"]["public"] is True
    assert public[0]["body"]["collaborative"] is False


def test_private_rename_sends_public_false_on_the_playlist_endpoint():
    private = plan_push("pl", [], [{"id": 9, "op": "rename", "payload": {"public": False}}])
    assert private[0]["method"] == "PUT"
    assert private[0]["path"] == "/playlists/pl"
    assert private[0]["body"] == {"public": False}
    assert "is_public" not in private[0]["body"]
    assert "Public" not in private[0]["body"]
    named = plan_push("pl", [], [{"id": 1, "op": "rename", "payload": {"name": "Later"}}])
    assert named[0]["body"] == {"name": "Later"}
    assert "public" not in named[0]["body"]
    both = plan_push("pl", [], [{"id": 3, "op": "rename", "payload": {"name": "Later", "public": False}}])
    assert both[0]["body"] == {"name": "Later"}
    assert both[1]["body"] == {"public": False}


def test_add_skips_tracks_already_present_and_batches_the_rest():
    present = ["spotify:track:a"]
    wanted = [f"spotify:track:t{i}" for i in range(101)]
    actions = plan_push("pl", present, [{"id": 3, "op": "add", "payload": {"uris": ["spotify:track:a", *wanted]}}])
    requests = [item for item in actions if item["kind"] == "request"]
    assert len(requests) == 2
    assert requests[0]["method"] == "POST"
    assert len(requests[0]["body"]["uris"]) == 100
    assert len(requests[1]["body"]["uris"]) == 1
    assert "position" not in requests[0]["body"]


def test_remove_of_a_missing_track_is_a_skip():
    actions = plan_push("pl", ["spotify:track:a"], [{"id": 4, "op": "remove", "payload": {"uris": ["spotify:track:z"]}}])
    assert actions == [{"change_id": 4, "kind": "skip"}]


def test_reorder_conflict_stops_later_ops():
    actions = plan_push("pl", ["spotify:track:a", "spotify:track:b"], [
        {"id": 5, "op": "reorder", "payload": {
            "range_start": 0, "insert_before": 2, "length": 1,
            "base_uris": ["spotify:track:b", "spotify:track:a"],
        }},
        {"id": 6, "op": "rename", "payload": {"name": "After"}},
    ])
    assert actions == [{"change_id": 5, "kind": "fail", "error": REORDER_CONFLICT}]


def test_reorder_matching_the_current_list_is_sent():
    uris = ["spotify:track:a", "spotify:track:b"]
    actions = plan_push("pl", uris, [{"id": 7, "op": "reorder", "payload": {
        "range_start": 0, "insert_before": 2, "length": 1, "base_uris": uris,
    }}])
    assert actions[0]["kind"] == "request"
    assert actions[0]["method"] == "PUT"
    assert actions[0]["body"] == {"range_start": 0, "insert_before": 2, "range_length": 1}


def test_replace_uses_put_then_post_past_one_hundred():
    uris = [f"spotify:track:t{i}" for i in range(120)]
    actions = plan_push("pl", [], [{"id": 8, "op": "replace", "payload": {"uris": uris}}])
    assert [item["method"] for item in actions] == ["PUT", "POST"]
    assert len(actions[0]["body"]["uris"]) == 100
    assert len(actions[1]["body"]["uris"]) == 20


def test_delete_stops_the_plan():
    actions = plan_push("pl", [], [
        {"id": 9, "op": "delete", "payload": {}},
        {"id": 10, "op": "rename", "payload": {"name": "Too late"}},
    ])
    assert len(actions) == 1
    assert actions[0]["method"] == "DELETE"
    assert actions[0]["path"] == "/playlists/pl"
    assert is_playlist_delete("DELETE", actions[0]["path"])
    assert is_playlist_delete("DELETE", "/playlists/pl/items") is False


def test_add_and_remove_use_playlist_items():
    added = plan_push("pl", [], [{"id": 3, "op": "add", "payload": {"uris": ["spotify:track:a"]}}])
    assert added[0]["path"] == "/playlists/pl/items"
    removed = plan_push("pl", ["spotify:track:a"], [{"id": 4, "op": "remove", "payload": {"uris": ["spotify:track:a"]}}])
    assert removed[0]["path"] == "/playlists/pl/items"
    assert removed[0]["body"]["items"] == [{"uri": "spotify:track:a"}]
    assert "tracks" not in removed[0]["body"]


def test_playlist_total_reads_items_or_tracks():
    assert playlist_total({"items": {"total": 12}}) == 12
    assert playlist_total({"tracks": {"total": 4}}) == 4
    assert playlist_total({"name": "Night"}) is None
    assert playlist_total({"items": {"total": 30}, "tracks": {"total": 0}}) == 30
    counted = item_sync_result(0, 30, None)
    assert counted["track_count"] == 30
    assert counted["replace"] is True
    assert playlist_item_object({"item": {"id": "abc"}})["id"] == "abc"
    assert playlist_item_object({"track": {"id": "def"}})["id"] == "def"


def test_page_items_reads_a_flat_page_and_a_nested_playlist():
    flat = {"items": [{"item": {"id": "abc"}}], "next": "https://api.spotify.com/v1/next", "total": 2}
    nested = {"id": "pl", "items": {"total": 2, "next": None, "items": [{"item": {"id": "def"}}]}}
    library = {"items": [{"id": "pl", "snapshot_id": "snap"}], "next": None}
    assert page_items(flat) == [{"item": {"id": "abc"}}]
    assert page_next(flat) == "https://api.spotify.com/v1/next"
    assert page_items(nested) == [{"item": {"id": "def"}}]
    assert page_next(nested) is None
    assert page_items(library) == [{"id": "pl", "snapshot_id": "snap"}]
    assert page_next(library) is None


def test_item_sync_keeps_tracks_when_spotify_refuses_them():
    forbidden = item_sync_result(12, None, 403)
    assert forbidden["replace"] is False
    assert forbidden["track_count"] == 12
    assert forbidden["sync_error"] == ITEM_FORBIDDEN
    empty = item_sync_result(0, 0, None)
    assert empty["replace"] is True
    assert empty["sync_error"] is None
    unread = item_sync_result(8, 0, None)
    assert unread["replace"] is False
    assert unread["sync_error"] == ITEM_UNREADABLE


def test_push_all_skips_playlists_someone_else_owns():
    assert can_push_playlist({"spotify_id": None, "is_owned": 0}) is True
    assert can_push_playlist({"spotify_id": "abc", "is_owned": 1}) is True
    assert can_push_playlist({"spotify_id": "abc", "is_owned": True}) is True
    assert can_push_playlist({"spotify_id": "abc", "is_owned": 0}) is False
    assert "read-only" in READ_ONLY


def test_cipher_golden_vector_matches_php():
    key = key_bytes("spotify-test-key")
    iv = bytes([1] * 12)
    assert seal(PLAIN, key, iv) == GOLDEN
    assert open_blob(GOLDEN, key) == PLAIN


def test_cipher_rejects_the_wrong_key():
    with pytest.raises(ValueError):
        open_blob(GOLDEN, key_bytes("other-key"))


def test_recommendations_403_message():
    assert "recommendations or audio features" in error_message(403, "/recommendations", "{}")
    assert error_message(403, "/me/player", "{}") == "Spotify refused that request (403)."


def test_http_retries_429_and_stops_on_401():
    calls = {"n": 0}
    slept = []
    seen = {}

    def transport(method, url, body, headers):
        calls["n"] += 1
        seen["auth"] = headers.get("Authorization")
        if calls["n"] == 1:
            return 429, "{}", {"retry-after": "90"}
        return 200, '{"ok": true}', {}

    client = SpotifyHttp(transport, slept.append)
    assert client.api("GET", "/me", "access-token-example") == {"ok": True}
    assert slept == [60]
    assert seen["auth"] == "Bearer access-token-example"

    def denied(method, url, body, headers):
        return 401, '{"error":{"message":"expired"}}', {}

    client = SpotifyHttp(denied, lambda seconds: pytest.fail("401 must not wait"))
    with pytest.raises(SpotifyHttpError) as caught:
        client.api("GET", "/me", "access-token-example")
    assert caught.value.reauth is True
    assert caught.value.status == 409
    assert "access-token-example" not in str(caught.value)


def test_bodiless_put_and_post_send_content_length():
    seen = []

    def transport(method, url, body, headers):
        seen.append((method, body, headers.get("Content-Length"), url))
        return 204, "", {}

    client = SpotifyHttp(transport, lambda seconds: None)
    client.api("PUT", "/me/player/pause", "token")
    client.api("POST", "/me/player/next", "token")
    client.api("PUT", "/me/player/volume", "token", None, {"volume_percent": 40})
    assert seen[0] == ("PUT", "", "0", "https://api.spotify.com/v1/me/player/pause")
    assert seen[1][0:3] == ("POST", "", "0")
    assert seen[2][0:3] == ("PUT", "", "0")
    assert "volume_percent=40" in seen[2][3]
    encoded, headers = with_length("GET", None, {})
    assert encoded is None
    assert "Content-Length" not in headers


def test_restriction_violated_names_the_device_limit():
    body = '{"error":{"status":403,"message":"Player command failed: Restriction violated"}}'
    assert error_message(403, "/me/player/volume", body) == "This device does not support volume."
    assert "volume" not in error_message(403, "/me/player/shuffle", body)
    assert "playback command" in error_message(403, "/me/player/shuffle", body)


def test_scrub_redacts_tokens():
    clean = scrub("Bearer abc.def access_token=secret client_secret=no")
    assert "abc.def" not in clean
    assert "=secret" not in clean
    assert "Bearer [redacted]" in clean


class _Result:
    def __init__(self, rows):
        self.rows = rows

    def fetchone(self):
        return self.rows[0] if self.rows else None

    def fetchall(self):
        return list(self.rows)


class _Conn:
    def __init__(self, playlist):
        self.playlist = playlist

    def execute(self, sql, params=None):
        text = " ".join(sql.split())
        if text.startswith("SELECT id FROM spotify_playlists WHERE user_id"):
            return _Result([{"id": self.playlist["id"]}])
        if text.startswith("SELECT id, spotify_id, snapshot_id"):
            return _Result([self.playlist])
        if "SELECT id, op, payload" in text:
            return _Result([{"id": 7, "op": "add", "payload": {"uris": ["spotify:track:abc"]}}])
        if "SELECT spotify_id FROM spotify_playlists" in text:
            return _Result([{"spotify_id": self.playlist.get("spotify_id")}])
        return _Result([])


def _worker(conn, api):
    from lifedash.spotify_sync import Worker

    worker = Worker.__new__(Worker)
    worker.conn = conn
    worker._api = api
    return worker


def test_a_retired_playlist_id_is_claimed_when_the_same_spotify_id_returns():
    seen = []

    class Conn:
        def execute(self, sql, params=None):
            text = " ".join(sql.split())
            seen.append((text, params))
            if text.startswith("SELECT id FROM spotify_playlists WHERE user_id"):
                return _Result([{"id": 1325}])
            if "SELECT COUNT(*)" in text:
                return _Result([{"n": 0}])
            return _Result([])

    def gone(*args, **kwargs):
        raise SpotifyHttpError("missing", 404)

    worker = _worker(Conn(), gone)
    worker._drop_remote(1, "abc")
    assert any(sql.startswith("INSERT INTO spotify_playlist_id_gaps") for sql, _params in seen)
    assert any(params == (1, 1325, "abc") for sql, params in seen if sql.startswith("INSERT INTO spotify_playlist_id_gaps"))
    seen.clear()
    worker._claim_playlist_aliases(1, 1378, "abc")
    assert any("INSERT INTO spotify_playlist_aliases" in sql for sql, _params in seen)
    assert any(params == (1378, 1, "abc", 1378) for _sql, params in seen)


def test_a_playlist_missing_from_the_list_is_kept_when_spotify_does_not_say_404():
    deleted = []

    class Conn:
        def execute(self, sql, params=None):
            text = " ".join(sql.split())
            if text.startswith("SELECT id FROM spotify_playlists WHERE user_id"):
                return _Result([{"id": 9}])
            if "SELECT COUNT(*)" in text:
                return _Result([{"n": 0}])
            if text.startswith("DELETE FROM spotify_playlists"):
                deleted.append(params)
            return _Result([])

    def busy(*args, **kwargs):
        raise SpotifyHttpError("busy", 503)

    worker = _worker(Conn(), busy)
    worker._note = lambda message: None
    worker._drop_remote(1, "abc")
    assert deleted == []


def test_an_old_playlist_id_follows_aliases_until_the_live_row():
    class Conn:
        def execute(self, sql, params=None):
            text = " ".join(sql.split())
            current = params[1]
            if "FROM spotify_playlists" in text:
                return _Result([{"id": 1864}] if current == 1864 else [])
            if "FROM spotify_playlist_aliases" in text:
                hops = {1378: 1751, 1751: 1864}
                if current in hops:
                    return _Result([{"playlist_id": hops[current]}])
                return _Result([])
            return _Result([])

    worker = _worker(Conn(), None)
    assert worker._resolve_playlist_id(1, 1378) == 1864


def test_a_playlist_alias_cycle_is_not_found():
    class Conn:
        def execute(self, sql, params=None):
            text = " ".join(sql.split())
            current = params[1]
            if "FROM spotify_playlists" in text:
                return _Result([])
            if "FROM spotify_playlist_aliases" in text:
                hops = {1: 2, 2: 1}
                if current in hops:
                    return _Result([{"playlist_id": hops[current]}])
                return _Result([])
            return _Result([])

    worker = _worker(Conn(), None)
    with pytest.raises(SpotifyHttpError):
        worker._resolve_playlist_id(1, 1)


def test_pull_one_stores_tracks_when_the_snapshot_already_matches():
    remote = {"id": "pl", "snapshot_id": "snap", "items": {"total": 35}}
    saved = []
    worker = _worker(_Conn({"id": 52, "spotify_id": "pl", "snapshot_id": "snap", "track_count": 0}), lambda *args, **kwargs: remote)
    worker._save_remote_playlist = lambda user_id, playlist: saved.append(playlist) or 52
    assert worker._pull_one(1, 52) == {"refreshed": 1, "removed": 0}
    assert saved == [remote]


def test_pull_one_skips_a_playlist_whose_tracks_are_already_stored():
    remote = {"id": "pl", "snapshot_id": "snap", "items": {"total": 35}}
    worker = _worker(_Conn({"id": 52, "spotify_id": "pl", "snapshot_id": "snap", "track_count": 35}), lambda *args, **kwargs: remote)
    worker._save_remote_playlist = lambda user_id, playlist: pytest.fail("stored tracks were fetched again")
    assert worker._pull_one(1, 52) == {"refreshed": 0, "removed": 0}


def test_push_reloads_tracks_after_a_successful_add():
    worker = _worker(_Conn({"id": 52, "spotify_id": "pl", "snapshot_id": "snap"}), lambda *args, **kwargs: {"snapshot_id": "snap", "id": "pl"})
    reloaded = []
    worker._reload_tracks = lambda user_id, playlist_id: reloaded.append((user_id, playlist_id))
    assert worker._push_playlist(1, 52) == {"pushed": 1, "failed": 0}
    assert reloaded == [(1, 52)]


def test_replace_push_puts_the_first_hundred_then_posts_the_rest():
    uris = [f"spotify:track:t{i}" for i in range(120)]
    calls = []

    class Conn(_Conn):
        def execute(self, sql, params=None):
            text = " ".join(sql.split())
            if "SELECT id, op, payload" in text:
                return _Result([{"id": 8, "op": "replace", "payload": {"uris": uris}}])
            return super().execute(sql, params)

    def api(user_id, method, path, body=None):
        calls.append((method, path, body))
        return {"snapshot_id": "snap", "id": "pl"}

    worker = _worker(Conn({"id": 52, "spotify_id": "pl", "snapshot_id": "snap"}), api)
    worker._reload_tracks = lambda user_id, playlist_id: None
    assert worker._push_playlist(1, 52) == {"pushed": 1, "failed": 0}
    writes = [call for call in calls if call[0] != "GET"]
    assert [call[0] for call in writes] == ["PUT", "POST"]
    assert writes[0][1] == "/playlists/pl/items"
    assert writes[1][1] == "/playlists/pl/items"
    assert len(writes[0][2]["uris"]) == 100
    assert writes[1][2]["uris"] == uris[100:]


def test_items_follow_a_nested_playlist_page():
    pages = {
        "/playlists/pl/items?limit=50": {
            "items": {
                "total": 2,
                "next": "https://api.spotify.com/v1/playlists/pl/items?offset=1",
                "items": [{"item": {"id": "abc", "type": "track"}}],
            }
        },
        "https://api.spotify.com/v1/playlists/pl/items?offset=1": {
            "items": [{"item": {"id": "def", "type": "track"}}],
            "next": None,
        },
    }

    class Http:
        def api(self, method, path, token, body=None, query=None):
            return pages[path]

    from lifedash.spotify_sync import Worker

    worker = Worker.__new__(Worker)
    worker.http = Http()
    worker._token = lambda user_id, force=False: "tok"
    rows = worker._items(1, "/playlists/pl/items?limit=50")
    assert [row["item"]["id"] for row in rows] == ["abc", "def"]


def test_reload_keeps_the_push_when_the_follow_up_read_fails():
    def down(*args, **kwargs):
        raise SpotifyHttpError("down", 502)

    worker = _worker(_Conn({"id": 52, "spotify_id": "pl", "snapshot_id": "snap"}), down)
    worker._note = lambda message: None
    worker._reload_tracks(1, 52)


def test_push_reports_the_real_spotify_flag_when_a_private_write_does_not_stick():
    """Spotify answered 200 and left Vintage Christmas Classics public."""
    calls = []

    def api(user_id, method, path, body=None):
        calls.append((method, path, None if body is None else dict(body)))
        return {"id": "2r2xtc9oago3zC1GkeYRoq", "public": True, "snapshot_id": "snap"}

    class Conn(_Conn):
        def execute(self, sql, params=None):
            text = " ".join(sql.split())
            if "SELECT scopes" in text:
                return _Result([{"scopes": "playlist-modify-public playlist-modify-private"}])
            if "SELECT id, op, payload" in text:
                return _Result([{"id": 2, "op": "rename", "payload": {"public": False}}])
            return super().execute(sql, params)

    worker = _worker(
        Conn({"id": 52, "spotify_id": "2r2xtc9oago3zC1GkeYRoq", "snapshot_id": "snap"}),
        api,
    )
    slept = []
    worker._reload_tracks = lambda user_id, playlist_id: None
    worker._token = lambda user_id, force=False: "tok"
    worker._sleep = lambda seconds: slept.append(seconds)
    result = worker._push_playlist(1, 52)
    assert result["verified"] is False
    assert result["spotify_public"] is True
    assert result["public"] is False
    assert result["error"] == STILL_PUBLIC
    puts = [call for call in calls if call[0] == "PUT" and call[1] == "/playlists/2r2xtc9oago3zC1GkeYRoq"]
    assert puts
    assert all(call[2] == {"public": False} for call in puts)
    assert slept == [delay for delay in READ_BACK_DELAYS if delay]


def test_private_push_does_not_call_spotify_without_playlist_modify_private():
    calls = []

    def api(*args, **kwargs):
        calls.append(args)
        return {}

    class Conn(_Conn):
        def execute(self, sql, params=None):
            text = " ".join(sql.split())
            if "SELECT scopes" in text:
                return _Result([{"scopes": "playlist-modify-public"}])
            if "SELECT id, op, payload" in text:
                return _Result([{"id": 2, "op": "create", "payload": {"name": "Night", "public": False}}])
            return super().execute(sql, params)

    worker = _worker(Conn({"id": 52, "spotify_id": None, "snapshot_id": None}), api)
    worker._token = lambda user_id, force=False: "tok"
    result = worker._push_playlist(1, 52)
    assert calls == []
    assert result["verified"] is False
    assert result["spotify_public"] is None
    assert result["error"] == SCOPE_ERROR
    assert "Reconnect" in result["error"]
    assert "Settings" in result["error"]


def test_a_late_private_read_is_not_a_failure():
    """The first reads still say public. A later read shows the update."""
    flags = [True, True, True, False]

    def api(user_id, method, path, body=None):
        if method == "GET":
            return {"id": "2r2xtc9oago3zC1GkeYRoq", "public": flags.pop(0), "snapshot_id": "snap", "collaborative": False}
        return {}

    class Conn(_Conn):
        def execute(self, sql, params=None):
            text = " ".join(sql.split())
            if "SELECT scopes" in text:
                return _Result([{"scopes": "playlist-modify-private playlist-modify-public"}])
            if "SELECT id, op, payload" in text:
                return _Result([{"id": 2, "op": "rename", "payload": {"public": False}}])
            return super().execute(sql, params)

    worker = _worker(Conn({"id": 52, "spotify_id": "2r2xtc9oago3zC1GkeYRoq", "snapshot_id": "snap"}), api)
    worker._reload_tracks = lambda user_id, playlist_id: None
    worker._token = lambda user_id, force=False: "tok"
    worker._sleep = lambda seconds: None
    result = worker._push_playlist(1, 52)
    assert result["verified"] is True
    assert result["spotify_public"] is False
    assert "error" not in result


def test_token_endpoint_scope_overrides_a_stored_grant():
    calls = []

    def api(*args, **kwargs):
        calls.append(args)
        return {"public": True, "snapshot_id": "snap", "id": "pl"}

    class Conn(_Conn):
        def __init__(self):
            super().__init__({"id": 52, "spotify_id": None, "snapshot_id": None})
            self.scopes = "playlist-modify-private playlist-modify-public"

        def execute(self, sql, params=None):
            text = " ".join(sql.split())
            if "SELECT scopes" in text:
                return _Result([{"scopes": self.scopes}])
            if "SELECT id, op, payload" in text:
                return _Result([{"id": 2, "op": "create", "payload": {"name": "Night", "public": False}}])
            return super().execute(sql, params)

    conn = Conn()

    def token(user_id, force=False):
        conn.scopes = granted_scopes({"scope": "playlist-modify-public"}, conn.scopes)
        return "tok"

    worker = _worker(conn, api)
    worker._token = token
    result = worker._push_playlist(1, 52)
    assert calls == []
    assert result["error"] == SCOPE_ERROR
    assert "playlist-modify-private" not in conn.scopes.split()
