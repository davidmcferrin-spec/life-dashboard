<?php

declare(strict_types=1);

namespace Dashboard\Health;

/**
 * Maps one Strava activity into a health_workouts row.
 */
final class StravaActivity
{
    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    public static function fromApi(array $row): ?array
    {
        if (!isset($row['id']) || !is_numeric($row['id'])) {
            return null;
        }
        $id = (int) $row['id'];
        if ($id < 1) {
            return null;
        }
        $name = trim((string) ($row['name'] ?? ''));
        $sport = strtolower(trim((string) ($row['sport_type'] ?? $row['type'] ?? 'workout')));
        $sport = substr(preg_replace('/[^a-z0-9_]/', '', str_replace([' ', '-'], '_', $sport)) ?? 'workout', 0, 32);
        if ($sport === '') {
            $sport = 'workout';
        }
        if ($name === '') {
            $name = $sport;
        }
        if (mb_strlen($name) > 80) {
            $name = mb_substr($name, 0, 80);
        }
        $start = self::utc($row['start_date'] ?? null);
        if ($start === null) {
            return null;
        }
        // start_date is always UTC. The zone it was recorded in comes on its own, in seconds.
        $offset = is_numeric($row['utc_offset'] ?? null) ? intdiv((int) $row['utc_offset'], 60) : $start['offset'];
        if (abs($offset) > 840) {
            $offset = $start['offset'];
        }
        $moving = is_numeric($row['moving_time'] ?? null) ? (int) $row['moving_time'] : null;
        if ($moving !== null && ($moving < 0 || $moving > 86400 * 2)) {
            $moving = null;
        }
        $ended = $moving !== null
            ? (new \DateTimeImmutable($start['utc'], new \DateTimeZone('UTC')))->modify('+' . $moving . ' seconds')->format('Y-m-d H:i:s')
            : null;
        $distance = is_numeric($row['distance'] ?? null) ? (float) $row['distance'] : null;
        if ($distance !== null && ($distance < 0 || $distance > 1000000)) {
            $distance = null;
        }
        $elevation = is_numeric($row['total_elevation_gain'] ?? null) ? (float) $row['total_elevation_gain'] : null;
        if ($elevation !== null && ($elevation < 0 || $elevation > 20000)) {
            $elevation = null;
        }
        $hr = is_numeric($row['average_heartrate'] ?? null) ? (float) $row['average_heartrate'] : null;
        if ($hr !== null && ($hr < 20 || $hr > 250)) {
            $hr = null;
        }

        return [
            'title'       => $name,
            'started_at'  => $start['utc'],
            'ended_at'    => $ended,
            'minutes'     => $moving === null ? null : round($moving / 60, 2),
            'authority'   => 'strava',
            'sport'       => $sport,
            'distance_m'  => $distance,
            'elevation_m' => $elevation,
            'avg_hr'      => $hr,
            'zone_offset_minutes' => $offset,
            'dedupe_key'  => 'strava:' . $id,
            'provenance'  => [
                'provider' => 'strava',
                'id'       => $id,
                'sport'    => $sport,
            ],
        ];
    }

    /**
     * @return array{utc: string, offset: int}|null
     */
    private static function utc(mixed $value): ?array
    {
        $parsed = HealthIngest::instant(is_string($value) ? $value : null, 0);

        return $parsed;
    }
}
