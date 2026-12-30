#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * cron/run_automations.php — read where the person and the car are from Home Assistant, look at every trigger,
 * and go on with the runs that are due.
 *
 *   php cron/run_automations.php          the regular check
 *   php cron/run_automations.php --run=12 go on with one run, as lifedash-automations starts it
 * systemd: lifedash-job@automations every 2 minutes.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/bootstrap.php';

use Dashboard\Automation\AutomationRunner;
use Dashboard\DB\Database;

$runner = AutomationRunner::fromDatabase(Database::getInstance());
$one = getopt('', ['run:'])['run'] ?? null;
if (is_string($one)) {
    $runner->advance((int) $one);
    exit(0);
}
$started = microtime(true);
$result = $runner->tick();
printf("[%s] Done. %d started, %d ran, %d failed. %.2fs\n", date('Y-m-d H:i:s'), $result['started'], $result['ran'], $result['failed'], microtime(true) - $started);
