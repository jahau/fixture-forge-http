<?php

declare(strict_types=1);

namespace FixtureForge;

/**
 * A JSON object in the output. Keeps member order and encodes an empty object as `{}` (a PHP
 * array would become `[]`), including members PHP objects cannot hold, such as "".
 */
final class JsonObject implements \JsonSerializable
{
    /** @param array<string, mixed> $members */
    public function __construct(public array $members = [])
    {
    }

    public function jsonSerialize(): object
    {
        return (object) $this->members;
    }
}
