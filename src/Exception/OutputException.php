<?php

declare(strict_types=1);

namespace FixtureForge\Exception;

/** The output cannot be written safely (exit code 2 for refusals, 3 for I/O failures). */
final class OutputException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $refused = true)
    {
        parent::__construct($message);
    }
}
