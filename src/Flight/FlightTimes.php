<?php

declare(strict_types=1);

namespace Dashboard\Flight;

use Dashboard\Config;
use Dashboard\Location\Airports;

/**
 * When a flight leaves and lands, in the time of each airport.
 *
 * departure_at and arrival_at are stored in the dashboard's time zone, so the poll
 * window and the order need no airport. Everything a person reads comes from here.
 */
final class FlightTimes
{
    public static function home(): \DateTimeZone
    {
        return new \DateTimeZone(Config::get('APP_TIMEZONE', 'America/New_York'));
    }

    /** The zone of the first code that is a known airport. */
    public static function zone(?string ...$codes): ?\DateTimeZone
    {
        foreach ($codes as $code) {
            $airport = $code === null || trim($code) === '' ? null : Airports::find($code);
            if ($airport !== null) {
                try {
                    return new \DateTimeZone($airport['timezone']);
                } catch (\Exception) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * An airport that is not known leaves its zone null, and its time is the dashboard's.
     *
     * @param array<string, mixed> $row a user_flight_watches row
     * @return array{departs_at: string, departs_zone: ?string, departs_offset: string, departs_text: string, arrives_at: ?string, arrives_zone: ?string, arrives_offset: ?string, arrives_text: ?string}
     */
    public static function of(array $row): array
    {
        $home = self::home();
        $from = self::zone($row['origin_icao'] ?? null, $row['origin_display'] ?? null);
        $to = self::zone($row['dest_icao'] ?? null, $row['dest_display'] ?? null);
        $departZone = $from ?? self::storedZone($row['departure_offset'] ?? null) ?? $home;
        $arriveZone = $to ?? self::storedZone($row['arrival_offset'] ?? null) ?? $home;
        $departs = (new \DateTimeImmutable((string) $row['departure_at'], $home))->setTimezone($departZone);
        $arrives = empty($row['arrival_at']) ? null : (new \DateTimeImmutable((string) $row['arrival_at'], $home))->setTimezone($arriveZone);

        return [
            'departs_at' => $departs->format(DATE_ATOM),
            'departs_zone' => $from?->getName(),
            'departs_offset' => $departs->format('P'),
            'departs_text' => self::text($departs),
            'arrives_at' => $arrives?->format(DATE_ATOM),
            'arrives_zone' => $to?->getName(),
            'arrives_offset' => $arrives?->format('P'),
            'arrives_text' => $arrives === null ? null : self::text($arrives, $departs->format('Y-m-d')),
        ];
    }

    public static function offsetAt(string $stored, ?\DateTimeZone $zone): ?string
    {
        if ($zone === null || $stored === '') {
            return null;
        }

        return (new \DateTimeImmutable($stored, self::home()))->setTimezone($zone)->format('P');
    }

    private static function storedZone(mixed $offset): ?\DateTimeZone
    {
        if (!is_string($offset) || preg_match('/^[+-]\d{2}:\d{2}$/', $offset) !== 1) {
            return null;
        }
        try {
            return new \DateTimeZone($offset);
        } catch (\Exception) {
            return null;
        }
    }

    /** "3:10 PM PST (5:10 PM CST)". The second time is the dashboard's, and is left out when both clocks agree. */
    public static function text(\DateTimeImmutable $at, ?string $day = null): string
    {
        $here = $at->setTimezone(self::home());
        $own = $at->format('Y-m-d');

        return ($day !== null && $day !== $own ? $at->format('D ') : '') . self::clock($at)
            . ($here->getOffset() === $at->getOffset() ? '' : ' (' . self::atHome($at) . ')');
    }

    /** The dashboard's time for it, with the day when that is another one. */
    public static function atHome(\DateTimeImmutable $at): string
    {
        $here = $at->setTimezone(self::home());

        return ($here->format('Y-m-d') === $at->format('Y-m-d') ? '' : $here->format('D ')) . self::clock($here);
    }

    public static function clock(\DateTimeImmutable $at): string
    {
        $zone = $at->format('T');

        return $at->format('g:i A ') . (preg_match('/^[+-]/', $zone) === 1 ? 'GMT' : '') . $zone;
    }

    /**
     * A time someone gave, as it is stored. One with its own offset is that moment, and any other is in $zone.
     *
     * @throws \InvalidArgumentException when it is not a date and time
     */
    public static function store(string $text, \DateTimeZone $zone): string
    {
        $text = trim($text);
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?\s*(Z|[+-]\d{2}:?\d{2})?$/i', $text) !== 1) {
            throw new \InvalidArgumentException('Enter the date and time, such as 2027-01-04 15:10.');
        }
        try {
            $at = new \DateTimeImmutable($text, $zone);
        } catch (\Exception) {
            throw new \InvalidArgumentException('That date or time does not exist.');
        }
        $given = \DateTimeImmutable::getLastErrors();
        if ($given !== false && $given['warning_count'] > 0) {
            throw new \InvalidArgumentException('That date or time does not exist.');
        }

        return $at->setTimezone(self::home())->format('Y-m-d H:i:s');
    }
}
