# Configuration

Pass a JSON file with `--config FILE`. Every key is optional; unknown keys, wrong types and
invalid values are rejected (exit code 2). `fixture-forge default-config` prints the defaults.

```json
{
  "version": 1,
  "placeholder_host": "api.example.test",
  "redaction_value": "[REDACTED]",
  "remove_headers": ["x-internal-*"],
  "keep_headers": null,
  "redact_query_params": ["tenant"],
  "redact_keys": ["customer_note"],
  "redact_json_paths": ["$..meta_data[*].value"],
  "synthetic_id_keys": ["sku"],
  "synthetic_id_paths": ["$.items[*].key"],
  "synthetic_email_keys": [],
  "synthetic_path_ids": true,
  "text_bodies": "omit",
  "binary_bodies": "reject",
  "max_input_bytes": 10485760,
  "max_body_bytes": 2097152,
  "max_entries": 1000
}
```

## List options

A plain list **extends** the built-in defaults. To replace them, use
`{"extend": false, "values": [...]}`:

```json
{ "redact_keys": { "extend": false, "values": ["password", "token"] } }
```

Name lists (`remove_headers`, `keep_headers`, `redact_query_params`, `redact_keys`,
`synthetic_id_keys`, `synthetic_email_keys`) match case-insensitively, and `*` matches any run of
characters (`x-amz-*`, `*_token`).

| Option | Default | Effect |
|---|---|---|
| `placeholder_host` | `api.example.test` | Replaces every recorded host (with or without port) in URLs, header values and body strings. `--host` overrides it. Must be a lower-case DNS name. |
| `redaction_value` | `[REDACTED]` | Value written in place of redacted data. |
| `remove_headers` | sensitive, tracking and proxy headers (see `default-config`) | Request and response headers to drop. HTTP/2 pseudo-headers and transport headers (`content-length`, `content-encoding`, `transfer-encoding`, `connection`, `keep-alive`) are always dropped. |
| `keep_headers` | `null` | When set, an **allowlist**: only these headers are kept and `remove_headers` is ignored. |
| `redact_query_params` | credentials, signatures, sessions, `*token*`, `*secret*`, `email` | Query parameters (and form fields) whose value is replaced. |
| `redact_keys` | credentials, payment data, contact and address fields, names, IP addresses, user agents | JSON members and form fields whose value is replaced, at any depth. An object or list under such a key is replaced as a whole. Empty strings and `null` are kept. |
| `redact_json_paths` | none | JSON paths whose values are replaced (see below). |
| `synthetic_id_keys` | `id`, `*_id`, `*_ids`, `uuid`, `*_uuid` | Integers, numeric strings, UUIDs and other strings under these keys (and lists of them) get synthetic values. Also applies to query and form values that look like ids. |
| `synthetic_id_paths` | none | JSON paths whose values get synthetic ids. |
| `synthetic_email_keys` | `email`, `*_email`, `email_address` | Strings containing `@` become `user-NNNN@<placeholder_host>`. |
| `synthetic_path_ids` | `true` | Numeric and UUID URL path segments get synthetic ids (shared with body ids). |
| `text_bodies` | `omit` | `keep` keeps non-JSON, non-form text bodies (HTML, plain text) with host replacement only. |
| `binary_bodies` | `reject` | `omit` replaces binary bodies with `{"omitted": "binary"}` instead of failing. |
| `max_input_bytes` | 10 MiB | Larger input files are rejected. |
| `max_body_bytes` | 2 MiB | Larger bodies (after base64 decoding) are rejected. |
| `max_entries` | 1000 | Inputs with more exchanges are rejected. |

Precedence for a JSON member: redaction (by key or path) first, then synthetic ids, then
synthetic e-mails; anything else is processed recursively.

## Synthetic values

- Integers and numeric strings share one sequence starting at 1001, so `42` and `"42"` map to
  `1001` and `"1001"`. `0` and empty strings are kept, as they usually mean "none".
- Other strings (including UUIDs) become `id-0001`, `id-0002`, ...
- E-mail addresses (case-insensitively) become `user-0001@<placeholder_host>`, ...
- Numbering follows the order of first appearance (request URL, query, headers, request body,
  response, then the next exchange), so the output is deterministic. Original values are not
  hashed, so they cannot be recovered by guessing.

## JSON paths

A small, strict subset, matched against the location of each value in a JSON body:

| Syntax | Meaning |
|---|---|
| `$` | the document root |
| `.name`, `['name']`, `["name"]` | a member |
| `[N]` | array element N (0-based) |
| `.*`, `[*]` | any member or element |
| `..name`, `..*`, `..[N]` | at any depth below |

Examples: `$.billing.phone`, `$..token`, `$.line_items[*].meta_data[*].value`,
`$['odd key'].value`. Filters (`[?(...)]`), slices, unions and negative indices are rejected.
