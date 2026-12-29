#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * cron/run_automations.php — read where the person and the car are from Home Assistant, and run the rules that are due.
 *
 *   php cron/run_automations.php
 * systemd: lifedash-job@automations every 2 minutes.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/bootstrap.php';

use Dashboard\Automation\AutomationRunner;
use Dashboard\DB\Database;

$started = microtime(true);
$result = AutomationRunner::fromDatabase(Database::getInstance())->tick();
printf("[%s] Done. %d ran, %d failed. %.2fs\n", date('Y-m-d H:i:s'), $result['ran'], $result['failed'], microtime(true) - $started);
