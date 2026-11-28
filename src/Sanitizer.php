<?php

declare(strict_types=1);

namespace FixtureForge;

/**
 * Turns normalised exchanges into a sanitized fixture.
 *
 * Applied in order, per exchange: recorded hosts are replaced by the placeholder host everywhere
 * (URLs, header values, body strings); headers on the remove list (and HTTP/2 pseudo-headers,
 * cookies and transport headers) are dropped; query parameters, JSON members and form fields on
 * the redact lists get the redaction value; configured identifiers and e-mail addresses are
 * replaced with stable synthetic values; unstructured bodies are omitted unless configured.
 * Timings, IP addresses, cookies arrays, redirect URLs and other HAR metadata are never copied.
 *
 * @phpstan-import-type Exchange from InputReader
 * @phpstan-import-type Body from InputReader
 * @phpstan-import-type Pair from InputReader
 */
final class Sanitizer
{
    public const FORMAT = 'fixture-forge-http/1';

    public const NOTICE = 'Sanitized automatically by fixture-forge-http. Anonymization is not guaranteed: review this file before sharing it.';

    private const TRANSPORT_HEADERS = ['content-length', 'content-encoding', 'transfer-encoding', 'connection', 'keep-alive'];

    private readonly NameMatcher $removeHeaders;
    private readonly ?NameMatcher $keepHeaders;
    private readonly NameMatcher $redactQuery;
    private readonly NameMatcher $redactKeys;
    private readonly NameMatcher $idKeys;
    private readonly NameMatcher $emailKeys;

    private RedactionSummary $summary;
    private IdentifierMap $ids;

    /** @var list<string> recorded hosts, longest first */
    private array $hosts = [];

    public function __construct(private readonly Config $config)
    {
        $this->removeHeaders = new NameMatcher($config->removeHeaders);
        $this->keepHeaders = $config->keepHeaders === null ? null : new NameMatcher($config->keepHeaders);
        $this->redactQuery = new NameMatcher($config->redactQueryParams);
        $this->redactKeys = new NameMatcher($config->redactKeys);
        $this->idKeys = new NameMatcher($config->syntheticIdKeys);
        $this->emailKeys = new NameMatcher($config->syntheticEmailKeys);
        $this->summary = new RedactionSummary();
        $this->ids = new IdentifierMap();
    }

    /**
     * @param list<Exchange> $exchanges
     * @return array{fixture: array<string, mixed>, summary: RedactionSummary}
     */
    public function sanitize(array $exchanges): array
    {
        $this->summary = new RedactionSummary();
        $this->ids = new IdentifierMap();
        $hosts = [];
        foreach ($exchanges as $e) {
            $hosts[$e['request']['host']] = true;
            $bare = preg_replace('/:\d+$/', '', $e['request']['host']) ?? '';
            $hosts[$bare] = true;
        }
        unset($hosts[$this->config->placeholderHost], $hosts['']);
        $this->hosts = array_keys($hosts);
        usort($this->hosts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

        $out = [];
        foreach ($exchanges as $e) {
            $out[] = $this->exchange($e);
        }
        $this->summary->exchanges = count($exchanges);
        $this->summary->identifiersReplaced = $this->ids->replaced;
        $this->summary->distinctIdentifiers = $this->ids->distinct();

        return [
            'fixture' => [
                'format' => self::FORMAT,
                'generator' => ['name' => 'fixture-forge-http', 'version' => Application::VERSION],
                'notice' => self::NOTICE,
                'exchanges' => $out,
                'redaction' => $this->summary->counts(),
            ],
            'summary' => $this->summary,
        ];
    }

    /**
     * @param Exchange $e
     * @return array<string, mixed>
     */
    private function exchange(array $e): array
    {
        $r = $e['request'];
        $path = $this->path($r['path']);
        if ($r['host'] !== $this->config->placeholderHost) {
            $this->summary->hostsReplaced++;
        }
        $this->summary->cookiesRemoved += $r['cookies'];
        $request = [
            'method' => $r['method'],
            'url' => $r['scheme'] . '://' . $this->config->placeholderHost . $path,
            'query' => $this->query($r['query']),
            'headers' => $this->headers($r['headers']),
            'body' => $this->body($r['body']),
        ];

        $response = null;
        if ($e['response'] !== null) {
            $s = $e['response'];
            $this->summary->cookiesRemoved += $s['cookies'];
            $response = [
                'status' => $s['status'],
                'headers' => $this->headers($s['headers']),
                'body' => $this->body($s['body']),
            ];
        }

        return ['name' => $r['method'] . ' ' . $path, 'request' => $request, 'response' => $response];
    }

    private function path(string $path): string
    {
        $segments = explode('/', $path);
        foreach ($segments as $i => $segment) {
            $decoded = rawurldecode($segment);
            if ($this->config->syntheticPathIds && self::looksLikeId($decoded)) {
                $segments[$i] = rawurlencode((string) $this->ids->id($decoded));
            } else {
                $segments[$i] = $this->hostsIn($segment);
            }
        }

        return implode('/', $segments);
    }

    /**
     * @param list<Pair> $pairs
     * @return list<array{0: string, 1: string}>
     */
    private function query(array $pairs): array
    {
        $out = [];
        foreach ($pairs as [$name, $value]) {
            if ($this->redactQuery->matches($name)) {
                $this->summary->queryParamsRedacted++;
                $this->summary->redactedQueryNames[strtolower($name)] = true;
                $out[] = [$name, $this->config->redactionValue];
            } else {
                $out[] = [$name, $this->scalarByName($name, $value)];
            }
        }

        return $out;
    }

    /** @param list<Pair> $headers */
    private function headers(array $headers): JsonObject
    {
        $kept = [];
        foreach ($headers as [$name, $value]) {
            $lower = strtolower($name);
            if (str_starts_with($lower, ':') || in_array($lower, self::TRANSPORT_HEADERS, true)) {
                continue; // HTTP/2 pseudo-headers repeat the URL; transport headers no longer fit the body
            }
            $remove = $this->keepHeaders !== null ? !$this->keepHeaders->matches($lower) : $this->removeHeaders->matches($lower);
            if ($remove) {
                $this->summary->headersRemoved++;
                $this->summary->removedHeaderNames[$lower] = true;
                if ($lower === 'cookie' || $lower === 'set-cookie') {
                    $this->summary->cookiesRemoved += $lower === 'cookie' ? max(1, substr_count($value, ';') + 1) : 1;
                }
                continue;
            }
            $kept[$lower][] = $this->hostsIn($value);
        }
        ksort($kept, SORT_STRING);
        $members = [];
        foreach ($kept as $name => $values) {
            $members[(string) $name] = count($values) === 1 ? $values[0] : $values;
        }

        return new JsonObject($members);
    }

    /**
     * @param Body|null $body
     * @return array<string, mixed>|null
     */
    private function body(?array $body): ?array
    {
        if ($body === null || $body['kind'] === 'empty') {
            return null;
        }
        $mime = $body['mime'];
        switch ($body['kind']) {
            case 'json':
                return ['mime_type' => $mime, 'json' => $this->json($body['value'], [])];
            case 'form':
                $pairs = [];
                /** @var list<Pair> $form */
                $form = $body['value'];
                foreach ($form as [$name, $value]) {
                    if ($this->redactKeys->matches($name) || $this->redactQuery->matches($name)) {
                        $this->summary->formFieldsRedacted++;
                        $pairs[] = [$name, $this->config->redactionValue];
                    } else {
                        $pairs[] = [$name, $this->scalarByName($name, $value)];
                    }
                }

                return ['mime_type' => $mime, 'form' => $pairs];
            case 'text':
                if ($this->config->textBodies === 'keep') {
                    return ['mime_type' => $mime, 'text' => $this->hostsIn((string) $body['value'])];
                }

                return $this->omitted($mime, 'unstructured');
            case 'invalid-json':
                return $this->omitted($mime, 'invalid-json');
            default:
                return $this->omitted($mime, 'binary');
        }
    }

    /** @return array{mime_type: string, omitted: string} */
    private function omitted(string $mime, string $reason): array
    {
        $this->summary->bodiesOmitted++;
        $this->summary->omittedBodyTypes[$mime] = true;

        return ['mime_type' => $mime, 'omitted' => $reason];
    }

    /** @param list<string|int> $location */
    private function json(mixed $node, array $location): mixed
    {
        if ($node instanceof \stdClass) {
            $members = [];
            foreach (get_object_vars($node) as $key => $value) {
                $key = (string) $key;
                $members[$key] = $this->member($key, $value, [...$location, $key]);
            }

            return new JsonObject($members);
        }
        if (is_array($node)) {
            $items = [];
            foreach (array_values($node) as $i => $value) {
                $items[] = $this->member(null, $value, [...$location, $i]);
            }

            return $items;
        }
        if (is_string($node)) {
            return $this->recordedUrl($node) ?? $this->hostsIn($node);
        }

        return $node;
    }

    /**
     * A string that is a URL on a recorded host (such as a `_links` href) gets the same treatment
     * as the request URL: placeholder host, synthetic path ids and redacted query parameters.
     */
    private function recordedUrl(string $value): ?string
    {
        if (!preg_match('#^https?://#i', $value)) {
            return null;
        }
        $parsed = Url::parse($value);
        if ($parsed === null || !in_array($parsed['host'], $this->hosts, true)) {
            return null;
        }
        $this->summary->hostsReplaced++;
        $query = array_map(
            static fn (array $p): string => rawurlencode($p[0]) . '=' . rawurlencode($p[1]),
            $this->query($parsed['query']),
        );

        return $parsed['scheme'] . '://' . $this->config->placeholderHost . $this->path($parsed['path'])
            . ($query === [] ? '' : '?' . implode('&', $query));
    }

    /** @param list<string|int> $location */
    private function member(?string $key, mixed $value, array $location): mixed
    {
        if (($key !== null && $this->redactKeys->matches($key)) || self::anyMatch($this->config->redactJsonPaths, $location)) {
            if ($value === null || $value === '') {
                return $value; // nothing to hide; keeping it preserves the shape
            }
            $this->summary->jsonValuesRedacted++;

            return $this->config->redactionValue;
        }
        $isId = ($key !== null && $this->idKeys->matches($key)) || self::anyMatch($this->config->syntheticIdPaths, $location);
        if ($isId && (is_int($value) || is_string($value))) {
            return $this->ids->id($value);
        }
        if ($isId && is_array($value) && array_filter($value, static fn (mixed $v): bool => !is_int($v) && !is_string($v)) === []) {
            return array_map(fn (int|string $v): int|string => $this->ids->id($v), array_values($value));
        }
        if ($key !== null && is_string($value) && $this->emailKeys->matches($key) && str_contains($value, '@')) {
            return $this->ids->email($value, $this->config->placeholderHost);
        }

        return $this->json($value, $location);
    }

    /** Query and form values: ids and e-mails by name, hosts everywhere. */
    private function scalarByName(string $name, string $value): string
    {
        if ($this->idKeys->matches($name) && self::looksLikeId($value)) {
            return (string) $this->ids->id($value);
        }
        if ($this->emailKeys->matches($name) && str_contains($value, '@')) {
            return $this->ids->email($value, $this->config->placeholderHost);
        }

        return $this->hostsIn($value);
    }

    private function hostsIn(string $value): string
    {
        foreach ($this->hosts as $host) {
            $count = 0;
            $value = str_ireplace($host, $this->config->placeholderHost, $value, $count);
            $this->summary->hostsReplaced += $count;
        }

        return $value;
    }

    /**
     * @param list<JsonPath> $paths
     * @param list<string|int> $location
     */
    private static function anyMatch(array $paths, array $location): bool
    {
        foreach ($paths as $path) {
            if ($path->matches($location)) {
                return true;
            }
        }

        return false;
    }

    public static function looksLikeId(string $value): bool
    {
        return preg_match('/^(?:[0-9]{1,18}|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i', $value) === 1;
    }
}
