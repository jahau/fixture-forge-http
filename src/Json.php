<?php

declare(strict_types=1);

namespace FixtureForge;

final class Json
{
    /**
     * Deterministic encoding: fixed member order (as built), shortest round-trip floats,
     * unescaped slashes and Unicode, four-space indentation, LF newlines and a final newline.
     */
    public static function encode(mixed $value): string
    {
        $previous = ini_set('serialize_precision', '-1');
        try {
            return json_encode(
                $value,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
            ) . "\n";
        } finally {
            if ($previous !== false) {
                ini_set('serialize_precision', $previous);
            }
        }
    }
}
