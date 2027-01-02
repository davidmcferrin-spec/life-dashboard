<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Alerts\AlertReadings;
use Dashboard\DB\Database;
use Dashboard\Home\HomeCoverage;
use Dashboard\Home\HomeStates;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;

/** What one person's automations can name: places, alerts, blocks, and readings. Checks them when saving, and spells them out. */
final class Known
{
    /** @var array<int, string> */
    private array $places;

    /** @var array<int, string> */
    private array $alerts;

    /** @var array<int, array<string, mixed>> */
    private array $blocks = [];

    /** @var array<string, true> readings that were already saved, which are not checked again */
    private array $kept = [];

    /** @param callable(string): bool|null $can whether the caller holds a scope. Null is for reading back only */
    public function __construct(private readonly Database $db, public readonly int $userId, private readonly ?Facts $facts = null, private $can = null)
    {
        $this->places = array_column($db->fetchAll('SELECT id, name FROM places WHERE user_id = ?', [$userId]), 'name', 'id');
        $this->alerts = array_column($db->fetchAll('SELECT id, name FROM alert_rules WHERE user_id = ?', [$userId]), 'name', 'id');
        foreach ($db->fetchAll('SELECT * FROM automation_blocks WHERE user_id = ? ORDER BY lower(name)', [$userId]) as $row) {
            $this->blocks[(int) $row['id']] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'about' => (string) $row['about'], 'steps' => json_decode((string) $row['steps'], true)];
        }
    }

    /** Let what is already saved stay, so that an automation can be changed while Home Assistant is down. */
    public function keep(mixed $saved): void
    {
        if (is_array($saved)) {
            if (is_string($saved['key'] ?? null)) {
                $this->kept[$saved['key'] . '=' . (is_scalar($saved['value'] ?? '') ? $saved['value'] ?? '' : '')] = true;
            }
            array_map($this->keep(...), $saved);
        }
    }

    public function allow(string $scope, bool $admin, string $what): void
    {
        if ($this->can !== null && !($this->can)($scope)) {
            throw new ForbiddenException('This key also needs ' . $scope . ' for an automation that ' . $what . '.');
        }
        if ($admin && (int) $this->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$this->userId]) !== 1) {
            throw new ForbiddenException('Only an admin can make an automation that ' . $what . '.');
        }
    }

    public function place(mixed $id, string $field): int
    {
        $id = filter_var($id, FILTER_VALIDATE_INT);

        return $id !== false && isset($this->places[$id]) ? $id : throw ValidationException::withFields([$field => 'Pick one of the saved places.']);
    }

    public function alert(mixed $id, string $field): int
    {
        $id = filter_var($id, FILTER_VALIDATE_INT);

        return $id !== false && isset($this->alerts[$id]) ? $id : throw ValidationException::withFields([$field => 'Pick one of the alerts.']);
    }

    /** Sunrise and sunset are worked out for Home. */
    public function home(string $field): void
    {
        if ($this->facts?->sun($this->userId) === null) {
            throw ValidationException::withFields([$field => 'Add Home under Places first. Sunrise and sunset are worked out for it.']);
        }
    }

    /** @return array<string, mixed>|null */
    public function block(int $id): ?array
    {
        return $this->blocks[$id] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function blocks(): array
    {
        return array_values($this->blocks);
    }

    public function placeName(int $id): string
    {
        return $this->places[$id] ?? 'a deleted place';
    }

    public function alertName(int $id): string
    {
        return $this->alerts[$id] ?? 'a deleted alert';
    }

    /**
     * @param array<string, mixed> $input
     * @return array{key: string, name: string, unit: string}
     */
    public function reading(array $input, string $field): array
    {
        $key = is_string($input['key'] ?? null) ? trim($input['key']) : '';
        [$source, $subject, $part] = AlertReadings::parts($key);
        $ok = in_array($source, Facts::SOURCES, true) && $part !== '' && strlen($key) <= 300 && preg_match('/[\x00-\x1f{}]/', $key) !== 1;
        if ($ok && $source === 'health') {
            $ok = isset(Facts::HEALTH[$subject]);
        }
        $haOk = $source !== 'ha' || HomeCoverage::allowsSubject($subject);
        if (!$ok || !$haOk) {
            throw ValidationException::withFields([$field => 'key must be a reading, such as ha|sensor.office_temperature|state or wake|plug:2|power_w.']);
        }
        match ($source) {
            'ha' => $this->allow('homeassistant:read', true, 'reads Home Assistant'),
            'wake' => $this->allow('wakehub:read', false, 'reads Wake Hub'),
            'health' => $this->allow('health:read', false, 'reads health'),
            'trip' => $this->allow('trips:read', false, 'reads trips'),
            'stay' => $this->allow('location:read', false, 'reads hotel stays'),
            'money' => $this->allow('money:read', false, 'reads money'),
            'host' => $this->allow('system:read', true, 'reads this server'),
            default => null,
        };
        $name = is_string($input['name'] ?? null) ? mb_substr(trim($input['name']), 0, 100) : '';
        $unit = is_string($input['unit'] ?? null) ? mb_substr(trim($input['unit']), 0, 12) : '';
        if ($source === 'health') {
            [$name, $unit] = Facts::HEALTH[$subject];
        } elseif ($source === 'ha' && HomeCoverage::isEntity($subject)) {
            $row = $this->entity($subject);
            if ($row !== null) {
                $friendly = is_string($row['attributes']['friendly_name'] ?? null) ? trim($row['attributes']['friendly_name']) : '';
                $name = mb_substr($friendly === '' ? $subject : $friendly, 0, 100) . ($part === 'state' ? '' : ' ' . str_replace('_', ' ', $part));
                $unit = $part === 'state' && is_string($row['attributes']['unit_of_measurement'] ?? null) ? mb_substr($row['attributes']['unit_of_measurement'], 0, 12) : $unit;
            } elseif (!$this->isKept($key)) {
                throw ValidationException::withFields([$field => $this->facts?->states() === null
                    ? 'Home Assistant did not answer, so that entity could not be checked. Try again in a minute.'
                    : 'Home Assistant has no ' . $subject . '.']);
            }
        }

        return ['key' => $key, 'name' => $name === '' ? $key : $name, 'unit' => $unit];
    }

    /** What a reading is compared with. A word a sensor never says would make an automation that never runs. */
    public function want(array $input, string $op, string $field): string|float|int
    {
        $want = $input['value'] ?? null;
        $want = is_bool($want) ? ($want ? 'true' : 'false') : (is_string($want) ? trim($want) : $want);
        if (!is_scalar($want) || $want === '' || mb_strlen((string) $want) > 200) {
            throw ValidationException::withFields([$field => 'Enter what the reading is compared with.']);
        }
        if ($op === 'over' || $op === 'under') {
            return is_numeric($want) ? $want + 0 : throw ValidationException::withFields([$field => 'Enter a number.']);
        }
        [$source, $subject, $part] = AlertReadings::parts((string) $input['key']);
        $row = $source === 'ha' && $part === 'state' ? $this->entity($subject) : null;
        if ($row === null || isset($this->kept[$input['key'] . '=' . $want]) || $want === ($row['state'] ?? null)) {
            return $want;
        }
        $choices = HomeStates::catalog([$row])[0]['choices'] ?? [];
        // Home Assistant's own word, such as not_home, is good too.
        if ($choices !== [] && !in_array(mb_strtolower((string) $want), array_map(mb_strtolower(...), $choices), true) && preg_match('/^(on|off|open|closed|opening|closing|locked|unlocked|locking|unlocking|jammed|home|not_home|armed_[a-z_]+|disarmed|arming|pending|triggered)$/', (string) $want) !== 1) {
            throw ValidationException::withFields([$field => 'It can be ' . implode(' or ', $choices) . '.']);
        }

        return $want;
    }

    /** @return array<string, mixed>|null */
    public function entity(string $id): ?array
    {
        foreach ($this->facts?->states() ?? [] as $row) {
            if (($row['entity_id'] ?? null) === $id) {
                return $row;
            }
        }

        return null;
    }

    private function isKept(string $key): bool
    {
        foreach (array_keys($this->kept) as $one) {
            if (str_starts_with((string) $one, $key . '=')) {
                return true;
            }
        }

        return false;
    }

    public static function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : null;
    }

    public static function clock(string $time): string
    {
        return (new \DateTimeImmutable('2000-01-01 ' . $time))->format('g:i A');
    }

    /** @return list<int> 1 is Monday. Every day is an empty list. */
    public static function days(mixed $input, string $field): array
    {
        $days = is_array($input) ? array_values(array_unique(array_map(static fn (mixed $one): int => is_numeric($one) ? (int) $one : 0, $input))) : [0];
        sort($days);
        if (array_filter($days, static fn (int $one): bool => $one < 1 || $one > 7) !== []) {
            throw ValidationException::withFields([$field => 'days are 1 for Monday to 7 for Sunday.']);
        }

        return count($days) === 7 ? [] : $days;
    }

    /** @param list<int> $days */
    public static function dayWords(array $days): string
    {
        $names = [1 => 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

        return match ($days) {
            [], [1, 2, 3, 4, 5, 6, 7] => '',
            [1, 2, 3, 4, 5] => ' on a weekday',
            [6, 7] => ' on a weekend',
            default => ' on ' . implode(', ', array_map(static fn (int $day): string => $names[$day], $days)),
        };
    }

    /** "5 minutes before sunset", or only "sunset". */
    public static function beside(int $minutes, string $what): string
    {
        return $minutes === 0 ? $what : self::span(abs($minutes) * 60) . ($minutes < 0 ? ' before ' : ' after ') . $what;
    }

    public static function span(int $seconds): string
    {
        foreach ([[86400, 'day'], [3600, 'hour'], [60, 'minute']] as [$size, $word]) {
            if ($seconds >= $size && $seconds % $size === 0) {
                $n = intdiv($seconds, $size);

                return $n . ' ' . $word . ($n === 1 ? '' : 's');
            }
        }

        return $seconds . ($seconds === 1 ? ' second' : ' seconds');
    }
}
