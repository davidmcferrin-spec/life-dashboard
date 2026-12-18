<?php

declare(strict_types=1);

namespace Dashboard\Support;

/**
 * Settings notices stored for the next page.
 * A string is an older success notice. kind or type error is a failure.
 */
final class SettingsFlash
{
    public const KEY = 'settings_flash';

    public static function ok(string $text): void
    {
        $_SESSION[self::KEY] = ['kind' => 'ok', 'text' => $text];
    }

    public static function error(string $text): void
    {
        $_SESSION[self::KEY] = ['kind' => 'error', 'text' => $text];
    }

    /**
     * @return array{kind: string, text: string}|null
     */
    public static function normalize(mixed $flash): ?array
    {
        if (is_string($flash)) {
            $text = trim($flash);
            if ($text === '') {
                return null;
            }

            return ['kind' => 'ok', 'text' => $text];
        }
        if (!is_array($flash)) {
            return null;
        }
        $text = trim((string) ($flash['text'] ?? $flash['message'] ?? ''));
        if ($text === '') {
            return null;
        }
        $kind = (string) ($flash['kind'] ?? $flash['type'] ?? 'ok');

        return [
            'kind' => $kind === 'error' ? 'error' : 'ok',
            'text' => $text,
        ];
    }
}
