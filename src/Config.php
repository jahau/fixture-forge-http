<?php

declare(strict_types=1);

namespace FixtureForge;

use FixtureForge\Exception\UsageException;

/**
 * Sanitization rules. Built-in defaults can be extended or replaced by a JSON config file:
 * for list options, `"extend": true` (default) appends to the defaults and `false` replaces them.
 */
final class Config
{
    public const VERSION = 1;

    /** @var list<string> */
    public const DEFAULT_REMOVE_HEADERS = [
        'authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'x-api-key', 'api-key', 'x-auth-token',
        'x-access-token', 'x-csrf-token', 'x-xsrf-token', 'x-wp-nonce', 'nonce', '*-nonce', 'x-amz-*', 'x-goog-*', 'cf-*',
        'x-forwarded-*', 'x-real-ip', 'forwarded', 'origin', 'referer', 'user-agent', 'via', 'x-client-ip',
        'true-client-ip', 'x-request-id', 'x-correlation-id', 'traceparent', 'tracestate', 'x-amzn-*',
        'x-datadog-*', 'sec-ch-*', 'sec-fetch-*', 'x-session-*', '*-token', '*-secret', '*-signature',
    ];

    /** @var list<string> */
    public const DEFAULT_REDACT_QUERY_PARAMS = [
        'key', 'api_key', 'apikey', 'access_token', 'refresh_token', 'id_token', 'token', 'auth', 'password',
        'passwd', 'secret', 'client_secret', 'signature', 'sig', 'code', 'state', 'nonce', 'session*', 'sid',
        'consumer_key', 'consumer_secret', 'oauth_*', 'x-amz-*', '*token*', '*secret*', 'email',
    ];

    /** @var list<string> */
    public const DEFAULT_REDACT_KEYS = [
        'password', 'passwd', 'pass', 'secret', '*_secret', 'client_secret', 'token', '*_token', 'access_token',
        'refresh_token', 'api_key', 'apikey', 'authorization', 'auth', 'cookie', 'session', 'session_id',
        'card_number', 'cardnumber', 'pan', 'cvv', 'cvc', 'security_code', 'iban', 'bic', 'account_number',
        'ssn', 'social_security_number', 'tax_id', 'vat_id', 'phone', 'mobile', 'phone_number', 'address_1',
        'address_2', 'street', 'date_of_birth', 'dob', 'ip', 'ip_address', 'customer_ip_address',
        'customer_user_agent', 'user_agent', 'first_name', 'last_name', 'name', 'display_name', 'username',
        'login', 'postcode', 'zip', 'latitude', 'longitude',
    ];

    /** @var list<string> */
    public const DEFAULT_SYNTHETIC_ID_KEYS = ['id', '*_id', '*_ids', 'uuid', '*_uuid'];

    /** @var list<string> */
    public const DEFAULT_SYNTHETIC_EMAIL_KEYS = ['email', '*_email', 'email_address'];

    public const ALLOWED_KEYS = [
        'version', 'placeholder_host', 'redaction_value', 'remove_headers', 'keep_headers', 'redact_query_params',
        'redact_keys', 'redact_json_paths', 'synthetic_id_keys', 'synthetic_id_paths', 'synthetic_email_keys',
        'synthetic_path_ids', 'text_bodies', 'binary_bodies', 'max_input_bytes', 'max_body_bytes', 'max_entries',
    ];

    /**
     * @param list<string> $removeHeaders
     * @param list<string>|null $keepHeaders
     * @param list<string> $redactQueryParams
     * @param list<string> $redactKeys
     * @param list<JsonPath> $redactJsonPaths
     * @param list<string> $syntheticIdKeys
     * @param list<JsonPath> $syntheticIdPaths
     * @param list<string> $syntheticEmailKeys
     */
    public function __construct(
        public readonly string $placeholderHost = 'api.example.test',
        public readonly string $redactionValue = '[REDACTED]',
        public readonly array $removeHeaders = self::DEFAULT_REMOVE_HEADERS,
        public readonly ?array $keepHeaders = null,
        public readonly array $redactQueryParams = self::DEFAULT_REDACT_QUERY_PARAMS,
        public readonly array $redactKeys = self::DEFAULT_REDACT_KEYS,
        public readonly array $redactJsonPaths = [],
        public readonly array $syntheticIdKeys = self::DEFAULT_SYNTHETIC_ID_KEYS,
        public readonly array $syntheticIdPaths = [],
        public readonly array $syntheticEmailKeys = self::DEFAULT_SYNTHETIC_EMAIL_KEYS,
        public readonly bool $syntheticPathIds = true,
        public readonly string $textBodies = 'omit',
        public readonly string $binaryBodies = 'reject',
        public readonly int $maxInputBytes = 10 * 1024 * 1024,
        public readonly int $maxBodyBytes = 2 * 1024 * 1024,
        public readonly int $maxEntries = 1000,
    ) {
    }

    public static function defaults(): self
    {
        return new self();
    }

    /** Loads and validates a JSON config file. Unknown keys and wrong types are errors. */
    public static function fromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new UsageException(sprintf("config file '%s' is not a readable file", basename($path)));
        }
        if (filesize($path) > 1024 * 1024) {
            throw new UsageException('config file is larger than 1 MiB');
        }
        $data = json_decode((string) file_get_contents($path), true, 32);
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw new UsageException(sprintf("config file '%s' is not a JSON object", basename($path)));
        }

        return self::fromArray($data);
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $unknown = array_diff(array_keys($data), self::ALLOWED_KEYS);
        if ($unknown !== []) {
            throw new UsageException('unknown config key(s): ' . implode(', ', array_map('strval', $unknown)));
        }
        if (($data['version'] ?? self::VERSION) !== self::VERSION) {
            throw new UsageException('config "version" must be ' . self::VERSION);
        }
        $d = self::defaults();

        return new self(
            placeholderHost: self::host($data, 'placeholder_host', $d->placeholderHost),
            redactionValue: self::string($data, 'redaction_value', $d->redactionValue, 1, 64),
            removeHeaders: self::names($data, 'remove_headers', $d->removeHeaders),
            keepHeaders: array_key_exists('keep_headers', $data) && $data['keep_headers'] !== null
                ? self::names($data, 'keep_headers', [])
                : null,
            redactQueryParams: self::names($data, 'redact_query_params', $d->redactQueryParams),
            redactKeys: self::names($data, 'redact_keys', $d->redactKeys),
            redactJsonPaths: array_map(JsonPath::parse(...), self::names($data, 'redact_json_paths', [], lowercase: false)),
            syntheticIdKeys: self::names($data, 'synthetic_id_keys', $d->syntheticIdKeys),
            syntheticIdPaths: array_map(JsonPath::parse(...), self::names($data, 'synthetic_id_paths', [], lowercase: false)),
            syntheticEmailKeys: self::names($data, 'synthetic_email_keys', $d->syntheticEmailKeys),
            syntheticPathIds: self::bool($data, 'synthetic_path_ids', $d->syntheticPathIds),
            textBodies: self::choice($data, 'text_bodies', ['omit', 'keep'], $d->textBodies),
            binaryBodies: self::choice($data, 'binary_bodies', ['reject', 'omit'], $d->binaryBodies),
            maxInputBytes: self::int($data, 'max_input_bytes', $d->maxInputBytes, 1, 512 * 1024 * 1024),
            maxBodyBytes: self::int($data, 'max_body_bytes', $d->maxBodyBytes, 1, 64 * 1024 * 1024),
            maxEntries: self::int($data, 'max_entries', $d->maxEntries, 1, 100000),
        );
    }

    /**
     * The effective default configuration as a JSON-serialisable array (for `default-config`).
     *
     * @return array<string, mixed>
     */
    public static function defaultsAsArray(): array
    {
        $d = self::defaults();

        return [
            'version' => self::VERSION,
            'placeholder_host' => $d->placeholderHost,
            'redaction_value' => $d->redactionValue,
            'remove_headers' => ['extend' => true, 'values' => $d->removeHeaders],
            'keep_headers' => null,
            'redact_query_params' => ['extend' => true, 'values' => $d->redactQueryParams],
            'redact_keys' => ['extend' => true, 'values' => $d->redactKeys],
            'redact_json_paths' => ['extend' => true, 'values' => []],
            'synthetic_id_keys' => ['extend' => true, 'values' => $d->syntheticIdKeys],
            'synthetic_id_paths' => ['extend' => true, 'values' => []],
            'synthetic_email_keys' => ['extend' => true, 'values' => $d->syntheticEmailKeys],
            'synthetic_path_ids' => $d->syntheticPathIds,
            'text_bodies' => $d->textBodies,
            'binary_bodies' => $d->binaryBodies,
            'max_input_bytes' => $d->maxInputBytes,
            'max_body_bytes' => $d->maxBodyBytes,
            'max_entries' => $d->maxEntries,
        ];
    }

    public function withPlaceholderHost(string $host): self
    {
        $clone = get_object_vars($this);
        $clone['placeholderHost'] = self::host(['h' => $host], 'h', $this->placeholderHost);

        return new self(...$clone);
    }

    /**
     * A list option is either a plain list (extends the defaults) or {"extend": bool, "values": [...]}.
     *
     * @param array<mixed> $data
     * @param list<string> $default
     * @return list<string>
     */
    private static function names(array $data, string $key, array $default, bool $lowercase = true): array
    {
        if (!array_key_exists($key, $data)) {
            return $default;
        }
        $value = $data[$key];
        $extend = true;
        if (is_array($value) && !array_is_list($value)) {
            $unknown = array_diff(array_keys($value), ['extend', 'values']);
            if ($unknown !== [] || !is_bool($value['extend'] ?? true) || !is_array($value['values'] ?? null)) {
                throw new UsageException("config \"$key\" must be a list of strings or {\"extend\": bool, \"values\": [...]}");
            }
            $extend = $value['extend'] ?? true;
            $value = $value['values'];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new UsageException("config \"$key\" must be a list of strings");
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '' || strlen($item) > 200 || preg_match('/[\x00-\x1f\x7f]/', $item)) {
                throw new UsageException("config \"$key\" entries must be non-empty strings without control characters");
            }
            $out[] = $lowercase ? strtolower($item) : $item;
        }

        return array_values(array_unique($extend ? [...$default, ...$out] : $out));
    }

    /** @param array<mixed> $data */
    private static function string(array $data, string $key, string $default, int $min, int $max): string
    {
        $v = $data[$key] ?? $default;
        if (!is_string($v) || strlen($v) < $min || strlen($v) > $max || preg_match('/[\x00-\x1f\x7f]/', $v)) {
            throw new UsageException("config \"$key\" must be a string of $min to $max printable characters");
        }

        return $v;
    }

    /** @param array<mixed> $data */
    private static function host(array $data, string $key, string $default): string
    {
        $v = $data[$key] ?? $default;
        if (!is_string($v) || !preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $v)) {
            throw new UsageException('the placeholder host must be a lower-case DNS name such as api.example.test');
        }

        return $v;
    }

    /** @param array<mixed> $data */
    private static function bool(array $data, string $key, bool $default): bool
    {
        $v = $data[$key] ?? $default;
        if (!is_bool($v)) {
            throw new UsageException("config \"$key\" must be true or false");
        }

        return $v;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $choices
     */
    private static function choice(array $data, string $key, array $choices, string $default): string
    {
        $v = $data[$key] ?? $default;
        if (!is_string($v) || !in_array($v, $choices, true)) {
            throw new UsageException("config \"$key\" must be one of: " . implode(', ', $choices));
        }

        return $v;
    }

    /** @param array<mixed> $data */
    private static function int(array $data, string $key, int $default, int $min, int $max): int
    {
        $v = $data[$key] ?? $default;
        if (!is_int($v) || $v < $min || $v > $max) {
            throw new UsageException("config \"$key\" must be an integer from $min to $max");
        }

        return $v;
    }
}
