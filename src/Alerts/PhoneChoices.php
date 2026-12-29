<?php

declare(strict_types=1);

namespace Dashboard\Alerts;

use Dashboard\DB\Database;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Settings\ToolSettings;
use Dashboard\Support\ValidationException;

/**
 * One list of everything that tells the person something, and where it goes: the web, the phone, and
 * the voice pod, each on its own. level is how it reaches the phone. Each choice is stored where it already lives:
 * on the alert rule, with Wake Hub's probes, or in the alert preferences.
 */
final class PhoneChoices
{
    private const KINDS = [
        'reminder' => ['Todo reminder', 'Every day at 8:00 AM'],
        'document' => ['Documents about to expire', 'On the day set for each one, 7 days before, and that day'],
        'job' => ['Backups and scheduled jobs', 'When one fails, stops running, or works again'],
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

    /** @return array{alerts_on: bool, choices: list<array{key: string, group: string, label: string, detail: string, level: string, levels: list<string>, web: bool, pod: bool, active: bool}>} */
    public function list(int $userId): array
    {
        $prefs = ToolPrefs::read($this->db, $userId, 'alerts');
        $out = [];
        foreach ($this->rules->list($userId)['alerts'] as $rule) {
            $out[] = [
                'key' => 'rule:' . $rule['id'], 'group' => 'Your alerts', 'label' => $rule['name'], 'detail' => $rule['enabled'] ? '' : 'This alert is turned off',
                'level' => !$rule['phone'] ? 'off' : ($rule['urgent'] ? 'popup' : 'notify'), 'levels' => WakeAlerts::LEVELS,
                'web' => $rule['web'], 'pod' => $rule['pod'], 'active' => $rule['enabled'] && $rule['state'] === 'firing',
            ];
        }
        $out = array_merge($out, $this->wake->choices($userId));
        foreach (self::KINDS as $kind => [$label, $detail]) {
            $out[] = [
                'key' => 'kind:' . $kind, 'group' => 'Everything else', 'label' => $label, 'detail' => $detail,
                'level' => $prefs['phone_' . $kind] ? 'notify' : 'off', 'levels' => ['off', 'notify'],
                'web' => (bool) $prefs['web_' . $kind], 'pod' => (bool) $prefs['pod_' . $kind], 'active' => $kind === 'job' && JobWatch::active($this->db),
            ];
        }

        return ['alerts_on' => (bool) $prefs['phone_alert'], 'choices' => $out];
    }

    /**
     * @param array<string, mixed> $input key with level, web, or pod, or alerts_on for all alerts on the phone at once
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
        $set = array_intersect_key($input, ['level' => 1, 'web' => 1, 'pod' => 1]);
        $found = null;
        foreach ($this->list($userId)['choices'] as $one) {
            $found = $one['key'] === $key ? $one : $found;
        }
        if ($found === null) {
            throw ValidationException::withFields(['key' => 'Pick a key from the list.']);
        }
        if ($set === []) {
            throw ValidationException::withFields(['level' => 'Send level, web, or pod.']);
        }
        foreach (['web', 'pod'] as $channel) {
            if (array_key_exists($channel, $set) && !is_bool($set[$channel])) {
                throw ValidationException::withFields([$channel => $channel . ' must be true or false.']);
            }
        }
        $level = $set['level'] ?? null;
        if (array_key_exists('level', $set) && !in_array($level, $found['levels'], true)) {
            throw ValidationException::withFields(['level' => 'level must be ' . implode(', ', $found['levels']) . '.']);
        }
        [$source, $rest] = explode(':', $key, 2);
        match ($source) {
            'rule' => $this->rules->update($userId, (int) $rest, array_diff_key($set, ['level' => 1]) + match ($level) {
                null => [],
                'off' => ['phone' => false],
                default => ['phone' => true, 'urgent' => $level === 'popup'],
            }, true),
            'wake' => $this->wake->choose($userId, $rest, $set),
            default => (new ToolSettings($this->db))->save($userId, 'alerts', ($level === null ? [] : ['phone_' . $rest => $level !== 'off'])
                + (isset($set['web']) ? ['web_' . $rest => $set['web']] : []) + (isset($set['pod']) ? ['pod_' . $rest => $set['pod']] : [])),
        };

        return $this->list($userId);
    }
}
