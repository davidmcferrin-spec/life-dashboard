"""Samsung Health export parser and the health_import_points MCP tool."""
from __future__ import annotations

import importlib.util
import zipfile
from pathlib import Path

from lifedash.mcp_server import TOOLS, resolve
from lifedash.tool_scopes import tool_scope

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "scripts" / "import_samsung_health.py"
FIXTURE = ROOT / "tests" / "fixtures" / "samsung-health" / "export"


def load_importer():
    spec = importlib.util.spec_from_file_location("import_samsung_health", SCRIPT)
    assert spec is not None and spec.loader is not None
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def by_metric(points):
    out = {}
    for point in points:
        out.setdefault(point["metric"], []).append(point)
    return out


def test_parser_reads_the_synthetic_export():
    importer = load_importer()
    points = importer.parse_export(FIXTURE)
    grouped = by_metric(points)

    body = grouped["body"][0]
    assert body["pkg"] == "com.renpho.health"
    assert body["value"] == round(82.0 * importer.LB_PER_KG, 4)
    assert grouped["body_fat"][0]["value"] == 22.0
    assert grouped["lean_mass"][0]["value"] == 62.0
    assert grouped["body_water"][0]["value"] == 42.0
    assert grouped["bmr"][0]["value"] == 1620.0
    assert "skeletal_muscle" not in grouped

    assert grouped["height"][0]["value"] == 175.26
    assert grouped["bp_sys"][0]["value"] == 122.0
    assert grouped["bp_dia"][0]["value"] == 83.0
    assert grouped["bp_sys"][0]["values"]["pulse"] == 72.0

    glucose = grouped["glucose"][0]
    assert glucose["value"] == round(6.1058235 * importer.MG_DL_PER_MMOL, 3)
    assert glucose["values"]["meal_type"] == "80013"
    assert glucose["values"]["measurement_type"] == "-1"

    spo2 = {row["day"]: row["value"] for row in grouped["oxygen_sat"]}
    assert spo2["2026-03-19"] == 96.0
    assert spo2["2025-01-01"] == 91.0

    heart = {row["day"]: row for row in grouped["heart_rate"]}
    assert heart["2026-12-29"]["value"] == 76.0
    assert heart["2026-12-30"]["values"]["max"] == 92.0

    assert grouped["resting_hr"][0]["value"] == 69.0
    assert grouped["hrv"][0]["value"] == 44.0
    assert grouped["hrv"][0]["day"] == "2025-09-09"

    sleep_daily = [row for row in grouped["sleep"] if row["external_id"].startswith("sleep:")][0]
    assert sleep_daily["value"] == 420.0
    assert grouped["snoring_min"][0]["value"] == 3.0
    assert grouped["sleep_apnea"][0]["value"] == 1.0

    steps = {row["day"]: row["value"] for row in grouped["steps"]}
    assert steps["2026-10-19"] == 8100.0
    assert steps["2025-01-01"] == 5000.0

    exercise = grouped["exercise"][0]
    assert exercise["values"]["activity"] == "walking"
    assert exercise["values"]["distance"] == 743.09
    assert grouped["hydration"][0]["value"] == 550.0
    assert "stress" not in grouped


def test_parser_strips_bom_and_column_prefixes():
    importer = load_importer()
    assert importer.strip_bom("\ufeffstart_time") == "start_time"
    row = importer.plain_row(
        {"com.samsung.health.blood_pressure.systolic": "120", "pulse": "70"},
        "blood_pressure",
    )
    assert row["systolic"] == "120"
    assert row["pulse"] == "70"


def test_local_day_uses_start_plus_offset():
    importer = load_importer()
    start = importer.parse_utc("2026-12-31 09:58:30.000")
    assert start is not None
    assert importer.local_day(start, importer.parse_offset("UTC-0500")) == "2026-12-31"
    assert importer.local_day(start, importer.parse_offset("UTC-0600")) == "2026-12-31"
    late = importer.parse_utc("2026-12-31 03:00:00.000")
    assert late is not None
    assert importer.local_day(late, importer.parse_offset("UTC-0500")) == "2026-12-30"


def test_day_time_accepts_epoch_milliseconds():
    importer = load_importer()
    assert importer.day_time_local("2026-10-19 00:00:00.000") == "2026-10-19"
    assert importer.day_time_local("1735689600000") == "2025-01-01"


def test_only_and_since_filters():
    importer = load_importer()
    points = importer.parse_export(FIXTURE, only={"steps"}, since="2026-01-01")
    assert {point["metric"] for point in points} == {"steps"}
    assert all(point["day"] >= "2026-01-01" for point in points)


def test_zip_export_is_read(tmp_path):
    importer = load_importer()
    archive = tmp_path / "export.zip"
    with zipfile.ZipFile(archive, "w") as zipped:
        for path in FIXTURE.rglob("*"):
            if path.is_file():
                zipped.write(path, path.relative_to(FIXTURE))
    root, tmp = importer.open_export(archive)
    try:
        points = importer.parse_export(root, only={"height"})
        assert points[0]["metric"] == "height"
    finally:
        if tmp is not None:
            tmp.cleanup()


def test_health_import_points_tool_matches_the_rest_route():
    names = [tool["name"] for tool in TOOLS]
    assert names.count("health_import_points") == 1
    described = {tool["name"]: tool["description"] for tool in TOOLS}
    assert "health:write" in described["health_import_points"]
    method, path, body = resolve(
        "health_import_points",
        {"source": "samsung_health_export", "authority": "samsung", "dry_run": True, "points": [{"metric": "steps", "day": "2024-05-01", "value": 8000, "external_id": "steps:2024-05-01"}]},
    )
    assert (method, path) == ("POST", "/api/v1/health/import")
    assert body["dry_run"] is True
    assert body["points"][0]["metric"] == "steps"
    assert tool_scope("health_import_points", resolve) == "health:write"
