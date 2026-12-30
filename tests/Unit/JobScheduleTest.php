<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\System\SystemHealthService;
use PHPUnit\Framework\TestCase;

/** Each watched job has something that starts it, and logs the time the dashboard expects. */
final class JobScheduleTest extends TestCase
{
    public function testEveryWatchedJobHasATimer(): void
    {
        $dir = dirname(__DIR__, 2) . '/deploy/systemd/lifedash-';
        foreach (array_keys(SystemHealthService::JOBS) as $job) {
            self::assertTrue(is_file($dir . 'job-' . $job . '.timer') || is_file($dir . $job . '.timer'), $job . ' has no timer.');
        }
    }

    public function testJobLogsUseLocalTime(): void
    {
        foreach (glob(dirname(__DIR__, 2) . '/cron/*.php') ?: [] as $file) {
            self::assertStringNotContainsString("'[' . gmdate(", (string) file_get_contents($file), basename($file) . ' logs UTC.');
        }
    }
}
