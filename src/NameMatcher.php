<?php

declare(strict_types=1);

namespace FixtureForge;

/** Case-insensitive name matching where `*` matches any run of characters. */
final class NameMatcher
{
    /** @var list<string> */
    private array $regexes;

    /** @param list<string> $patterns */
    public function __construct(array $patterns)
    {
        $this->regexes = array_map(
            static fn (string $p): string => '/^' . str_replace('\*', '.*', preg_quote(strtolower($p), '/')) . '$/s',
            $patterns,
        );
    }

    public function matches(string $name): bool
    {
        $lower = strtolower($name);
        foreach ($this->regexes as $regex) {
            if (preg_match($regex, $lower) === 1) {
                return true;
            }
        }

        return false;
    }
}
