# Changelog

All notable changes are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/). The fixture format is versioned separately
(`fixture-forge-http/1`).

## [Unreleased]

## [0.1.0] - 2026-11-28

### Added

- `fixture-forge convert` for HAR 1.2 files and JSON HTTP examples, writing deterministic
  `fixture-forge-http/1` fixtures to an output directory or standard output.
- Header removal (configurable list or allowlist), cookie and HAR metadata removal, query
  parameter redaction, JSON member and form field redaction by key and by JSON path.
- Stable synthetic identifiers for ids, UUIDs, numeric path segments and e-mail addresses, shared
  across exchanges, and placeholder replacement of recorded hosts in URLs, headers and bodies.
- A redaction summary on standard error and in the fixture (`redaction` counts).
- Rejection of binary bodies, malformed and oversized input; limits for input size, body size,
  entries and JSON depth.
- Path-traversal-safe output names, overwrite protection (`--force`), no writes through symbolic
  links, atomic writes.
- JSON configuration with strict validation and `default-config`.
- PHPUnit tests (nested secrets, cookies, query parameters, identifiers, hosts, malformed input,
  binary bodies, repeatability, CLI safety, a static no-network guard), PHPStan level 8, CI on
  PHP 8.3 to 8.5, dependency audit and licence check, and a synthetic WooCommerce-style demo.

[Unreleased]: https://github.com/jahau/fixture-forge-http/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/jahau/fixture-forge-http/releases/tag/v0.1.0
