<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Alerts\AlertReadings;
use Dashboard\DB\Database;
use Dashboard\Home\HomeRead;
use Dashboard\Home\HomeStates;
use Dashboard\Homelab\HomelabException;
use Dashboard\Location\LocationService;
use Dashboard\Support\Clock;
use Dashboard\WakeHub\WakeHubService;

/**
 * What is so right now, for triggers, conditions, and {values} in a text. Null always means that it is not
 * known, and never that it is false. Each source is asked once per check.
 *
 * A reading is source|subject|field: wake, ping, and host as in AlertReadings, ha|entity|state or an
 * attribute's name, health|metric|today, trip|next|days_until, and stay|next|check_in.
 */
final class Facts
{
    public const SOURCES = ['wake', 'ping', 'host', 'ha', 'health', 'trip', 'stay', 'spotify', 'money'];

    /** health field => [label, unit, column] */
    public const HEALTH = [
        'steps' => ['Steps today', 'steps', 'steps'], 'sleep_hours' => ['Sleep last night', 'h', 'sleep_minutes / 60'], 'resting_hr' => ['Resting heart rate', 'bpm', 'resting_hr'],
        'readiness' => ['Readiness', '%', 'readiness_score'], 'water_ml' => ['Water today', 'ml', ''],
        'glucose' => ['Glucose today', 'mg/dL', ''], 'bp_sys' => ['Systolic today', 'mmHg', ''],
        'snore_min' => ['Snoring last night', 'min', ''], 'apnea_ahi' => ['Apnea events per hour', 'events/h', ''],
    ];

    /** @var list<array<string, mixed>>|null */
    private ?array $states = null;

    private bool $asked = false;

    /** @var array<string, array<string, mixed>|null> */
    private array $whole = [];

    private bool $silent = false;

    /** @var array<int, AlertReadings> */
    private array $readings = [];

    /** @var array<int, bool> */
    private array $admins = [];

    public function __construct(
        private readonly Database $db,
        public readonly Clock $clock,
        private readonly LocationService $location,
        private readonly ?HomeStates $home = null,
    ) {}

    public static function fromDatabase(Database $db, Clock $clock, ?HomeStates $home = null): self
    {
        $home ??= new HomeStates($db);

        return new self($db, $clock, new LocationService($db, $clock, $home), $home);
    }

    /** Ask everything again. */
    public function forget(): void
    {
        $this->asked = false;
        $this->states = null;
        $this->whole = [];
        $this->silent = false;
        $this->readings = [];
        $this->admins = [];
    }

    public function location(): LocationService
    {
        return $this->location;
    }

    public function admin(int $userId): bool
    {
        return $this->admins[$userId] ??= (int) $this->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]) === 1;
    }

    /** @return list<array<string, mixed>>|null every Home Assistant entity, or null when it did not answer */
    public function states(): ?array
    {
        if (!$this->asked) {
            $this->asked = true;
            $this->states = $this->home?->configured() ? $this->home->all() : null;
        }

        return $this->states;
    }

    /** @return array{value: ?float, text: ?string, raw: string, unit: string}|null text is in plain words, and raw is what the source says */
    public function reading(int $userId, string $key): ?array
    {
        [$source, $subject, $field] = AlertReadings::parts($key);
        if ($source === 'ha') {
            // Home Assistant is one login for the whole server.
            return $this->admin($userId) ? $this->ha($subject, $field) : null;
        }
        if ($source === 'health') {
            return $this->health($userId, $subject);
        }
        if ($source === 'trip' || $source === 'stay' || $source === 'spotify' || $source === 'money') {
            $this->readings[$userId] ??= new AlertReadings($this->db, WakeHubService::fromDatabase($this->db), $userId, $this->admin($userId));
            $now = $this->readings[$userId]->now($key);

            return $now === null ? null : $now + ['raw' => $now['text'] ?? self::plain((float) $now['value'])];
        }
        if (!in_array($source, ['wake', 'ping', 'host'], true)) {
            return null;
        }
        $this->readings[$userId] ??= new AlertReadings($this->db, WakeHubService::fromDatabase($this->db), $userId, $this->admin($userId));
        $now = $this->readings[$userId]->now($key);

        return $now === null ? null : $now + ['raw' => $now['text'] ?? self::plain((float) $now['value'])];
    }

    /** @return array{value: ?float, text: ?string, raw: string, unit: string}|null */
    private function ha(string $subject, string $field): ?array
    {
        if (\Dashboard\Home\HomeCoverage::isEntity($subject)) {
            return $this->entity($subject, $field);
        }
        if ($this->silent || ($this->asked && $this->states === null)) {
            return null;
        }
        $home = new \Dashboard\Home\HomeAssistant($this->db, $this->clock);
        try {
            if ($subject === 'config' && $field === 'version') {
                $version = (string) (($home->config()['config']['version'] ?? ''));

                return $version === '' ? null : ['value' => null, 'text' => $version, 'raw' => $version, 'unit' => ''];
            }
            if ($subject === 'components' && $field === 'count') {
                $n = count($home->components()['components']);

                return ['value' => (float) $n, 'text' => null, 'raw' => (string) $n, 'unit' => ''];
            }
            if ($subject === 'summary' && $field === 'people_home') {
                $n = count(array_filter($home->summary()['people'], static fn (array $one): bool => ($one['state'] ?? '') === 'home'));

                return ['value' => (float) $n, 'text' => null, 'raw' => (string) $n, 'unit' => ''];
            }
            if ($subject === 'events' && $field === 'count') {
                $n = count($home->events()['events']);

                return ['value' => (float) $n, 'text' => null, 'raw' => (string) $n, 'unit' => ''];
            }
            if ($subject === 'calendars' && $field === 'count') {
                $n = count($home->calendars()['calendars']);

                return ['value' => (float) $n, 'text' => null, 'raw' => (string) $n, 'unit' => ''];
            }
            if ($subject === 'error_log' && $field === 'lines') {
                $n = (int) $home->errorLog(['lines' => '1'])['total'];

                return ['value' => (float) $n, 'text' => null, 'raw' => (string) $n, 'unit' => ''];
            }
            if (str_starts_with($subject, 'area.') && $field === 'count') {
                $id = substr($subject, 5);
                foreach ($home->areas()['areas'] as $area) {
                    if (($area['id'] ?? '') === $id || mb_strtolower((string) ($area['name'] ?? '')) === mb_strtolower($id)) {
                        $n = count($area['entities'] ?? []);

                        return ['value' => (float) $n, 'text' => (string) ($area['name'] ?? $id), 'raw' => (string) $n, 'unit' => ''];
                    }
                }

                return null;
            }
            if (str_starts_with($subject, 'history.') && $field === 'state') {
                $id = substr($subject, 8);
                $points = $home->history(['entity_id' => $id])['history'][0]['points'] ?? [];
                $last = $points === [] ? null : $points[array_key_last($points)];
                $raw = is_array($last) ? trim((string) ($last['state'] ?? '')) : '';

                return $raw === '' ? null : ['value' => is_numeric($raw) ? (float) $raw : null, 'text' => is_numeric($raw) ? null : $raw, 'raw' => $raw, 'unit' => ''];
            }
            if (str_starts_with($subject, 'logbook.') && $field === 'state') {
                $id = substr($subject, 8);
                $entries = $home->logbook(['entity_id' => $id])['entries'];
                $last = $entries === [] ? null : $entries[array_key_last($entries)];
                $raw = is_array($last) ? trim((string) ($last['state'] ?? $last['message'] ?? '')) : '';

                return $raw === '' ? null : ['value' => null, 'text' => mb_substr($raw, 0, 80), 'raw' => mb_substr($raw, 0, 200), 'unit' => ''];
            }
            if (str_starts_with($subject, 'services.') && $field === 'count') {
                $domain = substr($subject, 9);
                $n = count($home->services(['domain' => $domain])['services']);

                return ['value' => (float) $n, 'text' => null, 'raw' => (string) $n, 'unit' => ''];
            }
            if (str_starts_with($subject, 'calendar.') && $field === 'count') {
                $id = substr($subject, 9);
                $n = count($home->calendarEvents(['entity_id' => $id])['events']);

                return ['value' => (float) $n, 'text' => null, 'raw' => (string) $n, 'unit' => ''];
            }
        } catch (\Throwable $e) {
            $this->silent = $e instanceof HomelabException && $e->codeName === 'unreachable';

            return null;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function entity(string $id, string $field): ?array
    {
        $row = null;
        foreach ($this->states() ?? [] as $one) {
            if (($one['entity_id'] ?? null) === $id) {
                $row = $one;
                break;
            }
        }
        // The list has the state and a few attributes. One that did not answer is not asked for again in this look.
        if ($row !== null && $field !== 'state' && !array_key_exists($field, $row['attributes'] ?? []) && !in_array($field, HomeRead::CARRIED, true)) {
            $row = $this->full($id);
        }
        if ($row !== null) {
            $raw = $field === 'state' ? ($row['state'] ?? null) : ($row['attributes'][$field] ?? null);
            $raw = is_bool($raw) ? ($raw ? 'true' : 'false') : (is_scalar($raw) ? trim((string) $raw) : '');
            if ($raw === '' || in_array($raw, ['unknown', 'unavailable'], true)) {
                return null;
            }
            $said = $field === 'state' ? HomeStates::reading([$row], $id) : null;
            $number = is_numeric($raw) ? (float) $raw : null;

            return [
                'value' => $said['value'] ?? $number, 'text' => $said['text'] ?? ($number === null ? $raw : null), 'raw' => $raw,
                'unit' => $said['unit'] ?? '',
            ];
        }

        return null;
    }

    /** @return array<string, mixed>|null one entity with every attribute */
    private function full(string $id): ?array
    {
        if (!array_key_exists($id, $this->whole)) {
            $this->whole[$id] = $this->silent ? null : $this->home?->one($id);
            $this->silent = $this->whole[$id] === null;
        }

        return $this->whole[$id];
    }

    /** @return array<string, mixed>|null */
    private function health(int $userId, string $field): ?array
    {
        $today = $this->clock->today();
        if ($field === 'water_ml') {
            $services = new \Dashboard\Tracking\Services($this->db, $this->clock);
            $value = (new \Dashboard\Health\WaterLog($services))->today($userId)['total_ml'];
        } elseif (isset(self::HEALTH[$field]) && self::HEALTH[$field][2] !== '') {
            $value = $this->db->fetchScalar('SELECT ' . self::HEALTH[$field][2] . ' FROM health_daily WHERE user_id = ? AND day = ?', [$userId, $today]);
        } elseif (isset(self::HEALTH[$field])) {
            $value = $this->db->fetchScalar('SELECT extras->>? FROM health_daily WHERE user_id = ? AND day = ?', [$field, $userId, $today]);
        } else {
            return null;
        }

        return is_numeric($value) ? ['value' => (float) $value, 'text' => null, 'raw' => self::plain((float) $value), 'unit' => self::HEALTH[$field][1]] : null;
    }

    public function isAt(int $userId, string $who, int $placeId): ?bool
    {
        return $this->location->isAt($userId, $who, $placeId);
    }

    public function heldFor(int $userId, string $who, int $placeId, bool $there): ?int
    {
        return $this->location->heldFor($userId, $who, $placeId, $there);
    }

    public function bothAtHome(int $userId, bool $home): ?bool
    {
        return $this->location->bothAtHome($userId, $home);
    }

    public function bothHeldFor(int $userId, bool $home): ?int
    {
        return $this->location->bothHeldFor($userId, $home);
    }

    /** Whether an alert is on. One that is turned off is not. */
    public function alert(int $userId, int $alertId): ?bool
    {
        $row = $this->db->fetchOne('SELECT state, enabled FROM alert_rules WHERE id = ? AND user_id = ?', [$alertId, $userId]);

        return $row === null ? null : $row['state'] === 'firing' && in_array($row['enabled'], [true, 1, '1', 't'], true);
    }

    /** @return array{0: int, 1: int}|null when the sun rises and sets at Home on this local day */
    public function sun(int $userId, ?string $day = null): ?array
    {
        $home = $this->db->fetchOne("SELECT latitude, longitude FROM places WHERE user_id = ? AND kind = 'home'", [$userId]);
        if ($home === null) {
            return null;
        }
        $noon = (new \DateTimeImmutable(($day ?? $this->clock->today()) . ' 12:00', $this->clock->timezone()))->getTimestamp();
        $sun = date_sun_info($noon, (float) $home['latitude'], (float) $home['longitude']);

        return is_int($sun['sunrise']) && is_int($sun['sunset']) ? [$sun['sunrise'], $sun['sunset']] : null;
    }

    /** Whether it is between sunrise and sunset at Home, each moved by some seconds. A moved one can fall on the day before or after. */
    public function daylight(int $userId, int $rise, int $set): ?bool
    {
        if ($this->sun($userId) === null) {
            return null;
        }
        $now = $this->clock->now()->getTimestamp();
        $noon = $this->local()->setTime(12, 0);
        foreach (['-1 day', '+0 day', '+1 day'] as $move) {
            $sun = $this->sun($userId, $noon->modify($move)->format('Y-m-d'));
            if ($sun !== null && $now >= $sun[0] + $rise && $now < $sun[1] + $set) {
                return true;
            }
        }

        return false;
    }

    public function local(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone($this->clock->timezone());
    }

    /** 72.0 as 72, and 72.456 as 72.46 */
    public static function plain(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** @param array{value: ?float, text: ?string, raw: string, unit: string} $reading */
    public static function say(array $reading): string
    {
        if ($reading['value'] === null) {
            return $reading['text'] ?? $reading['raw'];
        }
        $unit = $reading['unit'];

        return self::plain($reading['value']) . ($unit === '' ? '' : (preg_match('/^[%°]/u', $unit) === 1 ? '' : ' ') . $unit);
    }
}
