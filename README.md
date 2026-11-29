# fixture-forge-http

[![CI](https://github.com/jahau/fixture-forge-http/actions/workflows/ci.yml/badge.svg)](https://github.com/jahau/fixture-forge-http/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/jahau/fixture-forge-http)](https://github.com/jahau/fixture-forge-http/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

A PHP 8.3+ command-line tool that converts **explicitly supplied** HAR files and JSON HTTP
examples into sanitized, deterministic test fixtures. Record a few requests in the browser or a
proxy, run `fixture-forge convert`, review the result, and commit a fixture your tests can replay
with their own HTTP mock, without credentials, cookies, customer data or your real host names.

What it does to every exchange:

- **Removes sensitive headers**: `Authorization`, `Cookie`, `Set-Cookie`, API keys, CSRF and
  nonce headers, proxy, tracing and client-hint headers, and anything matching `*-token`,
  `*-secret` or `*-signature` (configurable, or an allowlist with `keep_headers`).
- **Drops cookies and HAR metadata**: HAR cookie arrays, timings, server IP addresses, redirect
  URLs, HTTP versions and status texts are never copied.
- **Redacts query parameters** by name (`consumer_key`, `access_token`, `signature`, `*token*`, ...).
- **Redacts JSON members and form fields** by key at any depth (`password`, `card_number`, `phone`,
  `address_1`, ...) and by configurable **JSON paths** (`$..customer_note`, `$.items[*].secret`).
- **Replaces identifiers with stable synthetic ones**: `id`, `*_id`, `*_ids`, UUIDs and numeric URL
  path segments become 1001, 1002, ... in order of first appearance, and e-mail addresses become
  `user-0001@<placeholder host>`. The same original value always gets the same synthetic value
  within an input, so `/orders/42`, `"id": 42` and `_links` to it still match.
- **Replaces recorded hosts** with a placeholder (`api.example.test` by default) in URLs, header
  values and body strings.
- **Rejects binary bodies and malformed or oversized input**, and omits unstructured text bodies
  unless configured to keep them.
- **Prints a redaction summary** (counts and names, never values) and writes **deterministic**
  JSON: the same input and configuration always give the same bytes.

It never replays a request and never contacts a recorded host: it has no HTTP client, and a test
guards that the source never gains network or process calls.

> **Treat inputs as sensitive, and review every fixture before sharing it.** Automatic
> sanitization reduces risk; it does not guarantee anonymization. Rules are name-based: a secret
> under an unexpected key, inside free text or in a header with an unusual name can survive. See
> [Limitations](#limitations).

## Installation

Requires PHP 8.3 or later with the standard `json` extension. There are no runtime dependencies.
The package is not published on Packagist.

From a clone:

```console
git clone https://github.com/jahau/fixture-forge-http.git
cd fixture-forge-http
composer install --no-dev
php bin/fixture-forge --help
```

As a development dependency of another project, through the Git repository:

```console
composer config repositories.fixture-forge-http vcs https://github.com/jahau/fixture-forge-http
composer require --dev jahau/fixture-forge-http:^0.1
vendor/bin/fixture-forge --help
```

## Usage

```text
fixture-forge convert INPUT... (--out-dir DIR | --stdout) [--config FILE] [--host NAME] [--force]
fixture-forge default-config
fixture-forge --help | --version
```

| Option | Meaning |
|---|---|
| `--out-dir DIR` | Write `NAME.fixture.json` for each input into `DIR` (which must exist) |
| `--stdout` | Write the fixture to standard output (one input only) |
| `--config FILE` | JSON configuration, see [docs/configuration.md](docs/configuration.md) |
| `--host NAME` | Placeholder for recorded hosts (default `api.example.test`) |
| `--force` | Replace existing output files |

The redaction summary goes to standard error. Exit codes: `0` success; `2` usage error, invalid
configuration or input, or a refused write; `3` I/O error. All inputs are read and checked before
anything is written, so one bad input leaves no partial output.

Output names come from the input's base name reduced to `[A-Za-z0-9._-]`, so `../../x.har` is
written as `DIR/x.fixture.json` and never outside `DIR`. Existing files are kept unless `--force`
is given, symbolic links are never written through, and files are written via a temporary file
and a rename.

### Input formats

- **HAR 1.2** as exported by browser developer tools or proxies (`{"log": {"entries": [...]}}`).
  Base64 response bodies are decoded; requests that failed in the browser (status 0) must be
  removed first.
- **JSON HTTP examples**, for hand-written cases:

  ```json
  {
    "exchanges": [
      {
        "request": {
          "method": "POST",
          "url": "https://api.real-host.example/v1/orders?api_key=abc",
          "headers": { "Authorization": "Bearer abc", "Content-Type": "application/json" },
          "body": { "customer_id": 42, "note": "..." }
        },
        "response": { "status": 201, "headers": { "Content-Type": "application/json" }, "body": "{\"id\": 7}" }
      }
    ]
  }
  ```

  A single `{"request": ..., "response": ...}` object is also accepted. `headers` may be an
  object (values may be lists) or a HAR-style list of `{name, value}`. `body` is either a JSON
  value or a string interpreted by `Content-Type`; `response` is optional.

### Output format

```json
{
  "format": "fixture-forge-http/1",
  "generator": { "name": "fixture-forge-http", "version": "0.1.0" },
  "notice": "Sanitized automatically by fixture-forge-http. Anonymization is not guaranteed: ...",
  "exchanges": [
    {
      "name": "GET /wp-json/wc/v3/orders/1001",
      "request": {
        "method": "GET",
        "url": "https://shop.example.test/wp-json/wc/v3/orders/1001",
        "query": [["consumer_key", "[REDACTED]"], ["per_page", "2"]],
        "headers": { "accept": "application/json" },
        "body": null
      },
      "response": {
        "status": 200,
        "headers": { "content-type": "application/json; charset=UTF-8" },
        "body": { "mime_type": "application/json", "json": { "id": 1001, "billing": { "email": "user-0001@shop.example.test" } } }
      }
    }
  ],
  "redaction": { "exchanges": 1, "headers_removed": 5, "...": "..." }
}
```

Header names are lower-cased and sorted; repeated headers become lists. `query` keeps order and
repeated names. A body is `null`, or has `mime_type` plus one of `json`, `form` (name/value
pairs), `text` (only with `"text_bodies": "keep"`) or `omitted` (`unstructured`, `invalid-json`
or `binary`). `Content-Length`, `Content-Encoding` and similar transport headers are dropped
because the body is re-encoded.

## Demo: a synthetic WooCommerce-style API session

[examples/woocommerce](examples/woocommerce) contains a synthetic HAR of four requests to a
WooCommerce-style REST API (listing orders with `consumer_key`/`consumer_secret`, reading a
customer, creating an order with card details in the body, and a Store API cart call with a
`Cart-Token`), all with fictional data and `.example` hosts, plus a small configuration:

```console
$ fixture-forge convert examples/woocommerce/orders.har --stdout --config examples/woocommerce/fixture-forge.json > orders.fixture.json
Redaction summary for orders.har (4 exchanges):
  headers removed:           24 (cart-token, cookie, link, nonce, server, set-cookie, user-agent, x-robots-tag, x-wp-nonce)
  cookies removed:           18
  query parameters redacted: 6 (consumer_key, consumer_secret)
  JSON values redacted:      67
  form fields redacted:      0
  identifiers replaced:      43 (11 distinct)
  hosts replaced:            11 (now shop.example.test)
  bodies omitted:            0
Review the output before sharing it: automatic sanitization does not guarantee anonymization.
```

The committed [orders.fixture.json](examples/woocommerce/orders.fixture.json) and
[summary.txt](examples/woocommerce/summary.txt) are regenerated by
[scripts/update-examples.sh](scripts/update-examples.sh); tests and CI fail if they drift. This
project is not affiliated with WooCommerce; the demo only imitates the shape of its REST API.

## Configuration

`fixture-forge default-config` prints every option with its default. List options extend the
defaults (or replace them with `{"extend": false, "values": [...]}`), and unknown keys are errors.
Full reference: [docs/configuration.md](docs/configuration.md).

```json
{
  "version": 1,
  "placeholder_host": "shop.example.test",
  "remove_headers": ["server", "x-robots-tag"],
  "redact_keys": ["avatar_url"],
  "redact_json_paths": ["$..customer_note", "$..meta_data[*].value"],
  "synthetic_id_paths": ["$.items[*].key"]
}
```

## Limitations

- **Name-based rules.** Secrets are found by header, parameter and key names and JSON paths, not
  by looking at values. A token in a key called `x`, in free text, in an unusual header or inside
  a JSON string that itself contains JSON is not detected. Extend the rules for your API.
- **No guarantee of anonymization.** Combinations of kept values (city, totals, dates, product
  SKUs) may still identify a person or a business. Review fixtures before sharing them.
- Kept text bodies (`"text_bodies": "keep"`) only get host replacement.
- Binary bodies are rejected or omitted, never converted.
- Synthetic identifiers are stable within one input file, not across files.
- Integers larger than PHP's integer range are written as strings.
- JSON paths are a small subset (`$`, `.name`, `['name']`, `[N]`, `[*]`, `..`); filters and
  slices are rejected.

## Security

See [SECURITY.md](SECURITY.md). Dependencies and licences: [docs/license-review.md](docs/license-review.md).

## Development

```console
composer install
composer check            # PHPStan level 8 and PHPUnit
sh scripts/update-examples.sh
```

## License

[MIT](LICENSE)
