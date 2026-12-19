<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Stubs\CallMapVersionFilter;
use Psalm\Tests\TestConfig;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function Psalm\Internal\Stubs\assertEntryParameters;
use function Psalm\Internal\Stubs\writeCallMapExtensions;
use function chmod;
use function dirname;
use function file_put_contents;
use function getenv;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const PHP_OS_FAMILY;

final class CallMapGenerationTest extends TestCase
{
    public function testPolyfillsDoNotBecomeBuiltins(): void
    {
        require_once dirname(__DIR__, 2) . '/bin/stubs/CallMapVersionFilter.php';

        $filter = new CallMapVersionFilter([
            'array_key_first' => ['standard' => true],
            'random_int' => ['standard' => true, 'random' => true],
        ]);
        $entry = [0 => 'mixed'];
        $map = [
            'array_key_first' => $entry,
            "array_key_first'1" => $entry,
            'random_int' => $entry,
            'swoole_string' => $entry,
            'external_api' => $entry,
        ];
        foreach ([[], ['array_key_first' => 'swoole']] as $owners) {
            foreach (['standard', 'random'] as $random_owner) {
                self::assertSame(
                    ['random_int' => $entry, 'swoole_string' => $entry, 'external_api' => $entry],
                    $filter->filter($map, $owners + ['random_int' => $random_owner, 'external_api' => 'redis']),
                );
            }
        }
        self::assertSame($map, $filter->filter($map, [
            'array_key_first' => 'standard',
            'random_int' => 'random',
        ]));
    }

    public function testParametersRenamedSinceAnOlderPhpMatchByPosition(): void
    {
        require_once dirname(__DIR__, 2) . '/bin/stubs/gen_callmap_utils.php';
        new ProjectAnalyzer(new TestConfig(), new Providers(new FileProvider()));

        // PHP 7 reflects imap_open(..., $options, $n_retries, $params), PHP 8 imap_open(..., $flags, $retries, $options)
        self::assertSame(
            [
                0 => 'false|resource',
                'mailbox' => 'string',
                'user' => 'string',
                'password' => 'string',
                'options=' => 'int',
                'n_retries=' => 'int',
                'params=' => 'array<array-key, mixed>',
            ],
            assertEntryParameters(
                'imap_open',
                [
                    0 => 'mixed',
                    'mailbox' => 'mixed',
                    'user' => 'mixed',
                    'password' => 'mixed',
                    'options=' => 'mixed',
                    'n_retries=' => 'mixed',
                    'params=' => 'mixed',
                ],
                [
                    0 => 'false|resource',
                    'mailbox' => 'string',
                    'user' => 'string',
                    'password' => 'string',
                    'flags=' => 'int',
                    'retries=' => 'int',
                    'options=' => 'array<array-key, mixed>',
                ],
            ),
        );
    }

    public function testVariadicTakenByAnOverloadIsNotAddedBack(): void
    {
        require_once dirname(__DIR__, 2) . '/bin/stubs/gen_callmap_utils.php';
        new ProjectAnalyzer(new TestConfig(), new Providers(new FileProvider()));

        $reflected = [0 => 'mixed', 'stream' => 'mixed', 'format' => 'string', '&...vars=' => 'mixed'];
        $override = [0 => 'false|list<mixed>', 'stream' => 'resource', 'format' => 'string'];

        self::assertSame($override, assertEntryParameters('fscanf', $reflected, $override, true));
        self::assertSame(
            $override + ['&...vars=' => 'mixed'],
            assertEntryParameters('fscanf', $reflected, $override),
        );
    }

    public function testExtensionsListTheVersionsTheyChangeIn(): void
    {
        require_once dirname(__DIR__, 2) . '/bin/stubs/gen_callmap_utils.php';

        $file = sys_get_temp_dir() . '/psalm-callmap-extensions-' . uniqid() . '.php';
        try {
            writeCallMapExtensions($file, [
                80 => ['removed' => 'a', 'moved' => 'a', 'c::x' => 'b', 'c::y' => 'a', 'c::z' => 'a'],
                81 => ['moved' => 'b', 'added' => 'a', 'c::x' => 'b', 'c::y' => 'a', 'c::z' => 'a'],
                82 => ['removed' => 'a', 'moved' => 'b', 'added' => 'a', 'c::x' => 'b'],
            ]);

            self::assertSame(
                [
                    'functions' => [
                        'added' => [81 => 'a'],
                        'moved' => [80 => 'a', 81 => 'b'],
                        'removed' => [80 => 'a', 81 => null, 82 => 'a'],
                    ],
                    'classes' => ['c' => [80 => 'a', 82 => 'b']],
                ],
                require $file,
            );
        } finally {
            @unlink($file);
        }
    }

    public function testFailedImagePreventsMergingCallmaps(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The generation script requires a POSIX shell environment.');
        }

        $path = getenv('PATH');
        self::assertNotFalse($path, 'PATH must be available to run the generation script.');

        $directory = sys_get_temp_dir() . '/psalm-callmap-test-' . uniqid();
        $repository = $directory . '/repository with spaces';
        $commands = $directory . '/commands';
        $filesystem = new Filesystem();
        $filesystem->mkdir([$repository . '/bin/stubs', $commands]);

        try {
            $filesystem->copy(
                dirname(__DIR__, 2) . '/bin/stubs/gen_callmap.sh',
                $repository . '/bin/stubs/gen_callmap.sh',
            );
            file_put_contents($commands . '/php', <<<'SH'
                #!/bin/sh
                case "$1" in
                    */build_docker.php) printf '7.4 8.0 8.4\n' ;;
                    */gen_callmap.php)
                        [ "$PWD" = "$EXPECTED_ROOT" ] || exit 2
                        touch "$MERGE_MARKER"
                        ;;
                    *) exit 1 ;;
                esac
                SH);
            file_put_contents($commands . '/docker', <<<'SH'
                #!/bin/sh
                case "$*" in
                    *internal_stubs_8.0*) exit 1 ;;
                    *) sleep 0.1; exit 0 ;;
                esac
                SH);
            chmod($commands . '/php', 0755);
            chmod($commands . '/docker', 0755);

            $process = new Process(
                ['bash', 'bin/stubs/gen_callmap.sh'],
                $repository,
                [
                    'PATH' => $commands . ':' . $path,
                    'MERGE_MARKER' => $directory . '/merged',
                    'EXPECTED_ROOT' => $repository,
                ],
                timeout: 10,
            );
            $process->run();

            self::assertSame(1, $process->getExitCode(), $process->getErrorOutput());
            self::assertFileDoesNotExist($directory . '/merged');

            file_put_contents($commands . '/docker', "#!/bin/sh\nexit 0\n");
            $process = new Process(
                ['bash', $repository . '/bin/stubs/gen_callmap.sh'],
                $directory,
                [
                    'PATH' => $commands . ':' . $path,
                    'MERGE_MARKER' => $directory . '/merged',
                    'EXPECTED_ROOT' => $repository,
                ],
                timeout: 10,
            );
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertFileExists($directory . '/merged');
        } finally {
            $filesystem->remove($directory);
        }
    }
}
