<?php

declare(strict_types=1);

/**
 * scripts/backup-settings.php — what the backup needs from Settings → Backups, one NAME=value a line.
 * Only deploy/bin/lifedash-backup runs this. It holds secrets, so it is never written to a file.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

try {
    foreach ((new \Dashboard\Settings\BackupSettings(\Dashboard\DB\Database::getInstance()))->environment() as $name => $value) {
        echo $name . '=' . str_replace(["\r", "\n"], '', $value) . "\n";
    }
} catch (\Dashboard\Support\ValidationException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (\Throwable) {
    fwrite(STDERR, "the settings could not be read\n");
    exit(1);
}
