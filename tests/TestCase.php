<?php

declare(strict_types=1);

namespace FixtureForge\Tests;

use FixtureForge\Application;
use FixtureForge\Config;
use FixtureForge\InputReader;
use FixtureForge\Json;
use FixtureForge\Sanitizer;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeTree($dir);
        }
        $this->tempDirs = [];
    }

    protected function tempDir(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ffh-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * A HAR document with one entry per [request, response] pair.
     *
     * @param list<array{0: array<string, mixed>, 1: array<string, mixed>}> $entries
     */
    protected static function har(array $entries): string
    {
        return json_encode(['log' => ['version' => '1.2', 'creator' => ['name' => 'test', 'version' => '1'], 'entries' => array_map(
            static fn (array $e): array => [
                'startedDateTime' => '2026-01-01T00:00:00.000Z',
                'time' => 12.5,
                'serverIPAddress' => '203.0.113.7',
                'request' => $e[0] + ['method' => 'GET', 'url' => 'https://shop.real-store.example/', 'httpVersion' => 'HTTP/1.1', 'headers' => [], 'cookies' => [], 'queryString' => [], 'headersSize' => -1, 'bodySize' => 0],
                'response' => $e[1] + ['status' => 200, 'statusText' => 'OK', 'httpVersion' => 'HTTP/1.1', 'headers' => [], 'cookies' => [], 'content' => ['size' => 0, 'mimeType' => 'application/json'], 'redirectURL' => '', 'headersSize' => -1, 'bodySize' => 0],
                'timings' => ['send' => 1, 'wait' => 10, 'receive' => 1.5],
            ],
            $entries,
        )]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{fixture: array<string, mixed>, summary: \FixtureForge\RedactionSummary, json: string, data: array<string, mixed>} */
    protected static function convert(string $input, ?Config $config = null): array
    {
        $config ??= Config::defaults();
        $result = (new Sanitizer($config))->sanitize((new InputReader($config))->readString($input, 'test.har'));
        $json = Json::encode($result['fixture']);

        return $result + ['json' => $json, 'data' => json_decode($json, true, 512, JSON_THROW_ON_ERROR)];
    }

    /**
     * @param list<string> $args
     * @return array{code: int, out: string, err: string}
     */
    protected static function cli(array $args, string $cwd): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Application($out, $err, $cwd))->run($args);
        rewind($out);
        rewind($err);

        return ['code' => $code, 'out' => (string) stream_get_contents($out), 'err' => (string) stream_get_contents($err)];
    }

    protected static function repoRoot(): string
    {
        return dirname(__DIR__);
    }

    private static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($dir . DIRECTORY_SEPARATOR . $entry);
            }
        }
        @rmdir($dir);
    }
}
