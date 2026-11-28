<?php

declare(strict_types=1);

namespace FixtureForge;

/**
 * Replaces identifiers with synthetic ones, numbered in order of first appearance. The same
 * original value always maps to the same synthetic value within one input, so relationships
 * (an order's customer_id and the customer's id, or /orders/42 and "id": 42) survive.
 * Original values are never hashed or stored in the output. 0 and "" are kept, as they usually
 * mean "none".
 */
final class IdentifierMap
{
    /** @var array<string, int> */
    private array $numbers = [];

    /** @var array<string, int> */
    private array $strings = [];

    /** @var array<string, int> */
    private array $emails = [];

    public int $replaced = 0;

    public const FIRST_NUMBER = 1001;

    /** Numbers and numeric strings share one sequence so 42 and "42" stay linked. */
    public function id(int|string $value): int|string
    {
        if ($value === 0 || $value === '0' || $value === '') {
            return $value; // "no id" (such as parent_id 0) keeps its meaning
        }
        $this->replaced++;
        if (is_int($value) || preg_match('/^[0-9]{1,18}$/', $value) === 1) {
            $key = (string) $value;
            $this->numbers[$key] ??= self::FIRST_NUMBER + count($this->numbers);
            $synthetic = $this->numbers[$key];

            return is_int($value) ? $synthetic : (string) $synthetic;
        }
        $this->strings[$value] ??= count($this->strings) + 1;

        return sprintf('id-%04d', $this->strings[$value]);
    }

    public function email(string $value, string $host): string
    {
        $this->replaced++;
        $this->emails[strtolower($value)] ??= count($this->emails) + 1;

        return sprintf('user-%04d@%s', $this->emails[strtolower($value)], $host);
    }

    public function distinct(): int
    {
        return count($this->numbers) + count($this->strings) + count($this->emails);
    }
}
