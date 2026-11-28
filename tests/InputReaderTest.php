<?php

declare(strict_types=1);

namespace FixtureForge\Tests;

use FixtureForge\Config;
use FixtureForge\Exception\InvalidInputException;
use FixtureForge\InputReader;
use PHPUnit\Framework\Attributes\DataProvider;

final class InputReaderTest extends TestCase
{
    private static function read(string $text, ?Config $config = null): array
    {
        return (new InputReader($config ?? Config::defaults()))->readString($text, 'in.har');
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformed(): iterable
    {
        yield 'not JSON' => ['{"log":', 'is not valid JSON'];
        yield 'JSON list' => ['[1,2]', 'must contain a JSON object'];
        yield 'scalar' => ['"text"', 'must contain a JSON object'];
        yield 'unknown shape' => ['{"hello":"world"}', 'neither HAR'];
        yield 'HAR without entries' => ['{"log":{"version":"1.2"}}', 'no log.entries list'];
        yield 'HAR empty entries' => ['{"log":{"entries":[]}}', 'contains no exchanges'];
        yield 'entry not object' => ['{"log":{"entries":[5]}}', 'entry 1 must be a JSON object'];
        yield 'missing request' => ['{"log":{"entries":[{"response":{"status":200}}]}}', 'entry 1 request must be a JSON object'];
        yield 'bad method' => ['{"log":{"entries":[{"request":{"method":"GE T","url":"https://a.example/"},"response":{"status":200}}]}}', 'request.method'];
        yield 'relative URL' => ['{"log":{"entries":[{"request":{"method":"GET","url":"/path"},"response":{"status":200}}]}}', 'absolute http or https URL'];
        yield 'file URL' => ['{"log":{"entries":[{"request":{"method":"GET","url":"file:///etc/passwd"},"response":{"status":200}}]}}', 'absolute http or https URL'];
        yield 'status zero' => ['{"log":{"entries":[{"request":{"method":"GET","url":"https://a.example/"},"response":{"status":0}}]}}', 'status code from 100 to 599'];
        yield 'status string' => ['{"log":{"entries":[{"request":{"method":"GET","url":"https://a.example/"},"response":{"status":"200"}}]}}', 'status code'];
        yield 'headers not list' => ['{"log":{"entries":[{"request":{"method":"GET","url":"https://a.example/","headers":{"a":"b"}},"response":{"status":200}}]}}', 'request.headers must be a list'];
        yield 'bad header name' => ['{"log":{"entries":[{"request":{"method":"GET","url":"https://a.example/","headers":[{"name":"bad name","value":"x"}]},"response":{"status":200}}]}}', 'valid header name'];
        yield 'bad base64' => ['{"log":{"entries":[{"request":{"method":"GET","url":"https://a.example/"},"response":{"status":200,"content":{"mimeType":"text/plain","text":"!!!","encoding":"base64"}}}]}}', 'not valid base64'];
        yield 'unknown encoding' => ['{"log":{"entries":[{"request":{"method":"GET","url":"https://a.example/"},"response":{"status":200,"content":{"mimeType":"text/plain","text":"x","encoding":"gzip"}}}]}}', 'encoding must be base64'];
        yield 'examples not list' => ['{"exchanges":{"a":1}}', '"exchanges" must be a list'];
        yield 'example body headers' => ['{"request":{"method":"GET","url":"https://a.example/","headers":5}}', 'must be an object or a list'];
        yield 'too deep' => [str_repeat('[', 100) . str_repeat(']', 100), 'is not valid JSON'];
        yield 'invalid UTF-8' => ["{\"log\":\xff}", 'not valid UTF-8'];
    }

    #[DataProvider('malformed')]
    public function testRejectsMalformedInput(string $text, string $message): void
    {
        try {
            self::read($text);
            self::fail('expected an InvalidInputException');
        } catch (InvalidInputException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testErrorMessagesNeverEchoValues(): void
    {
        $har = self::har([[['url' => 'https://a.example/?token=SECRET-VALUE-123'], ['status' => 0]]]);
        try {
            self::read($har);
            self::fail('expected an exception');
        } catch (InvalidInputException $e) {
            self::assertStringNotContainsString('SECRET-VALUE-123', $e->getMessage());
        }
    }

    public function testRejectsOversizedInputAndBodies(): void
    {
        $har = self::har([[[], ['content' => ['size' => 1, 'mimeType' => 'application/json', 'text' => json_encode(['x' => str_repeat('a', 5000)])]]]]);
        $this->expectExceptionMessageMatches('/larger than the 1000-byte input limit/');
        try {
            self::read($har, Config::fromArray(['max_body_bytes' => 100]));
            self::fail('expected the body limit');
        } catch (InvalidInputException $e) {
            self::assertStringContainsString('larger than the 100-byte body limit', $e->getMessage());
        }
        self::read($har, Config::fromArray(['max_input_bytes' => 1000]));
    }

    public function testRejectsTooManyEntries(): void
    {
        $har = self::har(array_fill(0, 3, [[], []]));
        $this->expectExceptionMessage('has 3 exchanges; the limit is 2');
        self::read($har, Config::fromArray(['max_entries' => 2]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function binary(): iterable
    {
        yield 'image' => ['image/png', base64_encode("\x89PNG\r\n\x1a\n\0\0")];
        yield 'octet-stream' => ['application/octet-stream', base64_encode('abc')];
        yield 'NUL in text' => ['text/plain', base64_encode("a\0b")];
        yield 'invalid UTF-8 text' => ['text/plain', base64_encode("caf\xe9")];
        yield 'pdf' => ['application/pdf', base64_encode('%PDF-1.7')];
    }

    #[DataProvider('binary')]
    public function testRejectsBinaryBodiesByDefault(string $mime, string $base64): void
    {
        $har = self::har([[[], ['content' => ['size' => 1, 'mimeType' => $mime, 'text' => $base64, 'encoding' => 'base64']]]]);
        try {
            self::read($har);
            self::fail('expected an exception');
        } catch (InvalidInputException $e) {
            self::assertStringContainsString('entry 1 response body is binary', $e->getMessage());
        }
        $omitted = self::convert($har, Config::fromArray(['binary_bodies' => 'omit']))['data']['exchanges'][0]['response']['body'];
        self::assertSame('binary', $omitted['omitted']);
    }

    public function testBase64TextIsDecodedAndSvgIsText(): void
    {
        $har = self::har([
            [[], ['content' => ['size' => 1, 'mimeType' => 'application/json', 'text' => base64_encode('{"ok":true}'), 'encoding' => 'base64']]],
            [[], ['content' => ['size' => 1, 'mimeType' => 'image/svg+xml', 'text' => '<svg/>']]],
        ]);
        $x = self::convert($har, Config::fromArray(['text_bodies' => 'keep']))['data']['exchanges'];
        self::assertSame(['ok' => true], $x[0]['response']['body']['json']);
        self::assertSame('<svg/>', $x[1]['response']['body']['text']);
    }

    public function testJsonExampleFormats(): void
    {
        $single = json_encode([
            'request' => ['method' => 'post', 'url' => 'https://api.real.example/v1/items?id=7', 'headers' => ['Content-Type' => 'application/json', 'X-Multi' => ['a', 'b']], 'body' => ['name' => 'x', 'qty' => 2]],
            'response' => ['status' => 201, 'headers' => [['name' => 'Content-Type', 'value' => 'application/json']], 'body' => '{"id":7}'],
        ], JSON_THROW_ON_ERROR);
        $e = self::convert($single)['data']['exchanges'][0];
        self::assertSame('POST', $e['request']['method']);
        self::assertSame([['id', '1001']], $e['request']['query']);
        self::assertSame(['content-type' => 'application/json', 'x-multi' => ['a', 'b']], $e['request']['headers']);
        self::assertSame(['name' => '[REDACTED]', 'qty' => 2], $e['request']['body']['json']);
        self::assertSame(['id' => 1001], $e['response']['body']['json']);

        $list = json_encode(['exchanges' => [['request' => ['method' => 'GET', 'url' => 'http://a.example/']]]], JSON_THROW_ON_ERROR);
        $only = self::convert($list)['data']['exchanges'][0];
        self::assertNull($only['response']);
        self::assertSame('http://api.example.test/', $only['request']['url']);
    }

    public function testUtf8BomIsAccepted(): void
    {
        self::assertCount(1, self::read("\xEF\xBB\xBF" . self::har([[[], []]])));
    }
}
