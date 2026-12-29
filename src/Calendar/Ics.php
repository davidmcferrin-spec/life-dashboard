<?php

declare(strict_types=1);

namespace Dashboard\Calendar;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Reads an iCalendar file (RFC 5545) and lists every time an event happens in a window.
 * It covers what Google, Outlook, iCloud, Nextcloud, and Home Assistant write: repeats by day, week,
 * month, and year, with skipped, added, and moved ones. An hourly repeat shows only its first time.
 */
final class Ics
{
    /** A feed that repeats without end stops at the window. This stops one that never reaches it. */
    private const MAX_PERIODS = 40000;

    private const DAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

    /**
     * @param DateTimeZone $zone for a time that names no zone, and for whole days
     * @return list<array{title: string, location: string, start: DateTimeImmutable, end: DateTimeImmutable, all_day: bool}>
     */
    public static function events(string $text, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeZone $zone, int $limit = 5000): array
    {
        $parsed = self::parse($text);
        $home = self::zone($parsed['zone'], $zone);
        $series = [];
        $moved = [];
        foreach ($parsed['events'] as $event) {
            $start = self::time($event['DTSTART'][0] ?? null, $home, $zone);
            if ($start === null) {
                continue;
            }
            $uid = $event['UID'][0]['value'] ?? '';
            $one = ['event' => $event, 'start' => $start['at'], 'day' => $start['day'], 'length' => self::length($event, $start, $home, $zone)];
            $was = self::time($event['RECURRENCE-ID'][0] ?? null, $home, $zone);
            if ($was !== null && $uid !== '') {
                $moved[$uid][self::key($was['at'], $start['day'] && $was['day'])] = $one;
            } else {
                $series[] = $one + ['uid' => $uid];
            }
        }
        $out = [];
        foreach ($series as $one) {
            $instead = $one['uid'] === '' ? [] : ($moved[$one['uid']] ?? []);
            foreach (self::times($one['event'], $one['start'], $one['day'], $from->sub($one['length']), $to, $home, $zone) as $at) {
                if (!isset($instead[self::key($at, $one['day'])])) {
                    self::keep($out, $one, $at, $from, $to);
                }
            }
        }
        foreach ($moved as $list) {
            foreach ($list as $one) {
                self::keep($out, $one, $one['start'], $from, $to);
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['start'], $a['title']] <=> [$b['start'], $b['title']]);

        return array_slice($out, 0, $limit);
    }

    /** Whether this is a calendar at all, and not a sign-in page. */
    public static function looksRight(string $text): bool
    {
        return preg_match('/^\s*(?:\xEF\xBB\xBF)?BEGIN:VCALENDAR/i', $text) === 1;
    }

    /**
     * @param list<array<string, mixed>> $out
     * @param array<string, mixed> $one
     */
    private static function keep(array &$out, array $one, DateTimeImmutable $at, DateTimeImmutable $from, DateTimeImmutable $to): void
    {
        if (strtoupper($one['event']['STATUS'][0]['value'] ?? '') === 'CANCELLED') {
            return;
        }
        $end = $at->add($one['length']);
        if ($at >= $to || ($end <= $from && $at < $from)) {
            return;
        }
        $title = self::text($one['event']['SUMMARY'][0]['value'] ?? '');
        $out[] = [
            'title' => $title === '' ? 'Busy' : $title,
            'location' => self::text($one['event']['LOCATION'][0]['value'] ?? ''),
            'start' => $at,
            'end' => $end,
            'all_day' => $one['day'],
        ];
    }

    /** @return array{zone: string, events: list<array<string, list<array{value: string, params: array<string, string>}>>>} */
    private static function parse(string $text): array
    {
        $text = (string) preg_replace('/\r?\n[ \t]/', '', $text);
        $zone = '';
        $events = [];
        $event = null;
        $inside = 0;
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            // NAME;PARAM="a:b";PARAM=c:value
            if (preg_match('/^([A-Za-z0-9-]+)((?:;[A-Za-z0-9-]+=(?:"[^"]*"|[^;:"]*)(?:,(?:"[^"]*"|[^;:",]*))*)*):(.*)$/s', $line, $m) !== 1) {
                continue;
            }
            $name = strtoupper($m[1]);
            $value = $m[3];
            if ($name === 'BEGIN') {
                if ($event !== null) {
                    $inside++;
                } elseif (strtoupper(trim($value)) === 'VEVENT') {
                    $event = [];
                }
            } elseif ($name === 'END') {
                if ($inside > 0) {
                    $inside--;
                } elseif ($event !== null) {
                    $events[] = $event;
                    $event = null;
                }
            } elseif ($event !== null) {
                if ($inside === 0) {
                    $params = [];
                    preg_match_all('/;([A-Za-z0-9-]+)=("[^"]*"|[^;]*)/', $m[2], $found, PREG_SET_ORDER);
                    foreach ($found as $pair) {
                        $params[strtoupper($pair[1])] = trim($pair[2], '"');
                    }
                    $event[$name][] = ['value' => $value, 'params' => $params];
                }
            } elseif ($name === 'X-WR-TIMEZONE') {
                $zone = trim($value);
            }
        }

        return ['zone' => $zone, 'events' => $events];
    }

    /**
     * Every start of one event before $to. Ones before $from are left out when that is cheap to know.
     *
     * @param array<string, list<array{value: string, params: array<string, string>}>> $event
     * @return list<DateTimeImmutable>
     */
    private static function times(array $event, DateTimeImmutable $start, bool $day, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeZone $home, DateTimeZone $zone): array
    {
        $out = [self::key($start, $day) => $start];
        foreach ($event['RRULE'] ?? [] as $rule) {
            foreach (self::repeat($rule['value'], $start, $day, $from, $to) as $at) {
                $out[self::key($at, $day)] = $at;
            }
        }
        foreach (['RDATE' => true, 'EXDATE' => false] as $name => $add) {
            foreach ($event[$name] ?? [] as $row) {
                foreach (explode(',', $row['value']) as $value) {
                    $at = self::time(['value' => explode('/', $value)[0]] + $row, $home, $zone);
                    if ($at === null) {
                        continue;
                    }
                    // A whole day skips the time of that day too.
                    $key = self::key($at['at'], $day || $at['day']);
                    if ($add) {
                        $out[$key] = $at['at'];
                    } elseif ($at['day'] && !$day) {
                        $out = array_filter($out, static fn (DateTimeImmutable $one): bool => $one->format('Ymd') !== $key);
                    } else {
                        unset($out[$key]);
                    }
                }
            }
        }

        return array_values($out);
    }

    /** @return list<DateTimeImmutable> */
    private static function repeat(string $text, DateTimeImmutable $start, bool $day, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $rule = [];
        foreach (explode(';', strtoupper(trim($text))) as $part) {
            [$name, $value] = explode('=', $part, 2) + [1 => ''];
            $rule[$name] = $value;
        }
        $freq = $rule['FREQ'] ?? '';
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            return [];
        }
        $every = max(1, (int) ($rule['INTERVAL'] ?? 1));
        $count = isset($rule['COUNT']) ? (int) $rule['COUNT'] : null;
        $until = null;
        if (preg_match('/^(\d{8})(T\d{6}(Z?))?$/', $rule['UNTIL'] ?? '', $m) === 1) {
            $until = ($m[2] ?? '') === '' || $day
                ? new DateTimeImmutable($m[1] . ' 23:59:59', $start->getTimezone())
                : new DateTimeImmutable($rule['UNTIL'], $m[3] === 'Z' ? new DateTimeZone('UTC') : $start->getTimezone());
        }
        $numbers = static fn (string $name): array => array_values(array_filter(array_map('intval', explode(',', $rule[$name] ?? ''))));
        $by = [
            'months' => $numbers('BYMONTH'), 'monthdays' => $numbers('BYMONTHDAY'), 'yeardays' => $numbers('BYYEARDAY'), 'pos' => $numbers('BYSETPOS'), 'weeks' => $numbers('BYWEEKNO'),
            'days' => [], 'freq' => $freq, 'wkst' => self::DAYS[$rule['WKST'] ?? 'MO'] ?? 1,
        ];
        foreach (array_filter(explode(',', $rule['BYDAY'] ?? '')) as $one) {
            if (preg_match('/^([+-]?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/', $one, $m) === 1) {
                $by['days'][] = [(int) $m[1], self::DAYS[$m[2]]];
            }
        }
        // Work on plain dates. The clock time goes back on at the end, so it holds across a daylight saving change.
        $utc = new DateTimeZone('UTC');
        $first = new DateTimeImmutable($start->format('Y-m-d'), $utc);
        $anchor = match ($freq) {
            'WEEKLY' => $first->modify('-' . (((int) $first->format('N') - $by['wkst'] + 7) % 7) . ' days'),
            'MONTHLY' => $first->modify('first day of this month'),
            'YEARLY' => $first->setDate((int) $first->format('Y'), 1, 1),
            default => $first,
        };
        $step = ['DAILY' => 'days', 'WEEKLY' => 'weeks', 'MONTHLY' => 'months', 'YEARLY' => 'years'][$freq];
        $out = [];
        $seen = 0;
        for ($i = 0; $i < self::MAX_PERIODS; $i++) {
            $period = $anchor->modify('+' . $i * $every . ' ' . $step);
            if ($period->format('Y-m-d') > $to->format('Y-m-d') && $period > $to) {
                break;
            }
            foreach (self::inPeriod($period, $first, $by) as $date) {
                if ($date < $first) {
                    continue;
                }
                // The start counts as the first time, also when the rule would not have picked it.
                $seen = $seen === 0 && $date > $first ? 1 : $seen;
                $at = new DateTimeImmutable($date->format('Y-m-d') . ' ' . $start->format('H:i:s'), $start->getTimezone());
                if (($until !== null && $at > $until) || ($count !== null && $seen >= $count) || $at >= $to) {
                    return $out;
                }
                $seen++;
                if ($at >= $from) {
                    $out[] = $at;
                }
            }
        }

        return $out;
    }

    /**
     * The dates of one day, week, month, or year that a rule picks, in order.
     *
     * @param array<string, mixed> $by
     * @return list<DateTimeImmutable>
     */
    private static function inPeriod(DateTimeImmutable $period, DateTimeImmutable $first, array $by): array
    {
        $freq = $by['freq'];
        $days = match ($freq) {
            'WEEKLY' => 7,
            'MONTHLY' => (int) $period->format('t'),
            'YEARLY' => 365 + (int) $period->format('L'),
            default => 1,
        };
        // With nothing said about which day, it is the day the event started on.
        $plain = $by['days'] === [] && $by['monthdays'] === [] && $by['yeardays'] === [];
        $months = $by['months'];
        if ($freq === 'YEARLY' && $plain && $by['weeks'] === []) {
            $out = [];
            foreach ($months === [] ? [(int) $first->format('n')] : $months as $month) {
                if (checkdate($month, (int) $first->format('j'), (int) $period->format('Y'))) {
                    $out[] = $period->setDate((int) $period->format('Y'), $month, (int) $first->format('j'));
                }
            }
            sort($out);

            return self::positions($out, $by['pos']);
        }
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $i === 0 ? $period : $period->modify('+' . $i . ' days');
            $month = (int) $date->format('n');
            $of = (int) $date->format('j');
            $last = (int) $date->format('t');
            $week = (int) $date->format('N');
            if ($months !== [] && !in_array($month, $months, true)) {
                continue;
            }
            if ($by['weeks'] !== [] && !in_array((int) $date->format('W'), $by['weeks'], true)) {
                continue;
            }
            if ($by['yeardays'] !== []) {
                $year = 365 + (int) $date->format('L');
                $nth = (int) $date->format('z') + 1;
                if (!in_array($nth, $by['yeardays'], true) && !in_array($nth - $year - 1, $by['yeardays'], true)) {
                    continue;
                }
            }
            if ($by['monthdays'] !== [] && !in_array($of, $by['monthdays'], true) && !in_array($of - $last - 1, $by['monthdays'], true)) {
                continue;
            }
            if ($by['days'] !== []) {
                $hit = false;
                // "The second Tuesday" counts in the month, or in the year when no month is named.
                $inYear = $freq === 'YEARLY' && $months === [];
                $at = $inYear ? (int) $date->format('z') + 1 : $of;
                $size = $inYear ? 365 + (int) $date->format('L') : $last;
                foreach ($by['days'] as [$nth, $weekday]) {
                    $hit = $hit || ($weekday === $week && ($nth === 0 || $freq === 'WEEKLY' || $freq === 'DAILY'
                        || $nth === intdiv($at - 1, 7) + 1 || $nth === -(intdiv($size - $at, 7) + 1)));
                }
                if (!$hit) {
                    continue;
                }
            }
            if ($plain && (($freq === 'WEEKLY' && $week !== (int) $first->format('N')) || ($freq === 'MONTHLY' && $of !== (int) $first->format('j')))) {
                continue;
            }
            if ($plain && $freq === 'YEARLY' && $week !== (int) $first->format('N')) {
                continue;
            }
            $out[] = $date;
        }

        return self::positions($out, $by['pos']);
    }

    /**
     * @param list<DateTimeImmutable> $dates
     * @param list<int> $positions
     * @return list<DateTimeImmutable>
     */
    private static function positions(array $dates, array $positions): array
    {
        if ($positions === []) {
            return $dates;
        }
        $out = [];
        foreach ($dates as $i => $date) {
            if (in_array($i + 1, $positions, true) || in_array($i - count($dates), $positions, true)) {
                $out[] = $date;
            }
        }

        return $out;
    }

    /**
     * @param array<string, list<array{value: string, params: array<string, string>}>> $event
     * @param array{at: DateTimeImmutable, day: bool} $start
     */
    private static function length(array $event, array $start, DateTimeZone $home, DateTimeZone $zone): DateInterval
    {
        $end = self::time($event['DTEND'][0] ?? null, $home, $zone);
        if ($end !== null && $end['at'] > $start['at']) {
            // Whole days are counted as days, and anything else as elapsed time.
            return $start['day'] ? new DateInterval('P' . max(1, (int) $start['at']->diff($end['at'])->days) . 'D') : new DateInterval('PT' . ($end['at']->getTimestamp() - $start['at']->getTimestamp()) . 'S');
        }
        if (preg_match('/^\+?(P(?:\d+W)?(?:\d+D)?(?:T(?:\d+H)?(?:\d+M)?(?:\d+S)?)?)$/', trim($event['DURATION'][0]['value'] ?? ''), $m) === 1) {
            try {
                return new DateInterval($m[1]);
            } catch (\Exception) {
                // "P" alone names no length.
            }
        }

        return new DateInterval($start['day'] ? 'P1D' : 'PT0S');
    }

    /**
     * @param array{value: string, params?: array<string, string>}|null $row
     * @return array{at: DateTimeImmutable, day: bool}|null
     */
    private static function time(?array $row, DateTimeZone $home, DateTimeZone $zone): ?array
    {
        if ($row === null || preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})?(Z?))?$/', strtoupper(trim($row['value'])), $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $date = $m[1] . '-' . $m[2] . '-' . $m[3];
        if (!isset($m[4])) {
            return ['at' => new DateTimeImmutable($date . ' 00:00:00', $zone), 'day' => true];
        }
        if ((int) $m[4] > 23 || (int) $m[5] > 59) {
            return null;
        }
        $in = ($m[7] ?? '') === 'Z' ? new DateTimeZone('UTC') : self::zone($row['params']['TZID'] ?? '', $home);

        return ['at' => new DateTimeImmutable($date . ' ' . $m[4] . ':' . $m[5] . ':' . (($m[6] ?? '') === '' ? '00' : min(59, (int) $m[6])), $in), 'day' => false];
    }

    /** Outlook writes "Central Standard Time", and some programs put a path in front of the name. */
    private static function zone(string $name, DateTimeZone $default): DateTimeZone
    {
        $name = trim($name);
        if ($name === '') {
            return $default;
        }
        $tries = [$name];
        if (preg_match('#([A-Za-z_]+/[A-Za-z_+\-/0-9]+)$#', $name, $m) === 1) {
            $tries[] = $m[1];
            $tries[] = implode('/', array_slice(explode('/', $m[1]), -2));
        }
        if (class_exists(\IntlTimeZone::class)) {
            $tries[] = (string) \IntlTimeZone::getIDForWindowsID($name);
        }
        foreach ($tries as $try) {
            try {
                // "+0500" is a zone to PHP as well.
                return $try === '' ? throw new \Exception('blank') : new DateTimeZone($try);
            } catch (\Exception) {
                continue;
            }
        }

        return $default;
    }

    private static function key(DateTimeImmutable $at, bool $day): string
    {
        return $day ? $at->format('Ymd') : (string) $at->getTimestamp();
    }

    private static function text(string $value): string
    {
        $value = strtr($value, ['\\n' => ' ', '\\N' => ' ', '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
        $value = mb_scrub($value, 'UTF-8');

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 300);
    }
}
