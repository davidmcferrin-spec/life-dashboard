<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Dashboard\Calendar\Ics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IcsTest extends TestCase
{
    /** @return list<array{title: string, location: string, start: DateTimeImmutable, end: DateTimeImmutable, all_day: bool}> */
    private static function read(string $lines, string $from = '2027-01-01', string $to = '2027-04-01', string $head = ''): array
    {
        $zone = new DateTimeZone('America/Chicago');

        return Ics::events("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . $head . str_replace("\n", "\r\n", $lines) . "\r\nEND:VCALENDAR\r\n", new DateTimeImmutable($from, $zone), new DateTimeImmutable($to, $zone), $zone);
    }

    private static function event(string $lines): string
    {
        return "BEGIN:VEVENT\nUID:one\nSUMMARY:Standup\n" . $lines . "\nEND:VEVENT";
    }

    /** @return list<string> */
    private static function days(string $lines): array
    {
        return array_map(static fn (array $one): string => $one['start']->format('m-d'), self::read(self::event($lines)));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function rules(): array
    {
        return [
            'every other week on two days' => ['RRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;COUNT=5', ['01-04', '01-06', '01-18', '01-20', '02-01']],
            'the second Tuesday' => ["RRULE:FREQ=MONTHLY;BYDAY=2TU;UNTIL=20270320T000000Z", ['01-04', '01-12', '02-09', '03-09']],
            'the last weekday of the month' => ['RRULE:FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1', ['01-04', '01-29', '02-26', '03-31']],
            'the last day of the month' => ['RRULE:FREQ=MONTHLY;BYMONTHDAY=-1', ['01-04', '01-31', '02-28', '03-31']],
            'a skipped day' => ["RRULE:FREQ=DAILY;COUNT=4\nEXDATE;TZID=America/New_York:20270105T093000,20270106T093000", ['01-04', '01-07']],
            'an added day' => ['RDATE;TZID=America/New_York:20270210T093000', ['01-04', '02-10']],
            'one event' => ['STATUS:CONFIRMED', ['01-04']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('rules')]
    public function testRepeats(string $rule, array $expected): void
    {
        self::assertSame($expected, self::days("DTSTART;TZID=America/New_York:20270104T093000\nDTEND;TZID=America/New_York:20270104T100000\n" . $rule));
    }

    public function testARepeatKeepsItsClockTimeAcrossDaylightSaving(): void
    {
        $found = self::read(self::event("DTSTART;TZID=America/Chicago:20270310T090000\nDURATION:PT45M\nRRULE:FREQ=WEEKLY;COUNT=2"));
        self::assertSame(['09:00 -06:00', '09:00 -05:00'], array_map(static fn (array $one): string => $one['start']->format('H:i P'), $found));
        self::assertSame('09:45', $found[1]['end']->format('H:i'));
    }

    public function testAMovedTimeReplacesTheUsualOneAndACanceledOneGoes(): void
    {
        $base = self::event("DTSTART;TZID=America/Chicago:20270104T090000\nDURATION:PT1H\nRRULE:FREQ=WEEKLY;COUNT=3");
        $moved = "\nBEGIN:VEVENT\nUID:one\nSUMMARY:Standup moved\nRECURRENCE-ID;TZID=America/Chicago:20270111T090000\nDTSTART;TZID=America/Chicago:20270112T140000\nDURATION:PT1H\nEND:VEVENT";
        $gone = "\nBEGIN:VEVENT\nUID:one\nRECURRENCE-ID:20270118T150000Z\nDTSTART:20270118T150000Z\nSTATUS:CANCELLED\nEND:VEVENT";
        self::assertSame(['Standup 01-04 09:00', 'Standup moved 01-12 14:00'], array_map(static fn (array $one): string => $one['title'] . ' ' . $one['start']->format('m-d H:i'), self::read($base . $moved . $gone)));
    }

    public function testWholeDaysAndAnEventThatBeganBefore(): void
    {
        $found = self::read(self::event("DTSTART;VALUE=DATE:20261230\nDTEND;VALUE=DATE:20270103"));
        self::assertTrue($found[0]['all_day']);
        self::assertSame(['2026-12-30', '2027-01-03'], [$found[0]['start']->format('Y-m-d'), $found[0]['end']->format('Y-m-d')]);
        self::assertSame([], self::read(self::event("DTSTART;VALUE=DATE:20261230\nDTEND;VALUE=DATE:20270101")));
        self::assertSame(['02-14'], self::days("DTSTART;VALUE=DATE:20200214\nRRULE:FREQ=YEARLY"));
    }

    public function testNamesFoldedLinesAndAlarms(): void
    {
        $found = self::read("BEGIN:VEVENT\nDTSTART;TZID=\"Eastern Standard Time\":20270104T093000\nSUMMARY:Lunch\\, then a very lo\n ng walk\nLOCATION:Room 1\\nFloor 2\nBEGIN:VALARM\nSUMMARY:Reminder\nDTSTART:20200101T000000Z\nEND:VALARM\nEND:VEVENT");
        self::assertSame(['Lunch, then a very long walk', 'Room 1 Floor 2'], [$found[0]['title'], $found[0]['location']]);
        self::assertSame('2027-01-04T09:30:00-05:00', $found[0]['start']->format(DATE_ATOM));
    }

    public function testATimeWithNoZoneUsesTheCalendarsZone(): void
    {
        $found = self::read(self::event('DTSTART:20270104T093000'), head: "X-WR-TIMEZONE:Europe/London\r\n");
        self::assertSame('Europe/London', $found[0]['start']->getTimezone()->getName());
    }

    public function testBrokenTextIsSkippedNotThrown(): void
    {
        self::assertSame([], self::read(self::event('DTSTART:20271345T990000')));
        self::assertCount(1, self::read(self::event("DTSTART:20270104T093000Z\nRRULE:FREQ=FORTNIGHTLY;UNTIL=soon\nDURATION:P\nEXDATE:never")));
        self::assertCount(1, self::read(self::event("DTSTART:20270104T093000Z\nRRULE:FREQ=MONTHLY;BYMONTH=2;BYMONTHDAY=31")));
        self::assertFalse(Ics::looksRight('<!doctype html><title>Sign in</title>'));
        self::assertTrue(Ics::looksRight("\xEF\xBB\xBFBEGIN:VCALENDAR\n"));
    }
}
