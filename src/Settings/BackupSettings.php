<?php

declare(strict_types=1);

namespace Dashboard\Settings;

use Dashboard\CloudStorage\ConnectionRepository;
use Dashboard\CloudStorage\CredentialCrypto;
use Dashboard\CloudStorage\UserDropboxAppService;
use Dashboard\DB\Database;
use Dashboard\Support\ValidationException;

/**
 * Where the nightly backup is copied, set on Settings → Backups. The backup itself runs as root
 * (deploy/bin/lifedash-backup) and reads this through scripts/backup-settings.php.
 */
final class BackupSettings
{
    public const KEY = 'backup';

    /** here means the person chose to keep it on this server only. Blank means nothing was chosen. */
    private const PLACES = ['here', 'dropbox', 's3'];

    private const RUNNING = 7200;

    public function __construct(
        private readonly Database $db,
        private readonly ServiceControl $services = new ServiceControl(),
        private readonly string $dir = '/var/lib/lifedash',
    ) {}

    /** @return array<string, mixed> what is saved, with no secret in it */
    public function view(int $userId): array
    {
        $saved = $this->read();

        return [
            'where' => $saved['where'] ?? '',
            'folder' => $saved['folder'] ?? 'lifedash-backups',
            'keep_days' => (int) ($saved['keep_days'] ?? 7),
            's3_endpoint' => $saved['s3_endpoint'] ?? '',
            's3_bucket' => $saved['s3_bucket'] ?? '',
            's3_key_id' => $saved['s3_key_id'] ?? '',
            's3_secret_hint' => SecretMask::hint($saved['s3_secret'] ?? ''),
            'dropbox_connected' => $this->dropbox((int) ($saved['dropbox_user'] ?? $userId)) !== null || $this->dropbox($userId) !== null,
            'recovery_key_set' => ($saved['recovery_key'] ?? '') !== '',
            'last' => $this->last(),
            'running' => $this->running(),
        ];
    }

    /**
     * Omitted fields stay. The first copy off this server also makes the recovery key.
     *
     * @param array<string, mixed> $input
     */
    public function save(array $input, int $userId): void
    {
        $saved = $this->read();
        foreach (['where', 'folder', 's3_endpoint', 's3_bucket', 's3_key_id', 's3_secret'] as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = is_string($input[$key]) ? trim($input[$key]) : throw ValidationException::withFields([$key => $key . ' must be text.']);
            // A blank secret keeps the one that is saved.
            if ($key !== 's3_secret' || $value !== '') {
                $saved[$key] = $value;
            }
        }
        if (array_key_exists('keep_days', $input)) {
            $days = filter_var($input['keep_days'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
            $saved['keep_days'] = $days === false ? throw ValidationException::withFields(['keep_days' => 'Days to keep is 1 to 365.']) : $days;
        }
        $where = $saved['where'] ?? '';
        if (!in_array($where, self::PLACES, true)) {
            throw ValidationException::withFields(['where' => 'Pick Dropbox, S3, or this server only.']);
        }
        $saved['folder'] = trim($saved['folder'] ?? 'lifedash-backups', '/');
        if (preg_match('#^[A-Za-z0-9_-][A-Za-z0-9._ -]*(/[A-Za-z0-9_-][A-Za-z0-9._ -]*)*$#', $saved['folder']) !== 1 || strlen($saved['folder']) > 120) {
            throw ValidationException::withFields(['folder' => 'Folder is letters, digits, spaces, dots, dashes, and slashes.']);
        }
        if ($where === 'dropbox') {
            if ($this->dropbox($userId) === null) {
                throw ValidationException::withFields(['where' => 'Connect Dropbox first, on Settings, Clipboard.']);
            }
            $saved['dropbox_user'] = $userId;
        }
        if ($where === 's3') {
            $saved['s3_endpoint'] = rtrim($saved['s3_endpoint'] ?? '', '/');
            if (preg_match('#^https?://[A-Za-z0-9.-]+(:\d{1,5})?$#', $saved['s3_endpoint']) !== 1) {
                throw ValidationException::withFields(['s3_endpoint' => 'The address looks like https://s3.us-east-1.amazonaws.com.']);
            }
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,62}$/', $saved['s3_bucket'] ?? '') !== 1) {
                throw ValidationException::withFields(['s3_bucket' => 'Enter the bucket\'s name.']);
            }
            foreach (['s3_key_id' => 'key id', 's3_secret' => 'secret key'] as $key => $name) {
                if (preg_match('/^[\x21-\x7E]{1,300}$/', $saved[$key] ?? '') !== 1) {
                    throw ValidationException::withFields([$key => 'Enter the ' . $name . '.']);
                }
            }
        }
        if ($where !== 'here' && ($saved['recovery_key'] ?? '') === '') {
            $saved['recovery_key'] = rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
        }
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, $saved, $userId);
    }

    /** What opens the copies. Without it they cannot be read, so the person keeps it somewhere else too. */
    public function recoveryKey(): string
    {
        return $this->read()['recovery_key'] ?? '';
    }

    /** Whether the person chose to keep backups on this server only. */
    public function staysHere(): bool
    {
        return ($this->read()['where'] ?? '') === 'here';
    }

    public function runNow(): void
    {
        $this->services->request('backup-now');
    }

    /**
     * What restic and rclone need, for the root script only.
     *
     * @return array<string, string>
     */
    public function environment(): array
    {
        $saved = $this->read();
        $out = ['LOCAL_KEEP_DAYS' => (string) (int) ($saved['keep_days'] ?? 7)];
        $where = $saved['where'] ?? '';
        if ($where === '' || $where === 'here') {
            return $out;
        }
        $out['RESTIC_PASSWORD'] = $saved['recovery_key'];
        if ($where === 's3') {
            return $out + [
                'RESTIC_REPOSITORY' => 's3:' . $saved['s3_endpoint'] . '/' . $saved['s3_bucket'] . '/' . $saved['folder'],
                'AWS_ACCESS_KEY_ID' => $saved['s3_key_id'],
                'AWS_SECRET_ACCESS_KEY' => $saved['s3_secret'],
            ];
        }
        $dropbox = $this->dropbox((int) ($saved['dropbox_user'] ?? 0));
        if ($dropbox === null) {
            throw new ValidationException('Dropbox is not connected any more. Connect it again, or pick another place on Settings, Backups');
        }

        return $out + [
            'RESTIC_REPOSITORY' => 'rclone:dropbox:' . $saved['folder'],
            'RCLONE_CONFIG_DROPBOX_TYPE' => 'dropbox',
            'RCLONE_CONFIG_DROPBOX_CLIENT_ID' => $dropbox['app_key'],
            'RCLONE_CONFIG_DROPBOX_CLIENT_SECRET' => $dropbox['app_secret'],
            // Already expired, so rclone asks Dropbox for a new one with the refresh token.
            'RCLONE_CONFIG_DROPBOX_TOKEN' => json_encode(['access_token' => 'expired', 'token_type' => 'bearer', 'refresh_token' => $dropbox['refresh_token'], 'expiry' => '2020-01-01T00:00:00Z'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
    }

    /** @return array{app_key: string, app_secret: string, refresh_token: string}|null */
    private function dropbox(int $userId): ?array
    {
        $row = (new ConnectionRepository($this->db))->findActiveByUserId($userId);
        $app = (new UserDropboxAppService($this->db))->getCredentials($userId);
        if ($row === null || $row['provider'] !== 'dropbox' || $app === null) {
            return null;
        }
        try {
            $token = (string) (CredentialCrypto::decryptJson((string) $row['credentials_encrypted'])['refresh_token'] ?? '');
        } catch (\Throwable) {
            return null;
        }

        return $token === '' ? null : $app + ['refresh_token' => $token];
    }

    /** @return array{at: string, ok: bool, offsite: bool, message: string}|null */
    private function last(): ?array
    {
        $file = $this->dir . '/backup-status.json';
        $raw = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($raw) && is_string($raw['at'] ?? null)
            ? ['at' => $raw['at'], 'ok' => ($raw['ok'] ?? false) === true, 'offsite' => ($raw['offsite'] ?? false) === true, 'message' => (string) ($raw['message'] ?? '')]
            : null;
    }

    private function running(): bool
    {
        $file = $this->dir . '/backup-running';

        return is_file($file) && time() - (int) filemtime($file) < self::RUNNING;
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        return (new SystemSettingsRepository($this->db))->getJson(self::KEY) ?? [];
    }
}
