#!/usr/bin/env python3
"""Read a Samsung Health export and post normalized points to the dashboard.

The export stays on the machine that runs this script. A rerun is safe: the
server skips Health Connect and manual days and updates a Samsung row only
when its value changed.
"""
from __future__ import annotations

import argparse
import csv
import io
import json
import os
import re
import sys
import tempfile
import time
import urllib.error
import urllib.request
import zipfile
from collections import defaultdict
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Any, Iterable, Iterator

LB_PER_KG = 2.2046226218
MG_DL_PER_MMOL = 18.0156
BATCH = 500
SOURCE = "samsung_health_export"
AUTHORITY = "samsung"
EARLIEST = datetime(2010, 1, 1)
SLEEP_MAX_MIN = 16 * 60
SAMSUNG_PKG = "com.sec.android.app.shealth"

# Health Connect keeps the latest HRV sample of the local day and does not
# limit it to a sleep window. Daily values here are the median rmssd of that
# local day after windows above 200 ms are dropped.
HRV_RULE = "median"

WEIGHT_PKG = ("com.renpho.health", "com.qingniu.renpho")

EXERCISE = {
    0: "custom",
    1001: "walking",
    1002: "running",
    2001: "baseball",
    2002: "softball",
    2003: "cricket",
    3001: "golf",
    3002: "billiards",
    3003: "bowling",
    4001: "hockey",
    4002: "rugby",
    4003: "basketball",
    4004: "football",
    4005: "handball",
    4006: "american_football",
    5001: "volleyball",
    5002: "beach_volleyball",
    6001: "squash",
    6002: "tennis",
    6003: "badminton",
    6004: "table_tennis",
    7001: "zumba",
    7002: "dancing",
    7003: "ballroom_dancing",
    8001: "pilates",
    8002: "yoga",
    9001: "skipping",
    10001: "rowing",
    11001: "elliptical",
    11002: "stepper",
    11003: "treadmill",
    11004: "hiking",
    11005: "climbing",
    11007: "cycling",
    11008: "mountain_biking",
    13001: "swimming",
    14001: "aquarobics",
    15001: "canoeing",
    15002: "sailing",
    15003: "scuba_diving",
    15004: "snorkeling",
    16001: "kayaking",
    16002: "kitesurfing",
    16003: "rafting",
    16004: "rowing",
    16006: "windsurfing",
    16007: "yachting",
    16008: "water_skiing",
}

SKIP_TYPES = (
    "social",
    "badge",
    "reward",
    "preference",
    "goal",
    "device",
    "permission",
    "insight",
    "food",
    "mood",
    "stress",
)


def strip_bom(text: str) -> str:
    return text.lstrip("\ufeff")


def parse_offset(raw: str | None) -> int:
    text = (raw or "").strip().upper().replace("UTC", "").replace("GMT", "")
    if text == "":
        return 0
    sign = -1 if text.startswith("-") else 1
    digits = text[1:] if text[:1] in "+-" else text
    digits = digits.replace(":", "")
    if len(digits) == 3:
        digits = "0" + digits
    if len(digits) < 4 or not digits[:4].isdigit():
        return 0
    hours = int(digits[:2])
    mins = int(digits[2:4])
    return sign * (hours * 60 + mins)


def parse_utc(raw: str | None) -> datetime | None:
    text = (raw or "").strip()
    if text == "":
        return None
    if text.isdigit():
        ms = int(text)
        if ms > 10_000_000_000:
            stamp = datetime.fromtimestamp(ms / 1000, tz=timezone.utc).replace(tzinfo=None)
        else:
            stamp = datetime.fromtimestamp(ms, tz=timezone.utc).replace(tzinfo=None)
        return stamp if stamp >= EARLIEST else None
    for fmt in ("%Y-%m-%d %H:%M:%S.%f", "%Y-%m-%d %H:%M:%S", "%Y-%m-%d"):
        try:
            stamp = datetime.strptime(text[:26], fmt)
        except ValueError:
            continue
        return stamp if stamp >= EARLIEST else None
    return None


def local_day(start: datetime, offset_min: int) -> str:
    return (start + timedelta(minutes=offset_min)).strftime("%Y-%m-%d")


def day_time_local(raw: str | None) -> str | None:
    text = (raw or "").strip()
    if text == "":
        return None
    if text.isdigit():
        ms = int(text)
        stamp = datetime.fromtimestamp((ms / 1000) if ms > 10_000_000_000 else ms, tz=timezone.utc).replace(tzinfo=None)
        if stamp < EARLIEST:
            return None
        return stamp.strftime("%Y-%m-%d")
    parsed = parse_utc(text)
    return parsed.strftime("%Y-%m-%d") if parsed else None


def number(raw: Any) -> float | None:
    if raw is None:
        return None
    text = str(raw).strip()
    if text == "":
        return None
    try:
        return float(text)
    except ValueError:
        return None


COLUMN_PREFIX = re.compile(r"^com\.samsung\.health\.[A-Za-z0-9_]+\.")


def plain_row(row: dict[str, str], kind: str) -> dict[str, str]:
    prefix = f"com.samsung.health.{kind}."
    out: dict[str, str] = {}
    for key, value in row.items():
        name = strip_bom(key or "")
        if name.startswith(prefix):
            name = name[len(prefix) :]
        else:
            # sleep_combined columns keep the sleep prefix, not the file type.
            name = COLUMN_PREFIX.sub("", name)
        out[name] = value
    return out


def file_kind(name: str) -> str | None:
    base = Path(name).name
    if not base.endswith(".csv"):
        return None
    if not (base.startswith("com.samsung.health.") or base.startswith("com.samsung.shealth.")):
        return None
    rest = base[len("com.samsung.health.") :] if base.startswith("com.samsung.health.") else base[len("com.samsung.shealth.") :]
    stem = rest[:-4]
    if "." not in stem:
        return None
    kind, export_id = stem.rsplit(".", 1)
    if kind == "" or not export_id.isdigit():
        return None
    return kind


def skipped_kind(kind: str) -> bool:
    lowered = kind.lower()
    return any(token in lowered for token in SKIP_TYPES)


class Export:
    def __init__(self, root: Path):
        self.root = root
        self._json_index: dict[str, Path] | None = None

    def csv_files(self) -> list[tuple[str, Path]]:
        found: list[tuple[str, Path]] = []
        for path in sorted(self.root.rglob("*.csv")):
            kind = file_kind(path.name)
            if kind is None or skipped_kind(kind):
                continue
            found.append((kind, path))
        return found

    def rows(self, path: Path, kind: str) -> Iterator[dict[str, str]]:
        with path.open("r", encoding="utf-8-sig", newline="") as handle:
            first = handle.readline()
            if first == "":
                return
            header_line = handle.readline()
            if header_line == "":
                return
            reader = csv.DictReader(io.StringIO(header_line + handle.read()))
            prefix_kind = kind.split(".")[-1] if kind.startswith("tracker.") else kind
            for raw in reader:
                yield plain_row({k: (v or "") for k, v in raw.items() if k is not None}, prefix_kind)

    def json_for(self, datauuid: str) -> Any | None:
        if datauuid == "":
            return None
        if self._json_index is None:
            index: dict[str, Path] = {}
            for path in self.root.rglob("*.json"):
                index[path.name] = path
                stem = path.name.split(".")[0]
                index.setdefault(stem, path)
            self._json_index = index
        path = self._json_index.get(datauuid)
        if path is None:
            for name, candidate in self._json_index.items():
                if datauuid in name:
                    path = candidate
                    break
        if path is None:
            return None
        try:
            return json.loads(path.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return None


def point(
    metric: str,
    day: str,
    value: float,
    unit: str,
    external_id: str,
    *,
    start: datetime | None = None,
    end: datetime | None = None,
    offset: int = 0,
    values: dict[str, Any] | None = None,
    device: str = "",
    pkg: str = "",
) -> dict[str, Any]:
    row: dict[str, Any] = {
        "metric": metric,
        "day": day,
        "value": value,
        "unit": unit,
        "external_id": external_id,
        "zone_offset_minutes": offset,
        "provenance": {"source": SOURCE, "pkg": pkg, "device": device},
    }
    if start is not None:
        row["start"] = start.strftime("%Y-%m-%d %H:%M:%S")
    if end is not None:
        row["end"] = end.strftime("%Y-%m-%d %H:%M:%S")
    if values:
        row["values"] = values
    if device:
        row["device"] = device
    if pkg:
        row["pkg"] = pkg
    return row


def wanted(metric: str, day: str, only: set[str] | None, since: str | None) -> bool:
    if only is not None and metric not in only:
        return False
    if since is not None and day < since:
        return False
    return True


def note_invalid(invalid: dict[str, int] | None, metric: str) -> None:
    if invalid is not None:
        invalid[metric] = invalid.get(metric, 0) + 1


def parse_export(root: Path, only: set[str] | None = None, since: str | None = None, invalid: dict[str, int] | None = None) -> list[dict[str, Any]]:
    export = Export(root)
    files = export.csv_files()
    by_kind: dict[str, list[Path]] = defaultdict(list)
    for kind, path in files:
        by_kind[kind].append(path)

    points: list[dict[str, Any]] = []
    points.extend(parse_weight(export, by_kind.get("weight", []), only, since))
    points.extend(parse_height(export, by_kind.get("height", []), only, since))
    points.extend(parse_bp(export, by_kind.get("blood_pressure", []), only, since))
    points.extend(parse_glucose(export, by_kind.get("blood_glucose", []), only, since))
    points.extend(parse_spo2(export, by_kind.get("tracker.oxygen_saturation", []) + by_kind.get("oxygen_saturation", []), by_kind.get("vitals.daily", []), only, since, invalid))
    points.extend(parse_heart(export, by_kind.get("tracker.heart_rate", []) + by_kind.get("heart_rate", []), only, since))
    points.extend(parse_resting(export, by_kind.get("vitals.daily", []), only, since))
    points.extend(parse_hrv(export, by_kind.get("hrv", []), only, since))
    points.extend(parse_sleep(export, by_kind, only, since, invalid))
    points.extend(parse_snoring(export, by_kind.get("sleep_snoring", []), only, since))
    points.extend(parse_apnea(export, by_kind.get("sleep_apnea", []), only, since))
    points.extend(parse_steps(export, by_kind.get("step_daily_trend", []), by_kind.get("pedometer_day_summary", []), only, since))
    points.extend(parse_exercise(export, by_kind.get("exercise", []), only, since))
    points.extend(parse_water(export, by_kind.get("water_intake", []), only, since))
    points.extend(parse_resp(export, by_kind.get("vitals.daily", []), only, since))
    return points


def parse_weight(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    chosen: dict[str, tuple[int, datetime, dict[str, str]]] = {}
    rank = {pkg: i for i, pkg in enumerate(WEIGHT_PKG)}
    for path in paths:
        for row in export.rows(path, "weight"):
            start = parse_utc(row.get("start_time"))
            kg = number(row.get("weight"))
            if start is None or kg is None:
                continue
            offset = parse_offset(row.get("time_offset"))
            day = local_day(start, offset)
            pkg = row.get("pkg_name", "")
            score = rank.get(pkg, len(WEIGHT_PKG))
            prev = chosen.get(day)
            if prev is None or score < prev[0] or (score == prev[0] and start >= prev[1]):
                chosen[day] = (score, start, row)
    out: list[dict[str, Any]] = []
    for day, (_score, start, row) in chosen.items():
        kg = number(row.get("weight"))
        if kg is None:
            continue
        offset = parse_offset(row.get("time_offset"))
        pkg = row.get("pkg_name", "")
        device = row.get("deviceuuid", "")
        uuid = row.get("datauuid") or f"body:{day}"
        if wanted("body", day, only, since):
            out.append(point("body", day, round(kg * LB_PER_KG, 4), "lb", uuid, start=start, offset=offset, device=device, pkg=pkg))
        fat = number(row.get("body_fat"))
        if fat is not None and wanted("body_fat", day, only, since):
            out.append(point("body_fat", day, fat, "%", f"body_fat:{uuid}", start=start, offset=offset, device=device, pkg=pkg))
        lean = number(row.get("fat_free_mass"))
        if lean is not None and wanted("lean_mass", day, only, since):
            out.append(point("lean_mass", day, lean, "kg", f"lean_mass:{uuid}", start=start, offset=offset, device=device, pkg=pkg))
        water = number(row.get("total_body_water"))
        if water is not None and wanted("body_water", day, only, since):
            out.append(point("body_water", day, water, "kg", f"body_water:{uuid}", start=start, offset=offset, device=device, pkg=pkg))
        bmr = number(row.get("basal_metabolic_rate"))
        if bmr is not None and wanted("bmr", day, only, since):
            out.append(point("bmr", day, bmr, "kcal", f"bmr:{uuid}", start=start, offset=offset, device=device, pkg=pkg))
    return out


def parse_height(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    latest: dict[str, tuple[datetime, dict[str, str]]] = {}
    for path in paths:
        for row in export.rows(path, "height"):
            start = parse_utc(row.get("start_time"))
            cm = number(row.get("height"))
            if start is None or cm is None:
                continue
            day = local_day(start, parse_offset(row.get("time_offset")))
            prev = latest.get(day)
            if prev is None or start >= prev[0]:
                latest[day] = (start, row)
    out = []
    for day, (start, row) in latest.items():
        if not wanted("height", day, only, since):
            continue
        cm = number(row.get("height"))
        if cm is None:
            continue
        # Health Connect height is stored in centimetres, which is the export unit.
        out.append(point("height", day, cm, "cm", row.get("datauuid") or f"height:{day}", start=start, offset=parse_offset(row.get("time_offset")), device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def parse_bp(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    latest: dict[str, tuple[datetime, dict[str, str]]] = {}
    for path in paths:
        for row in export.rows(path, "blood_pressure"):
            start = parse_utc(row.get("start_time"))
            if start is None:
                continue
            day = local_day(start, parse_offset(row.get("time_offset")))
            prev = latest.get(day)
            if prev is None or start >= prev[0]:
                latest[day] = (start, row)
    out = []
    for day, (start, row) in latest.items():
        sys = number(row.get("systolic"))
        dia = number(row.get("diastolic"))
        offset = parse_offset(row.get("time_offset"))
        uuid = row.get("datauuid") or f"bp:{day}"
        extra = {"pulse": number(row.get("pulse"))}
        if sys is not None and wanted("bp_sys", day, only, since):
            out.append(point("bp_sys", day, sys, "mmHg", f"bp_sys:{uuid}", start=start, offset=offset, values=extra, device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
        if dia is not None and wanted("bp_dia", day, only, since):
            out.append(point("bp_dia", day, dia, "mmHg", f"bp_dia:{uuid}", start=start, offset=offset, values=extra, device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def parse_glucose(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    latest: dict[str, tuple[datetime, dict[str, str]]] = {}
    for path in paths:
        for row in export.rows(path, "blood_glucose"):
            start = parse_utc(row.get("start_time"))
            mmol = number(row.get("glucose"))
            if start is None or mmol is None:
                continue
            day = local_day(start, parse_offset(row.get("time_offset")))
            prev = latest.get(day)
            if prev is None or start >= prev[0]:
                latest[day] = (start, row)
    out = []
    for day, (start, row) in latest.items():
        if not wanted("glucose", day, only, since):
            continue
        mmol = number(row.get("glucose"))
        if mmol is None:
            continue
        values = {
            "meal_type": row.get("meal_type", ""),
            "meal_time": row.get("meal_time", ""),
            "measurement_type": row.get("measurement_type", ""),
        }
        out.append(point("glucose", day, round(mmol * MG_DL_PER_MMOL, 3), "mg/dL", row.get("datauuid") or f"glucose:{day}", start=start, offset=parse_offset(row.get("time_offset")), values=values, device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def parse_spo2(export: Export, paths: list[Path], daily_paths: list[Path], only: set[str] | None, since: str | None, invalid: dict[str, int] | None = None) -> list[dict[str, Any]]:
    latest: dict[str, tuple[datetime, float, dict[str, str]]] = {}
    for path in paths:
        for row in export.rows(path, "oxygen_saturation"):
            start = parse_utc(row.get("start_time"))
            spo2 = number(row.get("spo2"))
            if start is None or spo2 is None:
                continue
            if spo2 < 70 or spo2 > 100:
                note_invalid(invalid, "oxygen_sat")
                continue
            day = local_day(start, parse_offset(row.get("time_offset")))
            prev = latest.get(day)
            if prev is None or start >= prev[0]:
                latest[day] = (start, spo2, row)
    for path in daily_paths:
        for row in export.rows(path, "vitals.daily"):
            day = day_time_local(row.get("day_time"))
            spo2 = number(row.get("spo2_average"))
            if day is None or spo2 is None or day in latest:
                continue
            if spo2 < 70 or spo2 > 100:
                note_invalid(invalid, "oxygen_sat")
                continue
            latest[day] = (parse_utc(row.get("day_time")) or datetime.strptime(day, "%Y-%m-%d"), spo2, row)
    out = []
    for day, (start, spo2, row) in latest.items():
        if not wanted("oxygen_sat", day, only, since):
            continue
        out.append(point("oxygen_sat", day, spo2, "%", row.get("datauuid") or f"oxygen_sat:{day}", start=start, offset=parse_offset(row.get("time_offset")), device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def parse_heart(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    stats: dict[str, list[float]] = {}
    meta: dict[str, dict[str, str]] = {}
    for path in paths:
        kind = "heart_rate"
        for row in export.rows(path, kind):
            start = parse_utc(row.get("start_time"))
            bpm = number(row.get("heart_rate"))
            if start is None or bpm is None or bpm < 20 or bpm > 250:
                continue
            day = local_day(start, parse_offset(row.get("time_offset")))
            if not wanted("heart_rate", day, only, since):
                continue
            bucket = stats.setdefault(day, [bpm, bpm, 0.0, 0.0])
            bucket[0] = min(bucket[0], number(row.get("min")) or bpm)
            bucket[1] = max(bucket[1], number(row.get("max")) or bpm)
            bucket[2] += bpm
            bucket[3] += 1
            meta[day] = row
    out = []
    for day, (low, high, total, count) in stats.items():
        if count <= 0:
            continue
        row = meta[day]
        start = parse_utc(row.get("start_time"))
        out.append(point("heart_rate", day, round(total / count, 2), "bpm", f"heart_rate:{day}", start=start, offset=parse_offset(row.get("time_offset")), values={"min": low, "max": high, "avg": round(total / count, 2), "samples": int(count)}, device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def parse_resting(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    # The dashboard stores resting heart rate as its own sample. It does not
    # derive one from the day's heart-rate stream, so only shr_average is used.
    out = []
    for path in paths:
        for row in export.rows(path, "vitals.daily"):
            day = day_time_local(row.get("day_time"))
            bpm = number(row.get("shr_average"))
            if day is None or bpm is None or not wanted("resting_hr", day, only, since):
                continue
            out.append(point("resting_hr", day, bpm, "bpm", f"resting_hr:{day}", offset=0, device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def median(values: list[float]) -> float:
    ordered = sorted(values)
    mid = len(ordered) // 2
    if len(ordered) % 2:
        return ordered[mid]
    return (ordered[mid - 1] + ordered[mid]) / 2


def parse_hrv(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    windows: dict[str, list[float]] = defaultdict(list)
    meta: dict[str, dict[str, str]] = {}
    for path in paths:
        for row in export.rows(path, "hrv"):
            uuid = row.get("datauuid", "")
            offset = parse_offset(row.get("time_offset"))
            payload = export.json_for(uuid)
            bins = payload if isinstance(payload, list) else []
            samples: list[tuple[datetime, float]] = []
            if bins == []:
                start = parse_utc(row.get("start_time"))
                rmssd = number(row.get("rmssd") or row.get("binning_data"))
                if start is not None and rmssd is not None:
                    samples.append((start, rmssd))
            else:
                for item in bins:
                    if not isinstance(item, dict):
                        continue
                    rmssd = number(item.get("rmssd"))
                    start_ms = item.get("start_time")
                    if rmssd is None or not isinstance(start_ms, (int, float)):
                        continue
                    start = datetime.fromtimestamp(float(start_ms) / 1000, tz=timezone.utc).replace(tzinfo=None)
                    if start < EARLIEST:
                        continue
                    samples.append((start, rmssd))
            for start, rmssd in samples:
                if rmssd > 200:
                    continue
                day = local_day(start, offset)
                windows[day].append(rmssd)
                meta[day] = row
    out = []
    for day, values in windows.items():
        if not values or not wanted("hrv", day, only, since):
            continue
        row = meta[day]
        out.append(point("hrv", day, round(median(values), 2), "ms", f"hrv:{day}", offset=parse_offset(row.get("time_offset")), device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def union_minutes(intervals: list[tuple[datetime, datetime]]) -> float:
    if not intervals:
        return 0.0
    ordered = sorted(intervals, key=lambda pair: pair[0])
    start, end = ordered[0]
    total = 0.0
    for nxt_start, nxt_end in ordered[1:]:
        if nxt_start <= end:
            if nxt_end > end:
                end = nxt_end
            continue
        total += (end - start).total_seconds() / 60
        start, end = nxt_start, nxt_end
    total += (end - start).total_seconds() / 60
    return total


def parse_sleep(export: Export, by_kind: dict[str, list[Path]], only: set[str] | None, since: str | None, invalid: dict[str, int] | None = None) -> list[dict[str, Any]]:
    sessions: list[dict[str, Any]] = []
    for kind in ("sleep", "sleep_combined"):
        for path in by_kind.get(kind, []):
            for row in export.rows(path, kind):
                start = parse_utc(row.get("start_time"))
                end = parse_utc(row.get("end_time"))
                if start is None or end is None or end <= start:
                    continue
                minutes = (end - start).total_seconds() / 60
                if minutes > SLEEP_MAX_MIN:
                    note_invalid(invalid, "sleep")
                    continue
                offset = parse_offset(row.get("time_offset"))
                sessions.append({"start": start, "end": end, "offset": offset, "row": row, "id": row.get("datauuid", "")})
    stages_by_sleep: dict[str, dict[str, float]] = defaultdict(lambda: {"deep_min": 0.0, "light_min": 0.0, "rem_min": 0.0, "awake_min": 0.0})
    stage_map = {"40001": "awake_min", "40002": "light_min", "40003": "deep_min", "40004": "rem_min"}
    for path in by_kind.get("sleep_stage", []):
        for row in export.rows(path, "sleep_stage"):
            start = parse_utc(row.get("start_time"))
            end = parse_utc(row.get("end_time"))
            key = stage_map.get(str(row.get("stage", "")).strip())
            sleep_id = row.get("sleep_id", "")
            if start is None or end is None or key is None or sleep_id == "":
                continue
            minutes = (end - start).total_seconds() / 60
            if minutes > 0:
                stages_by_sleep[sleep_id][key] += minutes

    by_day: dict[str, list[dict[str, Any]]] = defaultdict(list)
    for session in sessions:
        day = local_day(session["end"], session["offset"])
        by_day[day].append(session)

    out: list[dict[str, Any]] = []
    for day, group in by_day.items():
        if not wanted("sleep", day, only, since):
            continue
        minutes = union_minutes([(s["start"], s["end"]) for s in group])
        # The dashboard stores one sleep total per day. Session copies of the
        # same night would be counted again if they were imported beside it.
        kept = collapse_sleep(group, stages_by_sleep)
        stages = {"deep_min": 0.0, "light_min": 0.0, "rem_min": 0.0, "awake_min": 0.0}
        for session in kept:
            for key, value in stages_by_sleep.get(session["id"], {}).items():
                stages[key] += value
        row = kept[0]["row"]
        out.append(point("sleep", day, round(minutes, 2), "min", f"sleep:{day}", start=min(s["start"] for s in group), end=max(s["end"] for s in group), offset=group[0]["offset"], values=stages, device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def collapse_sleep(group: list[dict[str, Any]], stages_by_sleep: dict[str, dict[str, float]]) -> list[dict[str, Any]]:
    ordered = sorted(group, key=lambda session: (session["start"], session["end"]))
    kept: list[dict[str, Any]] = []
    for session in ordered:
        replaced = False
        for index, other in enumerate(kept):
            if session["start"] < other["end"] and other["start"] < session["end"]:
                if sleep_rank(session, stages_by_sleep) > sleep_rank(other, stages_by_sleep):
                    kept[index] = session
                replaced = True
                break
        if not replaced:
            kept.append(session)
    return kept


def sleep_rank(session: dict[str, Any], stages_by_sleep: dict[str, dict[str, float]]) -> tuple[int, int, float]:
    stages = stages_by_sleep.get(session["id"], {})
    staged = 1 if sum(stages.values()) > 0 else 0
    native = 1 if session["row"].get("pkg_name") == SAMSUNG_PKG else 0
    length = (session["end"] - session["start"]).total_seconds()
    return (staged, native, length)


def parse_snoring(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    totals: dict[str, float] = defaultdict(float)
    meta: dict[str, dict[str, str]] = {}
    for path in paths:
        for row in export.rows(path, "sleep_snoring"):
            start = parse_utc(row.get("start_time"))
            duration = number(row.get("duration"))
            if start is None or duration is None:
                continue
            day = local_day(start, parse_offset(row.get("time_offset")))
            minutes = duration / 60000.0
            if minutes <= 0:
                continue
            totals[day] += minutes
            meta[day] = row
    out = []
    for day, minutes in totals.items():
        if minutes <= 0 or not wanted("snoring_min", day, only, since):
            continue
        row = meta[day]
        out.append(point("snoring_min", day, round(minutes, 2), "min", f"snoring:{day}", offset=parse_offset(row.get("time_offset")), device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def parse_apnea(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    out = []
    for path in paths:
        for row in export.rows(path, "sleep_apnea"):
            start = parse_utc(row.get("start_time"))
            result = number(row.get("result"))
            if start is None or result is None:
                continue
            day = local_day(start, parse_offset(row.get("time_offset")))
            if not wanted("sleep_apnea", day, only, since):
                continue
            out.append(point("sleep_apnea", day, result, "result", row.get("datauuid") or f"sleep_apnea:{day}", start=start, offset=parse_offset(row.get("time_offset")), device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def parse_steps(export: Export, trend_paths: list[Path], ped_paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    chosen: dict[str, tuple[datetime, float, dict[str, str]]] = {}
    for path in trend_paths:
        for row in export.rows(path, "step_daily_trend"):
            if str(row.get("source_type", "")).strip() != "-2":
                continue
            day = day_time_local(row.get("day_time"))
            count = number(row.get("count"))
            updated = parse_utc(row.get("update_time")) or parse_utc(row.get("create_time")) or datetime.min
            if day is None or count is None:
                continue
            prev = chosen.get(day)
            if prev is None or updated >= prev[0]:
                chosen[day] = (updated, count, row)
    for path in ped_paths:
        for row in export.rows(path, "pedometer_day_summary"):
            day = day_time_local(row.get("day_time"))
            count = number(row.get("step_count") or row.get("count"))
            if day is None or count is None or day in chosen:
                continue
            chosen[day] = (parse_utc(row.get("update_time")) or datetime.min, count, row)
    out = []
    for day, (_updated, count, row) in chosen.items():
        if not wanted("steps", day, only, since):
            continue
        out.append(point("steps", day, count, "count", f"steps:{day}", device=row.get("deviceuuid", ""), pkg=row.get("pkg_name") or row.get("source_pkg_name", "")))
    return out


def overlap_share(a_start: datetime, a_end: datetime, b_start: datetime, b_end: datetime) -> float:
    shared = (min(a_end, b_end) - max(a_start, b_start)).total_seconds()
    shorter = min((a_end - a_start).total_seconds(), (b_end - b_start).total_seconds())
    if shared <= 0 or shorter <= 0:
        return 0.0
    return shared / shorter


def dedupe_exercise(sessions: list[dict[str, Any]]) -> list[dict[str, Any]]:
    ordered = sorted(sessions, key=lambda session: (0 if session["pkg"] == SAMSUNG_PKG else 1, session["start"]))
    kept: list[dict[str, Any]] = []
    for session in ordered:
        duplicate = False
        for other in kept:
            if session["pkg"] != other["pkg"] and overlap_share(session["start"], session["end"], other["start"], other["end"]) > 0.8:
                duplicate = True
                break
        if not duplicate:
            kept.append(session)
    return kept


def parse_exercise(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    sessions: list[dict[str, Any]] = []
    for path in paths:
        for row in export.rows(path, "exercise"):
            start = parse_utc(row.get("start_time"))
            end = parse_utc(row.get("end_time"))
            if start is None:
                continue
            offset = parse_offset(row.get("time_offset"))
            if end is None:
                duration = number(row.get("duration")) or 0
                end = start + timedelta(milliseconds=duration)
            if end <= start:
                continue
            day = local_day(start, offset)
            if not wanted("exercise", day, only, since) and not wanted("exercise_min", day, only, since):
                continue
            code = int(number(row.get("exercise_type") or row.get("activity_type")) or 0)
            name = EXERCISE.get(code, f"exercise_{code}")
            minutes = (end - start).total_seconds() / 60
            uuid = row.get("datauuid") or f"exercise:{start.isoformat()}"
            sessions.append({
                "day": day,
                "start": start,
                "end": end,
                "offset": offset,
                "minutes": minutes,
                "uuid": uuid,
                "pkg": row.get("pkg_name", ""),
                "row": row,
                "values": {
                    "activity": name,
                    "title": name.replace("_", " "),
                    "calories": number(row.get("calorie") or row.get("total_calorie")),
                    "distance": number(row.get("distance")),
                    "mean_heart_rate": number(row.get("mean_heart_rate")),
                    "max_heart_rate": number(row.get("max_heart_rate")),
                },
            })
    kept = dedupe_exercise(sessions)
    out = []
    by_day: dict[str, list[dict[str, Any]]] = defaultdict(list)
    for session in kept:
        by_day[session["day"]].append(session)
        if wanted("exercise", session["day"], only, since):
            row = session["row"]
            out.append(point("exercise", session["day"], session["minutes"], "min", session["uuid"], start=session["start"], end=session["end"], offset=session["offset"], values=session["values"], device=row.get("deviceuuid", ""), pkg=session["pkg"]))
    for day, group in by_day.items():
        if not wanted("exercise_min", day, only, since):
            continue
        row = group[0]["row"]
        minutes = union_minutes([(session["start"], session["end"]) for session in group])
        out.append(point("exercise_min", day, round(minutes, 2), "min", f"exercise_min:{day}", device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def parse_water(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    totals: dict[str, float] = defaultdict(float)
    meta: dict[str, dict[str, str]] = {}
    for path in paths:
        for row in export.rows(path, "water_intake"):
            start = parse_utc(row.get("start_time"))
            amount = number(row.get("amount"))
            if start is None or amount is None:
                continue
            day = local_day(start, parse_offset(row.get("time_offset")))
            totals[day] += amount
            meta[day] = row
    out = []
    for day, ml in totals.items():
        if not wanted("hydration", day, only, since):
            continue
        row = meta[day]
        out.append(point("hydration", day, ml, "ml", f"hydration:{day}", device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def parse_resp(export: Export, paths: list[Path], only: set[str] | None, since: str | None) -> list[dict[str, Any]]:
    out = []
    for path in paths:
        for row in export.rows(path, "vitals.daily"):
            day = day_time_local(row.get("day_time"))
            rate = number(row.get("respiratory_rate_average"))
            if day is None or rate is None or not wanted("resp_rate", day, only, since):
                continue
            out.append(point("resp_rate", day, rate, "brpm", f"resp_rate:{day}", device=row.get("deviceuuid", ""), pkg=row.get("pkg_name", "")))
    return out


def open_export(path: Path) -> tuple[Path, tempfile.TemporaryDirectory[str] | None]:
    if path.is_dir():
        return path, None
    if path.is_file() and zipfile.is_zipfile(path):
        tmp = tempfile.TemporaryDirectory(prefix="samsung-health-")
        with zipfile.ZipFile(path) as archive:
            archive.extractall(tmp.name)
        return Path(tmp.name), tmp
    raise SystemExit("Give a Samsung Health export folder or zip.")


def post_batch(base: str, token: str, points: list[dict[str, Any]], dry: bool) -> dict[str, Any]:
    body = json.dumps({"source": SOURCE, "authority": AUTHORITY, "dry_run": dry, "points": points}).encode("utf-8")
    req = urllib.request.Request(
        base.rstrip("/") + "/api/v1/health/import",
        data=body,
        method="POST",
        headers={"Authorization": "Bearer " + token, "Content-Type": "application/json", "Accept": "application/json"},
    )
    delay = 1.0
    last_error = "import failed"
    for _attempt in range(5):
        try:
            with urllib.request.urlopen(req, timeout=60) as response:
                return json.loads(response.read().decode("utf-8"))
        except urllib.error.HTTPError as err:
            last_error = f"HTTP {err.code}"
            if err.code < 500 and err.code != 429:
                detail = err.read().decode("utf-8", "replace")
                raise SystemExit(f"Import refused ({err.code}): {detail[:300]}")
        except urllib.error.URLError as err:
            last_error = str(err.reason)
        time.sleep(delay)
        delay *= 2
    raise SystemExit(last_error)


def merge_counts(into: dict[str, dict[str, Any]], chunk: dict[str, Any]) -> None:
    metrics = chunk.get("metrics") or {}
    if not isinstance(metrics, dict):
        return
    for name, row in metrics.items():
        if not isinstance(row, dict):
            continue
        dest = into.setdefault(name, {"inserted": 0, "updated": 0, "skipped_hc_or_manual": 0, "skipped_duplicate": 0, "invalid": 0, "first_day": None, "last_day": None})
        for key in ("inserted", "updated", "skipped_hc_or_manual", "skipped_duplicate", "invalid"):
            dest[key] = int(dest[key]) + int(row.get(key) or 0)
        first = row.get("first_day")
        last = row.get("last_day")
        if isinstance(first, str) and (dest["first_day"] is None or first < dest["first_day"]):
            dest["first_day"] = first
        if isinstance(last, str) and (dest["last_day"] is None or last > dest["last_day"]):
            dest["last_day"] = last


def local_summary(points: list[dict[str, Any]], invalid: dict[str, int]) -> dict[str, dict[str, Any]]:
    summary: dict[str, dict[str, Any]] = {}
    for point in points:
        metric = str(point["metric"])
        row = summary.setdefault(metric, {"count": 0, "invalid": 0, "first_day": None, "last_day": None})
        row["count"] += 1
        day = str(point["day"])
        if row["first_day"] is None or day < row["first_day"]:
            row["first_day"] = day
        if row["last_day"] is None or day > row["last_day"]:
            row["last_day"] = day
    for metric, count in invalid.items():
        row = summary.setdefault(metric, {"count": 0, "invalid": 0, "first_day": None, "last_day": None})
        row["invalid"] = count
    return summary


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Import a Samsung Health export into Life-Dashboard.")
    parser.add_argument("export", help="Export folder or the original zip")
    parser.add_argument("--dry-run", action="store_true")
    parser.add_argument("--summary-only", action="store_true")
    parser.add_argument("--base-url", default="http://127.0.0.1")
    parser.add_argument("--token-env", default="LIFEDASH_TOKEN")
    parser.add_argument("--only", default="")
    parser.add_argument("--since", default="")
    args = parser.parse_args(argv)
    only = {item.strip() for item in args.only.split(",") if item.strip()} or None
    since = args.since.strip() or None
    if since is not None and (len(since) != 10 or since[4] != "-" or since[7] != "-"):
        raise SystemExit("Use --since YYYY-MM-DD.")
    root, tmp = open_export(Path(args.export))
    try:
        invalid: dict[str, int] = {}
        points = parse_export(root, only, since, invalid)
        if args.summary_only:
            json.dump(local_summary(points, invalid), sys.stdout, indent=2, sort_keys=True)
            sys.stdout.write("\n")
            return 0
        token = os.environ.get(args.token_env, "")
        if token == "":
            raise SystemExit(f"Set {args.token_env} to an admin token with health:write.")
        summary: dict[str, dict[str, Any]] = {}
        for i in range(0, len(points), BATCH):
            merge_counts(summary, post_batch(args.base_url, token, points[i : i + BATCH], args.dry_run))
        for metric, count in invalid.items():
            row = summary.setdefault(metric, {"inserted": 0, "updated": 0, "skipped_hc_or_manual": 0, "skipped_duplicate": 0, "invalid": 0, "first_day": None, "last_day": None})
            row["invalid"] = int(row["invalid"]) + count
        json.dump(summary, sys.stdout, indent=2, sort_keys=True)
        sys.stdout.write("\n")
    finally:
        if tmp is not None:
            tmp.cleanup()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
