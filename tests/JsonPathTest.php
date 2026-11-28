<?php

declare(strict_types=1);

namespace FixtureForge\Tests;

use FixtureForge\Exception\UsageException;
use FixtureForge\JsonPath;
use FixtureForge\NameMatcher;
use PHPUnit\Framework\Attributes\DataProvider;

final class JsonPathTest extends TestCase
{
    /** @return iterable<string, array{string, list<string|int>, bool}> */
    public static function cases(): iterable
    {
        yield 'member' => ['$.billing.email', ['billing', 'email'], true];
        yield 'member mismatch' => ['$.billing.email', ['shipping', 'email'], false];
        yield 'too short' => ['$.billing.email', ['billing'], false];
        yield 'too long' => ['$.billing', ['billing', 'email'], false];
        yield 'index' => ['$.line_items[0].sku', ['line_items', 0, 'sku'], true];
        yield 'index mismatch' => ['$.line_items[1].sku', ['line_items', 0, 'sku'], false];
        yield 'wildcard index' => ['$.line_items[*].sku', ['line_items', 3, 'sku'], true];
        yield 'wildcard member' => ['$.meta.*', ['meta', 'anything'], true];
        yield 'descendant' => ['$..token', ['a', 0, 'b', 'token'], true];
        yield 'descendant at root' => ['$..token', ['token'], true];
        yield 'descendant then path' => ['$..billing.phone', ['orders', 2, 'billing', 'phone'], true];
        yield 'descendant wildcard' => ['$.secrets..*', ['secrets', 'a', 'b'], true];
        yield 'quoted member' => ["\$['odd key'].x", ['odd key', 'x'], true];
        yield 'double-quoted member' => ['$["a.b"]', ['a.b'], true];
        yield 'index is not a member' => ['$.items.0', ['items', 0], false];
        yield 'root' => ['$', [], true];
    }

    /** @param list<string|int> $location */
    #[DataProvider('cases')]
    public function testMatching(string $path, array $location, bool $expected): void
    {
        self::assertSame($expected, JsonPath::parse($path)->matches($location));
    }

    /** @return iterable<array{string}> */
    public static function invalid(): iterable
    {
        foreach (['billing.email', '$.', '$..', '$[?(@.x)]', '$[0:2]', '$[1,2]', '$.a b', "\$['unterminated]", '$[-1]', '$.(x)'] as $p) {
            yield $p => [$p];
        }
    }

    #[DataProvider('invalid')]
    public function testRejectsUnsupportedSyntax(string $path): void
    {
        $this->expectException(UsageException::class);
        JsonPath::parse($path);
    }

    public function testNameMatcherIsCaseInsensitiveWithWildcards(): void
    {
        $m = new NameMatcher(['x-amz-*', '*_token', 'password']);
        self::assertTrue($m->matches('X-Amz-Security-Token'));
        self::assertTrue($m->matches('REFRESH_TOKEN'));
        self::assertTrue($m->matches('Password'));
        self::assertFalse($m->matches('passwords'));
        self::assertFalse($m->matches('x-amz'));
        self::assertTrue((new NameMatcher(['a.b']))->matches('A.B'));
        self::assertFalse((new NameMatcher(['a.b']))->matches('axb'), 'dots are literal');
    }
}
