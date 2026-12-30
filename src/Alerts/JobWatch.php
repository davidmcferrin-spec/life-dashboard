<?php

declare(strict_types=1);

namespace Dashboard\Alerts;

use Dashboard\DB\Database;
use Dashboard\Notification\NotificationService;
use Dashboard\Settings\BackupSettings;
use Dashboard\System\SystemHealthService;

/**
 * Says when the nightly backup or a scheduled job fails or stops running, and when it works again.
 * It runs with the alert checks, and tells each admin once. job_watch holds only what is wrong now.
 */
final class JobWatch
{
    public const BACKUP = 'backup';

    /** A problem has to be there at two checks, so a restart of the server is not one. */
    private const WAIT = 240;

    /** The backup runs every night. */
    private const BACKUP_LATE = 36 * 3600;

    /** Minutes a job may be quiet when its usual limit is too short, such as over a weekend. */
    private const QUIET = ['stocksheet' => 5760];

    /** A job that runs this seldom is told about at its first failure. Others get a second try. */
    private const SELDOM = 240;

    public function __construct(
        private readonly Database $db,
        private readonly SystemHealthService $health,
        private readonly NotificationService $notes,
        private readonly string $backupFile = '/var/lib/lifedash/backup-status.json',
    ) {}

    public static function fromDatabase(Database $db): self
    {
        return new self($db, new SystemHealthService($db), new NotificationService($db));
    }

    /**
     * Every job and the backup as they are now. unknown means it has never run here.
     *
     * @return list<array{job: string, label: string, state: string, detail: string, last_run_at: ?string}>
     */
    public function states(?int $now = null): array
    {
        $now ??= time();
        $out = [$this->backup($now)];
        foreach ($this->health->getCronJobs() as $id => $job) {
            $last = $job['last_run_at'];
            $at = $last === null ? false : strtotime((string) $last);
            $row = ['job' => (string) $id, 'label' => (string) $job['label'], 'state' => 'ok', 'detail' => '', 'last_run_at' => $at === false ? null : gmdate('Y-m-d\TH:i:s\Z', $at)];
            $limit = self::QUIET[$id] ?? 2 * (int) $job['stale_minutes'];
            if ($at === false) {
                $row['state'] = 'unknown';
            } elseif ($job['failures'] >= ((int) $job['stale_minutes'] >= self::SELDOM ? 1 : 2)) {
                $row['state'] = 'failed';
                $row['detail'] = 'The last ' . ($job['failures'] === 1 ? 'run' : $job['failures'] . ' runs') . ' failed.';
            } elseif ($now - $at > $limit * 60) {
                $row['state'] = 'late';
                $row['detail'] = 'It last ran ' . self::ago($now - $at) . ' ago.';
            }
            $out[] = $row;
        }

        return $out;
    }

    /** @return array{told: int, over: int} */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $known = array_column($this->db->fetchAll('SELECT job, state, detail, told, EXTRACT(EPOCH FROM since)::bigint AS since FROM job_watch'), null, 'job');
        $new = [];
        $over = [];
        foreach ($this->states($now) as $one) {
            $was = $known[$one['job']] ?? null;
            if ($one['state'] === 'unknown') {
                continue;
            }
            if ($one['state'] === 'ok') {
                if ($was !== null && $this->db->execute('DELETE FROM job_watch WHERE job = ?', [$one['job']]) > 0 && self::truthy($was['told'])) {
                    $over[] = $one;
                }
                continue;
            }
            if ($was === null || $was['state'] !== $one['state']) {
                $this->db->execute(
                    'INSERT INTO job_watch (job, state, detail, since, told) VALUES (?, ?, ?, ?, false)
                     ON CONFLICT (job) DO UPDATE SET state = EXCLUDED.state, detail = EXCLUDED.detail, since = EXCLUDED.since, told = false',
                    [$one['job'], $one['state'], $one['detail'], gmdate('Y-m-d H:i:s', $now)]
                );
            } elseif (!self::truthy($was['told']) && $now - (int) $was['since'] >= self::WAIT) {
                // Two runs at once: only the one that changes the row tells.
                if ($this->db->execute('UPDATE job_watch SET told = true, detail = ? WHERE job = ? AND NOT told', [$one['detail'], $one['job']]) > 0) {
                    $new[] = $one;
                }
            }
        }
        if ($new !== []) {
            $this->tell(
                count($new) === 1 ? $new[0]['label'] . ' ' . self::word($new[0]['state']) : count($new) . ' scheduled jobs need a look',
                count($new) === 1 ? $new[0]['detail'] : implode(' ', array_map(static fn (array $one): string => $one['label'] . ' ' . self::word($one['state']) . '.', $new)),
                count($new) === 1 && $new[0]['job'] === self::BACKUP ? '/settings/backups' : '/settings/system'
            );
        }
        if ($over !== []) {
            $this->tell(count($over) === 1 ? $over[0]['label'] . ' works again' : count($over) . ' scheduled jobs work again', count($over) === 1 ? '' : implode(', ', array_column($over, 'label')) . '.', '/settings/system');
        }

        return ['told' => count($new), 'over' => count($over)];
    }

    /** Whether something was told and is still wrong. */
    public static function active(Database $db): bool
    {
        return (int) $db->fetchScalar('SELECT COUNT(*) FROM job_watch WHERE told') > 0;
    }

    /** @return array{job: string, label: string, state: string, detail: string, last_run_at: ?string} */
    private function backup(int $now): array
    {
        $row = ['job' => self::BACKUP, 'label' => 'Nightly backup', 'state' => 'unknown', 'detail' => 'No backup has been recorded on this server.', 'last_run_at' => null];
        $raw = is_readable($this->backupFile) ? json_decode((string) file_get_contents($this->backupFile), true) : null;
        $at = is_array($raw) && is_string($raw['at'] ?? null) ? strtotime($raw['at']) : false;
        if ($at === false) {
            return $row;
        }
        $row['last_run_at'] = gmdate('Y-m-d\TH:i:s\Z', $at);
        if (($raw['ok'] ?? false) !== true) {
            return ['state' => 'failed', 'detail' => mb_substr(ucfirst((string) ($raw['message'] ?? 'It did not finish')), 0, 200) . '.'] + $row;
        }
        if ($now - $at > self::BACKUP_LATE) {
            return ['state' => 'late', 'detail' => 'The last one finished ' . self::ago($now - $at) . ' ago.'] + $row;
        }
        if (($raw['offsite'] ?? false) !== true && !(new BackupSettings($this->db))->staysHere()) {
            return ['state' => 'local', 'detail' => 'The copies are on this server\'s own disk. Pick Dropbox or S3 on Settings, Backups.'] + $row;
        }

        return ['state' => 'ok', 'detail' => ''] + $row;
    }

    private function tell(string $title, string $body, string $href): void
    {
        foreach ($this->db->fetchAll('SELECT id FROM users WHERE is_admin = 1 ORDER BY id') as $user) {
            $this->notes->create((int) $user['id'], mb_substr($title, 0, 160), mb_substr($body, 0, 1000), $href, 'job');
        }
    }

    private static function word(string $state): string
    {
        return match ($state) {
            'failed' => 'failed',
            'local' => 'has no copy off this server',
            default => 'has stopped running',
        };
    }

    private static function ago(int $seconds): string
    {
        return $seconds < 7200 ? intdiv($seconds, 60) . ' minutes' : ($seconds < 172800 ? intdiv($seconds, 3600) . ' hours' : intdiv($seconds, 86400) . ' days');
    }

    private static function truthy(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }
}
