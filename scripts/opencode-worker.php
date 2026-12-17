<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This worker is command line only.\n");
    exit(1);
}

require dirname(__DIR__) . '/bootstrap.php';

use Dashboard\Agents\AgentActivity;
use Dashboard\Agents\OpenCodeJobs;
use Dashboard\Agents\OpenCodeSettings;
use Dashboard\Agents\PgAgentLedger;
use Dashboard\DB\Database;

$userId = (int) ($argv[1] ?? 0);
$jobId = (int) ($argv[2] ?? 0);
if ($userId < 1 || $jobId < 1) {
    fwrite(STDERR, "Usage: opencode-worker.php user job\n");
    exit(2);
}

$db = Database::getInstance();
$settings = new OpenCodeSettings($db);
$ledger = new PgAgentLedger($db);
$jobs = new OpenCodeJobs($ledger, static fn (): array => $settings->runtime(), null, new AgentActivity($ledger));
$jobs->perform($userId, $jobId);
