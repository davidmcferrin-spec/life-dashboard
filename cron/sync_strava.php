#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * cron/sync_strava.php — pull Strava activities for the connected user.
 *
 *   php cron/sync_strava.php
 * systemd: lifedash-job@strava every 30 minutes.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/bootstrap.php';

use Dashboard\DB\Database;
use Dashboard\Health\StravaException;
use Dashboard\Health\StravaService;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

$started = microtime(true);
echo '[' . date('Y-m-d H:i:s') . '] Starting Strava sync...' . PHP_EOL;

try {
    $result = (new StravaService(Database::getInstance(), Clock::fromConfig()))->syncOwner();
} catch (StravaException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
} catch (ValidationException $e) {
    echo $e->getMessage() . PHP_EOL;
    exit(0);
}

echo sprintf(
    '[%s] Done. connected=%s activities=%d %.2fs',
    date('Y-m-d H:i:s'),
    !empty($result['connected']) ? 'yes' : 'no',
    (int) ($result['activities'] ?? 0),
    microtime(true) - $started,
) . PHP_EOL;

if (!empty($result['error'])) {
    echo $result['error'] . PHP_EOL;
}

exit(0);
