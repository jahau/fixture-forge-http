<?php

declare(strict_types=1);

namespace FixtureForge;

use FixtureForge\Exception\OutputException;

/**
 * Writes fixtures into an explicitly given directory. File names are derived from the input's
 * base name and reduced to [A-Za-z0-9._-], so an input name can never point outside the
 * directory. Existing files are not replaced without --force, a symbolic link is never written
 * through, an input file is never overwritten, and each file is written to a temporary file and
 * renamed into place.
 */
final class OutputWriter
{
    public function __construct(private readonly string $directory, private readonly bool $force)
    {
    }

    public static function fileNameFor(string $inputPath): string
    {
        $base = basename(str_replace('\\', '/', $inputPath));
        $base = preg_replace('/\.(har|json)$/i', '', $base) ?? '';
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?? '';
        $base = trim($base, '.-');
        if ($base === '') {
            $base = 'fixture';
        }

        return substr($base, 0, 100) . '.fixture.json';
    }

    /**
     * Resolves and checks every target before anything is written.
     *
     * @param list<string> $inputs
     * @return array<string, string> input path => target path
     */
    public function plan(array $inputs): array
    {
        $dir = realpath($this->directory);
        if ($dir === false || !is_dir($dir)) {
            throw new OutputException(sprintf("output directory '%s' does not exist", Text::printable($this->directory)));
        }
        $inputReal = array_filter(array_map('realpath', $inputs));
        $targets = [];
        foreach ($inputs as $input) {
            $target = $dir . DIRECTORY_SEPARATOR . self::fileNameFor($input);
            if (in_array($target, $targets, true)) {
                throw new OutputException(sprintf("two inputs would both be written to '%s'; convert them separately or rename one", basename($target)));
            }
            if (is_link($target)) {
                throw new OutputException(sprintf("'%s' is a symbolic link; refusing to write through it", basename($target)));
            }
            if (in_array(realpath($target), $inputReal, true)) {
                throw new OutputException(sprintf("'%s' is one of the inputs; refusing to overwrite it", basename($target)));
            }
            if (file_exists($target) && !$this->force) {
                throw new OutputException(sprintf("'%s' already exists; use --force to replace it", basename($target)));
            }
            $targets[$input] = $target;
        }

        return $targets;
    }

    public function write(string $target, string $content): void
    {
        $dir = dirname($target);
        $tmp = tempnam($dir, '.fixture-forge-');
        if ($tmp === false) {
            throw new OutputException(sprintf("cannot create a temporary file in '%s'", Text::printable($dir)), refused: false);
        }
        try {
            if (file_put_contents($tmp, $content) !== strlen($content)) {
                throw new OutputException(sprintf("cannot write '%s'", basename($target)), refused: false);
            }
            if (!$this->force && file_exists($target)) {
                throw new OutputException(sprintf("'%s' already exists; use --force to replace it", basename($target)));
            }
            if (!@rename($tmp, $target)) {
                throw new OutputException(sprintf("cannot move the fixture into place as '%s'", basename($target)), refused: false);
            }
        } finally {
            if (file_exists($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
