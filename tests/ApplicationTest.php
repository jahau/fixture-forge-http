<?php

declare(strict_types=1);

namespace FixtureForge\Tests;

use FixtureForge\Application;
use FixtureForge\OutputWriter;
use PHPUnit\Framework\Attributes\DataProvider;

final class ApplicationTest extends TestCase
{
    private function workspace(): string
    {
        $dir = $this->tempDir();
        file_put_contents("$dir/orders.har", self::har([[['url' => 'https://shop.real-store.example/wp-json/wc/v3/orders/5?consumer_key=ck_secret'], []]]));
        mkdir("$dir/out");

        return $dir;
    }

    public function testHelpVersionAndDefaultConfig(): void
    {
        $dir = $this->tempDir();
        self::assertStringContainsString('Usage:', self::cli(['--help'], $dir)['out']);
        self::assertSame("fixture-forge-http 0.1.0\n", self::cli(['--version'], $dir)['out']);
        $config = json_decode(self::cli(['default-config'], $dir)['out'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(1, $config['version']);
        self::assertContains('authorization', $config['remove_headers']['values']);
    }

    public function testConvertsToDirectoryAndPrintsSummary(): void
    {
        $dir = $this->workspace();
        $r = self::cli(['convert', 'orders.har', '--out-dir', 'out'], $dir);
        self::assertSame(Application::OK, $r['code'], $r['err']);
        self::assertSame('', $r['out']);
        $fixture = (string) file_get_contents("$dir/out/orders.fixture.json");
        self::assertStringContainsString('"url": "https://api.example.test/wp-json/wc/v3/orders/1001"', $fixture);
        self::assertStringNotContainsString('ck_secret', $fixture);
        self::assertStringContainsString('Redaction summary for orders.har (1 exchange):', $r['err']);
        self::assertStringContainsString('query parameters redacted: 1 (consumer_key)', $r['err']);
        self::assertStringContainsString('does not guarantee anonymization', $r['err']);
        self::assertStringNotContainsString('ck_secret', $r['err']);
        self::assertSame(['orders.fixture.json'], array_values(array_diff(scandir("$dir/out") ?: [], ['.', '..'])), 'no temporary files left behind');
    }

    public function testStdoutMode(): void
    {
        $dir = $this->workspace();
        $r = self::cli(['convert', 'orders.har', '--stdout', '--host', 'shop.example.test'], $dir);
        self::assertSame(Application::OK, $r['code'], $r['err']);
        self::assertStringContainsString('"url": "https://shop.example.test/', $r['out']);
        self::assertStringContainsString('Redaction summary', $r['err']);
    }

    public function testRefusesToOverwriteWithoutForce(): void
    {
        $dir = $this->workspace();
        file_put_contents("$dir/out/orders.fixture.json", 'existing');
        $r = self::cli(['convert', 'orders.har', '--out-dir', 'out'], $dir);
        self::assertSame(Application::INVALID, $r['code']);
        self::assertStringContainsString("'orders.fixture.json' already exists; use --force", $r['err']);
        self::assertSame('existing', file_get_contents("$dir/out/orders.fixture.json"));

        self::assertSame(Application::OK, self::cli(['convert', 'orders.har', '--out-dir', 'out', '--force'], $dir)['code']);
        self::assertStringStartsWith('{', (string) file_get_contents("$dir/out/orders.fixture.json"));
    }

    public function testNeverOverwritesAnInput(): void
    {
        // Output names always end in .fixture.json after stripping only .har/.json, so even an
        // input that is itself a fixture file in the output directory gets a different name.
        $dir = $this->workspace();
        copy("$dir/orders.har", "$dir/out/orders.fixture.json");
        $before = (string) file_get_contents("$dir/out/orders.fixture.json");
        $r = self::cli(['convert', 'out/orders.fixture.json', '--out-dir', 'out', '--force'], $dir);
        self::assertSame(Application::OK, $r['code'], $r['err']);
        self::assertSame($before, file_get_contents("$dir/out/orders.fixture.json"));
        self::assertFileExists("$dir/out/orders.fixture.fixture.json");
    }

    public function testRefusesToWriteThroughSymlinks(): void
    {
        $dir = $this->workspace();
        $target = "$dir/elsewhere.txt";
        file_put_contents($target, 'do not touch');
        if (!@symlink($target, "$dir/out/orders.fixture.json")) {
            self::markTestSkipped('symbolic links are not available');
        }
        $r = self::cli(['convert', 'orders.har', '--out-dir', 'out', '--force'], $dir);
        self::assertSame(Application::INVALID, $r['code']);
        self::assertStringContainsString('symbolic link', $r['err']);
        self::assertSame('do not touch', file_get_contents($target));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'plain' => ['orders.har', 'orders.fixture.json'];
        yield 'json' => ['api-examples.JSON', 'api-examples.fixture.json'];
        yield 'traversal' => ['../../etc/passwd', 'passwd.fixture.json'];
        yield 'windows traversal' => ['..\\..\\Windows\\win.ini', 'win.ini.fixture.json'];
        yield 'dots only' => ['...', 'fixture.fixture.json'];
        yield 'hidden' => ['.secret.har', 'secret.fixture.json'];
        yield 'odd characters' => ["a b\$c\n;rm.har", 'a-b-c-rm.fixture.json'];
    }

    #[DataProvider('names')]
    public function testOutputNamesCannotEscapeTheDirectory(string $input, string $expected): void
    {
        self::assertSame($expected, OutputWriter::fileNameFor($input));
    }

    public function testInvalidInputWritesNothing(): void
    {
        $dir = $this->workspace();
        file_put_contents("$dir/broken.har", '{"log":{"entries":[{"request":{},"response":{"status":200}}]}}');
        $r = self::cli(['convert', 'orders.har', 'broken.har', '--out-dir', 'out'], $dir);
        self::assertSame(Application::INVALID, $r['code']);
        self::assertStringStartsWith('error: entry 1 request.method', $r['err']);
        self::assertSame([], array_values(array_diff(scandir("$dir/out") ?: [], ['.', '..'])), 'a bad input leaves no partial output');
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function usageErrors(): iterable
    {
        yield 'no command' => [[], 'missing command'];
        yield 'unknown command' => [['replay'], "unknown command 'replay'"];
        yield 'no inputs' => [['convert', '--stdout'], 'at least one input'];
        yield 'no destination' => [['convert', 'orders.har'], 'exactly one of --out-dir'];
        yield 'both destinations' => [['convert', 'orders.har', '--stdout', '--out-dir', 'out'], 'exactly one of --out-dir'];
        yield 'stdout with two inputs' => [['convert', 'a.har', 'b.har', '--stdout'], 'one input at a time'];
        yield 'unknown option' => [['convert', 'orders.har', '--stdout', '--replay'], "unknown option '--replay'"];
        yield 'missing value' => [['convert', 'orders.har', '--out-dir'], '--out-dir needs a value'];
        yield 'bad host' => [['convert', 'orders.har', '--stdout', '--host', 'Not A Host'], 'placeholder host'];
        yield 'missing out dir' => [['convert', 'orders.har', '--out-dir', 'nowhere'], "output directory"];
        yield 'missing input' => [['convert', 'nope.har', '--stdout'], "'nope.har' is not a readable file"];
        yield 'missing config' => [['convert', 'orders.har', '--stdout', '--config', 'none.json'], "config file 'none.json'"];
        yield 'default-config args' => [['default-config', 'x'], 'takes no arguments'];
    }

    /** @param list<string> $args */
    #[DataProvider('usageErrors')]
    public function testUsageErrors(array $args, string $message): void
    {
        $r = self::cli($args, $this->workspace());
        self::assertSame(Application::INVALID, $r['code']);
        self::assertStringContainsString($message, $r['err']);
        self::assertSame('', $r['out']);
    }

    public function testConfigFileValidation(): void
    {
        $dir = $this->workspace();
        foreach ([
            '{"remove_header": []}' => 'unknown config key(s): remove_header',
            '{"version": 2}' => '"version" must be 1',
            '{"redact_keys": "password"}' => '"redact_keys" must be a list',
            '{"redact_json_paths": ["$..[?(@.x)]"]}' => 'invalid JSON path',
            '{"text_bodies": "maybe"}' => '"text_bodies" must be one of',
            '{"max_input_bytes": -5}' => '"max_input_bytes" must be an integer',
            '[1]' => 'is not a JSON object',
        ] as $json => $message) {
            file_put_contents("$dir/c.json", $json);
            $r = self::cli(['convert', 'orders.har', '--stdout', '--config', 'c.json'], $dir);
            self::assertSame(Application::INVALID, $r['code'], $json);
            self::assertStringContainsString($message, $r['err'], $json);
        }
    }
}
