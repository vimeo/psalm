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
use function Psalm\Internal\Stubs\getExtensionChanges;
use function chmod;
use function dirname;
use function explode;
use function file_put_contents;
use function getenv;
use function sys_get_temp_dir;
use function uniqid;

use const PHP_BINARY;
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

        self::assertSame(
            [
                'added' => [81 => 'a'],
                'class::' => [80 => 'a', 82 => 'b'],
                'moved' => [80 => 'a', 81 => 'b'],
                'removed' => [80 => 'a', 81 => null, 82 => 'a'],
            ],
            getExtensionChanges([
                80 => ['removed' => 'a', 'moved' => 'a', 'class::x' => 'a', 'class::y' => 'a'],
                81 => ['moved' => 'b', 'added' => 'a', 'class::x' => 'a'],
                82 => ['removed' => 'a', 'moved' => 'b', 'added' => 'a', 'class::x' => 'b'],
            ]),
        );
    }

    public function testGrpcIsBuiltInALayerOfItsOwn(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The build script requires a POSIX shell environment.');
        }

        $path = getenv('PATH');
        self::assertNotFalse($path, 'PATH must be available to run the build script.');

        $commands = sys_get_temp_dir() . '/psalm-build-docker-test-' . uniqid();
        $filesystem = new Filesystem();
        $filesystem->mkdir($commands);

        try {
            file_put_contents($commands . '/docker', <<<'SH'
                #!/bin/sh
                echo '{"config": {"Env": ["PHP_VERSION=7.3.33"]}}'
                SH);
            // no PIE release supports the PHP version, and the newest PECL release of every extension is 9.8.7
            file_put_contents($commands . '/curl', <<<'SH'
                #!/bin/sh
                case "$*" in
                    *repo.packagist.org*) echo '{"packages": {}}' ;;
                    *pecl.php.net*) echo 9.8.7 ;;
                    *) exit 1 ;;
                esac
                SH);
            chmod($commands . '/docker', 0755);
            chmod($commands . '/curl', 0755);

            foreach ([
                '7.1' => ['grpc-1.84.0: pecl@1.84.0', 'grpc-1.84.0'],
                '7.3' => ['grpc: pecl@9.8.7', 'grpc'],
            ] as $version => [$resolved, $extension]) {
                $process = new Process(
                    [PHP_BINARY, dirname(__DIR__, 2) . '/bin/stubs/build_docker.php', '--dockerfile', $version],
                    null,
                    ['PATH' => $commands . ':' . $path],
                    timeout: 30,
                );
                $process->run();
                self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

                $layers = explode('ARG CACHEBUST', $process->getOutput());
                self::assertCount(2, $layers);
                self::assertStringContainsString(
                    "RUN echo \"$resolved\" && \\\n    install-php-extensions $extension\n",
                    $layers[0],
                );
                self::assertStringContainsString('install-php-extensions igbinary memcached soap ', $layers[1]);
                self::assertStringNotContainsString('grpc', $layers[1]);
            }
        } finally {
            $filesystem->remove($commands);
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
