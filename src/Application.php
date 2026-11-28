<?php

declare(strict_types=1);

namespace FixtureForge;

use FixtureForge\Exception\InvalidInputException;
use FixtureForge\Exception\OutputException;
use FixtureForge\Exception\UsageException;

/**
 * Command-line entry point.
 *
 * Exit codes: 0 success; 2 usage error, invalid config or input, or a refused write; 3 I/O error.
 */
final class Application
{
    public const VERSION = '0.1.0';

    public const OK = 0;
    public const INVALID = 2;
    public const IO_ERROR = 3;

    public const USAGE = <<<'TXT'
        Usage:
          fixture-forge convert INPUT... (--out-dir DIR | --stdout) [--config FILE] [--host NAME] [--force]
          fixture-forge default-config
          fixture-forge --help | --version

        Converts explicitly supplied HAR files and JSON HTTP examples into sanitized test fixtures:
        sensitive headers and cookies are removed, configured query parameters, JSON members and form
        fields are redacted, identifiers and e-mail addresses get stable synthetic values, recorded
        hosts become a placeholder, and the output is deterministic. A redaction summary is printed
        to standard error. Requests are never replayed and recorded hosts are never contacted.

        Options:
          --out-dir DIR    Write INPUT.fixture.json for each input into DIR (DIR must exist)
          --stdout         Write the fixture to standard output (one input only)
          --config FILE    JSON configuration (see 'default-config' and docs/configuration.md)
          --host NAME      Placeholder host for recorded hosts (default: api.example.test)
          --force          Replace existing output files

        Treat inputs as sensitive. Automatic sanitization does not guarantee anonymization:
        review every fixture before sharing it.

        TXT;

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(private $stdout, private $stderr, private readonly string $cwd)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            return $this->dispatch($args);
        } catch (UsageException $e) {
            $this->err('error: ' . $e->getMessage() . "\nRun 'fixture-forge --help' for usage.\n");

            return self::INVALID;
        } catch (InvalidInputException $e) {
            $this->err('error: ' . $e->getMessage() . "\n");

            return self::INVALID;
        } catch (OutputException $e) {
            $this->err('error: ' . $e->getMessage() . "\n");

            return $e->refused ? self::INVALID : self::IO_ERROR;
        }
    }

    /** @param list<string> $args */
    private function dispatch(array $args): int
    {
        $command = $args[0] ?? null;

        return match ($command) {
            null => throw new UsageException('missing command'),
            '-h', '--help', 'help' => $this->out(self::USAGE),
            '--version' => $this->out('fixture-forge-http ' . self::VERSION . "\n"),
            'default-config' => count($args) === 1
                ? $this->out(Json::encode(Config::defaultsAsArray()))
                : throw new UsageException('default-config takes no arguments'),
            'convert' => $this->convert(array_slice($args, 1)),
            default => throw new UsageException(sprintf("unknown command '%s'", Text::printable($command, 40))),
        };
    }

    /** @param list<string> $args */
    private function convert(array $args): int
    {
        $inputs = [];
        $outDir = null;
        $stdout = false;
        $force = false;
        $configFile = null;
        $host = null;
        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];
            $value = static function () use ($args, &$i, $arg): string {
                if (!isset($args[$i + 1])) {
                    throw new UsageException("$arg needs a value");
                }

                return $args[++$i];
            };
            switch ($arg) {
                case '--out-dir':
                    $outDir = $outDir === null ? $value() : throw new UsageException('--out-dir given more than once');
                    break;
                case '--config':
                    $configFile = $configFile === null ? $value() : throw new UsageException('--config given more than once');
                    break;
                case '--host':
                    $host = $host === null ? $value() : throw new UsageException('--host given more than once');
                    break;
                case '--stdout':
                    $stdout = true;
                    break;
                case '--force':
                    $force = true;
                    break;
                case '--':
                    array_push($inputs, ...array_slice($args, $i + 1));
                    $i = count($args);
                    break;
                default:
                    if (str_starts_with($arg, '-') && $arg !== '-') {
                        throw new UsageException(sprintf("unknown option '%s'", Text::printable($arg, 40)));
                    }
                    $inputs[] = $arg;
            }
        }
        if ($inputs === []) {
            throw new UsageException('convert needs at least one input file');
        }
        if (($outDir === null) === !$stdout) {
            throw new UsageException('give exactly one of --out-dir DIR or --stdout');
        }
        if ($stdout && count($inputs) > 1) {
            throw new UsageException('--stdout converts one input at a time');
        }
        if ($stdout && $force) {
            throw new UsageException('--force only applies to --out-dir');
        }

        $config = $configFile === null ? Config::defaults() : Config::fromFile($this->path($configFile));
        if ($host !== null) {
            $config = $config->withPlaceholderHost($host);
        }
        $paths = array_map($this->path(...), $inputs);

        // Read and sanitize everything first, so a bad input leaves no partial output behind.
        $reader = new InputReader($config);
        $results = [];
        foreach ($paths as $path) {
            $results[$path] = (new Sanitizer($config))->sanitize($reader->readFile($path));
        }

        $writer = $stdout ? null : new OutputWriter($this->path((string) $outDir), $force);
        $targets = $writer?->plan($paths) ?? [];
        foreach ($results as $path => $result) {
            $json = Json::encode($result['fixture']);
            if ($writer === null) {
                $this->out($json);
            } else {
                $writer->write($targets[$path], $json);
                $this->err(sprintf("Wrote %s\n", Text::printable($targets[$path], 300)));
            }
            $this->err($result['summary']->render(basename($path), $config->placeholderHost));
        }

        return self::OK;
    }

    private function path(string $path): string
    {
        if ($path === '') {
            throw new UsageException('empty path');
        }
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;

        return $absolute ? $path : $this->cwd . DIRECTORY_SEPARATOR . $path;
    }

    private function out(string $text): int
    {
        fwrite($this->stdout, $text);

        return self::OK;
    }

    private function err(string $text): void
    {
        fwrite($this->stderr, $text);
    }
}
