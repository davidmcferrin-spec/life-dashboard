#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/bootstrap.php';

use Dashboard\DB\Database;
use Dashboard\Documents\DocumentService;
use Dashboard\Jarvis\Wizard;
use Dashboard\Support\Clock;
use Dashboard\Todo\TodoReminder;

$counts = (new Wizard(Database::getInstance(), Clock::fromConfig()))->runDue();

$reminded = (new TodoReminder(Database::getInstance(), Clock::fromConfig()))->run()
    + (new DocumentService(Database::getInstance(), Clock::fromConfig()))->remind();

echo '[' . date('Y-m-d H:i:s') . '] jarvis routines: '
    . $counts['ran'] . ' ran, ' . $counts['waiting'] . ' waiting, ' . $reminded . ' reminded' . PHP_EOL;
