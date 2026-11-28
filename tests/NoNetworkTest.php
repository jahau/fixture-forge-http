<?php

declare(strict_types=1);

namespace FixtureForge\Tests;

/**
 * A static guard for the "never replay, never contact recorded hosts" promise: the source code
 * must not use any PHP facility that can open a network connection or run a program.
 */
final class NoNetworkTest extends TestCase
{
    /** Function calls (matched as whole words followed by "("), plus classes and backticks. */
    private const FORBIDDEN_CALLS = [
        'curl_[a-z_]+', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_context_create', 'socket_create',
        'socket_connect', 'get_headers', 'gethostbyname', 'gethostbynamel', 'dns_get_record', 'ftp_[a-z_]+', 'mail',
        'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'eval', 'header',
    ];

    private const FORBIDDEN_TEXT = ['`', 'SoapClient', 'http://', 'https://'];

    public function testSourceHasNoNetworkOrProcessCalls(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::repoRoot() . '/src', \FilesystemIterator::SKIP_DOTS));
        $checked = 0;
        foreach ([...iterator_to_array($files), new \SplFileInfo(self::repoRoot() . '/bin/fixture-forge')] as $file) {
            $code = $this->codeOnly((string) file_get_contents($file->getPathname()));
            foreach (self::FORBIDDEN_CALLS as $call) {
                // Not preceded by a word character, '->' or '::' (so email() or $x->exec() do not count).
                self::assertDoesNotMatchRegularExpression('/(?<![\w>:$])' . $call . '\s*\(/i', $code, sprintf('%s calls %s()', $file->getFilename(), $call));
            }
            foreach (self::FORBIDDEN_TEXT as $needle) {
                self::assertStringNotContainsStringIgnoringCase($needle, $code, sprintf('%s uses %s', $file->getFilename(), $needle));
            }
            $checked++;
        }
        self::assertGreaterThan(10, $checked);
    }

    public function testFileReadsAreLocalOnly(): void
    {
        // file_get_contents() and fopen() would accept http:// URLs; every call site must read a
        // path that was checked with is_file() first.
        foreach (['src/InputReader.php', 'src/Config.php'] as $relative) {
            $code = (string) file_get_contents(self::repoRoot() . '/' . $relative);
            self::assertStringContainsString('is_file($path)', $code, $relative);
        }
    }

    /** Strips comments and string literals so documentation does not trigger the guard. */
    private function codeOnly(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                    continue;
                }
                $out .= $token[1];
            } else {
                $out .= $token;
            }
        }

        return $out;
    }
}
