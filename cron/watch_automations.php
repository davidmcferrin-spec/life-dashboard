#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * cron/watch_automations.php — listen to Home Assistant and start automations at once.
 * systemd: lifedash-automations.service, always running. journalctl -u lifedash-automations
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/bootstrap.php';

ini_set('memory_limit', '256M');
(new Dashboard\Automation\AutomationLive(Dashboard\DB\Database::getInstance(), Dashboard\Support\Clock::fromConfig()))->run();
