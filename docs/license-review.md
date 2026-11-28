# Dependency and licence review

Reviewed for v0.1.0 on 2026-11-28. fixture-forge-http is MIT-licensed.

## Runtime

**None.** The tool needs only PHP 8.3+ and the bundled `json` extension; `composer.json`
`require` lists nothing else, and CI fails if `composer.lock` gains a runtime package.

## Development only

Installed by `composer install` (without `--no-dev`), never required by users of the tool.
Versions are locked in `composer.lock`, resolved for PHP 8.3 (`config.platform.php`).

| Package | Version | Licence |
|---|---|---|
| phpunit/phpunit | 12.5.45 | BSD-3-Clause |
| phpunit/php-code-coverage, php-file-iterator, php-invoker, php-text-template, php-timer | 12.5.8, 6.0.2, 6.0.0, 5.0.1, 8.0.0 | BSD-3-Clause |
| sebastian/* (cli-parser, comparator, complexity, diff, environment, exporter, global-state, lines-of-code, object-enumerator, object-reflector, recursion-context, type, version) | various | BSD-3-Clause |
| phar-io/manifest, phar-io/version | 2.0.4, 3.2.1 | BSD-3-Clause |
| theseer/tokenizer | 2.0.1 | BSD-3-Clause |
| nikic/php-parser | 5.9.0 | BSD-3-Clause |
| myclabs/deep-copy | 1.14.0 | MIT |
| staabm/side-effects-detector | 1.0.5 | MIT |
| phpstan/phpstan | 2.3.7 | MIT |

All are permissive licences compatible with MIT. CI checks that every locked package uses one of
MIT, BSD-2-Clause, BSD-3-Clause, Apache-2.0 or ISC, and runs `composer audit`.

## GitHub Actions

`actions/checkout` (MIT) and `shivammathur/setup-php` (MIT), pinned to commit SHAs and updated by
Dependabot.

## Re-checking

```console
composer licenses
composer audit
```

Update this page whenever `composer.lock` changes.
