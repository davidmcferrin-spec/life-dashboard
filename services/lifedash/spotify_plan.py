"""Pure Spotify sync decisions. The worker and the tests share this module."""

from __future__ import annotations

from datetime import datetime, timezone

BATCH = 100
REORDER_CONFLICT = (
    "Spotify changed this playlist and the reorder no longer matches. "
    "Discard it or reorder again."
)
NOT_CREATED = "Playlist has not been created on Spotify yet."
READ_ONLY = "This playlist is read-only. Only playlists you own can be edited or pushed."
PRIVATE_SCOPE = "playlist-modify-private"
SCOPE_ERROR = (
    "Reconnect Spotify to grant playlist-modify-private. "
    "Open Settings, choose Spotify, and click Reconnect."
)
STILL_PUBLIC = "Spotify accepted the update but still reports this playlist as public."
# Three reads. The waits between them add up to about five seconds.
READ_BACK_DELAYS = (0, 2, 3)
ITEM_FORBIDDEN = "Spotify does not return tracks for a playlist you do not own."
ITEM_UNREADABLE = "Spotify reported tracks, but none of them could be read."
ITEM_FAILED = "Spotify did not return this playlist's tracks."


def partition_playlists(
    local: dict[str, str],
    remote: list[dict],
    counts: dict[str, int] | None = None,
) -> dict[str, list[str]]:
    """local maps spotify id to snapshot id. Drafts (no spotify id) are not included.

    counts maps the same id to the number of tracks stored locally. A push writes
    the new snapshot before those tracks exist, so a matching snapshot with a
    different count still needs a pull.
    """
    seen: set[str] = set()
    refresh: list[str] = []
    for item in remote:
        sid = str(item.get("id") or "")
        if not sid or sid in seen:
            continue
        seen.add(sid)
        count = None if counts is None else counts.get(sid)
        if sid not in local or playlist_needs_pull(local.get(sid, ""), item, count):
            refresh.append(sid)
    removed = [sid for sid in local if sid not in seen]
    return {"refresh": refresh, "removed": removed}


def needs_refresh(expires_at: object, now: int, skew: int = 60) -> bool:
    if expires_at is None:
        return True
    if isinstance(expires_at, datetime):
        moment = expires_at if expires_at.tzinfo else expires_at.replace(tzinfo=timezone.utc)
        return int(moment.timestamp()) <= now + skew
    if isinstance(expires_at, (int, float)):
        return int(expires_at) <= now + skew
    text = str(expires_at).strip()
    if text == "":
        return True
    text = text.replace("T", " ")
    if text.endswith("Z"):
        text = text[:-1]
    if "+" in text[10:]:
        text = text.split("+", 1)[0]
    try:
        moment = datetime.strptime(text[:19], "%Y-%m-%d %H:%M:%S").replace(tzinfo=timezone.utc)
    except ValueError:
        return True
    return int(moment.timestamp()) <= now + skew


def backoff_seconds(status: int, retry_after: int | None, attempt: int) -> int | None:
    if attempt >= 4:
        return None
    if status == 429:
        if retry_after is not None and retry_after >= 0:
            return min(int(retry_after), 60)
        return min(2**attempt, 30)
    if 500 <= status <= 599:
        return min(2**attempt, 30)
    return None


def new_plays(existing: set[tuple[str, str]], incoming: list[tuple[str, str]]) -> list[tuple[str, str]]:
    seen = set(existing)
    out: list[tuple[str, str]] = []
    for pair in incoming:
        if pair in seen:
            continue
        seen.add(pair)
        out.append(pair)
    return out


def plan_push(spotify_id: str | None, remote_uris: list[str], ops: list[dict]) -> list[dict]:
    """Turn pending ops into Spotify requests, skips, or failures.

    A create with no spotify id stops the plan so the caller can store the new
    id and plan the rest. Reorder fails when the URI list it was staged against
    is no longer the list we would send.
    """
    actions: list[dict] = []
    if not spotify_id:
        for op in ops:
            if op.get("op") == "create":
                payload = op.get("payload") or {}
                actions.append(
                    {
                        "change_id": op.get("id"),
                        "kind": "request",
                        "method": "POST",
                        "path": "/me/playlists",
                        "body": create_body(payload),
                    }
                )
                return actions
            actions.append({"change_id": op.get("id"), "kind": "fail", "error": NOT_CREATED})
        return actions

    present = list(remote_uris)
    for op in ops:
        kind = str(op.get("op") or "")
        payload = op.get("payload") or {}
        change_id = op.get("id")
        if kind == "create":
            actions.append({"change_id": change_id, "kind": "skip"})
            continue
        if kind == "add":
            wanted = [uri for uri in _uris(payload) if uri not in present]
            if not wanted:
                actions.append({"change_id": change_id, "kind": "skip"})
                continue
            position = payload.get("position")
            for offset in range(0, len(wanted), BATCH):
                chunk = wanted[offset : offset + BATCH]
                body: dict = {"uris": chunk}
                if position is not None and offset == 0:
                    body["position"] = int(position)
                actions.append(_request(change_id, "POST", f"/playlists/{spotify_id}/items", body))
            if position is None:
                present.extend(wanted)
            else:
                at = max(0, min(int(position), len(present)))
                present[at:at] = wanted
            continue
        if kind == "remove":
            drop = [uri for uri in _uris(payload) if uri in present]
            if not drop:
                actions.append({"change_id": change_id, "kind": "skip"})
                continue
            unique = list(dict.fromkeys(drop))
            for offset in range(0, len(unique), BATCH):
                chunk = unique[offset : offset + BATCH]
                actions.append(
                    _request(
                        change_id,
                        "DELETE",
                        f"/playlists/{spotify_id}/items",
                        {"items": [{"uri": uri} for uri in chunk]},
                    )
                )
            gone = set(unique)
            present = [uri for uri in present if uri not in gone]
            continue
        if kind == "reorder":
            base = list(payload.get("base_uris") or [])
            if base != present:
                actions.append({"change_id": change_id, "kind": "fail", "error": REORDER_CONFLICT})
                return actions
            actions.append(
                _request(
                    change_id,
                    "PUT",
                    f"/playlists/{spotify_id}/items",
                    {
                        "range_start": int(payload.get("range_start") or 0),
                        "insert_before": int(payload.get("insert_before") or 0),
                        "range_length": int(payload.get("length") or 1),
                    },
                )
            )
            present = _apply_reorder(
                present,
                int(payload.get("range_start") or 0),
                int(payload.get("length") or 1),
                int(payload.get("insert_before") or 0),
            )
            continue
        if kind == "replace":
            uris = _uris(payload)
            first, rest = uris[:BATCH], uris[BATCH:]
            actions.append(_request(change_id, "PUT", f"/playlists/{spotify_id}/items", {"uris": first}))
            for offset in range(0, len(rest), BATCH):
                actions.append(
                    _request(
                        change_id,
                        "POST",
                        f"/playlists/{spotify_id}/items",
                        {"uris": rest[offset : offset + BATCH]},
                    )
                )
            present = uris
            continue
        if kind == "rename":
            body = details_body(payload)
            if body:
                actions.append(_request(change_id, "PUT", f"/playlists/{spotify_id}", body))
            if "public" in payload:
                # Spotify can ignore public when it shares a body with the name.
                actions.append(_request(change_id, "PUT", f"/playlists/{spotify_id}", {"public": bool(payload["public"])}))
            if not body and "public" not in payload:
                actions.append({"change_id": change_id, "kind": "skip"})
            continue
        if kind == "describe":
            actions.append(
                _request(
                    change_id,
                    "PUT",
                    f"/playlists/{spotify_id}",
                    {"description": payload.get("description") or ""},
                )
            )
            continue
        if kind == "delete":
            actions.append(_request(change_id, "DELETE", f"/playlists/{spotify_id}", None))
            return actions
        actions.append({"change_id": change_id, "kind": "fail", "error": f"Unknown playlist change '{kind}'."})
        return actions
    return actions


def _uris(payload: dict) -> list[str]:
    return [str(uri) for uri in payload.get("uris") or []]


def _request(change_id: object, method: str, path: str, body: dict | None) -> dict:
    return {"change_id": change_id, "kind": "request", "method": method, "path": path, "body": body}


def playlist_total(remote: dict) -> int | None:
    """Spotify renamed tracks.total to items.total. Either shape is accepted.

    A leftover tracks.total of 0 must not hide a real items.total.
    """
    found: list[int] = []
    for key in ("items", "tracks"):
        block = remote.get(key)
        if not isinstance(block, dict) or "total" not in block:
            continue
        total = block.get("total")
        if isinstance(total, bool):
            continue
        if isinstance(total, int):
            found.append(total)
        elif isinstance(total, str) and total.isdigit():
            found.append(int(total))
    if not found:
        return None
    return max(found)


def playlist_needs_pull(local_snapshot: str, remote: dict, local_count: int | None = None) -> bool:
    """True when the snapshot moved, or the stored track count does not match Spotify."""
    if str(local_snapshot or "") != str(remote.get("snapshot_id") or ""):
        return True
    if local_count is None:
        return False
    total = playlist_total(remote)
    if total is None:
        return False
    return int(local_count) != total


def page_items(data: object) -> list[dict]:
    """A playlist page is items[]. The playlist object nests that page at items.items."""
    if not isinstance(data, dict):
        return []
    block = data.get("items")
    if isinstance(block, dict):
        block = block.get("items")
    if not isinstance(block, list):
        return []
    return [item for item in block if isinstance(item, dict)]


def page_next(data: object) -> str | None:
    if not isinstance(data, dict):
        return None
    block = data.get("items")
    source = data
    if isinstance(block, dict) and isinstance(block.get("items"), list):
        source = block
    nxt = source.get("next")
    if isinstance(nxt, str) and nxt != "":
        return nxt
    return None


def playlist_item_object(item: dict) -> dict | None:
    for key in ("item", "track"):
        obj = item.get(key)
        if isinstance(obj, dict):
            return obj
    return None


def create_body(payload: dict) -> dict:
    """Spotify defaults a new playlist to public and ignores public false unless collaborative is false."""
    public = bool(payload.get("public"))
    return {
        "name": payload.get("name") or "Playlist",
        "description": payload.get("description") or "",
        "public": public,
        "collaborative": False,
    }


def details_body(payload: dict) -> dict:
    """Name for a change-details PUT. public is sent in its own request."""
    body: dict = {}
    if "name" in payload:
        body["name"] = payload["name"]
    return body


def spotify_is_public(remote: dict) -> bool | None:
    if not isinstance(remote, dict) or "public" not in remote:
        return None
    value = remote.get("public")
    if value is True or value == 1:
        return True
    if value is False or value == 0:
        return False
    return None


def privacy_corrections(wanted_public: bool, remote: dict) -> list[dict]:
    """PUT bodies when Spotify's playlist does not match. Empty when it already does.

    A collaborative playlist is cleared first. public is then sent alone:
    PUT /playlists/{id} with {"public": false}. The field name is public.
    """
    actual = spotify_is_public(remote)
    collaborative = remote.get("collaborative") is True
    if actual is wanted_public and not (wanted_public is False and collaborative):
        return []
    steps: list[dict] = []
    if wanted_public is False and collaborative:
        steps.append({"collaborative": False})
    steps.append({"public": wanted_public})
    return steps


def granted_scopes(payload: dict, previous: str | None) -> str:
    """Scopes from a token response. A missing scope field does not invent a grant."""
    raw = payload.get("scope") if isinstance(payload, dict) else None
    if isinstance(raw, str) and raw.strip():
        return " ".join(raw.replace(",", " ").split())
    text = (previous or "").strip()
    return " ".join(text.replace(",", " ").split())


def privacy_verdict(wanted_public: bool, remote: dict) -> dict:
    """A 200 from Spotify is not success until the playlist's public flag matches."""
    actual = spotify_is_public(remote)
    state = "public" if wanted_public else "private"
    if actual is None:
        return {
            "ok": False,
            "public": wanted_public,
            "spotify_public": None,
            "verified": False,
            "error": f"Spotify did not confirm this playlist is {state}.",
        }
    if actual is not wanted_public:
        kept = "public" if actual else "private"
        extra = ""
        if not wanted_public:
            extra = " Private playlists need collaborative set to false and the playlist-modify-private scope."
        return {
            "ok": False,
            "public": wanted_public,
            "spotify_public": actual,
            "verified": False,
            "error": f"Spotify kept this playlist {kept} after a request to make it {state}.{extra}",
        }
    return {
        "ok": True,
        "public": wanted_public,
        "spotify_public": actual,
        "verified": True,
        "error": None,
    }


def missing_private_scope(scopes: str, wanted_public: bool) -> str | None:
    if wanted_public:
        return None
    granted = {part for part in str(scopes or "").replace(",", " ").split() if part}
    if PRIVATE_SCOPE in granted:
        return None
    return SCOPE_ERROR


def privacy_intent(ops: list[dict]) -> tuple[bool, int | None, str] | None:
    """The last staged public flag wins. Track edits do not imply a privacy write."""
    found: tuple[bool, int | None, str] | None = None
    for op in ops:
        payload = op.get("payload") or {}
        if not isinstance(payload, dict):
            continue
        kind = str(op.get("op") or "")
        if kind not in {"create", "rename"} or "public" not in payload:
            continue
        change_id = op.get("id")
        found = (bool(payload.get("public")), int(change_id) if isinstance(change_id, int) else None, kind)
    return found


def resolved_public(pending_ops: list[dict], remote_public: bool) -> int:
    """A staged privacy write is kept when a pull would otherwise copy Spotify's flag."""
    intent = privacy_intent(pending_ops)
    if intent is not None:
        return 1 if intent[0] else 0
    return 1 if remote_public else 0


def can_push_playlist(row: dict) -> bool:
    """A local draft can be pushed. A remote playlist can be pushed only when we own it."""
    if not row.get("spotify_id"):
        return True
    return row.get("is_owned") in (1, True, "1")


def is_playlist_delete(method: str, path: str) -> bool:
    if str(method).upper() != "DELETE":
        return False
    parts = [part for part in path.split("?", 1)[0].rstrip("/").split("/") if part]
    return len(parts) == 2 and parts[0] == "playlists"


def item_sync_result(total: int | None, parsed: int | None, status: int | None) -> dict:
    """parsed is None when the items request failed. A failure must not wipe stored tracks."""
    if parsed is None:
        message = ITEM_FORBIDDEN if status == 403 else ITEM_FAILED
        return {"replace": False, "track_count": total, "sync_error": message}
    if isinstance(total, int) and total > 0 and parsed == 0:
        return {"replace": False, "track_count": total, "sync_error": ITEM_UNREADABLE}
    if parsed > 0:
        count = parsed if not isinstance(total, int) else max(total, parsed)
    else:
        count = total if isinstance(total, int) else parsed
    return {"replace": True, "track_count": count, "sync_error": None}


def _apply_reorder(uris: list[str], start: int, length: int, before: int) -> list[str]:
    items = list(uris)
    if start < 0 or length < 1 or start + length > len(items):
        return items
    moved = items[start : start + length]
    del items[start : start + length]
    if before > start:
        before -= length
    before = max(0, min(before, len(items)))
    return items[:before] + moved + items[before:]
