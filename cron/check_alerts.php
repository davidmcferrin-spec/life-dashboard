#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * cron/check_alerts.php — check every alert rule once, pass on Wake Hub's own alerts, and look at the backup and the scheduled jobs.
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
use Dashboard\Alerts\JobWatch;
use Dashboard\Alerts\WakeAlerts;
use Dashboard\DB\Database;

$started = microtime(true);
$db = Database::getInstance();
// Wake Hub's own alerts go first, so a problem with a rule cannot hold them up.
$wake = WakeAlerts::fromDatabase($db)->run();
if ($wake['hubs'] > 0) {
    printf("[%s] Wake Hub: %d new, %d over, %d not answering.\n", date('Y-m-d H:i:s'), $wake['fired'], $wake['cleared'], $wake['unread']);
}
$jobs = JobWatch::fromDatabase($db)->run();
if ($jobs['told'] + $jobs['over'] > 0) {
    printf("[%s] Jobs: %d need a look, %d work again.\n", date('Y-m-d H:i:s'), $jobs['told'], $jobs['over']);
}
$result = AlertRules::fromDatabase($db)->run();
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
