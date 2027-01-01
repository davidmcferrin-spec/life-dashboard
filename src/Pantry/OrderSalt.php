<?php

declare(strict_types=1);

namespace Dashboard\Pantry;

/**
 * Salt wording on a substitution. A change is flagged even when the order marked it approved.
 */
final class OrderSalt
{
    public static function differs(string $original, string $got): bool
    {
        $from = self::mark($original);
        $to = self::mark($got);
        if ($from === '' && $to === '') {
            return false;
        }

        return $from !== $to;
    }

    public static function mark(string $name): string
    {
        $text = mb_strtolower($name);
        if (preg_match('/\b(unsalted|no salt|without salt|salt[- ]free)\b/', $text) === 1) {
            return 'unsalted';
        }
        if (preg_match('/\b(lightly salted|salted|with salt)\b/', $text) === 1) {
            return 'salted';
        }

        return '';
    }
}
