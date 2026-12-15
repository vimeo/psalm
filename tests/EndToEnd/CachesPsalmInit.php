<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;

use function assert;
use function file_get_contents;
use function file_put_contents;
use function str_replace;

/**
 * For the test cases that need a `psalm.xml` and don't test `psalm --init`: the first call runs `psalm --init` in
 * the unchanged fixture project, which analyses it to pick an errorLevel. The next calls restore its output, which
 * depends only on the fixture.
 *
 * @psalm-require-extends PsalmEndToEndTestCase
 */
trait CachesPsalmInit
{
    /** @var array{STDOUT: string, STDERR: string, CODE: int|null}|null */
    private static ?array $initOutput = null;

    private static ?string $initConfig = null;

    /**
     * @return array{STDOUT: string, STDERR: string, CODE: int|null}
     */
    #[Override]
    protected function runPsalmInit(?int $level = null, ?string $php_version = null): array
    {
        if ($level !== null) {
            return parent::runPsalmInit($level, $php_version);
        }

        if (self::$initOutput === null || self::$initConfig === null) {
            self::$initOutput = $this->runPsalm(['--init'], self::$tmpDir, false, false);
            $config = file_get_contents(self::$tmpDir . '/psalm.xml');
            assert($config !== false);
            self::$initConfig = $config;
        }

        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace(
                'errorLevel="1"',
                'errorLevel="1" '
                . 'cacheDirectory="' . self::$tmpDir . '/cache" '
                . ($php_version !== null ? ('phpVersion="' . $php_version . '"') : ''),
                self::$initConfig,
            ),
        );

        return self::$initOutput;
    }
}
