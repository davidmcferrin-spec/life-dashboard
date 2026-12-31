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
    assert grouped["height"][0]["unit"] == "cm"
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
    assert grouped["hrv"][0]["value"] == 37.0
    assert grouped["hrv"][0]["day"] == "2025-09-09"

    sleep_rows = [row for row in grouped["sleep"] if row["day"] == "2026-05-22"]
    assert len(sleep_rows) == 1
    assert sleep_rows[0]["external_id"] == "sleep:2026-05-22"
    assert sleep_rows[0]["value"] == 420.0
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


def write_csv(path: Path, header: str, rows: list[str]) -> None:
    path.write_text(header + "\n" + "\n".join(rows) + "\n", encoding="utf-8")


def test_watch_and_phone_sleep_make_one_union_total(tmp_path):
    importer = load_importer()
    write_csv(
        tmp_path / "com.samsung.shealth.sleep.1.csv",
        "com.samsung.shealth.sleep,1,2\nstart_time,end_time,time_offset,datauuid,pkg_name,deviceuuid",
        [
            "2026-05-22 04:00:00.000,2026-05-22 10:00:00.000,UTC-0500,sl-watch,com.sec.android.app.shealth,watch",
            "2026-05-22 05:00:00.000,2026-05-22 11:00:00.000,UTC-0500,sl-phone,com.sec.android.app.shealth,phone",
        ],
    )
    points = importer.parse_export(tmp_path, only={"sleep"})
    assert len(points) == 1
    assert points[0]["day"] == "2026-05-22"
    assert points[0]["value"] == 420.0


def test_long_sleep_epoch_snoring_and_spo2_outlier_are_dropped(tmp_path):
    importer = load_importer()
    write_csv(
        tmp_path / "com.samsung.shealth.sleep.1.csv",
        "com.samsung.shealth.sleep,1,1\nstart_time,end_time,time_offset,datauuid,pkg_name,deviceuuid",
        ["2021-05-20 03:46:00.000,2021-05-20 22:16:00.000,UTC+0000,sl-long,com.sec.android.app.shealth,watch"],
    )
    write_csv(
        tmp_path / "com.samsung.shealth.sleep_snoring.1.csv",
        "com.samsung.shealth.sleep_snoring,1,2\nduration,start_time,end_time,time_offset,datauuid,pkg_name,deviceuuid",
        [
            "0,0,0,UTC+0000,sn-epoch,com.sec.android.app.shealth,dev1",
            "60000,2026-12-03 08:10:32.987,2026-12-03 08:11:32.987,UTC-0500,sn-1,com.sec.android.app.shealth,dev1",
        ],
    )
    write_csv(
        tmp_path / "com.samsung.shealth.tracker.oxygen_saturation.1.csv",
        "com.samsung.shealth.tracker.oxygen_saturation,1,2\nstart_time,spo2,time_offset,datauuid,pkg_name,deviceuuid",
        [
            "2026-03-19 05:44:00.000,65.0,UTC-0500,ox-low,com.sec.android.app.shealth,dev1",
            "2026-03-19 18:00:00.000,96.0,UTC-0500,ox-ok,com.sec.android.app.shealth,dev1",
        ],
    )
    invalid = {}
    points = importer.parse_export(tmp_path, invalid=invalid)
    grouped = by_metric(points)
    assert "sleep" not in grouped
    assert invalid["sleep"] == 1
    assert grouped["snoring_min"][0]["day"] == "2026-12-03"
    assert grouped["snoring_min"][0]["value"] == 1.0
    assert grouped["oxygen_sat"][0]["value"] == 96.0
    assert invalid["oxygen_sat"] == 1


def test_hrv_uses_median_and_drops_windows_above_200(tmp_path):
    importer = load_importer()
    write_csv(
        tmp_path / "com.samsung.health.hrv.1.csv",
        "com.samsung.health.hrv,1,1\nstart_time,end_time,binning_data,time_offset,datauuid,pkg_name,deviceuuid",
        ["2026-09-09 10:00:00.000,2026-09-09 11:00:00.000,hrv-1.binning_data.json,UTC+0000,hrv-1,com.sec.android.app.shealth,dev1"],
    )
    folder = tmp_path / "jsons" / "hrv" / "0"
    folder.mkdir(parents=True)
    folder.joinpath("hrv-1.binning_data.json").write_text(
        '[{"start_time": 1788948000000, "end_time": 1788948300000, "rmssd": 30},'
        '{"start_time": 1788951600000, "end_time": 1788951900000, "rmssd": 44},'
        '{"start_time": 1788955200000, "end_time": 1788955500000, "rmssd": 245}]',
        encoding="utf-8",
    )
    points = importer.parse_export(tmp_path, only={"hrv"})
    assert points[0]["value"] == 37.0
    assert importer.HRV_RULE == "median"


def test_exercise_minutes_union_and_overlap_keeps_samsung(tmp_path):
    importer = load_importer()
    write_csv(
        tmp_path / "com.samsung.shealth.exercise.1.csv",
        "com.samsung.shealth.exercise,1,2\nstart_time,end_time,duration,exercise_type,time_offset,datauuid,pkg_name,deviceuuid",
        [
            "2026-03-21 12:00:00.000,2026-03-21 13:00:00.000,3600000,1001,UTC+0000,ex-samsung,com.sec.android.app.shealth,watch",
            "2026-03-21 12:05:00.000,2026-03-21 13:00:00.000,3300000,1001,UTC+0000,ex-withings,com.withings.wiscale2,scale",
        ],
    )
    points = importer.parse_export(tmp_path)
    grouped = by_metric(points)
    assert [row["external_id"] for row in grouped["exercise"]] == ["ex-samsung"]
    assert grouped["exercise_min"][0]["value"] == 60.0


def test_summary_only_needs_no_token(tmp_path, monkeypatch, capsys):
    importer = load_importer()
    monkeypatch.delenv("LIFEDASH_TOKEN", raising=False)
    code = importer.main([str(FIXTURE), "--summary-only", "--only", "height"])
    assert code == 0
    printed = capsys.readouterr().out
    assert '"height"' in printed
    assert '"count": 1' in printed
    assert "2018-03-26" in printed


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
