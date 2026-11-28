<?php

declare(strict_types=1);

namespace FixtureForge;

use FixtureForge\Exception\InvalidInputException;

/**
 * Reads an explicitly supplied input file and normalises it into exchanges. Accepts:
 *
 *  - HAR 1.2 (`{"log": {"entries": [...]}}`), as exported by browsers and proxies;
 *  - JSON HTTP examples: `{"exchanges": [{"request": {...}, "response": {...}}]}` or a single
 *    `{"request": {...}, "response": {...}}`.
 *
 * Nothing is fetched: URLs are only parsed. Error messages name the location (entry number and
 * field) but never echo input values, which may be secret.
 *
 * @phpstan-type Pair array{0: string, 1: string}
 * @phpstan-type Body array{mime: string, kind: string, value: mixed}
 * @phpstan-type Request array{method: string, scheme: string, host: string, path: string, query: list<Pair>, headers: list<Pair>, cookies: int, body: Body|null}
 * @phpstan-type Response array{status: int, headers: list<Pair>, cookies: int, body: Body|null}
 * @phpstan-type Exchange array{request: Request, response: Response|null}
 */
final class InputReader
{
    private const JSON_DEPTH = 64;

    private const BINARY_TYPES = [
        'application/octet-stream', 'application/pdf', 'application/zip', 'application/gzip', 'application/x-gzip',
        'application/x-tar', 'application/x-7z-compressed', 'application/vnd.ms-excel', 'application/msword',
        'application/x-protobuf', 'application/protobuf', 'application/grpc', 'application/wasm', 'application/x-shockwave-flash',
    ];

    public function __construct(private readonly Config $config)
    {
    }

    /** @return list<Exchange> */
    public function readFile(string $path): array
    {
        $name = basename($path);
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidInputException(sprintf("'%s' is not a readable file", Text::printable($name)));
        }
        $size = filesize($path);
        if ($size === false || $size > $this->config->maxInputBytes) {
            throw new InvalidInputException(sprintf("'%s' is larger than the %d-byte input limit (max_input_bytes)", Text::printable($name), $this->config->maxInputBytes));
        }
        $text = file_get_contents($path, false, null, 0, $this->config->maxInputBytes + 1);
        if ($text === false) {
            throw new InvalidInputException(sprintf("'%s' could not be read", Text::printable($name)));
        }

        return $this->readString($text, $name);
    }

    /** @return list<Exchange> */
    public function readString(string $text, string $name = 'input'): array
    {
        if (strlen($text) > $this->config->maxInputBytes) {
            throw new InvalidInputException(sprintf("'%s' is larger than the %d-byte input limit (max_input_bytes)", Text::printable($name), $this->config->maxInputBytes));
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        if (!Text::isUtf8($text)) {
            throw new InvalidInputException(sprintf("'%s' is not valid UTF-8", Text::printable($name)));
        }
        try {
            $doc = json_decode($text, false, self::JSON_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new InvalidInputException(sprintf("'%s' is not valid JSON (%s)", Text::printable($name), $e->getMessage()));
        }
        if (!$doc instanceof \stdClass) {
            throw new InvalidInputException(sprintf("'%s' must contain a JSON object", Text::printable($name)));
        }

        if (isset($doc->log)) {
            $entries = $doc->log instanceof \stdClass ? ($doc->log->entries ?? null) : null;
            if (!is_array($entries)) {
                throw new InvalidInputException(sprintf("'%s' looks like HAR but has no log.entries list", Text::printable($name)));
            }
            $this->checkCount(count($entries), $name);

            return array_map(fn (mixed $e, int $i): array => $this->harEntry($e, "entry " . ($i + 1)), $entries, array_keys($entries));
        }
        if (isset($doc->exchanges)) {
            if (!is_array($doc->exchanges)) {
                throw new InvalidInputException(sprintf("'%s': \"exchanges\" must be a list", Text::printable($name)));
            }
            $this->checkCount(count($doc->exchanges), $name);

            return array_map(fn (mixed $e, int $i): array => $this->example($e, "exchange " . ($i + 1)), $doc->exchanges, array_keys($doc->exchanges));
        }
        if (isset($doc->request)) {
            return [$this->example($doc, 'exchange 1')];
        }

        throw new InvalidInputException(sprintf("'%s' is neither HAR (log.entries) nor a JSON HTTP example (exchanges or request)", Text::printable($name)));
    }

    private function checkCount(int $count, string $name): void
    {
        if ($count === 0) {
            throw new InvalidInputException(sprintf("'%s' contains no exchanges", Text::printable($name)));
        }
        if ($count > $this->config->maxEntries) {
            throw new InvalidInputException(sprintf("'%s' has %d exchanges; the limit is %d (max_entries)", Text::printable($name), $count, $this->config->maxEntries));
        }
    }

    /** @return Exchange */
    private function harEntry(mixed $entry, string $where): array
    {
        $entry = $this->object($entry, $where);
        $req = $this->object($entry->request ?? null, "$where request");
        $res = $this->object($entry->response ?? null, "$where response");

        $reqBody = null;
        if (isset($req->postData)) {
            $post = $this->object($req->postData, "$where request.postData");
            $mime = $this->mime($post->mimeType ?? '', "$where request.postData.mimeType");
            if (isset($post->text)) {
                $reqBody = $this->body($mime, $this->string($post->text, "$where request.postData.text"), null, "$where request body");
            } elseif (isset($post->params) && is_array($post->params)) {
                $pairs = [];
                foreach ($post->params as $i => $param) {
                    $param = $this->object($param, "$where request.postData.params[$i]");
                    $pairs[] = [$this->string($param->name ?? null, "$where request.postData.params[$i].name"), $this->string($param->value ?? '', "$where request.postData.params[$i].value")];
                }
                $reqBody = ['mime' => $mime, 'kind' => 'form', 'value' => $pairs];
            }
        }

        $resBody = null;
        if (isset($res->content)) {
            $content = $this->object($res->content, "$where response.content");
            $mime = $this->mime($content->mimeType ?? '', "$where response.content.mimeType");
            if (isset($content->text)) {
                $encoding = $content->encoding ?? null;
                if ($encoding !== null && $encoding !== 'base64') {
                    throw new InvalidInputException("$where response.content.encoding must be base64 or absent");
                }
                $resBody = $this->body($mime, $this->string($content->text, "$where response.content.text"), $encoding, "$where response body");
            }
        }

        return [
            'request' => $this->request($req->method ?? null, $req->url ?? null, $this->harHeaders($req->headers ?? [], "$where request.headers"), is_array($req->cookies ?? null) ? count($req->cookies) : 0, $reqBody, $where),
            'response' => [
                'status' => $this->status($res->status ?? null, "$where response.status"),
                'headers' => $this->harHeaders($res->headers ?? [], "$where response.headers"),
                'cookies' => is_array($res->cookies ?? null) ? count($res->cookies) : 0,
                'body' => $resBody,
            ],
        ];
    }

    /** @return Exchange */
    private function example(mixed $exchange, string $where): array
    {
        $exchange = $this->object($exchange, $where);
        $req = $this->object($exchange->request ?? null, "$where request");
        $reqHeaders = $this->exampleHeaders($req->headers ?? [], "$where request.headers");
        $request = $this->request($req->method ?? null, $req->url ?? null, $reqHeaders, 0, $this->exampleBody($req, $reqHeaders, "$where request"), $where);

        $response = null;
        if (isset($exchange->response)) {
            $res = $this->object($exchange->response, "$where response");
            $resHeaders = $this->exampleHeaders($res->headers ?? [], "$where response.headers");
            $response = [
                'status' => $this->status($res->status ?? null, "$where response.status"),
                'headers' => $resHeaders,
                'cookies' => 0,
                'body' => $this->exampleBody($res, $resHeaders, "$where response"),
            ];
        }

        return ['request' => $request, 'response' => $response];
    }

    /**
     * @param list<Pair> $headers
     * @return Body|null
     */
    private function exampleBody(\stdClass $message, array $headers, string $where): ?array
    {
        if (!property_exists($message, 'body') || $message->body === null) {
            return null;
        }
        $mime = 'application/octet-stream';
        foreach ($headers as [$name, $value]) {
            if (strtolower($name) === 'content-type') {
                $mime = $this->mime($value, "$where content-type");
            }
        }
        if (!is_string($message->body)) {
            // A JSON value given directly: it is the body.
            return ['mime' => $mime === 'application/octet-stream' ? 'application/json' : $mime, 'kind' => 'json', 'value' => $message->body];
        }

        return $this->body($mime, $message->body, null, "$where body");
    }

    /** @return Body */
    private function body(string $mime, string $text, ?string $encoding, string $where): array
    {
        if ($encoding === 'base64') {
            $decoded = base64_decode($text, true);
            if ($decoded === false) {
                throw new InvalidInputException("$where is marked base64 but is not valid base64");
            }
            $text = $decoded;
        }
        if (strlen($text) > $this->config->maxBodyBytes) {
            throw new InvalidInputException(sprintf('%s is larger than the %d-byte body limit (max_body_bytes)', $where, $this->config->maxBodyBytes));
        }
        if ($text === '') {
            return ['mime' => $mime, 'kind' => 'empty', 'value' => null];
        }
        if ($this->isBinary($mime, $text)) {
            if ($this->config->binaryBodies === 'reject') {
                throw new InvalidInputException(sprintf(
                    '%s is binary (%s); binary bodies are not converted. Remove the exchange or set "binary_bodies": "omit".',
                    $where,
                    $mime,
                ));
            }

            return ['mime' => $mime, 'kind' => 'binary', 'value' => null];
        }
        if (self::isJsonType($mime)) {
            try {
                return ['mime' => $mime, 'kind' => 'json', 'value' => json_decode($text, false, self::JSON_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)];
            } catch (\JsonException) {
                return ['mime' => $mime, 'kind' => 'invalid-json', 'value' => null];
            }
        }
        if ($mime === 'application/x-www-form-urlencoded') {
            return ['mime' => $mime, 'kind' => 'form', 'value' => Url::parseQuery($text)];
        }

        return ['mime' => $mime, 'kind' => 'text', 'value' => $text];
    }

    private function isBinary(string $mime, string $text): bool
    {
        if (in_array($mime, self::BINARY_TYPES, true) || preg_match('#^(image|audio|video|font)/#', $mime) === 1) {
            return $mime !== 'image/svg+xml' || !Text::isUtf8($text);
        }

        return str_contains($text, "\0") || !Text::isUtf8($text);
    }

    public static function isJsonType(string $mime): bool
    {
        return $mime === 'application/json' || $mime === 'text/json' || str_ends_with($mime, '+json');
    }

    /**
     * @param list<Pair> $headers
     * @param Body|null $body
     * @return Request
     */
    private function request(mixed $method, mixed $url, array $headers, int $cookies, ?array $body, string $where): array
    {
        if (!is_string($method) || preg_match('/^[A-Za-z]{1,20}$/', $method) !== 1) {
            throw new InvalidInputException("$where request.method must be an HTTP method name");
        }
        if (!is_string($url)) {
            throw new InvalidInputException("$where request.url must be a string");
        }
        $parsed = Url::parse($url);
        if ($parsed === null) {
            throw new InvalidInputException("$where request.url must be an absolute http or https URL");
        }

        return ['method' => strtoupper($method), ...$parsed, 'headers' => $headers, 'cookies' => $cookies, 'body' => $body];
    }

    /** @return list<Pair> */
    private function harHeaders(mixed $headers, string $where): array
    {
        if (!is_array($headers)) {
            throw new InvalidInputException("$where must be a list");
        }
        $out = [];
        foreach ($headers as $i => $h) {
            $h = $this->object($h, "{$where}[$i]");
            $out[] = [$this->headerName($h->name ?? null, "{$where}[$i].name"), $this->string($h->value ?? '', "{$where}[$i].value")];
        }

        return $out;
    }

    /** @return list<Pair> */
    private function exampleHeaders(mixed $headers, string $where): array
    {
        if (is_array($headers)) {
            return $this->harHeaders($headers, $where);
        }
        if (!$headers instanceof \stdClass) {
            throw new InvalidInputException("$where must be an object or a list of {name, value}");
        }
        $out = [];
        foreach (get_object_vars($headers) as $name => $value) {
            $name = $this->headerName((string) $name, "$where name");
            foreach (is_array($value) ? $value : [$value] as $v) {
                $out[] = [$name, $this->string(is_int($v) ? (string) $v : $v, "$where.$name")];
            }
        }

        return $out;
    }

    private function headerName(mixed $name, string $where): string
    {
        if (!is_string($name) || preg_match('/^:?[!#$%&\'*+.^_`|~0-9A-Za-z-]{1,256}$/', $name) !== 1) {
            throw new InvalidInputException("$where must be a valid header name");
        }

        return $name;
    }

    private function status(mixed $status, string $where): int
    {
        if (!is_int($status) || $status < 100 || $status > 599) {
            throw new InvalidInputException("$where must be an HTTP status code from 100 to 599 (a HAR status of 0 means the request failed; remove that entry)");
        }

        return $status;
    }

    private function mime(mixed $value, string $where): string
    {
        if (!is_string($value)) {
            throw new InvalidInputException("$where must be a string");
        }
        $base = strtolower(trim(explode(';', $value, 2)[0]));

        return preg_match('#^[a-z0-9!\#$&^_.+-]+/[a-z0-9!\#$&^_.+-]+$#', $base) === 1 ? $base : 'application/octet-stream';
    }

    private function object(mixed $value, string $where): \stdClass
    {
        if (!$value instanceof \stdClass) {
            throw new InvalidInputException("$where must be a JSON object");
        }

        return $value;
    }

    private function string(mixed $value, string $where): string
    {
        if (!is_string($value)) {
            throw new InvalidInputException("$where must be a string");
        }

        return $value;
    }
}
