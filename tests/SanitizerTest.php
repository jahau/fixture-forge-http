<?php

declare(strict_types=1);

namespace FixtureForge\Tests;

use FixtureForge\Config;

final class SanitizerTest extends TestCase
{
    private const SECRET_VALUES = [
        'hunter2', 'sk_live_51ExampleSecret', 'eyJhbGciOiJIUzI1NiJ9.payload.sig', 'ck_0123456789abcdef',
        'cs_fedcba9876543210', 'wp_session_abc', '4111111111111111', '123 Synthetic Street', '+358401234567',
        'jane.doe@example.com', 'shop.real-store.example', '203.0.113.7', 'Mozilla/5.0 (Synthetic)',
    ];

    private static function jsonResponse(mixed $body): array
    {
        return ['content' => ['size' => 1, 'mimeType' => 'application/json; charset=utf-8', 'text' => json_encode($body, JSON_THROW_ON_ERROR)]];
    }

    public function testNestedSecretsAreRedactedAtAnyDepth(): void
    {
        $body = [
            'user' => ['password' => 'hunter2', 'profile' => ['api_key' => 'sk_live_51ExampleSecret', 'bio' => 'kept']],
            'sessions' => [['token' => 'eyJhbGciOiJIUzI1NiJ9.payload.sig'], ['refresh_token' => 'eyJhbGciOiJIUzI1NiJ9.payload.sig']],
            'payment' => ['card_number' => '4111111111111111', 'details' => ['cvv' => 123, 'nested' => ['client_secret' => ['deep' => 'sk_live_51ExampleSecret']]]],
            'billing' => ['address_1' => '123 Synthetic Street', 'phone' => '+358401234567', 'country' => 'FI', 'address_2' => '', 'company' => null],
            'parent_id' => 0,
        ];
        $r = self::convert(self::har([[[], self::jsonResponse($body)]]));
        $json = $r['data']['exchanges'][0]['response']['body']['json'];

        self::assertSame('[REDACTED]', $json['user']['password']);
        self::assertSame('[REDACTED]', $json['user']['profile']['api_key']);
        self::assertSame('kept', $json['user']['profile']['bio']);
        self::assertSame('[REDACTED]', $json['sessions'][0]['token']);
        self::assertSame('[REDACTED]', $json['sessions'][1]['refresh_token']);
        self::assertSame('[REDACTED]', $json['payment']['card_number']);
        self::assertSame('[REDACTED]', $json['payment']['details']['cvv']);
        self::assertSame('[REDACTED]', $json['payment']['details']['nested']['client_secret'], 'a secret object is replaced as a whole');
        self::assertSame('FI', $json['billing']['country']);
        self::assertSame('', $json['billing']['address_2'], 'empty values are not redacted');
        self::assertNull($json['billing']['company']);
        self::assertSame(0, $json['parent_id'], 'id 0 means none and is kept');
        self::assertSame(9, $r['summary']->jsonValuesRedacted);
        foreach (['hunter2', 'sk_live_51ExampleSecret', '4111111111111111', '123 Synthetic Street', '+358401234567'] as $secret) {
            self::assertStringNotContainsString($secret, $r['json']);
        }
    }

    public function testJsonPathRulesAndRequestBodies(): void
    {
        $config = Config::fromArray(['redact_json_paths' => ['$.order.note', '$..meta_data[*].value'], 'redact_keys' => ['extend' => false, 'values' => []]]);
        $request = ['method' => 'POST', 'postData' => ['mimeType' => 'application/json', 'text' => json_encode([
            'order' => ['note' => 'private note', 'status' => 'processing'],
            'meta_data' => [['key' => 'a', 'value' => 'v1'], ['key' => 'b', 'value' => ['x' => 'v2']]],
            'password' => 'not redacted: key rules were replaced',
        ])]];
        $json = self::convert(self::har([[$request, []]]), $config)['data']['exchanges'][0]['request']['body']['json'];
        self::assertSame(['note' => '[REDACTED]', 'status' => 'processing'], $json['order']);
        self::assertSame([['key' => 'a', 'value' => '[REDACTED]'], ['key' => 'b', 'value' => '[REDACTED]']], $json['meta_data']);
        self::assertSame('not redacted: key rules were replaced', $json['password']);
    }

    public function testCookiesAreRemovedEverywhere(): void
    {
        $request = [
            'headers' => [['name' => 'Cookie', 'value' => 'wordpress_logged_in_abc=wp_session_abc; woocommerce_cart_hash=1'], ['name' => 'Accept', 'value' => 'application/json']],
            'cookies' => [['name' => 'wordpress_logged_in_abc', 'value' => 'wp_session_abc'], ['name' => 'woocommerce_cart_hash', 'value' => '1']],
        ];
        $response = [
            'headers' => [['name' => 'Set-Cookie', 'value' => 'wp_woocommerce_session_x=wp_session_abc; path=/; HttpOnly'], ['name' => 'set-cookie', 'value' => 'b=2']],
            'cookies' => [['name' => 'wp_woocommerce_session_x', 'value' => 'wp_session_abc']],
        ];
        $r = self::convert(self::har([[$request, $response]]));
        $e = $r['data']['exchanges'][0];
        self::assertSame(['accept' => 'application/json'], $e['request']['headers']);
        self::assertSame([], $e['response']['headers']);
        self::assertStringNotContainsString('wp_session_abc', $r['json']);
        self::assertStringNotContainsStringIgnoringCase('cookie', json_encode($e, JSON_THROW_ON_ERROR));
        self::assertSame(2 + 2 + 1 + 1 + 1, $r['summary']->cookiesRemoved, 'HAR cookie arrays plus Cookie and Set-Cookie headers');
        self::assertSame(3, $r['summary']->headersRemoved);
    }

    public function testQueryParametersAreRedactedByName(): void
    {
        $url = 'https://shop.real-store.example/wp-json/wc/v3/orders?consumer_key=ck_0123456789abcdef&Consumer_Secret=cs_fedcba9876543210'
            . '&per_page=10&access_token=eyJhbGciOiJIUzI1NiJ9.payload.sig&search=caf%C3%A9+au+lait&per_page=20&customer=42&email=jane.doe%40example.com';
        $r = self::convert(self::har([[['url' => $url], []]]));
        $request = $r['data']['exchanges'][0]['request'];
        self::assertSame('https://api.example.test/wp-json/wc/v3/orders', $request['url']);
        self::assertSame([
            ['consumer_key', '[REDACTED]'],
            ['Consumer_Secret', '[REDACTED]'],
            ['per_page', '10'],
            ['access_token', '[REDACTED]'],
            ['search', 'café au lait'],
            ['per_page', '20'],
            ['customer', '42'],
            ['email', '[REDACTED]'],
        ], $request['query']);
        self::assertSame(4, $r['summary']->queryParamsRedacted);
        $names = array_keys($r['summary']->redactedQueryNames);
        sort($names);
        self::assertSame(['access_token', 'consumer_key', 'consumer_secret', 'email'], $names);
        foreach (['ck_0123456789abcdef', 'cs_fedcba9876543210', 'eyJhbGciOiJIUzI1NiJ9', 'jane.doe'] as $secret) {
            self::assertStringNotContainsString($secret, $r['json']);
        }
    }

    public function testIdentifiersAreStableAcrossExchanges(): void
    {
        $entries = [
            [['url' => 'https://shop.real-store.example/wp-json/wc/v3/orders/987'], self::jsonResponse(['id' => 987, 'customer_id' => 55, 'line_items' => [['product_id' => '31', 'id' => 4]], '_links' => ['customer' => 'https://shop.real-store.example/wp-json/wc/v3/customers/55?token=abc#frag']])],
            [['url' => 'https://shop.real-store.example/wp-json/wc/v3/customers/55'], self::jsonResponse(['id' => 55, 'email' => 'jane.doe@example.com', 'billing' => ['email' => 'JANE.DOE@example.com'], 'order_ids' => [987, 1000]])],
            [['url' => 'https://shop.real-store.example/wp-json/wc/v3/orders/987/notes/0b6f4e2a-9d3c-4c1b-8a7e-2f1d0c9b8a76'], self::jsonResponse(['uuid' => '0b6f4e2a-9d3c-4c1b-8a7e-2f1d0c9b8a76'])],
        ];
        $r = self::convert(self::har($entries));
        $x = $r['data']['exchanges'];
        self::assertSame('GET /wp-json/wc/v3/orders/1001', $x[0]['name']);
        self::assertSame(1001, $x[0]['response']['body']['json']['id'], 'path id and body id map to the same synthetic id');
        self::assertSame('https://api.example.test/wp-json/wc/v3/customers/1002?token=%5BREDACTED%5D', $x[0]['response']['body']['json']['_links']['customer']);
        self::assertSame(1002, $x[0]['response']['body']['json']['customer_id']);
        self::assertSame('1003', $x[0]['response']['body']['json']['line_items'][0]['product_id'], 'numeric strings stay strings');
        self::assertSame('https://api.example.test/wp-json/wc/v3/customers/1002', $x[1]['request']['url']);
        self::assertSame(1002, $x[1]['response']['body']['json']['id']);
        self::assertSame('user-0001@api.example.test', $x[1]['response']['body']['json']['email']);
        self::assertSame('user-0001@api.example.test', $x[1]['response']['body']['json']['billing']['email'], 'e-mails compare case-insensitively');
        self::assertSame([1001, 1005], $x[1]['response']['body']['json']['order_ids']);
        self::assertSame('id-0001', $x[2]['response']['body']['json']['uuid']);
        self::assertStringEndsWith('/notes/id-0001', $x[2]['request']['url']);
        self::assertStringNotContainsString('987', $r['json']);
    }

    public function testRecordedHostsAreReplacedEverywhere(): void
    {
        $request = ['url' => 'https://Shop.Real-Store.example:8443/wp-json/', 'headers' => [['name' => 'Host', 'value' => 'shop.real-store.example:8443'], ['name' => ':authority', 'value' => 'shop.real-store.example']]];
        $response = self::jsonResponse(['_links' => ['self' => [['href' => 'https://shop.real-store.example/wp-json/wc/v3/orders']]], 'note' => 'see SHOP.REAL-STORE.EXAMPLE']);
        $response['redirectURL'] = 'https://shop.real-store.example/login';
        $r = self::convert(self::har([[$request, $response]]));
        self::assertStringNotContainsStringIgnoringCase('real-store', $r['json']);
        $e = $r['data']['exchanges'][0];
        self::assertSame('https://api.example.test/wp-json/', $e['request']['url']);
        self::assertSame(['host' => 'api.example.test'], $e['request']['headers']);
        self::assertSame('https://api.example.test/wp-json/wc/v3/orders', $e['response']['body']['json']['_links']['self'][0]['href']);
    }

    public function testHarMetadataIsNeverCopied(): void
    {
        $json = self::convert(self::har([[['headers' => [['name' => 'User-Agent', 'value' => 'Mozilla/5.0 (Synthetic)'], ['name' => 'X-Forwarded-For', 'value' => '203.0.113.7']]], []]]))['json'];
        foreach (['203.0.113.7', 'startedDateTime', 'timings', 'serverIPAddress', 'Mozilla', '2026-01-01', 'HTTP/1.1', 'statusText'] as $value) {
            self::assertStringNotContainsString($value, $json);
        }
    }

    public function testBodiesByContentType(): void
    {
        $entries = [
            [['method' => 'POST', 'postData' => ['mimeType' => 'application/x-www-form-urlencoded', 'text' => 'log=jane&pwd=hunter2&rememberme=forever&user_email=jane.doe%40example.com']], ['content' => ['size' => 5, 'mimeType' => 'text/html', 'text' => '<p>shop.real-store.example</p>']]],
            [['method' => 'POST', 'postData' => ['mimeType' => 'application/x-www-form-urlencoded', 'params' => [['name' => 'password', 'value' => 'hunter2'], ['name' => 'q', 'value' => 'x']]]], ['content' => ['size' => 5, 'mimeType' => 'application/json', 'text' => '{not json']]],
            [[], ['content' => ['size' => 0, 'mimeType' => 'application/json', 'text' => '']]],
        ];
        $r = self::convert(self::har($entries), Config::fromArray(['redact_keys' => ['pwd', 'log']]));
        $x = $r['data']['exchanges'];
        self::assertSame([['log', '[REDACTED]'], ['pwd', '[REDACTED]'], ['rememberme', 'forever'], ['user_email', 'user-0001@api.example.test']], $x[0]['request']['body']['form']);
        self::assertSame(['mime_type' => 'text/html', 'omitted' => 'unstructured'], $x[0]['response']['body']);
        self::assertSame([['password', '[REDACTED]'], ['q', 'x']], $x[1]['request']['body']['form']);
        self::assertSame(['mime_type' => 'application/json', 'omitted' => 'invalid-json'], $x[1]['response']['body']);
        self::assertNull($x[2]['response']['body']);
        self::assertSame(2, $r['summary']->bodiesOmitted);

        $kept = self::convert(self::har([$entries[0]]), Config::fromArray(['text_bodies' => 'keep']))['data']['exchanges'][0]['response']['body'];
        self::assertSame(['mime_type' => 'text/html', 'text' => '<p>api.example.test</p>'], $kept);
    }

    public function testJsonValueShapesArePreserved(): void
    {
        $text = '{"empty_object":{},"empty_list":[],"float":1.0,"big":12345678901234567890,"":"empty key","0":"numeric key","unicode":"äö 😀","nested":{"a":[{"b":null,"c":true}]}}';
        $json = self::convert(self::har([[[], ['content' => ['size' => 1, 'mimeType' => 'application/json', 'text' => $text]]]]))['json'];
        self::assertStringContainsString('"empty_object": {}', $json);
        self::assertStringContainsString('"empty_list": []', $json);
        self::assertStringContainsString('"float": 1.0', $json);
        self::assertStringContainsString('"big": "12345678901234567890"', $json);
        self::assertStringContainsString('"": "empty key"', $json);
        self::assertStringContainsString('"0": "numeric key"', $json);
        self::assertStringContainsString('"unicode": "äö 😀"', $json);
    }

    public function testKeepHeadersAllowlist(): void
    {
        $request = ['headers' => [['name' => 'Accept', 'value' => 'a'], ['name' => 'X-Custom', 'value' => 'b'], ['name' => 'Authorization', 'value' => 'Bearer x']]];
        $r = self::convert(self::har([[$request, []]]), Config::fromArray(['keep_headers' => ['accept']]));
        self::assertSame(['accept' => 'a'], $r['data']['exchanges'][0]['request']['headers']);
        self::assertSame(2, $r['summary']->headersRemoved);
    }

    public function testOutputIsRepeatable(): void
    {
        $input = (string) file_get_contents(self::repoRoot() . '/examples/woocommerce/orders.har');
        $config = Config::fromFile(self::repoRoot() . '/examples/woocommerce/fixture-forge.json');
        $first = self::convert($input, $config)['json'];
        self::assertSame($first, self::convert($input, $config)['json']);
        self::assertSame($first, self::convert($input, $config)['json']);
        self::assertStringEndsWith("}\n", $first);
        self::assertStringNotContainsString("\r", $first);
    }

    public function testNoSecretValueSurvivesTheDemo(): void
    {
        $json = self::convert((string) file_get_contents(self::repoRoot() . '/examples/woocommerce/orders.har'), Config::fromFile(self::repoRoot() . '/examples/woocommerce/fixture-forge.json'))['json'];
        foreach (self::SECRET_VALUES as $secret) {
            self::assertStringNotContainsStringIgnoringCase($secret, $json, "'$secret' leaked");
        }
    }
}
