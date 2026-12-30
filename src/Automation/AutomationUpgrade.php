<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\DB\Database;

/**
 * Rules saved before migration 0102, moved to triggers, only_if, and steps. They ran without asking, so their
 * steps are marked just_do and go on as before. Each is moved once.
 */
final class AutomationUpgrade
{
    public static function run(Database $db): int
    {
        $rows = $db->fetchAll('SELECT id, trigger, conditions, actions, wait_minutes FROM automations WHERE steps IS NULL');
        foreach ($rows as $row) {
            $new = self::convert(json_decode((string) $row['trigger'], true), json_decode((string) $row['conditions'], true), json_decode((string) $row['actions'], true), (int) $row['wait_minutes']);
            $db->execute('UPDATE automations SET triggers = ?::jsonb, only_if = ?::jsonb, steps = ?::jsonb WHERE id = ? AND steps IS NULL', [
                AutomationRules::json($new['triggers']), $new['only_if'] === null ? null : AutomationRules::json($new['only_if']), AutomationRules::json($new['steps']), (int) $row['id'],
            ]);
        }

        return count($rows);
    }

    /**
     * @param array<string, mixed> $trigger
     * @param array<string, mixed> $only
     * @param list<array<string, mixed>> $actions
     * @return array{triggers: list<array<string, mixed>>, only_if: array<string, mixed>|null, steps: list<array<string, mixed>>}
     */
    public static function convert(array $trigger, array $only, array $actions, int $wait): array
    {
        $reading = static fn (array $one): array => ['kind' => 'reading', 'key' => 'ha|' . $one['entity_id'] . '|state', 'name' => $one['name'], 'unit' => '', 'op' => 'is', 'value' => $one['is']];
        $new = match ($trigger['kind']) {
            'alert_on', 'alert_off' => ['kind' => 'alert', 'alert_id' => $trigger['alert_id'], 'on' => $trigger['kind'] === 'alert_on'],
            'state' => $reading($trigger),
            default => $trigger,
        };
        if ($trigger['kind'] !== 'time') {
            $new['for_minutes'] = $wait;
        }
        $of = array_map(static fn (array $one): array => ['kind' => 'place'] + $one, $only['where'] ?? []);
        if (isset($only['state'])) {
            $of[] = $reading($only['state']);
        }
        if (isset($only['after'], $only['before'])) {
            $of[] = ['kind' => 'between', 'after' => $only['after'], 'before' => $only['before']];
        }
        if (($only['days'] ?? []) !== []) {
            $of[] = ['kind' => 'days', 'days' => $only['days']];
        }

        return [
            'triggers' => [$new],
            'only_if' => $of === [] ? null : ['kind' => 'all', 'of' => $of],
            'steps' => array_map(static function (array $one): array {
                if ($one['do'] === 'home') {
                    return ['do' => 'home', 'entity_id' => $one['entity_id'], 'service' => strstr($one['entity_id'], '.', true) . '.' . $one['service']] + (isset($one['name']) ? ['name' => $one['name']] : []) + ['just_do' => true, 'confirm' => true];
                }

                return $one['do'] === 'notify' ? $one : $one + ['just_do' => true];
            }, $actions),
        ];
    }
}
