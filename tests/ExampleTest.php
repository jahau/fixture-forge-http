<?php

declare(strict_types=1);

namespace FixtureForge\Tests;

use FixtureForge\Application;

/**
 * The synthetic WooCommerce-style demo in examples/woocommerce must convert to exactly the
 * committed fixture and summary. Regenerate with scripts/update-examples.sh.
 */
final class ExampleTest extends TestCase
{
    public function testWooCommerceDemoIsCurrent(): void
    {
        $dir = self::repoRoot() . '/examples/woocommerce';
        $r = self::cli(['convert', 'orders.har', '--stdout', '--config', 'fixture-forge.json'], $dir);
        self::assertSame(Application::OK, $r['code'], $r['err']);
        if (getenv('UPDATE_EXAMPLES') === '1') {
            file_put_contents("$dir/orders.fixture.json", $r['out']);
            file_put_contents("$dir/summary.txt", $r['err']);
        }
        self::assertSame(str_replace("\r\n", "\n", (string) file_get_contents("$dir/orders.fixture.json")), $r['out'], 'examples/woocommerce/orders.fixture.json is stale');
        self::assertSame(str_replace("\r\n", "\n", (string) file_get_contents("$dir/summary.txt")), $r['err'], 'examples/woocommerce/summary.txt is stale');
    }
}
