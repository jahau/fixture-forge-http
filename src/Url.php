<?php

declare(strict_types=1);

namespace FixtureForge;

/** URL helpers. URLs are parsed as text only; nothing is ever requested. */
final class Url
{
    /** @return array{scheme: string, host: string, path: string, query: list<array{0: string, 1: string}>}|null */
    public static function parse(string $url): ?array
    {
        if (strlen($url) > 16384 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $host = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return [
            'scheme' => $scheme,
            'host' => $host,
            'path' => $parts['path'] ?? '/',
            'query' => isset($parts['query']) ? self::parseQuery($parts['query']) : [],
        ];
    }

    /**
     * Parses `a=1&b=2&a=3` keeping order and repeated names (unlike parse_str, which also turns
     * `a[b]=1` into nested arrays).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function parseQuery(string $query): array
    {
        $pairs = [];
        foreach (explode('&', $query) as $part) {
            if ($part === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            $pairs[] = [urldecode($name), urldecode($value)];
        }

        return $pairs;
    }
}
