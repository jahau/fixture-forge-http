<?php

declare(strict_types=1);

namespace FixtureForge\Exception;

/** Malformed, oversized or unsupported input (exit code 2). Messages never contain input values. */
final class InvalidInputException extends \RuntimeException
{
}
