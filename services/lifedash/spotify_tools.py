"""Spotify MCP tools. They forward to /api/v1 and never see a token."""

from __future__ import annotations

import re
from typing import Any
from urllib.parse import urlencode

TASTE = (
    "Spotify recommendations and audio-features endpoints are unavailable to new apps. "
    "Build from search, play history, top items, liked songs, and the taste profile."
)
WRITE = "Requires spotify:write. A token write is refused until Allow MCP updates is on."
PLAYBACK = "Requires spotify:playback. A token playback command is refused until Allow MCP updates is on."


def _obj(properties: dict[str, Any], required: list[str] | None = None) -> dict[str, Any]:
    schema: dict[str, Any] = {"type": "object", "properties": properties, "additionalProperties": False}
    if required:
        schema["required"] = required
    return schema


def _tool(name: str, description: str, properties: dict[str, Any] | None = None, required: list[str] | None = None) -> dict[str, Any]:
    return {"name": name, "description": description, "inputSchema": _obj(properties or {}, required)}


SPOTIFY_TOOLS: list[dict[str, Any]] = [
    _tool(
        "spotify_status",
        "Connected Spotify account, the scopes Spotify granted, missing_scopes, and the last sync. No tokens. "
        "A private playlist needs playlist-modify-private. When that scope is missing, open Settings, choose Spotify, and click Reconnect. "
        "Requires spotify:read.",
    ),
    _tool("list_spotify_playlists", "Synced playlists, including local drafts and how many edits are waiting to push. Requires spotify:read."),
    _tool(
        "get_spotify_playlist",
        "One playlist, its synced tracks, staged changes, and the preview after those changes. "
        "Pass playlist_id for the local id. An old local id still resolves after the row moved. "
        "Pass spotify_id to look the playlist up by its Spotify playlist id. Requires spotify:read.",
        {
            "playlist_id": {"description": "Local id, an old local id, or a Spotify playlist id."},
            "spotify_id": {"type": "string"},
        },
    ),
    _tool(
        "search_spotify",
        "Live Spotify search for tracks, artists, or albums. Spotify rejects a limit above 10, so this asks for 10. "
        + TASTE + " Requires spotify:read.",
        {
            "q": {"type": "string"},
            "type": {"type": "string", "description": "track, artist, album, or a comma-separated mix. Default track."},
        },
        ["q"],
    ),
    _tool(
        "get_spotify_track",
        "One track by Spotify id, spotify:track URI, or local stored id. Requires spotify:read.",
        {"track_id": {"type": "string"}},
        ["track_id"],
    ),
    _tool(
        "get_stored_spotify_track",
        "A stored track by local id, Spotify id, or spotify:track URI. Requires spotify:read.",
        {"track_id": {"type": "string"}},
        ["track_id"],
    ),
    _tool(
        "list_play_history",
        "Plays stored from polling recently-played. " + TASTE + " Requires spotify:read.",
        {"from": {"type": "string"}, "to": {"type": "string"}, "limit": {"type": "integer"}},
    ),
    _tool(
        "list_saved_tracks",
        "Liked songs stored on the server. " + TASTE + " Requires spotify:read.",
        {"limit": {"type": "integer"}},
    ),
    _tool(
        "list_top_items",
        "Top artists or tracks by time range, refreshed daily. " + TASTE + " Requires spotify:read.",
        {
            "kind": {"type": "string", "description": "artist or track"},
            "time_range": {"type": "string", "description": "short_term, medium_term, or long_term"},
        },
    ),
    _tool("get_now_playing", "What is playing now, from Spotify. Requires spotify:read."),
    _tool("list_spotify_devices", "Spotify Connect devices: id, name, type, and which one is active. Requires spotify:read."),
    _tool("list_devices", "Spotify Connect devices: id, name, type, and which one is active. Requires spotify:read."),
    _tool(
        "list_playlist_changes",
        "Staged edits that have not been pushed, or that failed. Requires spotify:read.",
        {"playlist_id": {"type": "integer"}},
        ["playlist_id"],
    ),
    _tool(
        "get_taste_profile",
        "The taste profile document, including dislikes (tracks, artists, and titles to keep off playlists). "
        "do_not_use lists tracks marked thumbs down on the playlist page, and those URIs are also included in dislikes.tracks. "
        "Leave do_not_use tracks off future playlists. Editing the profile does not remove do_not_use. A thumbs up on the playlist page does. "
        + TASTE + " Requires spotify:read.",
    ),
    _tool(
        "list_track_ratings",
        "Ratings from the playlist page: track URI, playlist id, up or down, timestamp, and source. "
        "source is user. A down rating means not for playlists and includes has_replacement when a later add or replace was staged. "
        "since limits the list to ratings at or after that timestamp. Requires spotify:read.",
        {
            "playlist_id": {"type": "integer"},
            "rating": {"type": "string", "description": "up or down"},
            "since": {"type": "string", "description": "YYYY-MM-DD or a timestamp. Inclusive."},
            "limit": {"type": "integer", "description": "1 to 500. Default 100."},
        },
    ),
    _tool(
        "get_disliked_tracks",
        "Tracks marked thumbs down on the playlist page. This is the do-not-use list for future playlists. "
        "Spotify has no public dislike endpoint, so the list stays on the dashboard. Requires spotify:read.",
        {"limit": {"type": "integer", "description": "1 to 2000. Default 2000."}},
    ),
    _tool("list_spotify_prompts", "Playlist prompt library. A prompt from the Mixtape Builder is here as soon as it is written. "
        "target_playlist_id is null until its playlist is created. Requires spotify:read."),
    _tool(
        "get_spotify_prompt",
        "One playlist prompt. Requires spotify:read.",
        {"prompt_id": {"type": "integer"}},
        ["prompt_id"],
    ),
    _tool(
        "create_spotify_playlist",
        "Stage a new playlist locally. It is private unless public is true. Push it to create it on Spotify. "
        "Pass dedupe_key to update that playlist on a retry instead of creating another. "
        "source is stored and returned on list and get. "
        "Set ai true, or send prompt text, to make an AI playlist. A regular create is not an AI playlist. " + WRITE,
        {
            "name": {"type": "string"},
            "description": {"type": "string"},
            "public": {"type": "boolean", "description": "Defaults to false. Pass true only to publish the playlist."},
            "ai": {"type": "boolean"},
            "prompt": {"type": "string"},
            "refresh_schedule": {"type": "string"},
            "source_prompt_id": {"type": "integer"},
            "source": {"type": "string"},
            "dedupe_key": {"type": "string"},
            "save_prompt": {"type": "boolean", "description": "Defaults to true. False skips the automatic prompt."},
            "skip_prompt": {"type": "boolean", "description": "True skips the automatic prompt."},
        },
        ["name"],
    ),
    _tool(
        "update_spotify_playlist",
        "Stage a name, description, public flag, source, or dedupe_key. Refuses a playlist you do not own. "
        "A private playlist is sent with collaborative false. " + WRITE,
        {
            "playlist_id": {"type": "integer"},
            "name": {"type": "string"},
            "description": {"type": "string"},
            "public": {"type": "boolean"},
            "source": {"type": "string"},
            "dedupe_key": {"type": "string"},
        },
        ["playlist_id"],
    ),
    _tool(
        "set_spotify_playlist_privacy",
        "Set one owned playlist public or private, push that change, and read it back from Spotify. "
        "The result includes spotify_public. Private sends collaborative false and needs playlist-modify-private. "
        "If Spotify leaves the flag unchanged, this is an error, not a success. "
        "Followed and subscribed playlists are refused. " + WRITE,
        {
            "playlist_id": {"type": "integer"},
            "public": {"type": "boolean"},
        },
        ["playlist_id", "public"],
    ),
    _tool(
        "add_playlist_tracks",
        "Stage spotify:track URIs onto a playlist you own. " + WRITE,
        {
            "playlist_id": {"type": "integer"},
            "uris": {"type": "array", "items": {"type": "string"}},
            "position": {"type": "integer"},
        },
        ["playlist_id", "uris"],
    ),
    _tool(
        "remove_playlist_tracks",
        "Stage removal of spotify:track URIs from a playlist you own. " + WRITE,
        {
            "playlist_id": {"type": "integer"},
            "uris": {"type": "array", "items": {"type": "string"}},
        },
        ["playlist_id", "uris"],
    ),
    _tool(
        "reorder_playlist_tracks",
        "Stage a reorder against the current preview of a playlist you own. It fails on push if Spotify's track list changed. " + WRITE,
        {
            "playlist_id": {"type": "integer"},
            "range_start": {"type": "integer"},
            "insert_before": {"type": "integer"},
            "length": {"type": "integer"},
        },
        ["playlist_id", "range_start", "insert_before"],
    ),
    _tool(
        "replace_playlist_tracks",
        "Stage a full replacement of tracks on a playlist you own. " + WRITE,
        {
            "playlist_id": {"type": "integer"},
            "uris": {"type": "array", "items": {"type": "string"}},
        },
        ["playlist_id", "uris"],
    ),
    _tool(
        "discard_playlist_changes",
        "Drop staged edits for one playlist, or all of them when playlist_id is omitted. " + WRITE,
        {"playlist_id": {"type": "integer"}},
    ),
    _tool(
        "push_playlist_changes",
        "Push staged edits for one playlist you own, or every owned playlist when playlist_id is omitted. "
        "Shared and followed playlists stay read-only and are not pushed. "
        "A privacy write is read back. When the push runs now, the result includes spotify_public. A mismatch is an error. " + WRITE,
        {"playlist_id": {"type": "integer"}},
    ),
    _tool(
        "sync_spotify",
        "Pull from Spotify for one playlist, or the whole library when playlist_id is omitted. " + WRITE,
        {"playlist_id": {"type": "integer"}},
    ),
    _tool(
        "add_spotify_prompt",
        "Add a prompt for an AI playlist created here. target_playlist_id is refused for any other playlist. "
        "arc is opener, build, peak, breather, and closer energies from 1 to 10. theme is the tone. "
        "season_tags and allow_seasons name seasons such as christmas. " + WRITE,
        {
            "name": {"type": "string"},
            "prompt": {"type": "string"},
            "target_playlist_id": {"type": "integer"},
            "refresh_schedule": {"type": "string"},
            "notes": {"type": "string"},
            "active": {"type": "boolean"},
            "theme": {"type": "string"},
            "arc": {"type": "object"},
            "season_tags": {"type": "array", "items": {"type": "string"}},
            "allow_seasons": {"type": "array", "items": {"type": "string"}},
        },
        ["name", "prompt"],
    ),
    _tool(
        "update_spotify_prompt",
        "Update a prompt. target_playlist_id must be an AI playlist created here. "
        "arc, theme, season_tags, and allow_seasons are stored with the prompt. " + WRITE,
        {
            "prompt_id": {"type": "integer"},
            "name": {"type": "string"},
            "prompt": {"type": "string"},
            "target_playlist_id": {"type": "integer"},
            "refresh_schedule": {"type": "string"},
            "notes": {"type": "string"},
            "active": {"type": "boolean"},
            "theme": {"type": "string"},
            "arc": {"type": "object"},
            "season_tags": {"type": "array", "items": {"type": "string"}},
            "allow_seasons": {"type": "array", "items": {"type": "string"}},
        },
        ["prompt_id"],
    ),
    _tool(
        "set_track_metadata",
        "Store BPM, key, Camelot code, energy 1-10, mood tags, and season tags for tracks. "
        "source is manual or estimated. Spotify audio-features is unavailable, so label estimates. " + WRITE,
        {"tracks": {"type": "array", "items": {"type": "object"}}},
        ["tracks"],
    ),
    _tool(
        "get_track_metadata",
        "Read stored BPM, key, energy, mood, and season tags for spotify:track URIs. Requires spotify:read.",
        {"uris": {"type": "array", "items": {"type": "string"}}},
        ["uris"],
    ),
    _tool(
        "list_active_seasons",
        "Seasons whose window contains today. Christmas and holiday default to Thanksgiving through January 6. Requires spotify:read.",
    ),
    _tool(
        "plan_mixtape",
        "Order candidate track URIs along a prompt arc using stored energy, BPM, and Camelot codes. "
        "When energy is missing, stored notes, then genre or year, then the given order are used, and order_signal names which. "
        "Tracks, artists, and titles on the taste-profile dislike list are left out and returned in blocked. "
        "Pass tracks with name and artists when those URIs are not stored yet, so a title such as Christmas Shoes can match. "
        "Read-only: it does not stage or push. Missing metadata and rough transitions are flagged. Requires spotify:read.",
        {
            "uris": {"type": "array", "items": {"type": "string"}},
            "prompt_id": {"type": "integer"},
            "arc": {"type": "object"},
            "tracks": {"type": "array", "items": {"type": "object"}},
        },
        ["uris"],
    ),
    _tool(
        "remove_spotify_prompt",
        "Delete a prompt. " + WRITE,
        {"prompt_id": {"type": "integer"}},
        ["prompt_id"],
    ),
    _tool(
        "mark_prompt_run",
        "Record that a prompt was run. This does not call a model. " + WRITE,
        {"prompt_id": {"type": "integer"}},
        ["prompt_id"],
    ),
    _tool(
        "update_taste_profile",
        "Replace the taste profile. dislikes lists tracks, artists, and titles to keep off playlists, "
        "for example the title Christmas Shoes. Pass replace true to drop the previous blocklist; "
        "otherwise dislikes are added. A profile object that omits dislikes keeps the current blocklist. "
        + TASTE + " " + WRITE,
        {
            "profile": {"type": "object"},
            "dislikes": {"type": "object"},
            "replace": {"type": "boolean"},
        },
    ),
    _tool(
        "set_taste_dislikes",
        "Add tracks, artists, or titles the playlist builder must skip. "
        "titles match a song name such as Christmas Shoes. tracks are spotify:track URIs or ids. "
        "artists match the artist name. Pass replace true to drop the previous blocklist. "
        "plan_mixtape leaves matches out. " + WRITE,
        {
            "tracks": {"type": "array", "items": {"type": "string"}},
            "artists": {"type": "array", "items": {"type": "string"}},
            "titles": {"type": "array", "items": {"type": "string"}},
            "replace": {"type": "boolean"},
        },
    ),
    _tool(
        "get_queue",
        "The current track and the upcoming queue. Requires spotify:read.",
    ),
    _tool(
        "play",
        "Start playback of a context URI, track URIs, or a synced playlist id. "
        "Omit those to resume on the active device. device_id chooses a Connect device. "
        "code no_device means none is active: ask which one, then pass its id from list_spotify_devices. " + PLAYBACK,
        {
            "context_uri": {"type": "string"},
            "uris": {"type": "array", "items": {"type": "string"}},
            "playlist_id": {"type": "integer"},
            "device_id": {"type": "string"},
            "offset": {"type": "integer"},
        },
    ),
    _tool(
        "resume",
        "Resume playback on the active device, or on device_id. Same as play with no tracks. " + PLAYBACK,
        {"device_id": {"type": "string"}},
    ),
    _tool("pause", "Pause playback. " + PLAYBACK, {"device_id": {"type": "string"}}),
    _tool("next", "Skip to the next track. " + PLAYBACK, {"device_id": {"type": "string"}}),
    _tool("previous", "Return to the previous track. " + PLAYBACK, {"device_id": {"type": "string"}}),
    _tool(
        "seek",
        "Seek to position_ms. " + PLAYBACK,
        {"position_ms": {"type": "integer"}, "device_id": {"type": "string"}},
        ["position_ms"],
    ),
    _tool(
        "set_volume",
        "Set volume_percent from 0 to 100. " + PLAYBACK,
        {"volume_percent": {"type": "integer"}, "device_id": {"type": "string"}},
        ["volume_percent"],
    ),
    _tool(
        "set_shuffle",
        "Turn shuffle on or off. " + PLAYBACK,
        {"state": {"type": "boolean"}, "device_id": {"type": "string"}},
        ["state"],
    ),
    _tool(
        "set_repeat",
        "Set repeat to off, track, or context. " + PLAYBACK,
        {"state": {"type": "string"}, "device_id": {"type": "string"}},
        ["state"],
    ),
    _tool(
        "add_to_queue",
        "Queue a spotify:track URI. " + PLAYBACK,
        {"uri": {"type": "string"}, "device_id": {"type": "string"}},
        ["uri"],
    ),
    _tool(
        "transfer_playback",
        "Move playback to a Spotify Connect device. Omit play to keep the current playback state. " + PLAYBACK,
        {"device_id": {"type": "string"}, "play": {"type": "boolean"}},
        ["device_id"],
    ),
    _tool(
        "save_tracks",
        "Save tracks to Liked Songs. At most 50. Reconnect Spotify if the grant has no user-library-modify. " + WRITE,
        {"uris": {"type": "array", "items": {"type": "string"}}},
        ["uris"],
    ),
    _tool(
        "remove_saved_tracks",
        "Remove tracks from Liked Songs. At most 50. " + WRITE,
        {"uris": {"type": "array", "items": {"type": "string"}}},
        ["uris"],
    ),
    _tool(
        "delete_spotify_playlist",
        "Unfollow and delete an owned playlist. A draft that is not on Spotify yet is removed now. "
        "A playlist on Spotify is staged until push. Refused when you do not own it. " + WRITE,
        {"playlist_id": {"type": "integer"}},
        ["playlist_id"],
    ),
    _tool(
        "set_player_enabled",
        "Show or hide the floating player. " + WRITE,
        {"enabled": {"type": "boolean"}},
        ["enabled"],
    ),
    _tool("list_mixtape_drafts", "Saved mixtape builder drafts, newest first. Requires spotify:read."),
    _tool(
        "get_mixtape_draft",
        "One saved mixtape draft and its planned order. Requires spotify:read.",
        {"draft_id": {"type": "integer"}},
        ["draft_id"],
    ),
    _tool(
        "save_mixtape_draft",
        "Save a mixtape builder draft. uris are the planned order. Requires spotify:write.",
        {
            "id": {"type": "integer"},
            "prompt_id": {"type": "integer"},
            "name": {"type": "string"},
            "theme": {"type": "string"},
            "uris": {"type": "array", "items": {"type": "string"}},
            "plan": {"type": "object"},
            "order_signal": {"type": "string"},
        },
    ),
    _tool(
        "clear_failed_playlist_changes",
        "Clear failed staged playlist edits. Pending edits stay. playlist_id may be a local id or a Spotify playlist id. Omit it to clear every failed edit. Requires spotify:write.",
        {"playlist_id": {"description": "Local id, an old local id, or a Spotify playlist id."}},
    ),
]

_NAMES = {tool["name"] for tool in SPOTIFY_TOOLS}


def resolve_spotify(name: str, args: dict[str, Any]) -> tuple[str, str, dict[str, Any] | None] | None:
    if name not in _NAMES:
        return None
    if name == "spotify_status":
        _empty(name, args)
        return "GET", "/api/v1/spotify/status", None
    if name == "list_spotify_playlists":
        _empty(name, args)
        return "GET", "/api/v1/spotify/playlists", None
    if name == "get_spotify_playlist":
        _unknown(name, args, {"playlist_id", "spotify_id"})
        spotify_id = args.get("spotify_id")
        has_local = args.get("playlist_id") not in (None, "")
        if spotify_id not in (None, "") and has_local:
            raise ValueError("Pass playlist_id or spotify_id, not both.")
        if isinstance(spotify_id, str) and spotify_id.strip() != "":
            if re.fullmatch(r"[A-Za-z0-9]{1,64}", spotify_id) is None:
                raise ValueError("spotify_id must be a Spotify playlist id.")
            return "GET", "/api/v1/spotify/playlists/by-spotify/" + spotify_id, None
        return "GET", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}", None
    if name == "search_spotify":
        _unknown(name, args, {"q", "type"})
        q = args.get("q")
        if not isinstance(q, str) or not q.strip():
            raise ValueError("q is required.")
        query = {"q": q.strip()}
        if args.get("type"):
            query["type"] = str(args["type"])
        return "GET", "/api/v1/spotify/search?" + urlencode(query), None
    if name == "get_spotify_track":
        _unknown(name, args, {"track_id"})
        track_id = args.get("track_id")
        if isinstance(track_id, int) and not isinstance(track_id, bool) and track_id > 0:
            track_id = str(track_id)
        if not isinstance(track_id, str):
            raise ValueError("track_id must be a Spotify id or a local track id.")
        raw = track_id.strip()
        if raw.startswith("spotify:track:"):
            raw = raw[len("spotify:track:"):]
        if re.fullmatch(r"[A-Za-z0-9]+", raw) is None:
            raise ValueError("track_id must be a Spotify id or a local track id.")
        return "GET", "/api/v1/spotify/tracks/" + raw, None
    if name == "get_stored_spotify_track":
        _unknown(name, args, {"track_id"})
        track_id = args.get("track_id")
        if isinstance(track_id, int) and not isinstance(track_id, bool) and track_id > 0:
            track_id = str(track_id)
        if not isinstance(track_id, str):
            raise ValueError("track_id must be a Spotify id or a local track id.")
        raw = track_id.strip()
        if raw.startswith("spotify:track:"):
            raw = raw[len("spotify:track:"):]
        if re.fullmatch(r"[A-Za-z0-9]+", raw) is None:
            raise ValueError("track_id must be a Spotify id or a local track id.")
        return "GET", "/api/v1/spotify/tracks/local/" + raw, None
    if name == "list_play_history":
        _unknown(name, args, {"from", "to", "limit"})
        return "GET", "/api/v1/spotify/history" + _query(args, ("from", "to", "limit")), None
    if name == "list_saved_tracks":
        _unknown(name, args, {"limit"})
        return "GET", "/api/v1/spotify/saved" + _query(args, ("limit",)), None
    if name == "list_top_items":
        _unknown(name, args, {"kind", "time_range"})
        return "GET", "/api/v1/spotify/top" + _query(args, ("kind", "time_range")), None
    if name == "get_now_playing":
        _empty(name, args)
        return "GET", "/api/v1/spotify/player", None
    if name == "get_queue":
        _empty(name, args)
        return "GET", "/api/v1/spotify/queue", None
    if name == "list_spotify_devices":
        _empty(name, args)
        return "GET", "/api/v1/spotify/devices", None
    if name == "list_playlist_changes":
        return "GET", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}/changes", None
    if name == "get_taste_profile":
        _empty(name, args)
        return "GET", "/api/v1/spotify/taste", None
    if name == "list_track_ratings":
        _unknown(name, args, {"playlist_id", "rating", "since", "limit"})
        query: dict[str, Any] = {}
        if "playlist_id" in args and args["playlist_id"] is not None:
            query["playlist_id"] = _id(args, "playlist_id")
        if "rating" in args and args["rating"] is not None:
            if args["rating"] not in {"up", "down"}:
                raise ValueError("rating must be up or down.")
            query["rating"] = args["rating"]
        if args.get("since") not in (None, ""):
            since = args["since"]
            if not isinstance(since, str) or len(since) < 10:
                raise ValueError("since must be a timestamp.")
            query["since"] = since
        limit = _limit(args, 500)
        if limit is not None:
            query["limit"] = limit
        return "GET", "/api/v1/spotify/ratings" + (("?" + urlencode(query)) if query else ""), None
    if name == "get_disliked_tracks":
        _unknown(name, args, {"limit"})
        limit = _limit(args, 2000)
        query = {"limit": limit} if limit is not None else {}
        return "GET", "/api/v1/spotify/dislikes" + (("?" + urlencode(query)) if query else ""), None
    if name == "list_spotify_prompts":
        _empty(name, args)
        return "GET", "/api/v1/spotify/prompts", None
    if name == "get_spotify_prompt":
        return "GET", f"/api/v1/spotify/prompts/{_id(args, 'prompt_id')}", None
    if name == "create_spotify_playlist":
        fields = ("name", "description", "public", "ai", "prompt", "refresh_schedule", "source_prompt_id", "source", "dedupe_key", "save_prompt", "skip_prompt")
        _unknown(name, args, set(fields))
        return "POST", "/api/v1/spotify/playlists", _pick(args, fields)
    if name == "update_spotify_playlist":
        fields = ("name", "description", "public", "source", "dedupe_key")
        _unknown(name, args, {"playlist_id", *fields})
        playlist_id = _playlist_ref(args, "playlist_id")
        return "POST", f"/api/v1/spotify/playlists/{playlist_id}/update", _pick(args, fields)
    if name == "set_spotify_playlist_privacy":
        _unknown(name, args, {"playlist_id", "public"})
        if not isinstance(args.get("public"), bool):
            raise ValueError("public must be true or false.")
        return "POST", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}/privacy", {"public": args["public"]}
    if name == "add_playlist_tracks":
        _unknown(name, args, {"playlist_id", "uris", "position"})
        return "POST", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}/tracks", _uris(args)
    if name == "remove_playlist_tracks":
        _unknown(name, args, {"playlist_id", "uris"})
        return "POST", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}/tracks/remove", {"uris": _uri_list(args)}
    if name == "reorder_playlist_tracks":
        _unknown(name, args, {"playlist_id", "range_start", "insert_before", "length"})
        body = {"range_start": _nonneg(args, "range_start"), "insert_before": _nonneg(args, "insert_before")}
        if "length" in args:
            body["length"] = _nonneg(args, "length")
        return "POST", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}/tracks/reorder", body
    if name == "replace_playlist_tracks":
        _unknown(name, args, {"playlist_id", "uris"})
        return "POST", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}/tracks/replace", {"uris": _uri_list(args)}
    if name == "discard_playlist_changes":
        _unknown(name, args, {"playlist_id"})
        if "playlist_id" in args and args["playlist_id"] is not None:
            return "POST", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}/discard", {}
        return "POST", "/api/v1/spotify/discard", {}
    if name == "push_playlist_changes":
        _unknown(name, args, {"playlist_id"})
        return "POST", "/api/v1/spotify/push", _optional_playlist(args)
    if name == "sync_spotify":
        _unknown(name, args, {"playlist_id"})
        return "POST", "/api/v1/spotify/sync", _optional_playlist(args)
    if name == "add_spotify_prompt":
        fields = ("name", "prompt", "target_playlist_id", "refresh_schedule", "notes", "active", "theme", "arc", "season_tags", "allow_seasons")
        _unknown(name, args, set(fields))
        return "POST", "/api/v1/spotify/prompts", _pick(args, fields)
    if name == "update_spotify_prompt":
        fields = ("name", "prompt", "target_playlist_id", "refresh_schedule", "notes", "active", "theme", "arc", "season_tags", "allow_seasons")
        _unknown(name, args, {"prompt_id", *fields})
        prompt_id = _id(args, "prompt_id")
        return "POST", f"/api/v1/spotify/prompts/{prompt_id}/update", _pick(args, fields)
    if name == "set_track_metadata":
        _unknown(name, args, {"tracks"})
        tracks = args.get("tracks")
        if not isinstance(tracks, list) or not tracks:
            raise ValueError("tracks must be a list.")
        return "POST", "/api/v1/spotify/tracks/meta", {"tracks": tracks}
    if name == "get_track_metadata":
        _unknown(name, args, {"uris"})
        uris = _uri_list(args)
        return "GET", "/api/v1/spotify/tracks/meta?" + urlencode({"uris": ",".join(uris)}), None
    if name == "list_active_seasons":
        _empty(name, args)
        return "GET", "/api/v1/spotify/seasons/active", None
    if name == "plan_mixtape":
        _unknown(name, args, {"uris", "prompt_id", "arc", "tracks"})
        body: dict[str, Any] = {"uris": _uri_list(args)}
        if args.get("prompt_id") is not None:
            body["prompt_id"] = _id(args, "prompt_id")
        if isinstance(args.get("arc"), dict):
            body["arc"] = args["arc"]
        if isinstance(args.get("tracks"), list):
            body["tracks"] = args["tracks"]
        return "POST", "/api/v1/spotify/mixtape/plan", body
    if name == "remove_spotify_prompt":
        return "POST", f"/api/v1/spotify/prompts/{_id(args, 'prompt_id')}/remove", {}
    if name == "mark_prompt_run":
        return "POST", f"/api/v1/spotify/prompts/{_id(args, 'prompt_id')}/run", {}
    if name == "update_taste_profile":
        _unknown(name, args, {"profile", "dislikes", "replace"})
        body: dict[str, Any] = {}
        if "profile" in args:
            profile = args.get("profile")
            if not isinstance(profile, (dict, str)):
                raise ValueError("profile must be an object or text.")
            body["profile"] = profile
        if "dislikes" in args:
            dislikes = args.get("dislikes")
            if not isinstance(dislikes, (dict, list)):
                raise ValueError("dislikes must list tracks, artists, or titles.")
            body["dislikes"] = dislikes
        if "replace" in args:
            if not isinstance(args.get("replace"), bool):
                raise ValueError("replace must be true or false.")
            body["replace"] = args["replace"]
        if "profile" not in body and "dislikes" not in body:
            raise ValueError("profile or dislikes is required.")
        return "POST", "/api/v1/spotify/taste", body
    if name == "set_taste_dislikes":
        _unknown(name, args, {"tracks", "artists", "titles", "replace"})
        body = {}
        for key in ("tracks", "artists", "titles"):
            if key not in args:
                continue
            if not isinstance(args[key], list):
                raise ValueError(f"{key} must be a list.")
            body[key] = args[key]
        if "replace" in args:
            if not isinstance(args.get("replace"), bool):
                raise ValueError("replace must be true or false.")
            body["replace"] = args["replace"]
        if not body:
            raise ValueError("Send tracks, artists, titles, or replace.")
        return "POST", "/api/v1/spotify/taste/dislikes", body
    if name == "play":
        _unknown(name, args, {"context_uri", "uris", "playlist_id", "device_id", "offset"})
        return "POST", "/api/v1/spotify/playback/play", _pick(args, ("context_uri", "uris", "playlist_id", "device_id", "offset"))
    if name in {"pause", "next", "previous"}:
        _unknown(name, args, {"device_id"})
        return "POST", f"/api/v1/spotify/playback/{name}", _pick(args, ("device_id",))
    if name == "seek":
        _unknown(name, args, {"position_ms", "device_id"})
        body = {"position_ms": _nonneg(args, "position_ms")}
        body.update(_pick(args, ("device_id",)))
        return "POST", "/api/v1/spotify/playback/seek", body
    if name == "set_volume":
        _unknown(name, args, {"volume_percent", "device_id"})
        body = {"volume_percent": _nonneg(args, "volume_percent")}
        body.update(_pick(args, ("device_id",)))
        return "POST", "/api/v1/spotify/playback/volume", body
    if name == "set_shuffle":
        _unknown(name, args, {"state", "device_id"})
        if not isinstance(args.get("state"), bool):
            raise ValueError("state must be true or false.")
        return "POST", "/api/v1/spotify/playback/shuffle", _pick(args, ("state", "device_id"))
    if name == "set_repeat":
        _unknown(name, args, {"state", "device_id"})
        if args.get("state") not in {"off", "track", "context"}:
            raise ValueError("state must be off, track, or context.")
        return "POST", "/api/v1/spotify/playback/repeat", _pick(args, ("state", "device_id"))
    if name == "add_to_queue":
        _unknown(name, args, {"uri", "device_id"})
        uri = args.get("uri")
        if not isinstance(uri, str) or re.fullmatch(r"spotify:track:[A-Za-z0-9]+", uri) is None:
            raise ValueError("uri must be a spotify:track URI.")
        return "POST", "/api/v1/spotify/playback/queue", _pick(args, ("uri", "device_id"))
    if name == "transfer_playback":
        _unknown(name, args, {"device_id", "play"})
        device = args.get("device_id")
        if not isinstance(device, str) or not device:
            raise ValueError("device_id is required.")
        return "POST", "/api/v1/spotify/playback/transfer", _pick(args, ("device_id", "play"))
    if name in {"save_tracks", "remove_saved_tracks"}:
        _unknown(name, args, {"uris"})
        path = "/api/v1/spotify/saved" if name == "save_tracks" else "/api/v1/spotify/saved/remove"
        return "POST", path, {"uris": _uri_list(args)}
    if name == "delete_spotify_playlist":
        return "POST", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}/delete", {}
    if name == "set_player_enabled":
        _unknown(name, args, {"enabled"})
        if not isinstance(args.get("enabled"), bool):
            raise ValueError("enabled must be true or false.")
        return "POST", "/api/v1/spotify/player", {"enabled": args["enabled"]}
    if name == "list_mixtape_drafts":
        _empty(name, args)
        return "GET", "/api/v1/spotify/mixtape/drafts", None
    if name == "get_mixtape_draft":
        return "GET", f"/api/v1/spotify/mixtape/drafts/{_id(args, 'draft_id')}", None
    if name == "save_mixtape_draft":
        fields = ("id", "prompt_id", "name", "theme", "uris", "plan", "order_signal")
        _unknown(name, args, set(fields))
        return "POST", "/api/v1/spotify/mixtape/drafts", _pick(args, fields)
    if name == "clear_failed_playlist_changes":
        _unknown(name, args, {"playlist_id"})
        if "playlist_id" in args and args["playlist_id"] is not None:
            return "POST", f"/api/v1/spotify/playlists/{_playlist_ref(args, 'playlist_id')}/clear-failed", {}
        return "POST", "/api/v1/spotify/clear-failed", {}
    return None


def _empty(name: str, args: dict[str, Any]) -> None:
    if args:
        raise ValueError(f"{name} takes no arguments.")


def _unknown(name: str, args: dict[str, Any], allowed: set[str]) -> None:
    extra = set(args) - allowed
    if extra:
        raise ValueError(f"{name} does not accept {', '.join(sorted(extra))}.")


def _id(args: dict[str, Any], key: str) -> int:
    value = args.get(key)
    if isinstance(value, bool) or not isinstance(value, int) or value < 1:
        raise ValueError(f"{key} must be an id.")
    return value


def _playlist_ref(args: dict[str, Any], key: str) -> str:
    value = args.get(key)
    if isinstance(value, bool):
        raise ValueError(f"{key} must be a playlist id.")
    if isinstance(value, int) and value > 0:
        return str(value)
    if isinstance(value, str) and re.fullmatch(r"[A-Za-z0-9]{1,64}", value.strip()):
        return value.strip()
    raise ValueError(f"{key} must be a local id or a Spotify playlist id.")


def _limit(args: dict[str, Any], cap: int) -> int | None:
    if "limit" not in args or args.get("limit") is None:
        return None
    value = args["limit"]
    if isinstance(value, bool) or not isinstance(value, int) or value < 1 or value > cap:
        raise ValueError(f"limit must be from 1 to {cap}.")
    return value


def _nonneg(args: dict[str, Any], key: str) -> int:
    value = args.get(key)
    if isinstance(value, bool) or not isinstance(value, int) or value < 0:
        raise ValueError(f"{key} must be zero or greater.")
    return value


def _uri_list(args: dict[str, Any]) -> list[str]:
    uris = args.get("uris")
    if not isinstance(uris, list) or not uris:
        raise ValueError("uris must be a list of spotify:track URIs.")
    for uri in uris:
        if not isinstance(uri, str) or re.fullmatch(r"spotify:track:[A-Za-z0-9]+", uri) is None:
            raise ValueError("Each track must be a spotify:track URI.")
    return uris


def _uris(args: dict[str, Any]) -> dict[str, Any]:
    body: dict[str, Any] = {"uris": _uri_list(args)}
    if "position" in args and args["position"] is not None:
        body["position"] = _nonneg(args, "position")
    return body


def _optional_playlist(args: dict[str, Any]) -> dict[str, Any]:
    if "playlist_id" in args and args["playlist_id"] is not None:
        return {"playlist_id": _playlist_ref(args, "playlist_id")}
    return {}


def _pick(args: dict[str, Any], keys: tuple[str, ...]) -> dict[str, Any]:
    return {key: args[key] for key in keys if key in args and args[key] is not None}


def _query(args: dict[str, Any], keys: tuple[str, ...]) -> str:
    query = {key: args[key] for key in keys if args.get(key) not in (None, "")}
    return ("?" + urlencode(query)) if query else ""
