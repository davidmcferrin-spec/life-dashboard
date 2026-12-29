<?php

declare(strict_types=1);

namespace Dashboard\Shell;

use Dashboard\DB\Database;
use Dashboard\Settings\PreferenceService;

/** The time zone the top bar shows, taken from the Focus clock settings. */
final class ShellClock
{
    /**
     * A blank zone means the browser's own. The shell still renders when the
     * preference cannot be read.
     *
     * @return array{zone: string, auto: bool}
     */
    public static function read(int $userId): array
    {
        if ($userId <= 0) {
            return ['zone' => '', 'auto' => true];
        }
        try {
            $clock = (new PreferenceService(Database::getInstance()))->getFocusClock($userId);
        } catch (\RuntimeException) {
            return ['zone' => '', 'auto' => true];
        }

        return ['zone' => (string) ($clock['timezone'] ?? ''), 'auto' => !empty($clock['timezone_auto'])];
    }
}
