<?php

declare(strict_types=1);

namespace FixtureForge;

use FixtureForge\Exception\UsageException;

/**
 * A small JSONPath subset, matched against the concrete location of each value:
 *
 *   $            the document root
 *   .name        a member          ['name'] / ["name"]  a member with any characters
 *   .*  [*]      any member or element
 *   [N]          array element N (0-based)
 *   ..name       `name` at any depth below          ..*  anything below
 *
 * Filters, slices, unions and script expressions are not supported and are rejected.
 */
final class JsonPath
{
    private const DESCENDANT = ['..', ''];
    private const ANY = ['*', ''];

    /** @param list<array{0: string, 1: string|int}> $segments */
    private function __construct(public readonly string $expression, private readonly array $segments)
    {
    }

    public static function parse(string $expression): self
    {
        $fail = static fn (string $why): UsageException => new UsageException(sprintf('invalid JSON path "%s": %s', $expression, $why));
        if (!str_starts_with($expression, '$')) {
            throw $fail('it must start with $');
        }
        $segments = [];
        $i = 1;
        $n = strlen($expression);
        while ($i < $n) {
            $c = $expression[$i];
            if ($c === '.') {
                $descendant = $i + 1 < $n && $expression[$i + 1] === '.';
                $i += $descendant ? 2 : 1;
                if ($descendant) {
                    $segments[] = self::DESCENDANT;
                    if ($i < $n && $expression[$i] === '[') {
                        continue;
                    }
                }
                if ($i < $n && $expression[$i] === '*') {
                    $segments[] = self::ANY;
                    $i++;
                    continue;
                }
                if (!preg_match('/\G[A-Za-z0-9_$@-]+/', $expression, $m, 0, $i)) {
                    throw $fail('expected a member name after "."');
                }
                $segments[] = ['member', $m[0]];
                $i += strlen($m[0]);
            } elseif ($c === '[') {
                if (preg_match('/\G\[\*\]/', $expression, $m, 0, $i)) {
                    $segments[] = self::ANY;
                } elseif (preg_match('/\G\[(0|[1-9][0-9]{0,8})\]/', $expression, $m, 0, $i)) {
                    $segments[] = ['index', (int) $m[1]];
                } elseif (preg_match('/\G\[(\'|")((?:(?!\1)[^\\\\]|\\\\.)*)\1\]/', $expression, $m, 0, $i)) {
                    $segments[] = ['member', stripcslashes($m[2])];
                } else {
                    throw $fail('unsupported bracket expression (use [N], [*] or [\'name\'])');
                }
                $i += strlen($m[0]);
            } else {
                throw $fail(sprintf('unexpected character "%s"', $c));
            }
        }
        if ($segments !== [] && end($segments) === self::DESCENDANT) {
            throw $fail('".." must be followed by a member or *');
        }

        return new self($expression, $segments);
    }

    /** @param list<string|int> $location keys (strings) and indices (ints) from the root */
    public function matches(array $location): bool
    {
        return $this->match(0, $location, 0);
    }

    /** @param list<string|int> $location */
    private function match(int $s, array $location, int $p): bool
    {
        if ($s === count($this->segments)) {
            return $p === count($location);
        }
        $segment = $this->segments[$s];
        if ($segment === self::DESCENDANT) {
            for ($k = $p; $k < count($location); $k++) {
                if ($this->match($s + 1, $location, $k)) {
                    return true;
                }
            }

            return false;
        }
        if ($p === count($location)) {
            return false;
        }
        $step = $location[$p];
        $ok = match ($segment[0]) {
            '*' => true,
            'member' => is_string($step) && $step === $segment[1],
            'index' => is_int($step) && $step === $segment[1],
            default => false,
        };

        return $ok && $this->match($s + 1, $location, $p + 1);
    }
}
