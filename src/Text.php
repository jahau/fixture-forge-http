<?php

declare(strict_types=1);

namespace FixtureForge;

final class Text
{
    /**
     * For terminal output: control characters become '?', invalid UTF-8 bytes become '?' (without
     * needing ext-mbstring), and long values are shortened.
     */
    public static function printable(string $value, int $max = 120): string
    {
        $clean = preg_replace('/[\x00-\x1f\x7f]/', '?', $value) ?? '';
        if (!self::isUtf8($clean)) {
            $clean = preg_replace('/[\x80-\xff]/', '?', $clean) ?? '';
        }

        return strlen($clean) > $max ? substr($clean, 0, $max) . '...' : $clean;
    }

    public static function isUtf8(string $value): bool
    {
        return preg_match('//u', $value) === 1;
    }
}
