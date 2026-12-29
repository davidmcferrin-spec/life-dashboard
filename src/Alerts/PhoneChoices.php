<?php

declare(strict_types=1);

namespace Dashboard\Alerts;

use Dashboard\DB\Database;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Settings\ToolSettings;
use Dashboard\Support\ValidationException;

/**
 * One list of everything that can reach the phone. Each choice is stored where it already lives:
 * on the alert rule, with Wake Hub's probes, or in the alert preferences.
 */
final class PhoneChoices
{
    private const KINDS = [
        'reminder' => ['Todo reminder', 'Every day at 8:00 AM'],
        'system' => ['Tunnel down or restored', ''],
        'message' => ['Messages from agents and scripts', ''],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly AlertRules $rules,
        private readonly WakeAlerts $wake,
    ) {}

    public static function fromDatabase(Database $db): self
    {
        return new self($db, AlertRules::fromDatabase($db), WakeAlerts::fromDatabase($db));
    }

    /** @return array{alerts_on: bool, choices: list<array{key: string, group: string, label: string, detail: string, level: string, levels: list<string>, active: bool}>} */
    public function list(int $userId): array
    {
        $prefs = ToolPrefs::read($this->db, $userId, 'alerts');
        $out = [];
        foreach ($this->rules->list($userId)['alerts'] as $rule) {
            $out[] = [
                'key' => 'rule:' . $rule['id'], 'group' => 'Your alerts', 'label' => $rule['name'], 'detail' => $rule['enabled'] ? '' : 'This alert is turned off',
                'level' => !$rule['phone'] ? 'off' : ($rule['urgent'] ? 'popup' : 'notify'), 'levels' => WakeAlerts::LEVELS,
                'active' => $rule['enabled'] && $rule['state'] === 'firing',
            ];
        }
        $out = array_merge($out, $this->wake->choices($userId));
        foreach (self::KINDS as $kind => [$label, $detail]) {
            $out[] = [
                'key' => 'kind:' . $kind, 'group' => 'Everything else', 'label' => $label, 'detail' => $detail,
                'level' => $prefs['phone_' . $kind] ? 'notify' : 'off', 'levels' => ['off', 'notify'], 'active' => false,
            ];
        }

        return ['alerts_on' => (bool) $prefs['phone_alert'], 'choices' => $out];
    }

    /**
     * @param array<string, mixed> $input key and level, or alerts_on for all alerts at once
     * @return array{alerts_on: bool, choices: list<array<string, mixed>>}
     */
    public function set(int $userId, array $input): array
    {
        if (array_key_exists('alerts_on', $input)) {
            if (!is_bool($input['alerts_on'])) {
                throw ValidationException::withFields(['alerts_on' => 'alerts_on must be true or false.']);
            }
            (new ToolSettings($this->db))->save($userId, 'alerts', ['phone_alert' => $input['alerts_on']]);
            if (!array_key_exists('key', $input)) {
                return $this->list($userId);
            }
        }
        $key = $input['key'] ?? null;
        $level = $input['level'] ?? null;
        $found = null;
        foreach ($this->list($userId)['choices'] as $one) {
            $found = $one['key'] === $key ? $one : $found;
        }
        if ($found === null) {
            throw ValidationException::withFields(['key' => 'Pick a key from the list.']);
        }
        if (!in_array($level, $found['levels'], true)) {
            throw ValidationException::withFields(['level' => 'level must be ' . implode(', ', $found['levels']) . '.']);
        }
        [$source, $rest] = explode(':', $key, 2);
        match ($source) {
            'rule' => $this->rules->update($userId, (int) $rest, $level === 'off' ? ['phone' => false] : ['phone' => true, 'urgent' => $level === 'popup'], true),
            'wake' => $this->wake->choose($userId, $rest, $level),
            default => (new ToolSettings($this->db))->save($userId, 'alerts', ['phone_' . $rest => $level !== 'off']),
        };

        return $this->list($userId);
    }
}
