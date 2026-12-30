"""Job logs carry local time, because the dashboard reads them that way."""
from datetime import datetime, timezone

import pytest

from lifedash.config import Config
from lifedash.log import job_stamp

NOON = datetime(2026, 12, 30, 12, 0, tzinfo=timezone.utc)


@pytest.mark.parametrize(
    ("values", "expected"),
    [({}, "2026-12-30 06:00:00"), ({"APP_TIMEZONE": "Europe/Paris"}, "2026-12-30 13:00:00")],
)
def test_the_stamp_is_in_the_app_timezone(values, expected):
    assert job_stamp(NOON, Config(values)) == expected


def test_an_unknown_zone_does_not_stop_the_job():
    assert len(job_stamp(NOON, Config({"APP_TIMEZONE": "No/Such"}))) == 19
