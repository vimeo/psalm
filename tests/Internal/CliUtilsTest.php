<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\CliUtils;
use Psalm\Progress\DebugProgress;
use Psalm\Progress\LongProgress;
use Psalm\Progress\VoidProgress;
use Psalm\Tests\EndToEnd\PsalmRunnerTrait;
use Psalm\Tests\TemporaryDirectory;

use function array_keys;
use function chdir;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function getenv;
use function putenv;
use function realpath;
use function rmdir;
use function stream_isatty;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const PATH_SEPARATOR;
use const STDOUT;

final class CliUtilsTest extends TestCase
{
    use PsalmRunnerTrait;

    /**
     * @var list<string>
     */
    private array $argv = [];

    #[Override]
    protected function setUp(): void
    {
        global $argv;
        $this->argv = $argv;
    }

    #[Override]
    protected function tearDown(): void
    {
        global $argv;
        $argv = $this->argv;
    }

    /**
     * @return iterable<string,array{list<string>,list<string>}>
     * @psalm-pure
     */
    public static function provideGetArguments(): iterable
    {
        $psalter = __DIR__ . '/../../psalter';
        yield 'standardCallWithPsalter' => [
            ['--plugin=vendor/vimeo/psalm/examples/plugins/ClassUnqualifier.php', '--dry-run'],
            [$psalter, '--plugin=vendor/vimeo/psalm/examples/plugins/ClassUnqualifier.php', '--dry-run'],
        ];

        yield 'specialCaseWithBinary' => [
            ['--plugin=vendor/vimeo/psalm/examples/plugins/ClassUnqualifier.php', '--dry-run'],
            ['/bin/true', '--plugin=vendor/vimeo/psalm/examples/plugins/ClassUnqualifier.php', '--dry-run'],
        ];

        yield 'specialCaseWhichWouldFail' => [
            ['--plugin=vendor/vimeo/psalm/examples/plugins/ClassUnqualifier.php', '--dry-run'],
            ['/directory-does-not-exist/file-does-not-exist', '--plugin=vendor/vimeo/psalm/examples/plugins/ClassUnqualifier.php', '--dry-run'],
        ];
    }

    /**
     * @param list<string> $expected
     * @param list<string> $_input
     */
    #[DataProvider('provideGetArguments')]
    public function testGetArgumentsWillReturnExpectedValue(array $expected, array $_input): void
    {
        global $argv;
        $argv = $_input;
        $result = CliUtils::getArguments();
        self::assertEquals($expected, $result);
    }

    /** @return iterable<string,list{0: list<string>|null, 1: list<string>, 2?: list<string>}> */
    public static function provideGetPathsToCheck(): iterable
    {
        $psalm = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'psalm';
        $dummyProjectDir = (string)realpath(
            __DIR__
            . DIRECTORY_SEPARATOR . '..'
            . DIRECTORY_SEPARATOR . 'fixtures'
            . DIRECTORY_SEPARATOR . 'DummyProject',
        );
        $currentDir = (string)realpath('.');

        yield 'withoutPaths' => [
            null,
            [$psalm, '--plugin=vendor/vimeo/psalm/examples/plugins/ClassUnqualifier.php', '--dry-run'],
        ];

        yield 'withoutPathsAndArguments' => [
            null,
            [$psalm],
        ];

        yield 'withPaths' => [
            [
                $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bar.php',
                $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bat.php',
            ],
            [
                $psalm,
                $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bar.php',
                $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bat.php',
            ],
        ];

        yield 'withPathsAndArgumentsMixed' => [
            [
                $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bar.php',
                $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bat.php',
            ],
            [
                $psalm,
                '--plugin=vendor/vimeo/psalm/examples/plugins/ClassUnqualifier.php',
                $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bar.php',
                $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bat.php',
            ],
        ];

        yield 'withTheValueOfAnOptionAfterASpace' => [
            null,
            [$psalm, '--output-format', 'compact', '--threads', '4'],
        ];

        yield 'withTheValuesOfRefactorOptionsAfterASpace' => [
            null,
            [$psalm, '--move', 'Ns\A::foo', '--into', 'Ns\B', '--rename', 'Ns\A::bar', '--to', 'Ns\A::baz'],
        ];

        yield 'withTheValuesOfRefactorOptionsAfterAnEqualsSign' => [
            null,
            [$psalm, '--move=Ns\A::foo', '--into=Ns\B'],
        ];

        yield 'withTheValuesOfLanguageServerOptionsAfterASpace' => [
            null,
            ['psalm-language-server', '--tcp', '127.0.0.1:1234', '--use-baseline', 'missing.xml'],
        ];

        yield 'withTheValueOfAnOptionAfterASpaceAndPaths' => [
            [$dummyProjectDir . DIRECTORY_SEPARATOR . 'Bar.php'],
            [$psalm, '--memory-limit', '2G', $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bar.php', '--report', 'x.json'],
        ];

        yield 'withPathAfterAnOptionWithAnOptionalValue' => [
            [$dummyProjectDir . DIRECTORY_SEPARATOR . 'Bar.php'],
            [$psalm, '--show-snippet=false', $dummyProjectDir . DIRECTORY_SEPARATOR . 'Bar.php'],
        ];

        yield 'withFpathToCurrentDir' => [
            [$currentDir],
            [$psalm, '-f', '.'],
            ['.'],
        ];

        yield 'withFpathToProjectDir' => [
            [$dummyProjectDir],
            [$psalm, '-f', $dummyProjectDir],
            [$dummyProjectDir],
        ];
    }

    /**
     * @param list<string>|null $expected
     * @param list<string> $_input
     */
    #[DataProvider('provideGetPathsToCheck')]
    public function testGetPathsToCheckWillReturnExpectedValue(?array $expected, array $_input, array $fpaths = []): void
    {
        global $argv;
        $argv = $_input;
        $result = CliUtils::getPathsToCheck($fpaths);
        self::assertEquals($expected, $result);
    }

    public function testSyncShortOptionsCopiesGivenLongOptionsOntoTheirShortAliases(): void
    {
        $options = ['help' => false, 'config' => 'psalm.xml', 'root' => ['a', 'b'], 'c' => 'ignored.xml'];

        CliUtils::syncShortOptions($options, ['help' => 'h', 'monochrome' => 'm', 'config' => 'c', 'root' => 'r']);

        self::assertSame(
            [
                'help' => false,
                'config' => 'psalm.xml',
                'root' => ['a', 'b'],
                'c' => 'psalm.xml',
                'h' => false,
                'r' => ['a', 'b'],
            ],
            $options,
        );
    }

    public function testUseColorWithoutAnyEnvironmentHintFollowsTheTtyRule(): void
    {
        $this->withEnv([], static function (): void {
            self::assertTrue(CliUtils::useColor([], false));
            self::assertSame(stream_isatty(STDOUT), CliUtils::useColor([], true));
        });
    }

    public function testMonochromeFlagBeatsForceColor(): void
    {
        $this->withEnv(['FORCE_COLOR' => '1'], static function (): void {
            self::assertFalse(CliUtils::useColor(['m' => false], false));
            self::assertFalse(CliUtils::useColor(['m' => false], true));
        });
    }

    public function testForceColorBeatsEveryAutomaticOptOut(): void
    {
        $this->withEnv(
            ['FORCE_COLOR' => '1', 'NO_COLOR' => '1', 'AI_AGENT' => '1', 'TERM' => 'dumb'],
            static function (): void {
                self::assertTrue(CliUtils::useColor([], false));
                self::assertTrue(CliUtils::useColor([], true));
            },
        );
    }

    public function testEmptyForceColorIsIgnored(): void
    {
        $this->withEnv(['FORCE_COLOR' => '', 'NO_COLOR' => '1'], static function (): void {
            self::assertFalse(CliUtils::useColor([], false));
        });
    }

    public function testNoColorDisablesColor(): void
    {
        $this->withEnv(['NO_COLOR' => '1'], static function (): void {
            self::assertFalse(CliUtils::useColor([], false));
        });
        $this->withEnv(['NO_COLOR' => ''], static function (): void {
            self::assertTrue(CliUtils::useColor([], false));
        });
    }

    public function testAiAgentDisablesColor(): void
    {
        $this->withEnv(['AI_AGENT' => '1'], static function (): void {
            self::assertFalse(CliUtils::useColor([], false));
        });
    }

    public function testDumbTerminalDisablesColor(): void
    {
        $this->withEnv(['TERM' => 'dumb'], static function (): void {
            self::assertFalse(CliUtils::useColor([], false));
            self::assertFalse(CliUtils::useColor([], true));
        });
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, array<string, false>, bool}>
     * @psalm-pure
     */
    public static function provideProgressSuppression(): iterable
    {
        yield 'neither agent nor CI' => [[], false, [], false];
        yield 'CI only keeps the breadcrumbs' => [[], true, [], false];
        yield 'agent only' => [['CLAUDECODE' => '1'], false, [], true];
        yield 'agent and CI: the agent wins' => [['CLAUDECODE' => '1'], true, [], true];
        yield 'agent and CI with --long-progress' => [['CLAUDECODE' => '1'], true, ['long-progress' => false], false];
        yield 'agent only with --long-progress' => [['CLAUDECODE' => '1'], false, ['long-progress' => false], false];
        yield 'CI only with --no-progress' => [[], true, ['no-progress' => false], true];
        yield 'agent and CI with both flags: --no-progress wins' => [
            ['CLAUDECODE' => '1'],
            true,
            ['long-progress' => false, 'no-progress' => false],
            true,
        ];
    }

    /**
     * @param array<string, string> $env
     * @param array<string, false> $options
     */
    #[DataProvider('provideProgressSuppression')]
    public function testProgressSuppressionPrefersAnAgentMarkerOverCi(
        array $env,
        bool $in_ci,
        array $options,
        bool $suppressed,
    ): void {
        $this->withEnv($env, function () use ($in_ci, $options, $suppressed): void {
            $this->withCi($in_ci, static function () use ($in_ci, $options, $suppressed): void {
                self::assertSame($in_ci, CliUtils::runningInCI());
                self::assertSame($suppressed, CliUtils::progressIsSuppressed($options));
            });
        });
    }

    /**
     * The alter commands (psalter, psalm-refactor) have no --long-progress
     *
     * @return iterable<string, array{array<string, string>, bool, array<string, false>, bool}>
     * @psalm-pure
     */
    public static function provideAlterProgress(): iterable
    {
        yield 'CI only keeps the breadcrumbs' => [[], true, [], false];
        yield 'agent only' => [['CLAUDECODE' => '1'], false, [], true];
        yield 'agent and CI: the agent wins' => [['CLAUDECODE' => '1'], true, [], true];
        yield 'CI only with --no-progress' => [[], true, ['no-progress' => false], true];
    }

    /**
     * @param array<string, string> $env
     * @param array<string, false> $options
     */
    #[DataProvider('provideAlterProgress')]
    public function testAlterProgressPrefersAnAgentMarkerOverCi(
        array $env,
        bool $in_ci,
        array $options,
        bool $suppressed,
    ): void {
        $this->withEnv($env, function () use ($in_ci, $options, $suppressed): void {
            $this->withCi($in_ci, static function () use ($in_ci, $options, $suppressed): void {
                $progress = CliUtils::getAlterProgress($options, $in_ci);

                if ($suppressed) {
                    self::assertInstanceOf(VoidProgress::class, $progress);
                } else {
                    self::assertInstanceOf(LongProgress::class, $progress);
                }
            });
        });
    }

    public function testDebugKeepsItsProgressUnderAnAgentInCi(): void
    {
        $this->withEnv(['CLAUDECODE' => '1'], function (): void {
            $this->withCi(true, static function (): void {
                self::assertInstanceOf(DebugProgress::class, CliUtils::getAlterProgress(['debug' => false], true));
            });
        });
    }

    public function testWithEnvRestoresTheInheritedEnvironment(): void
    {
        $original = getenv('FORCE_COLOR');
        putenv('FORCE_COLOR=inherited-value');

        try {
            $this->withEnv(['FORCE_COLOR' => '1'], static function (): void {
                self::assertSame('1', getenv('FORCE_COLOR'));
            });

            self::assertSame('inherited-value', getenv('FORCE_COLOR'));
        } finally {
            putenv($original === false ? 'FORCE_COLOR' : 'FORCE_COLOR=' . $original);
        }
    }

    /**
     * @param list<string> $args
     * @param array<string, false|list<false|string>|string> $expected_options
     */
    #[DataProvider('provideOptionsAndPaths')]
    public function testOptionsAndPathsAreSeparatedTheSameWayByTheParserAndThePathExtraction(
        array $args,
        array $expected_options,
    ): void {
        global $argv;
        $argv = ['psalter', ...$args];

        self::assertSame(
            $expected_options,
            CliUtils::getOptions($args, ['c:', 'm', 'h', 'f:', 'r:'], ['issues:', 'no-cache']),
        );
        self::assertSame(
            [(string)realpath(__DIR__ . '/../fixtures/DummyProject/Bar.php')],
            CliUtils::getPathsToCheck(false),
        );
    }

    /** @return iterable<string, array{list<string>, array<string, false|list<false|string>|string>}> */
    public static function provideOptionsAndPaths(): iterable
    {
        $bar = (string)realpath(__DIR__ . '/../fixtures/DummyProject/Bar.php');

        yield 'a group of flags' => [['-mh', $bar], ['m' => false, 'h' => false]];
        yield 'a value attached to an option' => [['-cx', $bar], ['c' => 'x']];
        yield 'a value after an equals sign' => [['-c=x', $bar], ['c' => 'x']];
        yield 'a group that ends with an option that takes a value' => [
            ['-mc', 'x', $bar],
            ['m' => false, 'c' => 'x'],
        ];
        yield 'options after the path' => [
            [$bar, '--issues', 'x', '--no-cache'],
            ['issues' => 'x', 'no-cache' => false],
        ];
    }

    /**
     * @param list<string> $args
     * @param list<string> $expected
     */
    #[DataProvider('provideOperands')]
    public function testOperandsAreTheArgumentsThatAreNeitherOptionsNorTheirValues(array $args, array $expected): void
    {
        self::assertSame($expected, CliUtils::getOperands($args, ['i', 'm', 'r:'], ['init', 'no-cache', 'root:']));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     * @psalm-pure
     */
    public static function provideOperands(): iterable
    {
        yield 'no argument' => [['--init'], []];
        yield 'flags' => [['--init', '--no-cache', '-m', 'src', '3'], ['src', '3']];
        yield 'values after a space' => [['--init', '--root', 'project', '-r', 'project', 'src'], ['src']];
        yield 'values in the same argument' => [['--init', '--root=project', '-rproject', 'src'], ['src']];
        yield 'a group of short options' => [['-im', 'src'], ['src']];
        yield 'options after the operands' => [['src', '3', '--init'], ['src', '3']];
        yield 'after the terminator' => [['--init', 'src', '--', '-m', '3'], ['src', '-m', '3']];
    }

    #[DataProvider('provideCodebaseFlags')]
    public function testTheCommandsThatAlterCodeHaveTheCodebaseFlagsOfTheConfig(string $value, bool $expected): void
    {
        $config = Config::loadFromXML(
            __DIR__ . '/../fixtures/DummyProject',
            '<?xml version="1.0"?>
            <psalm
                allFunctionsGlobal="' . $value . '"
                allConstantsGlobal="' . $value . '"
                disallowLiteralKeysOnUnshapedArrays="' . $value . '"
            >
                <projectFiles>
                    <directory name="." />
                </projectFiles>
            </psalm>',
        );
        $config->cache_directory = null;

        $codebase = CliUtils::createAlterProjectAnalyzer($config, ['no-progress' => false], __DIR__, false)
            ->getCodebase();

        self::assertSame($expected, $codebase->all_functions_global);
        self::assertSame($expected, $codebase->all_constants_global);
        self::assertSame($expected, $codebase->literal_array_key_check);
    }

    /**
     * @return iterable<string, array{string, bool}>
     * @psalm-pure
     */
    public static function provideCodebaseFlags(): iterable
    {
        yield 'on' => ['true', true];
        yield 'off' => ['false', false];
    }

    public function testEverythingAfterTheTerminatorIsAPath(): void
    {
        $dir = TemporaryDirectory::create('CliUtilsTest_');
        $file = $dir . DIRECTORY_SEPARATOR . '--target.php';
        file_put_contents($file, "<?php\n");
        $cwd = (string)getcwd();

        try {
            chdir($dir);

            global $argv;
            $argv = ['psalter', '--issues=MissingReturnType', '--', '--target.php'];

            self::assertSame([(string)realpath($file)], CliUtils::getPathsToCheck(false));
        } finally {
            chdir($cwd);
            unlink($file);
            rmdir($dir);
        }
    }

    #[DataProvider('provideMissingRootDirectories')]
    public function testRootDirectoryNotFoundMessage(string $root, string $shown): void
    {
        self::assertSame(
            'Could not locate root directory ' . $shown,
            CliUtils::getRootDirectoryNotFoundMessage('C:\project', $root),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideMissingRootDirectories(): iterable
    {
        yield 'a path from the root' => ['/does-not-exist', '/does-not-exist'];
        yield 'a relative path' => ['does-not-exist', 'C:\project' . DIRECTORY_SEPARATOR . 'does-not-exist'];
        yield 'a drive path' => ['D:\does-not-exist', 'D:\does-not-exist'];
        yield 'a drive path with a slash' => ['D:/does-not-exist', 'D:/does-not-exist'];

        if (DIRECTORY_SEPARATOR === '\\') {
            yield 'a backslash path from the root of the drive' => ['\does-not-exist', '\does-not-exist'];
        }
    }

    /**
     * @return iterable<string, array{int, ?string}>
     * @psalm-pure
     */
    public static function provideFixedPhpVersions(): iterable
    {
        yield '8.2.0' => [8_02_00, '8.2.27'];
        yield '8.2.26' => [8_02_26, '8.2.27'];
        yield '8.2.27' => [8_02_27, null];
        yield '8.3.0' => [8_03_00, '8.3.16'];
        yield '8.3.15' => [8_03_15, '8.3.16'];
        yield '8.3.16' => [8_03_16, null];
        yield '8.4.2' => [8_04_02, '8.4.3'];
        yield '8.4.3' => [8_04_03, null];
        yield '8.5.0' => [8_05_00, null];
    }

    #[DataProvider('provideFixedPhpVersions')]
    public function testGetFixedPhpVersion(int $php_version_id, ?string $expected): void
    {
        self::assertSame($expected, CliUtils::getFixedPhpVersion($php_version_id));
    }

    #[DataProvider('provideStartedScripts')]
    public function testCommandThatStartsPsalmAgain(string $script, string $expected): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('The paths are those of a POSIX shell');
        }

        $this->withEnv(
            ['PATH' => '/project/vendor/bin' . PATH_SEPARATOR . '/global/bin'],
            fn() => $this->assertSame($expected, CliUtils::getCommand($script, '/project')),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideStartedScripts(): iterable
    {
        yield 'as typed' => ['./vendor/bin/psalm', './vendor/bin/psalm'];
        yield 'as typed outside the project' => ['../tools/vendor/bin/psalm', '../tools/vendor/bin/psalm'];
        // Composer adds vendor/bin to the PATH of its scripts only
        yield 'by a script of Composer' => ['/project/vendor/bin/psalm', 'vendor/bin/psalm'];
        yield 'a global installation in the PATH' => ['/global/bin/psalm', 'psalm'];
        yield 'an installation elsewhere' => ['/other tools/psalm', "'/other tools/psalm'"];
        yield 'a phar given to php' => ['psalm.phar', 'php psalm.phar'];
    }

    #[DataProvider('provideVendorDirs')]
    public function testVendorDir(?string $composer_json, string|false $variable, string $expected): void
    {
        $project = TemporaryDirectory::create('PsalmVendorDir_');
        $saved = getenv('COMPOSER_VENDOR_DIR');
        putenv($variable === false ? 'COMPOSER_VENDOR_DIR' : "COMPOSER_VENDOR_DIR=$variable");

        try {
            if ($composer_json !== null) {
                file_put_contents($project . '/composer.json', $composer_json);
            }

            self::assertSame($expected, CliUtils::getVendorDir($project));
        } finally {
            putenv($saved === false ? 'COMPOSER_VENDOR_DIR' : "COMPOSER_VENDOR_DIR=$saved");
            @unlink($project . '/composer.json');
            rmdir($project);
        }
    }

    #[DataProvider('provideConfigsToSetTheBaselineOf')]
    public function testTheBaselineIsSetInTheConfig(string $contents, string $baseline, string $expected): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'psalm-test-config');
        file_put_contents($path, $contents);

        try {
            CliUtils::updateConfigFile(Config::loadFromXML(__DIR__, $contents), $path, $baseline);

            self::assertSame($expected, file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    /**
     * @return iterable<string, array{non-empty-string, string, string}>
     * @psalm-pure
     */
    public static function provideConfigsToSetTheBaselineOf(): iterable
    {
        yield 'attributes on one line' => [
            '<psalm errorLevel="1"></psalm>',
            'new.xml',
            '<psalm errorLevel="1" errorBaseline="new.xml"></psalm>',
        ];
        yield 'an attribute per line' => [
            "<psalm\n\terrorLevel=\"1\"\n\tname=\"a\"\n></psalm>",
            'new.xml',
            "<psalm\n\terrorLevel=\"1\"\n\tname=\"a\"\n\terrorBaseline=\"new.xml\"\n></psalm>",
        ];
        yield 'an attribute per line, with the end of the tag on the last one' => [
            "<psalm\r\n  errorLevel=\"1\"\r\n  name=\"a\"></psalm>",
            'new.xml',
            "<psalm\r\n  errorLevel=\"1\"\r\n  name=\"a\"\r\n  errorBaseline=\"new.xml\"></psalm>",
        ];
        yield 'no attribute' => ['<psalm></psalm>', 'new.xml', '<psalm errorBaseline="new.xml"></psalm>'];
        yield 'an empty root' => ['<psalm />', 'new.xml', '<psalm errorBaseline="new.xml" />'];
        yield 'another baseline' => [
            '<psalm errorBaseline="old.xml" errorLevel="1"></psalm>',
            'new.xml',
            '<psalm errorBaseline="new.xml" errorLevel="1"></psalm>',
        ];
        yield 'another baseline in single quotes' => [
            "<psalm errorBaseline = 'old.xml'></psalm>",
            "it's.xml",
            "<psalm errorBaseline = 'it&apos;s.xml'></psalm>",
        ];
        yield 'an empty baseline' => [
            '<psalm errorBaseline=""></psalm>',
            'new.xml',
            '<psalm errorBaseline="new.xml"></psalm>',
        ];
        yield 'a comment that names the root and the attribute' => [
            '<!-- <psalm errorBaseline="a.xml"> --><psalm></psalm>',
            'new.xml',
            '<!-- <psalm errorBaseline="a.xml"> --><psalm errorBaseline="new.xml"></psalm>',
        ];
        yield 'a comment that names the baseline to replace' => [
            '<psalm errorBaseline="old.xml"><!-- errorBaseline="old.xml" --></psalm>',
            'new.xml',
            '<psalm errorBaseline="new.xml"><!-- errorBaseline="old.xml" --></psalm>',
        ];
        yield 'the end of a tag in an attribute' => [
            '<psalm name="a>b"></psalm>',
            'new.xml',
            '<psalm name="a>b" errorBaseline="new.xml"></psalm>',
        ];
        yield 'a path to escape' => [
            '<psalm errorBaseline="old.xml"></psalm>',
            'a&b$0.xml',
            '<psalm errorBaseline="a&amp;b$0.xml"></psalm>',
        ];
    }

    /**
     * @return iterable<string, array{?string, string|false, string}>
     * @psalm-pure
     */
    public static function provideVendorDirs(): iterable
    {
        $config = static fn(string $vendor_dir): string => '{"config": {"vendor-dir": "' . $vendor_dir . '"}}';

        yield 'default' => ['{}', false, 'vendor'];
        yield 'no composer.json' => [null, false, 'vendor'];
        yield 'relative vendor-dir' => [$config('lib'), false, 'lib'];
        yield 'absolute vendor-dir' => [$config('/deps/vendor'), false, '/deps/vendor'];
        yield 'vendor-dir on a drive' => [$config('C:/deps/vendor'), false, 'C:/deps/vendor'];
        yield 'relative variable' => [$config('lib'), 'deps', 'deps'];
        yield 'absolute variable' => ['{}', '/deps/vendor', '/deps/vendor'];
        yield 'absolute variable without composer.json' => [null, '/deps/vendor', '/deps/vendor'];
        yield 'empty variable' => [$config('lib'), '', 'lib'];
    }

    /**
     * Runs $test with a clean color/agent environment plus $env, then restores the previous one.
     *
     * @param array<string, string> $env
     * @param callable(): void $test
     */
    private function withEnv(array $env, callable $test): void
    {
        $names = array_keys(self::agentEnvVarsToUnset() + ['TERM' => false] + $env);

        $saved = [];
        foreach ($names as $name) {
            $saved[$name] = getenv($name);
            putenv($name);
        }

        try {
            foreach ($env as $name => $value) {
                putenv($name . '=' . $value);
            }

            $test();
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    /**
     * Runs $test as if on CI or not, whatever the developer shell exports, then restores the previous state.
     *
     * @param callable(): void $test
     */
    private function withCi(bool $ci, callable $test): void
    {
        // the variables CliUtils::runningInCI() looks at
        $names = ['TRAVIS', 'CIRCLECI', 'APPVEYOR', 'JENKINS_URL', 'SCRUTINIZER', 'GITLAB_CI', 'CI', 'GITHUB_WORKFLOW', 'DRONE'];

        $saved = [];
        foreach ($names as $name) {
            $saved[$name] = $_SERVER[$name] ?? null;
            unset($_SERVER[$name]);
        }

        try {
            if ($ci) {
                $_SERVER['CI'] = 'true';
            }

            $test();
        } finally {
            foreach ($saved as $name => $value) {
                if ($value === null) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $value;
                }
            }
        }
    }
}
