#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * cron/check_alerts.php — check every alert rule once.
 *
 *   php cron/check_alerts.php
 * systemd: lifedash-job@alerts every 5 minutes.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/bootstrap.php';

use Dashboard\Alerts\AlertRules;
use Dashboard\DB\Database;

$started = microtime(true);
$result = AlertRules::fromDatabase(Database::getInstance())->run();
echo $result['busy']
    ? sprintf('[%s] Done. Another check is still running.', date('Y-m-d H:i:s'))
    : sprintf(
        '[%s] Done. %d checked, %d fired, %d cleared, %d not readable. %.2fs',
        date('Y-m-d H:i:s'),
        $result['checked'],
        $result['fired'],
        $result['cleared'],
        $result['unread'],
        microtime(true) - $started,
    );
echo PHP_EOL;
