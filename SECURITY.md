# Security

## Design boundaries

- **Inputs are sensitive.** HAR files usually contain session cookies, tokens and personal data.
  Keep them out of version control and delete them when the fixture is done. fixture-forge-http
  reads only the files you name; error messages identify the location (entry and field) but never
  echo input values.
- **No network access, no replay.** The tool has no HTTP client and never contacts a recorded
  host; URLs are parsed as text. A test (`NoNetworkTest`) fails if the source gains network,
  DNS, mail or process-execution calls.
- **Bounded input.** Size, body-size, entry-count and JSON-depth limits; binary bodies are
  rejected by default; invalid UTF-8 and malformed structures are errors.
- **Safe output.** Output names cannot leave the output directory, existing files are not
  replaced without `--force`, symbolic links are not written through, and writes are atomic.
- **No guarantee of anonymization.** Redaction is rule-based (names and JSON paths). Review every
  fixture before sharing it, and extend the rules for your API.

## Reporting a vulnerability

Please report security issues privately through
[GitHub Security Advisories](https://github.com/jahau/fixture-forge-http/security/advisories/new)
rather than in a public issue. Never attach real HAR files to an issue.
