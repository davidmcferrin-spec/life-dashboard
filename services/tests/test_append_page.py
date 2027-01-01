from lifedash.mcp_server import TOOLS, resolve


def test_append_page_and_stale_write_are_described():
    described = {tool["name"]: tool["description"] for tool in TOOLS}
    assert "append_page" in described
    assert "logs and changelogs" in described["append_page"]
    assert "append_page" in described["write_page"]
    assert "stale_write" in described["write_page"]
    assert "append_page" in described["patch_page"]


def test_append_page_resolves():
    method, path, body = resolve("append_page", {"page_id": 91, "text": "- shipped", "under_heading": "Log"})
    assert (method, path) == ("POST", "/api/v1/pages/append")
    assert body == {"page_id": 91, "text": "- shipped", "under_heading": "Log"}
    method, path, body = resolve("append_page", {"page_id": 91, "text": "- end"})
    assert body == {"page_id": 91, "text": "- end"}


def test_append_page_options_and_changelog_resolve():
    method, path, body = resolve("append_page", {
        "page_id": 91,
        "text": "- top",
        "under_heading": "2026-12-17",
        "under_subheading": "Done",
        "position": "top",
        "create_heading": True,
        "dedupe": True,
        "return_body": False,
    })
    assert (method, path) == ("POST", "/api/v1/pages/append")
    assert body["create_heading"] is True
    assert body["dedupe"] is True
    assert body["return_body"] is False
    assert body["position"] == "top"
    assert body["under_subheading"] == "Done"
    described = {tool["name"]: tool["description"] for tool in TOOLS}
    assert "newest-first" in described["append_page"]
    assert "more than once" in described["append_page"]
    assert "real newline" in described["append_page"]
    method, path, body = resolve("changelog_add", {"bot": "Ada", "folder": "Vault", "text": "added a heading"})
    assert (method, path) == ("POST", "/api/v1/pages/changelog")
    assert body == {"bot": "Ada", "folder": "Vault", "text": "added a heading"}
    method, path, body = resolve("changelog_archive", {"before": "2026-12-01"})
    assert (method, path, body) == ("POST", "/api/v1/pages/changelog-archive", {"before": "2026-12-01"})
    assert "confirm" not in body
    method, path, body = resolve("changelog_archive", {"before": "2026-12-01", "confirm": True, "plan_token": "plan.sig", "page_id": 91})
    assert body["confirm"] is True
    assert body["plan_token"] == "plan.sig"
    assert "does not run by itself" in described["changelog_archive"]
    method, path, body = resolve("get_page_meta", {"page_id": 91})
    assert method == "GET"
    assert path == "/api/v1/pages/meta?page_id=91"
    assert body is None
    method, path, body = resolve("get_page", {"page_id": 91, "full": True})
    assert path == "/api/v1/pages/91"
    method, path, body = resolve("get_page", {"page_id": 91})
    assert "truncate=true" in path
    method, path, body = resolve("pages_changed_since", {"timestamp": "2026-12-17T19:32:00"})
    assert path.startswith("/api/v1/pages/changed?")
    assert "timestamp=2026-12-17" in path
    method, path, body = resolve("get_section", {"page_id": 91, "heading": "2026-12-17"})
    assert path.startswith("/api/v1/pages/section?")
    method, path, body = resolve("append_page", {"page_id": 91, "text": "- x", "expected_version": 4, "return_body": True})
    assert body["expected_version"] == 4
    assert body["return_body"] is True
    method, path, body = resolve("get_page", {"page_id": 91, "heading": "2026-12-17", "tail_lines": 20, "revisions": False, "links": False, "backlinks": False})
    assert path.startswith("/api/v1/pages/91?")
    assert "heading=2026-12-17" in path
    assert "tail=20" in path
    assert "revisions=false" in path
    assert "links=false" in path
    assert "backlinks=false" in path
    method, path, body = resolve("patch_page", {"page_id": 9, "mode": "replace_section", "heading": "Log", "text": "fresh", "return_body": False})
    assert body["return_body"] is False
    assert "Updated" in described["patch_page"]


def test_write_page_can_send_a_version_check():
    method, path, body = resolve("write_page", {
        "page_id": 91,
        "title": "Vault Changelog",
        "body": "whole",
        "expected_version": 3,
        "expected_updated_at": "2026-11-27 04:00:00",
    })
    assert (method, path) == ("POST", "/api/v1/pages/91/update")
    assert body["expected_version"] == 3
    assert body["expected_updated_at"] == "2026-11-27 04:00:00"
    method, path, body = resolve("write_page", {"title": "Notes", "body": "fresh"})
    assert path == "/api/v1/pages"
    assert "expected_version" not in body


def test_bad_version_is_refused_before_the_request():
    try:
        resolve("write_page", {"page_id": 91, "title": "Notes", "expected_version": 0})
    except ValueError as exc:
        assert "expected_version" in str(exc)
    else:
        raise AssertionError("version 0 was accepted")
