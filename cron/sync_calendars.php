#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * cron/sync_calendars.php — read every saved calendar feed.
 *
 *   php cron/sync_calendars.php
 * systemd: lifedash-job@calendar every 15 minutes.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/bootstrap.php';

use Dashboard\Calendar\CalendarService;
use Dashboard\DB\Database;
use Dashboard\Support\Clock;

$started = microtime(true);
$result = (new CalendarService(Database::getInstance(), Clock::fromConfig()))->syncAll();
printf("[%s] Done. %d read, %d failed. %.2fs\n", date('Y-m-d H:i:s'), $result['checked'] - $result['failed'], $result['failed'], microtime(true) - $started);
