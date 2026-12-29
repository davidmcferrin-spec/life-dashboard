<?php

declare(strict_types=1);

namespace Dashboard\Clock;

use Dashboard\DB\Database;
use Dashboard\Notification\NotificationService;
use Dashboard\Settings\PreferenceService;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Named timers: count down, count up, or run until a time of day.
 *
 * The server owns the finish time. A browser, the voice pod, and the phone each work
 * out what is left from ends_at and server_now, so they agree without a request a second.
 * A finished timer is noticed on the next read, by whoever reads first, and only once.
 */
final class TimerService
{
    public const MAX_TIMERS = 24;

    public const MAX_SECONDS = 86400;

    public const MODES = ['down', 'up', 'until'];

    public const ORIGINS = ['dashboard', 'pod', 'phone', 'assistant'];

    /** Tones made in the client. Uploaded sounds are "mine" and "library:<id>". */
    public const TONES = ['chime' => 'Chime', 'bell' => 'Kitchen bell', 'builtin' => 'Beep', 'none' => 'Silent'];

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {}

    /** @return array{server_now: int, timers: list<array<string, mixed>>} */
    public function list(int $userId): array
    {
        $this->settle($userId);
        $rows = $this->db->fetchAll(
            "SELECT * FROM timers WHERE user_id = ?
             ORDER BY CASE state WHEN 'done' THEN 0 WHEN 'running' THEN 1 WHEN 'paused' THEN 2 ELSE 3 END, ends_ms NULLS LAST, id",
            [$userId]
        );
        $now = $this->nowMs();

        return ['server_now' => $now, 'timers' => array_map(fn (array $row): array => $this->present($row, $now), $rows)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{server_now: int, timer: array<string, mixed>}
     */
    public function create(int $userId, array $input): array
    {
        $origin = (string) ($input['origin'] ?? 'dashboard');
        if (!in_array($origin, self::ORIGINS, true)) {
            throw ValidationException::withFields(['origin' => 'Origin must be ' . implode(', ', self::ORIGINS) . '.']);
        }
        $external = trim((string) ($input['external_id'] ?? ''));
        if (strlen($external) > 64) {
            throw ValidationException::withFields(['external_id' => 'External id is 64 characters or fewer.']);
        }

        return $this->db->transaction(function () use ($userId, $input, $origin, $external): array {
            // One person's creates run in turn, so the cap and a repeated external id both hold.
            $this->db->fetchScalar('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($external !== '') {
                $same = $this->db->fetchOne(
                    'SELECT * FROM timers WHERE user_id = ? AND origin = ? AND external_id = ?',
                    [$userId, $origin, $external]
                );
                if ($same !== null) {
                    return $this->answer($same);
                }
            }
            if ((int) $this->db->fetchScalar('SELECT COUNT(*) FROM timers WHERE user_id = ?', [$userId]) >= self::MAX_TIMERS) {
                throw ValidationException::withFields(['name' => 'You can keep ' . self::MAX_TIMERS . ' timers. Delete one first.']);
            }
            $fields = $this->fields($userId, $input, null);
            $row = $this->db->fetchOne(
                'INSERT INTO timers (user_id, name, mode, duration_seconds, until_time, timezone, sound, ring_seconds,
                                     snooze_minutes, notify, ring_pod, ring_phone, keep, origin, external_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?::boolean, ?::boolean, ?::boolean, ?::boolean, ?, ?)
                 RETURNING *',
                [
                    $userId, $fields['name'], $fields['mode'], $fields['duration_seconds'], $fields['until_time'], $fields['timezone'],
                    $fields['sound'], $fields['ring_seconds'], $fields['snooze_minutes'], self::bool($fields['notify']),
                    self::bool($fields['ring_pod']), self::bool($fields['ring_phone']), self::bool($fields['keep']),
                    $origin, $external === '' ? null : $external,
                ]
            );
            if ($row === null) {
                throw new \RuntimeException('The timer was not saved.');
            }

            return $this->flag($input['start'] ?? false) ? $this->startRow($row, $this->remaining($input)) : $this->answer($row);
        });
    }

    /**
     * Change a timer's name, length, or alarm. A running timer keeps its finish time.
     *
     * @param array<string, mixed> $input
     * @return array{server_now: int, timer: array<string, mixed>}
     */
    public function update(int $userId, int $id, array $input): array
    {
        return $this->locked($userId, $id, function (array $row) use ($userId, $input): array {
            $fields = $this->fields($userId, $input, $row);
            $shape = $fields['mode'] !== $row['mode']
                || $fields['duration_seconds'] !== ($row['duration_seconds'] === null ? null : (int) $row['duration_seconds'])
                || $fields['until_time'] !== $row['until_time'];
            if ($shape && in_array($row['state'], ['running', 'paused'], true)) {
                throw ValidationException::withFields(['mode' => 'Stop the timer before you change its length.']);
            }

            return $this->answer($this->write(
                $row,
                'UPDATE timers SET name = ?, mode = ?, duration_seconds = ?, until_time = ?, timezone = ?, sound = ?, ring_seconds = ?,
                        snooze_minutes = ?, notify = ?::boolean, ring_pod = ?::boolean, ring_phone = ?::boolean, keep = ?::boolean,
                        updated_at = (now() AT TIME ZONE \'UTC\')
                 WHERE id = ? RETURNING *',
                [
                    $fields['name'], $fields['mode'], $fields['duration_seconds'], $fields['until_time'], $fields['timezone'],
                    $fields['sound'], $fields['ring_seconds'], $fields['snooze_minutes'], self::bool($fields['notify']),
                    self::bool($fields['ring_pod']), self::bool($fields['ring_phone']), self::bool($fields['keep']),
                ]
            ));
        });
    }

    /** Start, start again, or go on after a pause. @return array{server_now: int, timer: array<string, mixed>} */
    public function start(int $userId, int $id): array
    {
        return $this->locked($userId, $id, fn (array $row): array => $row['state'] === 'running' ? $this->answer($row) : $this->startRow($row, null));
    }

    /** @return array{server_now: int, timer: array<string, mixed>} */
    public function pause(int $userId, int $id): array
    {
        return $this->locked($userId, $id, function (array $row): array {
            if ($row['state'] === 'paused') {
                return $this->answer($row);
            }
            if ($row['state'] !== 'running') {
                throw ValidationException::withFields(['timer' => 'That timer is not running.']);
            }
            if ($row['mode'] === 'until') {
                throw ValidationException::withFields(['timer' => 'A timer that runs until a time of day cannot be paused. Stop it instead.']);
            }
            $held = $row['mode'] === 'up' ? $this->nowMs() - (int) $row['started_ms'] : (int) $row['ends_ms'] - $this->nowMs();

            return $this->answer($this->write(
                $row,
                "UPDATE timers SET state = 'paused', held_ms = ?, ends_ms = NULL, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? RETURNING *",
                [max(0, $held)]
            ));
        });
    }

    /**
     * Back to the start, whatever it was doing. This is also how a ringing timer is dismissed.
     *
     * Any device can dismiss it, so the second one finds it already gone. That is a success, not an error.
     *
     * @return array{server_now: int, timer: array<string, mixed>|null, removed: bool, already_gone?: bool}
     */
    public function stop(int $userId, int $id): array
    {
        $gone = ['server_now' => $this->nowMs(), 'timer' => null, 'removed' => true, 'already_gone' => true];

        return $this->locked($userId, $id, function (array $row): array {
            $this->closeNote($row, 'Dismissed');
            if (!self::truthy($row['keep']) && $row['state'] !== 'idle') {
                $this->db->execute('DELETE FROM timers WHERE id = ?', [(int) $row['id']]);

                return ['server_now' => $this->nowMs(), 'timer' => null, 'removed' => true];
            }

            return $this->answer($this->write(
                $row,
                "UPDATE timers SET state = 'idle', started_ms = NULL, ends_ms = NULL, finished_ms = NULL, held_ms = NULL,
                        updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? RETURNING *",
                []
            )) + ['removed' => false];
        }, $gone);
    }

    /** @return array{server_now: int, timer: array<string, mixed>} */
    public function snooze(int $userId, int $id): array
    {
        return $this->locked($userId, $id, function (array $row): array {
            if ($row['state'] !== 'done') {
                throw ValidationException::withFields(['timer' => 'Only a finished timer can be snoozed.']);
            }
            $ends = $this->nowMs() + (int) $row['snooze_minutes'] * 60000;
            $this->closeNote($row, 'Snoozed');

            return $this->answer($this->write(
                $row,
                "UPDATE timers SET state = 'running', ends_ms = ?, finished_ms = NULL, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? RETURNING *",
                [$ends]
            ));
        });
    }

    /** Add time to a countdown, or take it off with a negative number. @return array{server_now: int, timer: array<string, mixed>} */
    public function extend(int $userId, int $id, int $seconds): array
    {
        if ($seconds === 0 || abs($seconds) > self::MAX_SECONDS) {
            throw ValidationException::withFields(['seconds' => 'Add or remove between 1 second and 24 hours.']);
        }

        return $this->locked($userId, $id, function (array $row) use ($seconds): array {
            if ($row['mode'] !== 'down' || !in_array($row['state'], ['running', 'paused'], true)) {
                throw ValidationException::withFields(['timer' => 'Only a running or paused countdown can change by a few minutes.']);
            }
            $now = $this->nowMs();
            $left = ($row['state'] === 'running' ? (int) $row['ends_ms'] - $now : (int) $row['held_ms']) + $seconds * 1000;
            $left = max(1000, min(self::MAX_SECONDS * 1000, $left));

            return $this->answer($row['state'] === 'running'
                ? $this->write($row, "UPDATE timers SET ends_ms = ?, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? RETURNING *", [$now + $left])
                : $this->write($row, "UPDATE timers SET held_ms = ?, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? RETURNING *", [$left]));
        });
    }

    /** @return array{ok: bool, id: int} */
    public function delete(int $userId, int $id): array
    {
        return $this->locked($userId, $id, function (array $row) use ($id): array {
            $this->closeNote($row, 'Dismissed');
            $this->db->execute('DELETE FROM timers WHERE id = ?', [$id]);

            return ['ok' => true, 'id' => $id];
        });
    }

    /**
     * Mark the timers whose time has passed. The update claims each row, so two readers
     * at the same moment leave one notification.
     */
    private function settle(int $userId): void
    {
        $rows = $this->db->fetchAll(
            "UPDATE timers SET state = 'done', finished_ms = ends_ms, held_ms = NULL, updated_at = (now() AT TIME ZONE 'UTC')
             WHERE user_id = ? AND state = 'running' AND ends_ms IS NOT NULL AND ends_ms <= ? RETURNING *",
            [$userId, $this->nowMs()]
        );
        foreach ($rows as $row) {
            if (!self::truthy($row['notify'])) {
                continue;
            }
            $at = (new \DateTimeImmutable('@' . intdiv((int) $row['finished_ms'], 1000)))->setTimezone(new \DateTimeZone((string) $row['timezone']));
            $note = (new NotificationService($this->db))->create($userId, $row['name'] . ' finished', 'At ' . $at->format('g:i A') . '.', '/clock', 'timer');
            $this->db->execute('UPDATE timers SET notification_id = ? WHERE id = ?', [$note['id'], (int) $row['id']]);
        }
    }

    /**
     * The timer was answered, so its dashboard notification is read and says what happened.
     *
     * @param array<string, mixed> $row
     */
    private function closeNote(array $row, string $what): void
    {
        if ($row['notification_id'] === null) {
            return;
        }
        $at = $this->clock->now()->setTimezone(new \DateTimeZone((string) $row['timezone']));
        (new NotificationService($this->db))->close((int) $row['user_id'], (int) $row['notification_id'], $what . ' at ' . $at->format('g:i A') . '.');
        $this->db->execute('UPDATE timers SET notification_id = NULL WHERE id = ?', [(int) $row['id']]);
    }

    /**
     * @param array<string, mixed> $row
     * @param int|null $remaining seconds left on a countdown that another device already started
     * @return array{server_now: int, timer: array<string, mixed>}
     */
    private function startRow(array $row, ?int $remaining): array
    {
        $this->closeNote($row, 'Started again');
        $now = $this->nowMs();
        $held = $row['state'] === 'paused' ? (int) $row['held_ms'] : 0;
        $length = $row['duration_seconds'] === null ? null : (int) $row['duration_seconds'] * 1000;
        $started = $now;
        if ($row['mode'] === 'until') {
            $ends = $this->nextMs((string) $row['until_time'], (string) $row['timezone']);
        } elseif ($row['mode'] === 'up') {
            $started = $now - $held;
            $ends = $length === null ? null : $started + $length;
        } else {
            $left = $row['state'] === 'paused' ? $held : (int) $length;
            $ends = $now + ($remaining !== null ? min($remaining * 1000, $left) : $left);
        }

        return $this->answer($this->write(
            $row,
            "UPDATE timers SET state = 'running', started_ms = ?, ends_ms = ?, finished_ms = NULL, held_ms = NULL,
                    updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? RETURNING *",
            [$started, $ends]
        ));
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @param array<string, mixed>|null $gone the answer when the timer no longer exists, or null to refuse
     * @return array<string, mixed>
     */
    private function locked(int $userId, int $id, callable $change, ?array $gone = null): array
    {
        $this->settle($userId);

        return $this->db->transaction(function () use ($userId, $id, $change, $gone): array {
            $row = $this->db->fetchOne('SELECT * FROM timers WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $userId]);
            if ($row === null) {
                if ($gone !== null) {
                    return $gone;
                }
                throw new NotFoundException('That timer is not here.');
            }

            return $change($row);
        });
    }

    /**
     * @param array<string, mixed> $row
     * @param list<mixed> $params
     * @return array<string, mixed>
     */
    private function write(array $row, string $sql, array $params): array
    {
        $saved = $this->db->fetchOne($sql, [...$params, (int) $row['id']]);
        if ($saved === null) {
            throw new NotFoundException('That timer is not here.');
        }

        return $saved;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{server_now: int, timer: array<string, mixed>}
     */
    private function answer(array $row): array
    {
        $now = $this->nowMs();

        return ['server_now' => $now, 'timer' => $this->present($row, $now)];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row, int $now): array
    {
        $state = (string) $row['state'];
        $up = $row['mode'] === 'up';
        $ends = $row['ends_ms'] === null ? null : (int) $row['ends_ms'];
        $started = $row['started_ms'] === null ? null : (int) $row['started_ms'];
        $finished = $row['finished_ms'] === null ? null : (int) $row['finished_ms'];
        $length = $row['duration_seconds'] === null ? null : (int) $row['duration_seconds'];
        $elapsed = 0;
        if ($up && $started !== null) {
            $elapsed = match ($state) {
                'running' => $now - $started,
                'paused' => (int) $row['held_ms'],
                'done' => (int) $finished - $started,
                default => 0,
            };
        }
        $left = match (true) {
            $state === 'done' => 0,
            $state === 'running' => $ends === null ? null : max(0, $ends - $now),
            $state === 'paused' => $up ? ($length === null ? null : $length * 1000 - (int) $row['held_ms']) : (int) $row['held_ms'],
            default => $length === null ? null : $length * 1000,
        };

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'mode' => (string) $row['mode'],
            'duration_seconds' => $length,
            'until_time' => $row['until_time'],
            'timezone' => (string) $row['timezone'],
            'state' => $state,
            'started_at' => $started,
            'ends_at' => $ends,
            'finished_at' => $finished,
            'remaining_seconds' => $left === null ? null : (int) ceil($left / 1000),
            'elapsed_seconds' => $up ? (int) floor($elapsed / 1000) : null,
            // An old alarm does not go off because a page opened hours later. It still shows as finished.
            'ringing' => $state === 'done' && $finished !== null && $now - $finished < (int) $row['ring_seconds'] * 1000,
            'sound' => (string) $row['sound'],
            'ring_seconds' => (int) $row['ring_seconds'],
            'snooze_minutes' => (int) $row['snooze_minutes'],
            'notify' => self::truthy($row['notify']),
            'ring_pod' => self::truthy($row['ring_pod']),
            'ring_phone' => self::truthy($row['ring_phone']),
            'keep' => self::truthy($row['keep']),
            'origin' => (string) $row['origin'],
            'external_id' => $row['external_id'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $row the saved timer, or null for a new one
     * @return array<string, mixed>
     */
    private function fields(int $userId, array $input, ?array $row): array
    {
        $errors = [];
        $mode = (string) ($input['mode'] ?? $row['mode'] ?? 'down');
        if (!in_array($mode, self::MODES, true)) {
            $errors['mode'] = 'Mode is down, up, or until.';
        }
        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) ($row['name'] ?? '');
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';
        if (mb_strlen($name) > 80) {
            $errors['name'] = 'A name is 80 characters or fewer.';
        }
        $duration = array_key_exists('duration_seconds', $input) ? $input['duration_seconds'] : ($row['duration_seconds'] ?? null);
        $duration = $duration === '' || $duration === null ? null : filter_var($duration, FILTER_VALIDATE_INT);
        if ($duration === false || ($duration !== null && ($duration < 1 || $duration > self::MAX_SECONDS))) {
            $errors['duration_seconds'] = 'A timer runs from 1 second to 24 hours.';
            $duration = null;
        } elseif ($mode === 'down' && $duration === null) {
            $errors['duration_seconds'] = 'Say how long the countdown is.';
        }
        $until = array_key_exists('until_time', $input) ? trim((string) $input['until_time']) : (string) ($row['until_time'] ?? '');
        if ($mode === 'until' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $until) !== 1) {
            $errors['until_time'] = 'Say what time it ends, such as 17:30.';
        }
        $zone = trim((string) ($input['timezone'] ?? $row['timezone'] ?? ''));
        if ($zone === '') {
            $zone = (string) ((new PreferenceService($this->db))->getFocusClock($userId)['timezone'] ?? $this->clock->timezone()->getName());
        }
        if (!in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            $errors['timezone'] = 'That time zone is not known.';
        }
        $ring = $this->whole($input, $row, 'ring_seconds', 60, 5, 600, 'Ring for 5 seconds to 10 minutes.', $errors);
        $snooze = $this->whole($input, $row, 'snooze_minutes', 5, 1, 60, 'Snooze is 1 to 60 minutes.', $errors);
        $sound = (string) ($input['sound'] ?? $row['sound'] ?? 'chime');
        if (!isset(self::TONES[$sound])) {
            $known = array_column((new AlarmSoundService($this->db))->listOptions($userId), 'id');
            if (!in_array($sound, $known, true)) {
                $errors['sound'] = 'That sound is not here.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withFields($errors);
        }
        if ($name === '') {
            $name = $this->plainName($mode, $duration, $until);
        }

        return [
            'name' => $name,
            'mode' => $mode,
            'duration_seconds' => $mode === 'until' ? null : $duration,
            'until_time' => $mode === 'until' ? $until : null,
            'timezone' => $zone,
            'sound' => $sound,
            'ring_seconds' => $ring,
            'snooze_minutes' => $snooze,
            'notify' => $this->choice($input, $row, 'notify'),
            'ring_pod' => $this->choice($input, $row, 'ring_pod'),
            'ring_phone' => $this->choice($input, $row, 'ring_phone'),
            'keep' => $this->choice($input, $row, 'keep'),
        ];
    }

    private function plainName(string $mode, ?int $duration, string $until): string
    {
        if ($mode === 'until') {
            $time = \DateTimeImmutable::createFromFormat('!H:i', $until);

            return 'Until ' . ($time === false ? $until : $time->format('g:i A'));
        }
        if ($duration === null) {
            return 'Stopwatch';
        }
        [$hours, $minutes, $seconds] = [intdiv($duration, 3600), intdiv($duration % 3600, 60), $duration % 60];
        $parts = [];
        foreach ([[$hours, 'hour'], [$minutes, 'minute'], [$seconds, 'second']] as [$n, $unit]) {
            if ($n > 0) {
                $parts[] = $n . ' ' . $unit;
            }
        }

        return implode(' ', $parts) . ' timer';
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $row
     * @param array<string, string> $errors
     */
    private function whole(array $input, ?array $row, string $key, int $default, int $min, int $max, string $error, array &$errors): int
    {
        $value = filter_var($input[$key] ?? $row[$key] ?? $default, FILTER_VALIDATE_INT);
        if ($value === false || $value < $min || $value > $max) {
            $errors[$key] = $error;

            return $default;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $row
     */
    private function choice(array $input, ?array $row, string $key): bool
    {
        if (array_key_exists($key, $input)) {
            return $this->flag($input[$key]);
        }

        return $row === null || self::truthy($row[$key]);
    }

    private function flag(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** @param array<string, mixed> $input */
    private function remaining(array $input): ?int
    {
        $left = filter_var($input['remaining_seconds'] ?? null, FILTER_VALIDATE_INT);

        return $left === false || $left < 1 ? null : $left;
    }

    /** The next time the clock on the wall reads this, today or tomorrow. */
    private function nextMs(string $time, string $zone): int
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone($zone));
        [$hour, $minute] = array_map('intval', explode(':', $time));
        $at = $now->setTime($hour, $minute);
        if ($at <= $now) {
            $at = $now->modify('+1 day')->setTime($hour, $minute);
        }

        return $at->getTimestamp() * 1000;
    }

    private function nowMs(): int
    {
        $now = $this->clock->now();

        return $now->getTimestamp() * 1000 + intdiv((int) $now->format('u'), 1000);
    }

    private static function bool(bool $value): string
    {
        return $value ? 'true' : 'false';
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }
}
