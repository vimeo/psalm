<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use Composer\Autoload\ClassLoader;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ErrorException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PhpParser;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use Psalm\CodeLocation\Raw;
use Psalm\Config;
use Psalm\Config\IssueHandler;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Exception\ConfigException;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Issue\ArgumentIssue;
use Psalm\Issue\ClassConstantIssue;
use Psalm\Issue\ClassIssue;
use Psalm\Issue\FunctionIssue;
use Psalm\Issue\MethodIssue;
use Psalm\Issue\NullArrayAccess;
use Psalm\Issue\PossiblyNullReference;
use Psalm\Issue\PropertyIssue;
use Psalm\Issue\TooManyArguments;
use Psalm\Issue\UndefinedFunction;
use Psalm\Issue\UnusedBaselineEntry;
use Psalm\Issue\VariableIssue;
use Psalm\Issue\WeakHash;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Tests\Config\Plugin\FileTypeSelfRegisteringPlugin;
use Psalm\Tests\Config\Plugin\TestPluginIssue;
use Psalm\Tests\Config\Plugin\TestPluginIssueDefaultLevel;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TemporaryDirectory;
use Psalm\Tests\TestConfig;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;
use UnexpectedValueException;

use function array_fill;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_pop;
use function array_values;
use function basename;
use function chdir;
use function chmod;
use function class_exists;
use function dirname;
use function error_get_last;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getcwd;
use function getenv;
use function glob;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_dir;
use function is_link;
use function is_readable;
use function is_subclass_of;
use function json_encode;
use function mkdir;
use function preg_match;
use function preg_quote;
use function putenv;
use function realpath;
use function restore_error_handler;
use function restore_exception_handler;
use function rmdir;
use function rsort;
use function set_error_handler;
use function set_exception_handler;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function substr;
use function symlink;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

final class ConfigTest extends DeferredAnalyzerTestCase
{
    protected ProjectAnalyzer $project_analyzer;

    /** @var callable|null */
    private $original_error_handler;

    /** @var callable(Throwable):void|null */
    private $original_exception_handler;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];

        new TestConfig();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->original_error_handler = set_error_handler(null);
        restore_error_handler();
        $this->original_exception_handler = set_exception_handler(null);
        restore_exception_handler();
    }

    private function getProjectAnalyzerWithConfig(Config $config): ProjectAnalyzer
    {
        $p = new ProjectAnalyzer(
            $config,
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );
        $p->initExtraFiles();
        $p->initProjectFiles();

        $p->setPhpVersion('7.4', 'tests');
        $p->initExtraFiles();
        $p->initProjectFiles();

        return $p;
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string}>
     */
    public static function providerUnusedIssueHandlerSuppressionMessage(): iterable
    {
        return [
            'only missing paths' => [
                '<InvalidGlobal><errorLevel type="suppress" allowMissingFiles="true">'
                    . '<directory name="does-not-exist"/></errorLevel></InvalidGlobal>',
                'Suppressed issue type "InvalidGlobal" for paths that do not exist was not thrown.',
            ],
            'no selector' => [
                '<InvalidGlobal><errorLevel type="suppress"/></InvalidGlobal>',
                'Suppressed issue type "InvalidGlobal" for an errorLevel without paths or references was not thrown.',
            ],
            'referenced class' => [
                '<UndefinedClass><errorLevel type="suppress"><referencedClass name="Foo\\Bar"/></errorLevel>'
                    . '</UndefinedClass>',
                'Suppressed issue type "UndefinedClass" for foo\\bar was not thrown.',
            ],
            'referenced class wildcard' => [
                '<UndefinedClass><errorLevel type="suppress"><referencedClass name="App\\*"/></errorLevel>'
                    . '</UndefinedClass>',
                'Suppressed issue type "UndefinedClass" for app\\* was not thrown.',
            ],
            'referenced method regex' => [
                '<UndefinedMethod><errorLevel type="suppress"><referencedMethod name="/^Foo::\S+$/"/></errorLevel>'
                    . '</UndefinedMethod>',
                'Suppressed issue type "UndefinedMethod" for /^Foo::\S+$/ was not thrown.',
            ],
            'referenced class without a name' => [
                '<UndefinedClass><errorLevel type="suppress"><referencedClass name=""/></errorLevel>'
                    . '</UndefinedClass>',
                'Suppressed issue type "UndefinedClass" for an errorLevel without paths or references was not thrown.',
            ],
            'referenced property without a name' => [
                '<UndefinedPropertyFetch><errorLevel type="suppress"><referencedProperty name=""/></errorLevel>'
                    . '</UndefinedPropertyFetch>',
                'Suppressed issue type "UndefinedPropertyFetch" for an errorLevel without paths or references was'
                    . ' not thrown.',
            ],
            'referenced variable without a name' => [
                '<UndefinedGlobalVariable><errorLevel type="suppress"><referencedVariable name=""/></errorLevel>'
                    . '</UndefinedGlobalVariable>',
                'Suppressed issue type "UndefinedGlobalVariable" for an errorLevel without paths or references was'
                    . ' not thrown.',
            ],
            'referenced class beside one without a name' => [
                '<UndefinedClass><errorLevel type="suppress"><referencedClass name=""/>'
                    . '<referencedClass name="Foo\\Bar"/></errorLevel></UndefinedClass>',
                'Suppressed issue type "UndefinedClass" for foo\\bar was not thrown.',
            ],
            'existing directory' => [
                '<InvalidGlobal><errorLevel type="suppress"><directory name="src"/></errorLevel></InvalidGlobal>',
                'Suppressed issue type "InvalidGlobal" for ' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR
                    . ' was not thrown.',
            ],
        ];
    }

    #[DataProvider('providerUnusedIssueHandlerSuppressionMessage')]
    public function testUnusedIssueHandlerSuppressionNamesWhatTheFilterSelects(
        string $issue_handlers,
        string $expected_message,
    ): void {
        $config = Config::loadFromXML(
            (string) getcwd(),
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <issueHandlers>' . $issue_handlers . '</issueHandlers>
            </psalm>',
        );

        $messages = array_map(
            static fn(IssueData $issue): string => $issue->message,
            IssueBuffer::getUnusedIssueHandlerSuppressions($config),
        );

        $this->assertSame([$expected_message], $messages);
    }

    /**
     * @param array<string, ?string> $env null unsets the variable; "{root}" is a scratch directory
     *     containing a writable "home", a writable "home_with_cache/.cache" and "home_with_file/.cache" (a file)
     */
    #[DataProvider('providerDefaultCacheDirectory')]
    public function testDefaultCacheDirectory(array $env, string $expected): void
    {
        $root = sys_get_temp_dir() . '/psalm_cache_dir_test_' . uniqid();
        mkdir($root . '/home', 0777, true);
        mkdir($root . '/home_with_cache/.cache', 0777, true);
        mkdir($root . '/home_with_file', 0777, true);
        file_put_contents($root . '/home_with_file/.cache', '');

        $env += [
            'XDG_CACHE_HOME' => null,
            'HOME' => null,
            'HOMEDRIVE' => null,
            'HOMEPATH' => null,
        ];

        $original_env = [];
        foreach ($env as $name => $_) {
            $original_env[$name] = getenv($name);
        }

        try {
            foreach ($env as $name => $value) {
                putenv($value === null ? $name : $name . '=' . str_replace('{root}', $root, $value));
            }

            $config = Config::loadFromXML(
                (string) getcwd(),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            );

            $this->assertSame(
                str_replace(['{root}', '{tmp}'], [$root, sys_get_temp_dir()], $expected),
                $config->getGlobalCacheDirectory(),
            );
        } finally {
            foreach ($original_env as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }

            rmdir($root . '/home_with_cache/.cache');
            rmdir($root . '/home_with_cache');
            unlink($root . '/home_with_file/.cache');
            rmdir($root . '/home_with_file');
            rmdir($root . '/home');
            rmdir($root);
        }
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{env: array<string, ?string>, expected: string}>
     */
    public static function providerDefaultCacheDirectory(): iterable
    {
        yield 'XDG_CACHE_HOME wins' => [
            'env' => ['XDG_CACHE_HOME' => '/custom/xdg', 'HOME' => '{root}/home'],
            'expected' => '/custom/xdg/psalm',
        ];

        yield 'HOME without a .cache directory' => [
            'env' => ['HOME' => '{root}/home'],
            'expected' => '{root}/home/.cache/psalm',
        ];

        yield 'HOME with a writable .cache directory' => [
            'env' => ['HOME' => '{root}/home_with_cache'],
            'expected' => '{root}/home_with_cache/.cache/psalm',
        ];

        yield 'empty XDG_CACHE_HOME falls through to HOME' => [
            'env' => ['XDG_CACHE_HOME' => '', 'HOME' => '{root}/home'],
            'expected' => '{root}/home/.cache/psalm',
        ];

        yield 'HOMEDRIVE and HOMEPATH when HOME is unset' => [
            'env' => ['HOMEDRIVE' => '{root}', 'HOMEPATH' => '/home'],
            'expected' => '{root}/home/.cache/psalm',
        ];

        yield 'HOME unset' => [
            'env' => [],
            'expected' => '{tmp}/psalm',
        ];

        yield 'HOME empty' => [
            'env' => ['HOME' => ''],
            'expected' => '{tmp}/psalm',
        ];

        yield 'HOME is the filesystem root' => [
            'env' => ['HOME' => '/'],
            'expected' => '{tmp}/psalm',
        ];

        yield 'HOME/.cache is a regular file' => [
            'env' => ['HOME' => '{root}/home_with_file'],
            'expected' => '{tmp}/psalm',
        ];

        yield 'HOME does not exist' => [
            'env' => ['HOME' => '{root}/missing'],
            'expected' => '{tmp}/psalm',
        ];

        yield 'HOMEDRIVE without HOMEPATH' => [
            'env' => ['HOMEDRIVE' => '{root}'],
            'expected' => '{tmp}/psalm',
        ];
    }

    public function testBarebonesConfig(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                (string)getcwd(),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Type.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('examples/TemplateScanner.php')));
    }

    public function testLoadFromXMLFileThrowsOnADirectory(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Cannot read the config file ' . __DIR__);
        ErrorHandler::install();

        Config::loadFromXMLFile(__DIR__, __DIR__);
    }

    public function testLoadFromXMLFileKeepsTheParseError(): void
    {
        $file_path = (string) tempnam(sys_get_temp_dir(), 'psalm-config-');
        file_put_contents($file_path, '<psalm><unknownElement /></psalm>');
        ErrorHandler::install();

        try {
            Config::loadFromXMLFile($file_path, __DIR__);
            $this->fail('Expected a ConfigException');
        } catch (ConfigException $e) {
            $this->assertInstanceOf(ConfigException::class, $e->getPrevious());
        } finally {
            unlink($file_path);
        }
    }

    public function testAMissingPluginFileThrowsAConfigException(): void
    {
        $file_path = (string) tempnam(sys_get_temp_dir(), 'psalm-config-');
        file_put_contents(
            $file_path,
            '<psalm><plugins><plugin filename="missing-plugin.php"/></plugins></psalm>',
        );
        ErrorHandler::install();

        try {
            Config::loadFromXMLFile($file_path, __DIR__);
            $this->fail('Expected a ConfigException');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('Cannot find plugin file', $e->getMessage());
        } finally {
            unlink($file_path);
        }
    }

    public function testIgnoreProjectDirectory(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <ignoreFiles>
                            <directory name="src/Psalm/Internal/Analyzer" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Type.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('examples/TemplateScanner.php')));
    }

    public function testIgnoreMissingProjectDirectory(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <ignoreFiles allowMissingFiles="true">
                            <directory name="does/not/exist" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Type.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath(__DIR__ . '/../../') . '/does/not/exist/FileAnalyzer.php'));
        $this->assertFalse($config->isInProjectDirs((string) realpath('examples/TemplateScanner.php')));
    }

    #[RequiresOperatingSystem('^(?!WIN)')]
    public function testIgnoreSymlinkedProjectDirectory(): void
    {
        @unlink(dirname(__DIR__, 1) . '/fixtures/symlinktest/ignored/b');

        $no_symlinking_error = [
            'symlink(): Cannot create symlink, error code(1314)',
            'symlink(): Permission denied',
        ];
        $last_error = error_get_last();
        $check_symlink_error =
            !is_array($last_error) ||
            !in_array($last_error['message'], $no_symlinking_error, true);

        @symlink(dirname(__DIR__, 1) . '/fixtures/symlinktest/a', dirname(__DIR__, 1) . '/fixtures/symlinktest/ignored/b');

        if ($check_symlink_error) {
            $last_error = error_get_last();

            if (is_array($last_error) && in_array($last_error['message'], $no_symlinking_error, true)) {
                $this->markTestSkipped($last_error['message']);
            }
        }

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="tests" />
                        <ignoreFiles>
                            <directory name="tests/fixtures/symlinktest/ignored" resolveSymlinks="true" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('tests/AnnotationTest.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('tests/fixtures/symlinktest/a/ignoreme.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('examples/TemplateScanner.php')));

        $regex = '/^unlink\([^\)]*\): (?:Permission denied|No such file or directory)$/';
        $last_error = error_get_last();

        $check_unlink_error =
            !is_array($last_error) ||
            !preg_match($regex, $last_error['message']);

        @unlink(__DIR__ . '/fixtures/symlinktest/ignored/b');

        if ($check_unlink_error) {
            $last_error = error_get_last();

            if (is_array($last_error) && !preg_match($regex, $last_error['message'])) {
                throw new ErrorException(
                    $last_error['message'],
                    0,
                    $last_error['type'],
                    $last_error['file'],
                    $last_error['line'],
                );
            }
        }
    }

    public function testASearchOfTheProjectDirectoriesSkipsTheCacheDirectory(): void
    {
        $root = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'psalm_cache_in_project_' . uniqid();
        $paths = self::createDirectoriesWithAFile($root, ['src', 'cache', 'lib']);

        try {
            $config = Config::loadFromXML(
                $root,
                '<?xml version="1.0"?>
                <psalm cacheDirectory="cache">
                    <projectFiles>
                        <directory name="." />
                    </projectFiles>
                    <extraFiles>
                        <directory name="." />
                    </extraFiles>
                </psalm>',
            );
            $file_provider = new FileProvider();

            $project_files = $file_provider->getFilesInDir($root, ['php'], $config->isInProjectDirs(...));
            $extra_files = $file_provider->getFilesInDir($root, ['php'], $config->isInExtraDirs(...));
            sort($project_files);
            sort($extra_files);

            $this->assertSame([$paths['lib'], $paths['src']], $project_files);
            $this->assertSame([$paths['lib'], $paths['src']], $extra_files);
        } finally {
            self::removeDirectoriesWithAFile($root, $paths);
        }
    }

    public function testASearchOfTheProjectDirectoriesInTheCacheDirectoryFindsTheirFiles(): void
    {
        $root = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'psalm_project_in_cache_' . uniqid();
        $paths = self::createDirectoriesWithAFile($root, ['src', 'lib']);

        try {
            $config = Config::loadFromXML(
                $root,
                '<?xml version="1.0"?>
                <psalm cacheDirectory=".">
                    <projectFiles>
                        <directory name="." />
                    </projectFiles>
                </psalm>',
            );

            $project_files = (new FileProvider())->getFilesInDir($root, ['php'], $config->isInProjectDirs(...));
            sort($project_files);

            $this->assertSame([$paths['lib'], $paths['src']], $project_files);
        } finally {
            self::removeDirectoriesWithAFile($root, $paths);
        }
    }

    /**
     * @param list<string> $directories
     * @return array<string, string> the path of the file in each directory
     */
    private static function createDirectoriesWithAFile(string $root, array $directories): array
    {
        $paths = [];

        foreach ($directories as $directory) {
            mkdir($root . DIRECTORY_SEPARATOR . $directory, 0777, true);
            $paths[$directory] = $root . DIRECTORY_SEPARATOR . $directory . DIRECTORY_SEPARATOR . 'a.php';
            file_put_contents($paths[$directory], '<?php');
        }

        return $paths;
    }

    /**
     * @param array<string, string> $paths
     */
    private static function removeDirectoriesWithAFile(string $root, array $paths): void
    {
        foreach ($paths as $directory => $path) {
            unlink($path);
            rmdir($root . DIRECTORY_SEPARATOR . $directory);
        }

        rmdir($root);
    }

    #[RequiresOperatingSystem('^(?!WIN)')]
    public function testRecursiveWildcardDoesNotFollowASymlinkCycle(): void
    {
        $root = sys_get_temp_dir() . '/psalm_symlink_cycle_' . uniqid();
        mkdir($root . '/app', 0777, true);
        mkdir($root . '/vendor/some/package/tests-app/example/vendor/some', 0777, true);
        mkdir($root . '/vendor/some/package/src');
        file_put_contents($root . '/app/a.php', '<?php');
        file_put_contents($root . '/vendor/some/package/b.php', '<?php');
        file_put_contents($root . '/vendor/some/package/src/c.php', '<?php');

        // vendor/some/package/tests-app/example/vendor/some/package is vendor/some/package again
        if (!@symlink('../../../../', $root . '/vendor/some/package/tests-app/example/vendor/some/package')) {
            $this->markTestSkipped('symlinks cannot be created');
        }

        try {
            $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
                Config::loadFromXML(
                    $root,
                    '<?xml version="1.0"?>
                    <psalm>
                        <projectFiles>
                            <directory name="app" />
                            <directory name="vendor" />
                            <ignoreFiles>
                                <directory name="vendor/**/src" />
                            </ignoreFiles>
                        </projectFiles>
                    </psalm>',
                ),
            );

            $config = $this->project_analyzer->getConfig();

            $this->assertTrue($config->isInProjectDirs($root . '/app/a.php'));
            $this->assertTrue($config->isInProjectDirs($root . '/vendor/some/package/b.php'));
            $this->assertFalse($config->isInProjectDirs($root . '/vendor/some/package/src/c.php'));
        } finally {
            unlink($root . '/vendor/some/package/tests-app/example/vendor/some/package');
            unlink($root . '/vendor/some/package/src/c.php');
            unlink($root . '/vendor/some/package/b.php');
            unlink($root . '/app/a.php');
            rmdir($root . '/vendor/some/package/src');
            rmdir($root . '/vendor/some/package/tests-app/example/vendor/some');
            rmdir($root . '/vendor/some/package/tests-app/example/vendor');
            rmdir($root . '/vendor/some/package/tests-app/example');
            rmdir($root . '/vendor/some/package/tests-app');
            rmdir($root . '/vendor/some/package');
            rmdir($root . '/vendor/some');
            rmdir($root . '/vendor');
            rmdir($root . '/app');
            rmdir($root);
        }
    }

    #[RequiresOperatingSystem('^(?!WIN)')]
    #[DataProvider('providerSymlinkedDirectoryKeepsDirectoryOptions')]
    public function testSymlinkedDirectoryKeepsDirectoryOptions(
        string $directory_name,
        string $link_path,
        string $link_target,
        string $resolve_symlinks = 'true',
    ): void {
        $root = (string) realpath(sys_get_temp_dir()) . '/psalm_symlink_options_' . uniqid();
        mkdir($root . '/src', 0777, true);
        mkdir($root . '/pkgs/a', 0777, true);
        mkdir($root . '/outside');
        file_put_contents($root . '/outside/a.php', '<?php');
        mkdir($root . '/src-shared');
        file_put_contents($root . '/src-shared/a.php', '<?php');

        try {
            if (!@symlink(str_replace('{root}', $root, $link_target), $root . '/' . $link_path)) {
                $this->markTestSkipped('symlinks cannot be created');
            }

            $config = Config::loadFromXML(
                $root,
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="' . $directory_name . '" resolveSymlinks="' . $resolve_symlinks . '"
                            useStrictTypes="true" ignoreTypeStats="true" />
                    </projectFiles>
                </psalm>',
            );

            $file_path = $root . '/' . basename($link_target) . '/a.php';

            $this->assertTrue($config->isInProjectDirs($file_path));
            $this->assertTrue($config->useStrictTypesForFile($file_path));
            $this->assertFalse($config->reportTypeStatsForFile($file_path));
        } finally {
            if (is_link($root . '/' . $link_path)) {
                unlink($root . '/' . $link_path);
            }

            unlink($root . '/outside/a.php');
            rmdir($root . '/outside');
            unlink($root . '/src-shared/a.php');
            rmdir($root . '/src-shared');
            rmdir($root . '/pkgs/a');
            rmdir($root . '/pkgs');
            rmdir($root . '/src');
            rmdir($root);
        }
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: string}>
     */
    public static function providerSymlinkedDirectoryKeepsDirectoryOptions(): iterable
    {
        yield 'absolute link target' => ['src', 'src/lib', '{root}/outside'];
        yield 'resolveSymlinks="1"' => ['src', 'src/lib', '{root}/outside', '1'];
        yield 'relative link target' => ['src', 'src/lib', '../outside'];
        yield 'link in a wildcard directory' => ['pkgs/*', 'pkgs/a/lib', '{root}/outside'];
        yield 'link target sharing the directory prefix' => ['src', 'src/lib', '{root}/src-shared'];
    }

    #[RequiresOperatingSystem('^(?!WIN)')]
    #[DataProvider('providerResolveSymlinksSkipsUnreadableDirectories')]
    public function testResolveSymlinksSkipsUnreadableDirectories(string $directory_name): void
    {
        $root = (string) realpath(sys_get_temp_dir()) . '/psalm_unreadable_' . uniqid();
        mkdir($root . '/pkgs/a/private', 0777, true);
        file_put_contents($root . '/pkgs/a/a.php', '<?php');
        chmod($root . '/pkgs/a/private', 0);

        try {
            if (is_readable($root . '/pkgs/a/private')) {
                $this->markTestSkipped('directory permissions are not enforced');
            }

            $config = Config::loadFromXML(
                $root,
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="' . $directory_name . '" resolveSymlinks="true" />
                        <ignoreFiles>
                            <directory name="pkgs/a/private" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            );

            $this->assertTrue($config->isInProjectDirs($root . '/pkgs/a/a.php'));
        } finally {
            chmod($root . '/pkgs/a/private', 0777);
            rmdir($root . '/pkgs/a/private');
            unlink($root . '/pkgs/a/a.php');
            rmdir($root . '/pkgs/a');
            rmdir($root . '/pkgs');
            rmdir($root);
        }
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string}>
     */
    public static function providerResolveSymlinksSkipsUnreadableDirectories(): iterable
    {
        yield 'directory' => ['pkgs'];
        yield 'wildcard directory' => ['pkgs/*'];
    }

    public function testDirectoryOptionsDoNotApplyToSiblingDirectories(): void
    {
        $root = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'psalm_sibling_options_' . uniqid();
        mkdir($root . '/src', 0777, true);
        mkdir($root . '/src2');
        file_put_contents($root . '/src/a.php', '<?php');
        file_put_contents($root . '/src2/b.php', '<?php');

        try {
            $config = Config::loadFromXML(
                $root,
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" useStrictTypes="true" ignoreTypeStats="true" />
                        <directory name="src2" />
                    </projectFiles>
                </psalm>',
            );

            $src_file = $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'a.php';
            $src2_file = $root . DIRECTORY_SEPARATOR . 'src2' . DIRECTORY_SEPARATOR . 'b.php';

            $this->assertTrue($config->useStrictTypesForFile($src_file));
            $this->assertFalse($config->reportTypeStatsForFile($src_file));
            $this->assertFalse($config->useStrictTypesForFile($src2_file));
            $this->assertTrue($config->reportTypeStatsForFile($src2_file));
        } finally {
            unlink($root . '/src/a.php');
            unlink($root . '/src2/b.php');
            rmdir($root . '/src');
            rmdir($root . '/src2');
            rmdir($root);
        }
    }

    public function testIgnoreWildcardProjectDirectory(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <ignoreFiles>
                            <directory name="src/*/Internal/Analyzer" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Type.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/Statements/ReturnAnalyzer.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('examples/TemplateScanner.php')));
    }

    public function testIgnoreRecursiveWildcardProjectDirectory(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <ignoreFiles>
                            <directory name="src/**/BinaryOp*" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/Statements/Expression/BinaryOpAnalyzer.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/Statements/Expression/BinaryOp/OrAnalyzer.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Node/Expr/BinaryOp/VirtualPlus.php')));
    }

    public function testIgnoreRecursiveDoubleWildcardProjectFiles(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <ignoreFiles>
                            <file name="src/**/*Analyzer.php" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Type.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/Statements/ReturnAnalyzer.php')));
    }

    public function testIgnoreWildcardFiles(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <ignoreFiles>
                            <file name="src/Psalm/Internal/Analyzer/*Analyzer.php" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Type.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php')));
        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/Statements/ReturnAnalyzer.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('examples/TemplateScanner.php')));
    }

    public function testIgnoreWildcardFilesInWildcardFolder(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="examples" />
                        <ignoreFiles>
                            <file name="src/Psalm/**/**/*Analyzer.php" />
                            <file name="src/Psalm/**/**/**/*Analyzer.php" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Type.php')));
        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Internal/PhpVisitor/ReflectorVisitor.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/Statements/ReturnAnalyzer.php')));
        $this->assertTrue($config->isInProjectDirs((string) realpath('examples/plugins/StringChecker.php')));
    }

    public function testIgnoreWildcardFilesInAllPossibleWildcardFolders(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="examples" />
                        <ignoreFiles>
                            <file name="**/**/**/**/*Analyzer.php" />
                            <file name="**/**/**/**/**/*Analyzer.php" />
                        </ignoreFiles>
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Type.php')));
        $this->assertTrue($config->isInProjectDirs((string) realpath('src/Psalm/Internal/PhpVisitor/ReflectorVisitor.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php')));
        $this->assertFalse($config->isInProjectDirs((string) realpath('src/Psalm/Internal/Analyzer/Statements/ReturnAnalyzer.php')));
    }

    public function testIssueHandler(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>

                    <issueHandlers>
                        <MissingReturnType errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertFalse($config->reportIssueInFile('MissingReturnType', (string) realpath(__FILE__)));
        $this->assertFalse($config->reportIssueInFile('MissingReturnType', (string) realpath('src/Psalm/Type.php')));
    }

    public function testReportMixedIssues(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                </psalm>',
            ),
        );
        $config = $this->project_analyzer->getConfig();

        $this->assertNull($config->show_mixed_issues);
        $this->assertTrue($config->reportIssueInFile('MixedArgument', (string) realpath(__FILE__)));

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm reportMixedIssues="false">
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                </psalm>',
            ),
        );
        $config = $this->project_analyzer->getConfig();

        $this->assertFalse($config->show_mixed_issues);
        $this->assertFalse($config->reportIssueInFile('MixedArgument', (string) realpath(__FILE__)));
        $this->assertFalse($config->reportIssueInFile('MixedClone', (string) realpath(__FILE__)));

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm errorLevel="5">
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                </psalm>',
            ),
        );
        $config = $this->project_analyzer->getConfig();

        $this->assertNull($config->show_mixed_issues);
        $this->assertFalse($config->reportIssueInFile('MixedArgument', (string) realpath(__FILE__)));

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm errorLevel="5" reportMixedIssues="true">
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                </psalm>',
            ),
        );
        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->show_mixed_issues);
        $this->assertTrue($config->reportIssueInFile('MixedArgument', (string) realpath(__FILE__)));
    }

    public function testInternalNamedArgumentCallsAreDisallowedByTheDocumentedAttribute(): void
    {
        // the second is a misspelling Psalm used to read instead of the first
        foreach (['allowInternalNamedArgumentCalls', 'allowInternalNamedArgumentsCalls'] as $attribute) {
            foreach (['false' => false, 'true' => true] as $value => $expected) {
                $config = Config::loadFromXML(
                    dirname(__DIR__, 2),
                    '<?xml version="1.0"?>
                    <psalm ' . $attribute . '="' . $value . '">
                        <projectFiles>
                            <directory name="src" />
                        </projectFiles>
                    </psalm>',
                );

                $this->assertSame($expected, $config->allow_internal_named_arg_calls, $attribute . '=' . $value);
            }
        }
    }

    public function testGlobalUndefinedFunctionSuppression(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>

                    <issueHandlers>
                        <UndefinedFunction>
                            <errorLevel type="suppress">
                                <referencedFunction name="zzz"/>
                            </errorLevel>
                        </UndefinedFunction>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();
        $this->assertSame(
            Config::REPORT_SUPPRESS,
            $config->getReportingLevelForFunction('UndefinedFunction', 'Some\Namespace\zzz'),
        );
    }

    public function testMultipleIssueHandlers(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>

                    <issueHandlers>
                        <MissingReturnType errorLevel="suppress" />
                    </issueHandlers>
                    <issueHandlers>
                        <UndefinedClass errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertFalse($config->reportIssueInFile('MissingReturnType', (string) realpath(__FILE__)));
        $this->assertFalse($config->reportIssueInFile('UndefinedClass', (string) realpath(__FILE__)));
    }

    public function testIssueNamedTwiceInTheIssueHandlersKeepsBothElements(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>

                    <issueHandlers>
                        <MissingReturnType>
                            <errorLevel type="suppress">
                                <directory name="tests" />
                            </errorLevel>
                        </MissingReturnType>
                        <UndefinedClass errorLevel="suppress" />
                        <MissingReturnType>
                            <errorLevel type="info">
                                <directory name="src/Psalm/Internal/Analyzer" />
                            </errorLevel>
                        </MissingReturnType>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertSame(
            Config::REPORT_SUPPRESS,
            $config->getReportingLevelForFile('MissingReturnType', (string) realpath(__FILE__)),
        );
        $this->assertSame(
            Config::REPORT_INFO,
            $config->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Internal/Analyzer/ProjectAnalyzer.php'),
            ),
        );
        $this->assertSame(
            Config::REPORT_ERROR,
            $config->getReportingLevelForFile('MissingReturnType', (string) realpath('src/Psalm/Type.php')),
        );
        $this->assertFalse($config->reportIssueInFile('UndefinedClass', (string) realpath(__FILE__)));
    }

    public function testErrorLevelOfALaterElementOfTheSameIssueWins(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <issueHandlers>
                        <MissingReturnType errorLevel="info" />
                        <MissingReturnType errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );

        $this->assertSame(
            Config::REPORT_SUPPRESS,
            $this->project_analyzer->getConfig()->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Type.php'),
            ),
        );
    }

    public function testIssueHandlerWithCustomErrorLevels(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>

                    <issueHandlers>
                        <MissingReturnType errorLevel="info">
                            <errorLevel type="suppress">
                                <directory name="tests" />
                            </errorLevel>
                            <errorLevel type="error">
                                <directory name="src/Psalm/Internal/Analyzer" />
                            </errorLevel>
                        </MissingReturnType>
                        <UndefinedClass>
                            <errorLevel type="suppress">
                                <referencedClass name="Psalm\Badger" />
                                <referencedClass name="Psalm\*Actor" />
                                <referencedClass name="*MagicFactory" />
                            </errorLevel>
                        </UndefinedClass>
                        <UndefinedMethod>
                            <errorLevel type="suppress">
                                <referencedMethod name="Psalm\Bodger::find1" />
                                <referencedMethod name="*::find2" />
                            </errorLevel>
                        </UndefinedMethod>
                        <UndefinedFunction>
                            <errorLevel type="suppress">
                                <referencedFunction name="fooBar" />
                            </errorLevel>
                            <errorLevel type="info">
                                <directory name="examples" />
                            </errorLevel>
                        </UndefinedFunction>
                        <PossiblyInvalidArgument>
                            <errorLevel type="suppress">
                                <directory name="tests" />
                            </errorLevel>
                            <errorLevel type="info">
                                <directory name="examples" />
                            </errorLevel>
                        </PossiblyInvalidArgument>
                        <UndefinedPropertyFetch>
                            <errorLevel type="suppress">
                                <referencedProperty name="Psalm\Bodger::$find3" />
                            </errorLevel>
                        </UndefinedPropertyFetch>
                        <UndefinedGlobalVariable>
                            <errorLevel type="suppress">
                                <referencedVariable name="a" />
                            </errorLevel>
                        </UndefinedGlobalVariable>
                        <InvalidConstantAssignmentValue>
                            <errorLevel type="suppress">
                                <referencedConstant name="Psalm\Bodger::FOO" />
                            </errorLevel>
                        </InvalidConstantAssignmentValue>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertSame(
            'info',
            $config->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Type.php'),
            ),
        );

        $this->assertSame(
            'error',
            $config->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php'),
            ),
        );

        $this->assertSame(
            'error',
            $config->getReportingLevelForFile(
                'PossiblyInvalidArgument',
                (string) realpath('src/psalm.php'),
            ),
        );

        $this->assertSame(
            'info',
            $config->getReportingLevelForFile(
                'PossiblyInvalidArgument',
                (string) realpath('examples/TemplateChecker.php'),
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\Badger',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\BadActor',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\GoodActor',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\MagicFactory',
            ),
        );

        $this->assertNull(
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\Bodger',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedMethod',
                'Psalm\Bodger::find1',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedMethod',
                'Psalm\Bodger::find2',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedMethod',
                'Psalm\Badger::find2',
            ),
        );

        $this->assertNull(
            $config->getReportingLevelForProperty(
                'UndefinedMethod',
                'Psalm\Bodger::$find3',
            ),
        );

        $this->assertNull(
            $config->getReportingLevelForProperty(
                'UndefinedMethod',
                'Psalm\Bodger::$find4',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedFunction',
                'fooBar',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedFunction',
                'foobar',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForVariable(
                'UndefinedGlobalVariable',
                'a',
            ),
        );

        $this->assertNull(
            $config->getReportingLevelForVariable(
                'UndefinedGlobalVariable',
                'b',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForClassConstant(
                'InvalidConstantAssignmentValue',
                'Psalm\Bodger::FOO',
            ),
        );
    }

    public function testIssueHandlerSetDynamically(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();
        $config->setAdvancedErrorLevel('MissingReturnType', [
            [
                'type' => 'suppress',
                'directory' => [['name' => 'tests']],
            ],
            [
                'type' => 'error',
                'directory' => [['name' => 'src/Psalm/Internal/Analyzer']],
            ],
        ], 'info');
        $config->setAdvancedErrorLevel('UndefinedClass', [
            [
                'type' => 'suppress',
                'referencedClass' => [
                    ['name' => 'Psalm\Badger'],
                    ['name' => 'Psalm\*Actor'],
                    ['name' => '*MagicFactory'],
                ],
            ],
        ]);
        $config->setAdvancedErrorLevel('UndefinedMethod', [
            [
                'type' => 'suppress',
                'referencedMethod' => [
                    ['name' => 'Psalm\Bodger::find1'],
                    ['name' => '*::find2'],
                ],
            ],
        ]);
        $config->setAdvancedErrorLevel('UndefinedFunction', [
            [
                'type' => 'suppress',
                'referencedFunction' => [
                    ['name' => 'fooBar'],
                ],
            ],
        ]);
        $config->setAdvancedErrorLevel('PossiblyInvalidArgument', [
            [
                'type' => 'suppress',
                'directory' => [
                    ['name' => 'tests'],
                ],
            ],
            [
                'type' => 'info',
                'directory' => [
                    ['name' => 'examples'],
                ],
            ],
        ]);
        $config->setAdvancedErrorLevel('UndefinedPropertyFetch', [
            [
                'type' => 'suppress',
                'referencedProperty' => [
                    ['name' => 'Psalm\Bodger::$find3'],
                ],
            ],
        ]);
        $config->setAdvancedErrorLevel('UndefinedGlobalVariable', [
            [
                'type' => 'suppress',
                'referencedVariable' => [
                    ['name' => 'a'],
                ],
            ],
        ]);

        $this->assertSame(
            'info',
            $config->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Type.php'),
            ),
        );

        $this->assertSame(
            'error',
            $config->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php'),
            ),
        );

        $this->assertSame(
            'error',
            $config->getReportingLevelForFile(
                'PossiblyInvalidArgument',
                (string) realpath('src/psalm.php'),
            ),
        );

        $this->assertSame(
            'info',
            $config->getReportingLevelForFile(
                'PossiblyInvalidArgument',
                (string) realpath('examples/TemplateChecker.php'),
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\Badger',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\BadActor',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\GoodActor',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\MagicFactory',
            ),
        );

        $this->assertNull(
            $config->getReportingLevelForClass(
                'UndefinedClass',
                'Psalm\Bodger',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedMethod',
                'Psalm\Bodger::find1',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedMethod',
                'Psalm\Bodger::find2',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedMethod',
                'Psalm\Badger::find2',
            ),
        );

        $this->assertNull(
            $config->getReportingLevelForProperty(
                'UndefinedMethod',
                'Psalm\Bodger::$find3',
            ),
        );

        $this->assertNull(
            $config->getReportingLevelForProperty(
                'UndefinedMethod',
                'Psalm\Bodger::$find4',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedFunction',
                'fooBar',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForMethod(
                'UndefinedFunction',
                'foobar',
            ),
        );

        $this->assertSame(
            'suppress',
            $config->getReportingLevelForVariable(
                'UndefinedGlobalVariable',
                'a',
            ),
        );

        $this->assertNull(
            $config->getReportingLevelForVariable(
                'UndefinedGlobalVariable',
                'b',
            ),
        );
    }

    public function testIssueHandlerOverride(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                    <issueHandlers>
                            <MissingReturnType errorLevel="error">
                                <errorLevel type="info">
                                    <directory name="tests" />
                                </errorLevel>
                                <errorLevel type="info">
                                    <directory name="src/Psalm/Internal/Analyzer" />
                                </errorLevel>
                            </MissingReturnType>
                            <UndefinedClass errorLevel="error"></UndefinedClass>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();
        $config->setAdvancedErrorLevel('MissingReturnType', [
            [
                'type' => 'error',
                'directory' => [['name' => 'src/Psalm/Internal/Analyzer']],
            ],
        ], 'info');
        $config->setCustomErrorLevel('UndefinedClass', 'suppress');

        $this->assertSame(
            'info',
            $config->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Type.php'),
            ),
        );

        $this->assertSame(
            'error',
            $config->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php'),
            ),
        );
        $this->assertSame(
            'suppress',
            $config->getReportingLevelForFile(
                'UndefinedClass',
                (string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php'),
            ),
        );
    }

    public function testIssueHandlerSafeOverride(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                    <issueHandlers>
                            <MissingReturnType errorLevel="error">
                                <errorLevel type="info">
                                    <directory name="tests" />
                                </errorLevel>
                                <errorLevel type="info">
                                    <directory name="src/Psalm/Internal/Analyzer" />
                                </errorLevel>
                            </MissingReturnType>
                            <UndefinedClass errorLevel="info"></UndefinedClass>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();
        $config->safeSetAdvancedErrorLevel('MissingReturnType', [
            [
                'type' => 'error',
                'directory' => [['name' => 'src/Psalm/Internal/Analyzer']],
            ],
        ], 'info');
        $config->safeSetCustomErrorLevel('UndefinedClass', 'suppress');

        $this->assertSame(
            'error',
            $config->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Type.php'),
            ),
        );

        $this->assertSame(
            'info',
            $config->getReportingLevelForFile(
                'MissingReturnType',
                (string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php'),
            ),
        );
        $this->assertSame(
            'info',
            $config->getReportingLevelForFile(
                'UndefinedClass',
                (string) realpath('src/Psalm/Internal/Analyzer/FileAnalyzer.php'),
            ),
        );
    }

    public function testAllIssueTypesIncludeTheIssuesWithAShortcode(): void
    {
        $issue_types = IssueHandler::getAllIssueTypes();

        // psalm.dev resolves the https://psalm.dev/<shortcode> links of the issues in this list
        $this->assertContains('ParseError', $issue_types);
        $this->assertNotContains('CodeIssue', $issue_types);
        $this->assertNotContains('PluginIssue', $issue_types);
    }

    public function testAllPossibleIssues(): void
    {
        $all_possible_handlers = implode(
            ' ',
            array_map(
                static fn(string $issue_name): string => '<' . $issue_name . ' errorLevel="suppress" />' . "\n",
                IssueHandler::getAllIssueTypes(),
            ),
        );

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <issueHandlers>
                    ' . $all_possible_handlers . '
                    </issueHandlers>
                </psalm>',
            ),
        );
    }

    #[DataProvider('providerConfigPathErrorNamesTheElement')]
    public function testConfigPathErrorNamesTheElement(string $xml, string $expected_message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($expected_message);
        Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                ' . $xml . '
            </psalm>',
        );
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string}>
     */
    public static function providerConfigPathErrorNamesTheElement(): iterable
    {
        yield 'directory of an issue handler' => [
            '<issueHandlers>
                <RedundantConditionGivenDocblockType>
                    <errorLevel type="suppress">
                        <directory name="missing_dir/" />
                    </errorLevel>
                </RedundantConditionGivenDocblockType>
            </issueHandlers>',
            'In <RedundantConditionGivenDocblockType>: Could not resolve config path to ',
        ];
        yield 'file of an issue handler' => [
            '<issueHandlers>
                <MixedAssignment>
                    <errorLevel type="suppress">
                        <file name="missing_file.php" />
                    </errorLevel>
                </MixedAssignment>
            </issueHandlers>',
            'In <MixedAssignment>: Could not resolve config path to ',
        ];
        yield 'glob directory of an issue handler' => [
            '<issueHandlers>
                <MixedAssignment>
                    <errorLevel type="suppress">
                        <directory name="missing_dir/*" />
                    </errorLevel>
                </MixedAssignment>
            </issueHandlers>',
            'In <MixedAssignment>: Could not resolve config path to ',
        ];
        yield 'glob file of an issue handler' => [
            '<issueHandlers>
                <MixedAssignment>
                    <errorLevel type="suppress">
                        <file name="missing_dir/*.php" />
                    </errorLevel>
                </MixedAssignment>
            </issueHandlers>',
            'In <MixedAssignment>: Could not resolve config path to ',
        ];
        yield 'plugin issue handler' => [
            '<issueHandlers>
                <PluginIssue name="MyPluginIssue">
                    <errorLevel type="suppress">
                        <directory name="missing_dir/" />
                    </errorLevel>
                </PluginIssue>
            </issueHandlers>',
            'In <PluginIssue name="MyPluginIssue">: Could not resolve config path to ',
        ];
        yield 'extraFiles' => [
            '<extraFiles>
                <directory name="missing_dir/" />
            </extraFiles>',
            'In <extraFiles>: Could not resolve config path to ',
        ];
        yield 'ignoreFiles of the taint analysis' => [
            '<taintAnalysis>
                <ignoreFiles>
                    <directory name="missing_dir/" />
                </ignoreFiles>
            </taintAnalysis>',
            'In <taintAnalysis><ignoreFiles>: Could not resolve config path to ',
        ];
    }

    public function testConfigPathErrorOfTheProjectFilesNamesTheElement(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('In <projectFiles>: Could not resolve config path to ');
        Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="missing_dir/" />
                </projectFiles>
            </psalm>',
        );
    }

    #[DataProvider('provideInvalidMinTypeCoverage')]
    public function testInvalidMinTypeCoverageIsAConfigError(string $min_type_coverage): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("attribute 'minTypeCoverage'");
        Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm minTypeCoverage="' . $min_type_coverage . '">
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideInvalidMinTypeCoverage(): iterable
    {
        yield 'above 100' => ['100.01'];
        yield 'three decimals' => ['95.555'];
        yield 'three decimals with a trailing zero' => ['95.500'];
        yield 'whitespace' => [' 95'];
    }

    /**
     * @param ?int<1, max> $threads
     * @param ?non-empty-string $relative_threads
     * @param ?int<1, max> $scan_threads
     * @param ?non-empty-string $relative_scan_threads
     */
    #[DataProvider('provideThreads')]
    public function testThreadsTakeANumberAutoOrARelativeSetting(
        string $attributes,
        ?int $threads,
        ?string $relative_threads,
        ?int $scan_threads,
        ?string $relative_scan_threads,
    ): void {
        $config = Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm ' . $attributes . '>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );

        $this->assertSame(
            [$threads, $relative_threads, $scan_threads, $relative_scan_threads],
            [$config->threads, $config->relative_threads, $config->scan_threads, $config->relative_scan_threads],
        );
    }

    /**
     * @return iterable<string, array{string, ?int<1, max>, ?non-empty-string, ?int<1, max>, ?non-empty-string}>
     * @psalm-pure
     */
    public static function provideThreads(): iterable
    {
        yield 'a number, which the scan takes too' => ['threads="4"', 4, null, 4, null];
        yield 'auto' => ['threads="auto"', null, null, null, null];
        yield 'fewer than auto' => ['threads="-2"', null, '-2', null, '-2'];
        yield 'a percentage of auto' => ['threads="50%"', null, '50%', null, '50%'];
        yield 'scanThreads of its own' => ['threads="-2" scanThreads="3"', null, '-2', 3, null];
        yield 'scanThreads relative' => ['threads="4" scanThreads="100%"', 4, null, null, '100%'];
    }

    #[DataProvider('provideInvalidThreads')]
    public function testInvalidThreadsAreAConfigError(string $threads): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("attribute 'threads'");
        Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm threads="' . $threads . '">
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideInvalidThreads(): iterable
    {
        yield 'zero' => ['0'];
        yield 'max' => ['max'];
        yield 'a multiple' => ['8x'];
        yield 'a fraction of a percent' => ['12.5%'];
        yield 'more than all' => ['101%'];
        yield 'minus zero' => ['-0'];
    }

    public function testImpossibleIssue(): void
    {
        $this->expectExceptionMessage('This element is not expected');
        $this->expectException(ConfigException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <issueHandlers>
                        <ImpossibleIssue errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );
    }

    public function testThing(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <mockClasses>
                        <class name="MyMockClass" />
                    </mockClasses>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class MyMockClass {}

                $a = new MyMockClass();
                $a->foo($b = 5);
                echo $b;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testArgumentsOfAMethodCallOnAMockClassAreEvaluatedOnce(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <mockClasses>
                        <class name="MyMockClass" />
                    </mockClasses>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class MyMockClass {}

                $a = new MyMockClass();
                $i = 0;
                $a->foo($i++);',
        );

        $context = new Context();

        $this->analyzeFile($file_path, $context);

        $this->assertSame('1', $context->vars_in_scope['$i']->getId());
    }

    public function testArgumentsThatFailAnalysisOfAMethodCallOnAMockClassStillEndTheAnalysis(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <mockClasses>
                        <class name="MyMockClass" />
                    </mockClasses>
                </psalm>',
            ),
        );

        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class MyMockClass {}

                function f(MyMockClass $a): void {
                    $a->foo($this->bar());
                    echo $undefined;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            ['InvalidScope', 'UnanalyzedCode'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testPropertyFetchOnAMockClassOrFalseIsPossiblyInvalid(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <mockClasses>
                        <class name="MyMockClass" />
                    </mockClasses>
                </psalm>',
            ),
        );

        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class MyMockClass {}

                /** @param MyMockClass|false $a */
                function f($a): void {
                    $a->foo;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            ['PossiblyInvalidPropertyFetch'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAnyPropertyOfAnIntersectionWithAMockClassCanBeFetched(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <mockClasses>
                        <class name="MyMockClass" />
                    </mockClasses>
                </psalm>',
            ),
        );

        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class A {}
                interface MyMockClass {}

                /** @param A&MyMockClass $a */
                function f($a): void {
                    $a->foo;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            [],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testProtobufExtensionStubIsLoadedWhenEnabled(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <enableExtensions>
                        <extension name="protobuf"/>
                    </enableExtensions>
                </psalm>',
            ),
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $config = $this->project_analyzer->getConfig();
        $config->visitStubFiles($this->project_analyzer->getCodebase());
        $this->assertContains((string) realpath('stubs/extensions/protobuf.phpstub'), $config->internal_stubs);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function seconds(): int|string {
                    return (new \\Google\\Protobuf\\Timestamp())->setSeconds(0)->getSeconds();
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * The config narrows an issue of a class, method, property, ... to the ones it names, so the schema must allow
     * naming them
     */
    public function testTheSchemaAllowsNamingWhatAnIssueIsAbout(): void
    {
        $schema = new DOMDocument();
        $schema->load(dirname(__DIR__, 2) . '/config.xsd');
        $xpath = new DOMXPath($schema);
        $xpath->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');

        $handler_types = [
            ClassIssue::class => 'ClassIssueHandlerType',
            MethodIssue::class => 'MethodIssueHandlerType',
            FunctionIssue::class => 'FunctionIssueHandlerType',
            PropertyIssue::class => 'PropertyIssueHandlerType',
            ArgumentIssue::class => 'ArgumentIssueHandlerType',
            VariableIssue::class => 'VariableIssueHandlerType',
            ClassConstantIssue::class => 'ClassConstantIssueHandlerType',
        ];

        $mismatches = [];
        $checked = 0;

        foreach ($xpath->query('//xs:complexType[@name="IssueHandlersType"]//xs:element') ?: [] as $element) {
            if (!$element instanceof DOMElement) {
                continue;
            }

            $issue_class = 'Psalm\\Issue\\' . $element->getAttribute('name');

            // never instantiated: IssueBuffer::finish() reports it without a class or the config's filters
            if (!class_exists($issue_class) || $issue_class === UnusedBaselineEntry::class) {
                continue;
            }

            foreach ($handler_types as $issue_parent => $handler_type) {
                if (is_subclass_of($issue_class, $issue_parent)) {
                    $checked++;

                    if ($element->getAttribute('type') !== $handler_type) {
                        $mismatches[] = $element->getAttribute('name') . ' is not a ' . $handler_type;
                    }

                    break;
                }
            }
        }

        $this->assertGreaterThan(50, $checked);
        $this->assertSame([], $mismatches);
    }

    /**
     * FileFilter reads allowMissingFiles on every element it loads: projectFiles, extraFiles, ignoreFiles (also the
     * taint analysis one) and each errorLevel
     */
    public function testTheSchemaDeclaresAllowMissingFilesWhereFileFilterReadsIt(): void
    {
        $schema = new DOMDocument();
        $schema->load(dirname(__DIR__, 2) . '/config.xsd');
        $xpath = new DOMXPath($schema);
        $xpath->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');

        $missing = [];

        foreach (['ProjectFilesType', 'IgnoreFilesType'] as $type) {
            $declared = $xpath->query(
                '//xs:complexType[@name="' . $type . '"]/xs:attribute[@name="allowMissingFiles"]',
            );

            if (!$declared || $declared->length === 0) {
                $missing[] = $type;
            }
        }

        $error_levels = $xpath->query('//xs:complexType[substring(@name, string-length(@name) - 15) = '
            . '"IssueHandlerType"]/xs:sequence/xs:element[@name="errorLevel"]/xs:complexType');
        $this->assertNotFalse($error_levels);
        $this->assertGreaterThan(8, $error_levels->length);

        foreach ($error_levels as $error_level) {
            $this->assertInstanceOf(DOMElement::class, $error_level);
            $declared = $xpath->query('xs:attribute[@name="allowMissingFiles"]', $error_level);

            if (!$declared || $declared->length === 0) {
                $handler = $error_level->parentNode?->parentNode?->parentNode;
                $missing[] = ($handler instanceof DOMElement ? $handler->getAttribute('name') : '?') . '/errorLevel';
            }
        }

        $this->assertSame([], $missing);
    }

    public function testAMissingDependencyIsSuppressedByTheNameOfTheDependency(): void
    {
        $this->expectNotToPerformAssertions();

        $this->analyzeClassWithAMissingDependency('Not\\Currently\\Installed');
    }

    public function testAMissingDependencyIsNotSuppressedByTheNameOfTheClassDependingOnIt(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MissingDependency');

        $this->analyzeClassWithAMissingDependency('Layer');
    }

    private function analyzeClassWithAMissingDependency(string $referenced_class): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <issueHandlers>
                        <MissingDependency>
                            <errorLevel type="suppress">
                                <referencedClass name="' . $referenced_class . '" />
                            </errorLevel>
                        </MissingDependency>
                        <UndefinedClass errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class Layer extends Not\Currently\Installed {}

                function f(): void {
                    new Layer();
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testEveryExtensionOfTheSchemaCanBeEnabled(): void
    {
        $schema = new DOMDocument();
        $schema->load(dirname(__DIR__, 2) . '/config.xsd');
        $xpath = new DOMXPath($schema);
        $xpath->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');
        $names = [];
        foreach ($xpath->query('//xs:simpleType[@name="ExtensionType"]//xs:enumeration/@value') ?: [] as $name) {
            if ($name->nodeValue !== null) {
                $names[] = $name->nodeValue;
            }
        }

        $this->assertContains('memcached', $names);

        $default_config = TestConfig::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );

        $extensions = '';
        foreach ($names as $name) {
            $this->assertArrayHasKey($name, $default_config->php_extensions);
            $extensions .= '<extension name="' . $name . '"/>';
        }

        $config = TestConfig::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <enableExtensions>' . $extensions . '</enableExtensions>
            </psalm>',
        );

        foreach ($names as $name) {
            $this->assertTrue($config->php_extensions[$name], $name);
        }
    }

    public function testZstdExtensionStubDeclaresItsFunctions(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <enableExtensions>
                        <extension name="zstd"/>
                    </enableExtensions>
                </psalm>',
            ),
        );

        $this->project_analyzer->setPhpVersion('8.4', 'tests');
        $config = $this->project_analyzer->getConfig();
        $config->visitStubFiles($this->project_analyzer->getCodebase());
        $this->assertContains((string) realpath('stubs/extensions/zstd.phpstub'), $config->internal_stubs);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @return string|false
                 * @psalm-pure
                 */
                function roundTrip(string $data) {
                    $compressed = zstd_compress($data, ZSTD_COMPRESS_LEVEL_DEFAULT);
                    return $compressed === false ? false : Zstd\\uncompress($compressed);
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string}>
     */
    public static function providerExtensionStubs(): iterable
    {
        yield 'curl' => [
            'curl',
            '<?php
                $curl = curl_init();
                curl_setopt_array($curl, [
                    CURLOPT_URL => "https://example.com",
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                ]);',
        ];

        yield 'ldap' => [
            'ldap',
            '<?php
                echo LDAP_OPT_PROTOCOL_VERSION, LDAP_OPT_REFERRALS, LDAP_DEREF_NEVER;',
        ];

        yield 'lz4' => [
            'lz4',
            '<?php
                /** @psalm-pure */
                function roundTrip(string $data): string {
                    $compressed = lz4_compress($data, LZ4_CLEVEL_MAX);
                    $data = $compressed === false ? false : lz4_uncompress($compressed);
                    return $data === false ? "" : $data;
                }

                echo lz4_compress_frame("a", 0, LZ4_BLOCK_SIZE_64KB, LZ4_CHECKSUM_FRAME | LZ4_CHECKSUM_BLOCK);',
        ];

        yield 'lz4 version of another build' => [
            'lz4',
            '<?php
                echo LZ4_VERSION_NUMBER === 10904 ? "1.9.4" : "other";
                echo LZ4_VERSION_TEXT === "1.9.4" ? "1.9.4" : "other";
                echo LZ4_CLEVEL_MIN === 3 ? "3" : "other";',
        ];

        yield 'ibm_db2' => [
            'ibm_db2',
            '<?php
                echo DB2_AUTOCOMMIT_ON, DB2_PARAM_IN, DB2_CHAR;',
        ];

        yield 'ibm_db2 values' => [
            'ibm_db2',
            '<?php
                echo match (DB2_PARAM_FILE) { 11 => "DB2_PARAM_FILE" };
                echo match (DB2_TRUSTED_CONTEXT_ENABLE) { 2561 => "DB2_TRUSTED_CONTEXT_ENABLE" };
                echo match (DB2_XML) { -370 => "DB2_XML" };
                echo match (DB2_I5_FMT_JOB) { 10 => "DB2_I5_FMT_JOB" };',
        ];

        yield 'ibm_db2 value that differs on IBM i' => [
            'ibm_db2',
            '<?php
                echo DB2_PARAM_OUT === 2 ? "IBM i" : "other";',
        ];

        yield 'inotify' => [
            'inotify',
            '<?php
                echo IN_MODIFY, IN_CLOSE_WRITE, IN_EXCL_UNLINK, IN_ALL_EVENTS;',
        ];

        yield 'interbase' => [
            'interbase',
            '<?php
                echo IBASE_DEFAULT, IBASE_COMMITTED, IBASE_NOWAIT;',
        ];

        yield 'interbase value that depends on the build' => [
            'interbase',
            '<?php
                echo IBASE_DEFAULT === 0 ? "0" : "other";',
        ];

        yield 'mcrypt' => [
            'mcrypt',
            '<?php
                echo MCRYPT_RIJNDAEL_128, MCRYPT_MODE_CBC, MCRYPT_DEV_URANDOM;',
        ];

        yield 'memcache' => [
            'memcache',
            '<?php
                echo MEMCACHE_COMPRESSED, MEMCACHE_USER1, MEMCACHE_HAVE_SESSION;',
        ];

        yield 'memcache without sessions' => [
            'memcache',
            '<?php
                echo MEMCACHE_HAVE_SESSION === 0 ? "without" : "with";',
        ];

        yield 'oci8' => [
            'oci8',
            '<?php
                echo OCI_DEFAULT, OCI_COMMIT_ON_SUCCESS, OCI_B_CURSOR, SQLT_CHR;',
        ];

        yield 'oci8 values' => [
            'oci8',
            '<?php
                echo match (OCI_SYSDBA) { 2 => "OCI_SYSDBA" };
                echo match (OCI_SYSOPER) { 4 => "OCI_SYSOPER" };
                echo match (OCI_COMMIT_ON_SUCCESS) { 32 => "OCI_COMMIT_ON_SUCCESS" };
                echo match (OCI_B_CURSOR) { 116 => "OCI_B_CURSOR" };
                echo match (SQLT_BOL) { 252 => "SQLT_BOL" };
                echo match (OCI_FO_ERROR) { 16 => "OCI_FO_ERROR" };
                echo match (OCI_FO_RETRY) { 25410 => "OCI_FO_RETRY" };',
        ];

        yield 'oci8 value that depends on the version' => [
            'oci8',
            '<?php
                echo OCI_CRED_EXT === 2147483648 ? "PHP 8" : "PHP 7";',
        ];

        yield 'snmp' => [
            'snmp',
            '<?php
                echo SNMP_VALUE_PLAIN, SNMP_OID_OUTPUT_NUMERIC, SNMP_OCTET_STR;',
        ];

        yield 'snmp type of a counter' => [
            'snmp',
            '<?php
                echo match (SNMP_COUNTER) { 66 => "counter" };',
        ];

        yield 'sqlite' => [
            'sqlite',
            '<?php
                echo SQLITE_ASSOC, SQLITE_NUM, SQLITE_BUSY;',
        ];

        yield 'sqlsrv' => [
            'sqlsrv',
            '<?php
                echo SQLSRV_FETCH_ASSOC, SQLSRV_PARAM_OUT, SQLSRV_CURSOR_KEYSET;',
        ];

        yield 'sqlsrv values' => [
            'sqlsrv',
            '<?php
                echo match (SQLSRV_PHPTYPE_DATETIME) { 5 => "SQLSRV_PHPTYPE_DATETIME" };
                echo match (SQLSRV_PHPTYPE_TABLE) { 7 => "SQLSRV_PHPTYPE_TABLE" };
                echo match (SQLSRV_SQLTYPE_BINARY) { -2 => "SQLSRV_SQLTYPE_BINARY" };
                echo match (SQLSRV_SQLTYPE_TABLE) { -153 => "SQLSRV_SQLTYPE_TABLE" };
                echo match (SQLSRV_SQLTYPE_JSON) { -157 => "SQLSRV_SQLTYPE_JSON" };
                echo match (SQLSRV_PARAM_OUT) { 4 => "SQLSRV_PARAM_OUT" };
                echo match (SQLSRV_ENC_UTF8_VARCHAR) { "utf-8-varchar" => "SQLSRV_ENC_UTF8_VARCHAR" };',
        ];

        yield 'sqlsrv value with uninitialized bits' => [
            'sqlsrv',
            '<?php
                echo SQLSRV_SQLTYPE_DATETIME === 2172661341 ? "highest bit set" : "other";',
        ];

        yield 'xhprof' => [
            'xhprof',
            '<?php
                echo XHPROF_FLAGS_NO_BUILTINS, XHPROF_FLAGS_CPU, XHPROF_FLAGS_MEMORY;',
        ];

        yield 'openssl' => [
            'openssl',
            '<?php
                echo OPENSSL_ALGO_SHA256, OPENSSL_KEYTYPE_RSA, OPENSSL_VERSION_NUMBER;',
        ];

        yield 'pgsql' => [
            'pgsql',
            '<?php
                echo PGSQL_CONNECT_FORCE_NEW, PGSQL_ASSOC, PGSQL_DIAG_SQLSTATE, PGSQL_LIBPQ_VERSION;',
        ];

        yield 'amqp version of another build' => [
            'amqp',
            '<?php
                echo AMQP_EXTENSION_VERSION === "2.1.2" ? "2.1.2" : "other";
                echo AMQP_EXTENSION_VERSION_MAJOR === 2 ? "2" : "other";
                echo AMQP_EXTENSION_VERSION_MINOR === 2 ? "2" : "other";
                echo AMQP_EXTENSION_VERSION_PATCH === 2 ? "2" : "other";
                echo AMQP_EXTENSION_VERSION_EXTRA === "" ? "stable" : "unstable";
                echo AMQP_EXTENSION_VERSION_ID === "20102" ? "2.1.2" : "other";',
        ];

        yield 'rdkafka version of another build' => [
            'rdkafka',
            '<?php
                echo RD_KAFKA_VERSION === 0x020300ff ? "2.3.0" : "other";
                echo RD_KAFKA_BUILD_VERSION === 0x020300ff ? "2.3.0" : "other";',
        ];

        yield 'zstd version of another build' => [
            'zstd',
            '<?php
                echo ZSTD_VERSION_NUMBER === 10400 ? "1.4.0" : "other";
                echo ZSTD_VERSION_TEXT === "1.4.0" ? "1.4.0" : "other";',
        ];

        yield 'intl' => [
            'intl',
            '<?php
                echo INTL_MAX_LOCALE_LEN, IDNA_DEFAULT, NumberFormatter::DECIMAL, IntlDateFormatter::FULL, Collator::PRIMARY, Locale::ACTUAL_LOCALE, IntlDateFormatter::formatObject(new DateTime(), "yyyy");',
        ];

        yield 'memcached' => [
            'memcached',
            '<?php
                $memcached = new Memcached();
                echo $memcached->getResultCode() === Memcached::RES_SUCCESS ? "ok" : "failed";',
        ];

        yield 'zip' => [
            'zip',
            '<?php
                echo ZipArchive::CREATE, ZipArchive::OVERWRITE;',
        ];
    }

    #[DataProvider('providerExtensionStubs')]
    public function testExtensionStubCanBeEnabled(string $extension, string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <enableExtensions>
                        <extension name="' . $extension . '"/>
                    </enableExtensions>
                </psalm>',
            ),
        );

        $this->project_analyzer->setPhpVersion('8.4', 'tests');
        $config = $this->project_analyzer->getConfig();
        $config->visitStubFiles($this->project_analyzer->getCodebase());
        $this->assertContains((string) realpath('stubs/extensions/' . $extension . '.phpstub'), $config->internal_stubs);

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());
    }

    /**
     * The polyfill of an extension is scanned before the stub of the extension, whose methods override the polyfill ones
     */
    public function testExtensionStubMethodsOverrideThoseOfAPolyfillScannedBeforeIt(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <extraFiles>
                        <directory name="tests/fixtures/IntlPolyfill" />
                    </extraFiles>
                    <enableExtensions>
                        <extension name="intl"/>
                    </enableExtensions>
                </psalm>',
            ),
        );

        $this->project_analyzer->setPhpVersion('8.4', 'tests');
        $codebase = $this->project_analyzer->getCodebase();
        foreach (['IntlDateFormatter.php', 'Stub.php'] as $fixture) {
            $codebase->scanner->addFileToShallowScan(dirname(__DIR__) . '/fixtures/IntlPolyfill/' . $fixture);
        }

        $codebase->scanner->scanFiles($codebase->classlikes);
        $this->project_analyzer->getConfig()->visitStubFiles($codebase);

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                $formatter = new IntlDateFormatter("de-DE", 1, 1);
                echo $formatter->format(0);',
        );
        $this->analyzeFile($file_path, new Context());
    }

    public function testEveryExtensionStubParses(): void
    {
        $paths = glob(dirname(__DIR__, 2) . '/stubs/extensions/*.phpstub');
        $this->assertIsArray($paths);

        $parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();

        foreach ($paths as $path) {
            $code = file_get_contents($path);
            $this->assertIsString($code);

            try {
                $parser->parse($code);
            } catch (PhpParser\Error $e) {
                $this->fail(basename($path) . ': ' . $e->getMessage());
            }
        }

        $this->assertNotSame([], $paths);
    }

    public function testEveryExtensionStubHasAConfigurableExtension(): void
    {
        $paths = glob(dirname(__DIR__, 2) . '/stubs/extensions/*.phpstub');
        $this->assertIsArray($paths);

        $stubs = [];
        foreach ($paths as $path) {
            $stubs[] = basename($path, '.phpstub');
        }

        sort($stubs);

        $config = TestConfig::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );

        $configurable = array_keys(array_intersect_key($config->php_extensions, array_flip($stubs)));
        sort($configurable);

        $this->assertSame($stubs, $configurable);

        $schema = file_get_contents(dirname(__DIR__, 2) . '/config.xsd');
        foreach ($stubs as $stub) {
            $this->assertStringContainsString('<xs:enumeration value="' . $stub . '"/>', (string) $schema, $stub);
        }
    }

    public function testPropertyNotSetInConstructorSuppressedForThePropertyOfTheClassTheMessageNames(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <issueHandlers>
                        <PropertyNotSetInConstructor>
                            <errorLevel type="suppress">
                                <referencedProperty name="Child::$inherited" />
                                <referencedProperty name="UsesTrait::$fromTrait" />
                            </errorLevel>
                        </PropertyNotSetInConstructor>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                abstract class Base {
                    protected string $inherited;
                }

                final class Child extends Base {
                    public function __construct() {}
                }

                trait HasProperty {
                    protected string $fromTrait;
                }

                final class UsesTrait {
                    use HasProperty;

                    public function __construct() {}
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testPropertyNotSetInConstructorSuppressedForOneClassIsReportedForAnother(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <issueHandlers>
                        <PropertyNotSetInConstructor>
                            <errorLevel type="suppress">
                                <referencedProperty name="Child::$inherited" />
                            </errorLevel>
                        </PropertyNotSetInConstructor>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                abstract class Base {
                    protected string $inherited;
                }

                final class Child extends Base {
                    public function __construct() {}
                }

                final class OtherChild extends Base {
                    public function __construct() {}
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('somefile.php:10:29 - Property OtherChild::$inherited');

        $this->analyzeFile($file_path, new Context());
    }

    public function testMutableDependencySuppressedForAReferencedClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <issueHandlers>
                        <MutableDependency>
                            <errorLevel type="suppress">
                                <referencedClass name="AbstractSerializable" />
                            </errorLevel>
                        </MutableDependency>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                abstract class AbstractSerializable {}

                /** @psalm-immutable */
                final class Document extends AbstractSerializable {}',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testImmutableDependencySuppressedForAReferencedClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <issueHandlers>
                        <ImmutableDependency>
                            <errorLevel type="suppress">
                                <referencedClass name="ImmutableParent" />
                            </errorLevel>
                        </ImmutableDependency>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @psalm-immutable */
                abstract class ImmutableParent {}

                final class Child extends ImmutableParent {}',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMutableDependencyNotSuppressedForAnotherReferencedClass(): void
    {
        $this->expectExceptionMessage('MutableDependency');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <issueHandlers>
                        <MutableDependency>
                            <errorLevel type="suppress">
                                <referencedClass name="SomethingElse" />
                            </errorLevel>
                        </MutableDependency>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                abstract class AbstractSerializable {}

                /** @psalm-immutable */
                final class Document extends AbstractSerializable {}',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function providerIgnoreInternalFalseReturn(): iterable
    {
        yield 'a method of a stub, ignored' => ['\\DateTimeImmutable::createFromFormat("Y-m-d", $date)', true, false];
        yield 'a method of a stub, reported' => ['\\DateTimeImmutable::createFromFormat("Y-m-d", $date)', false, true];
        yield 'a method of a mutable class, ignored' => ['\\DateTime::createFromFormat("Y-m-d", $date)', true, false];
        yield 'a method of a mutable class, reported' => ['\\DateTime::createFromFormat("Y-m-d", $date)', false, true];
        yield 'a method of the call map, ignored' => ['(new \\DateTime())->modify($date)', true, false];
        yield 'a method of the call map, not reported either' => ['(new \\DateTime())->modify($date)', false, false];
        yield 'a function, ignored' => ['date_create_from_format("Y-m-d", $date)', true, false];
        yield 'a function, reported' => ['date_create_from_format("Y-m-d", $date)', false, true];
    }

    #[DataProvider('providerIgnoreInternalFalseReturn')]
    public function testIgnoreInternalFunctionFalseReturnAppliesToStubbedMethods(
        string $call,
        bool $ignore_false_return,
        bool $is_reported,
    ): void {
        if ($is_reported) {
            $this->expectException(CodeException::class);
            $this->expectExceptionMessage('PossiblyFalseReference');
        }

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm ignoreInternalFunctionFalseReturn="' . ($ignore_false_return ? 'true' : 'false') . '">
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function resetTimestamp(string $date): void {
                    ' . $call . '->setTimestamp(0);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // an ignored issue: the analysis went through without an exception
        $this->addToAssertionCount(1);
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{bool, bool}>
     */
    public static function providerFalseReturnOfDateIntervalCreateFromDateString(): iterable
    {
        yield 'ignored' => [true, false];
        yield 'reported' => [false, true];
    }

    #[DataProvider('providerFalseReturnOfDateIntervalCreateFromDateString')]
    public function testDateIntervalCreateFromDateStringReturnsFalseOnAnInvalidString(
        bool $ignore_false_return,
        bool $is_reported,
    ): void {
        if ($is_reported) {
            $this->expectException(CodeException::class);
            $this->expectExceptionMessage('FalsableReturnStatement');
        }

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm ignoreInternalFunctionFalseReturn="' . ($ignore_false_return ? 'true' : 'false') . '">
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function interval(string $s): DateInterval {
                    return date_interval_create_from_date_string($s);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // an ignored issue: the analysis went through without an exception
        $this->addToAssertionCount(1);
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, bool}>
     */
    public static function providerUncheckedFalseOfCallMapFunctions(): iterable
    {
        yield 'a file that may be missing' => ['hash_hmac_file("sha256", $value, "key")', true];
        yield 'a protocol that may not exist' => ['getprotobynumber((int) $value)', true];
        yield 'an unknown image type' => ['image_type_to_extension((int) $value)', false];
        yield 'an unknown format' => ['(string) (idate($value) - idate("Z"))', false];
        yield 'a name in another case' => ['(string) (IDate($value) - IDate("Z"))', false];
        yield 'the usage of the process' => ['(string) count(getrusage())', false];
    }

    #[DataProvider('providerUncheckedFalseOfCallMapFunctions')]
    public function testUncheckedFalseOfCallMapFunctionsIsReportedUnlessItIsRare(string $call, bool $is_reported): void
    {
        if ($is_reported) {
            $this->expectException(CodeException::class);
            $this->expectExceptionMessage('FalsableReturnStatement');
        }

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm ignoreInternalFunctionFalseReturn="false">
                </psalm>',
            ),
        );
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(string $value): string {
                    return ' . $call . ';
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // an ignored issue: the analysis went through without an exception
        $this->addToAssertionCount(1);
    }

    public function testValidThrowInvalidCatch(): void
    {
        $this->expectExceptionMessage('InvalidCatch');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <issueHandlers>
                        <InvalidThrow>
                            <errorLevel type="suppress">
                                <referencedClass name="I" />
                            </errorLevel>
                        </InvalidThrow>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface I {}

                class E extends Exception implements I {}

                function foo() : void {
                    throw new E();
                }

                function handleThrow(I $e) : void {
                    echo "about to throw";
                    throw $e;
                }

                try {
                    foo();
                } catch (I $e) {
                    handleThrow($e);
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testInvalidThrowValidCatch(): void
    {
        $this->expectExceptionMessage('InvalidThrow');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <issueHandlers>
                        <InvalidCatch>
                            <errorLevel type="suppress">
                                <referencedClass name="I" />
                            </errorLevel>
                        </InvalidCatch>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface I {}

                class E extends Exception implements I {}

                function foo() : void {
                    throw new E();
                }

                function handleThrow(I $e) : void {
                    echo "about to throw";
                    throw $e;
                }

                try {
                    foo();
                } catch (I $e) {
                    handleThrow($e);
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testValidThrowValidCatch(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <issueHandlers>
                        <InvalidCatch>
                            <errorLevel type="suppress">
                                <referencedClass name="I" />
                            </errorLevel>
                        </InvalidCatch>
                        <InvalidThrow>
                            <errorLevel type="suppress">
                                <referencedClass name="I" />
                            </errorLevel>
                        </InvalidThrow>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface I {}

                class E extends Exception implements I {}

                function foo() : void {
                    throw new E();
                }

                function handleThrow(I $e) : void {
                    echo "about to throw";
                    throw $e;
                }

                try {
                    foo();
                } catch (I $e) {
                    handleThrow($e);
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testModularConfig(): void
    {
        $root = __DIR__ . '/../fixtures/ModularConfig';
        $config = Config::loadFromXMLFile($root . '/psalm.xml', $root);
        $this->assertEquals(
            [
                realpath($root . '/Bar.php'),
                realpath($root . '/Bat.php'),
            ],
            $config->getProjectFiles(),
        );
    }

    #[Override]
    public function tearDown(): void
    {
        // remove the error and exception handlers the test installed
        while (($handler = set_error_handler(null)) !== $this->original_error_handler && $handler !== null) {
            restore_error_handler();
            restore_error_handler();
        }
        restore_error_handler();
        while (($handler = set_exception_handler(null)) !== $this->original_exception_handler && $handler !== null) {
            restore_exception_handler();
            restore_exception_handler();
        }
        restore_exception_handler();

        parent::tearDown();

        if ($this->name() === 'testTemplatedFiles') {
            $project_root = dirname(__DIR__, 2);
            foreach (['1.xml', '2.xml', '3.xml', '4.xml', '5.xml', '6.xml', '7.xml', '8.xml'] as $file_name) {
                @unlink($project_root . DIRECTORY_SEPARATOR . $file_name);
            }
        }
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     * @psalm-pure
     */
    public static function providerCustomTaintsOfTheConfig(): array
    {
        $functions = '<?php
            /** @psalm-taint-sink nosql_json $query */
            function find(string $query): void {}

            /** @psalm-taint-sink session_id $id */
            function resume(string $id): void {}

            /** @psalm-taint-sink tainted_only $value */
            function keep(string $value): void {}

            /** @psalm-taint-source tainted */
            function readTainted(): string {
                return "";
            }

            /** @psalm-taint-source input */
            function read(): string {
                return "";
            }

            /** @psalm-taint-source session_id */
            function cookie(): string {
                return "";
            }

            /** @psalm-taint-escape html */
            function escapeHtml(string $text): string {
                return $text;
            }

            /** @psalm-taint-escape input */
            function validate(string $text): string {
                return $text;
            }

            function param(): string {
                $value = $_GET["q"] ?? "";
                return is_string($value) ? $value : "";
            }
            ';

        return [
            'a taint added to input comes from the user input' => [
                $functions . 'find(param());',
                'TaintedCustom',
            ],
            'a taint added to input comes from the sources of input' => [
                $functions . 'find(read());',
                'TaintedCustom',
            ],
            'a taint added to input comes from STDIN' => [
                $functions . 'find((string) fgets(STDIN));',
                'TaintedCustom',
            ],
            'a taint added to input comes from the builtins reading the network' => [
                $functions . '$handle = curl_init(); if ($handle !== false) { find((string) curl_exec($handle)); }',
                'TaintedCustom',
            ],
            'a taint added to input comes from a caught exception' => [
                $functions . 'try { param(); } catch (Exception $e) { find(print_r($e, true)); }',
                'TaintedCustom',
            ],
            'a number holds no taint added to input' => [
                $functions . 'find((string) (int) param());',
                null,
            ],
            'a value formatted as a number holds no taint added to input' => [
                $functions . 'find(sprintf("%d", param()));',
                null,
            ],
            'a value formatted as a string holds a taint added to input' => [
                $functions . 'find(sprintf("%s", param()));',
                'TaintedCustom',
            ],
            'escaping another kind keeps a taint added to input' => [
                $functions . 'find(escapeHtml(param()));',
                'TaintedCustom',
            ],
            'escaping input escapes a taint added to it' => [
                $functions . 'find(validate(param()));',
                null,
            ],
            'a taint added to tainted comes from the sources of tainted' => [
                $functions . 'keep(readTainted());',
                'TaintedCustom',
            ],
            'a taint added to tainted only does not come from the user input' => [
                $functions . 'keep(param());',
                null,
            ],
            'a taint added to input only does not come from the sources of tainted' => [
                $functions . 'find(readTainted());',
                null,
            ],
            'a taint without alias comes from where it is named' => [
                $functions . 'resume(cookie());',
                'TaintedCustom',
            ],
            'a taint without alias does not come from the user input' => [
                $functions . 'resume(param());',
                null,
            ],
            'a taint without alias reaches only the sinks naming it' => [
                $functions . 'echo cookie();',
                null,
            ],
        ];
    }

    /**
     * What an override passes to the method it overrides is not followed in a file the taint analysis ignores: what the
     * method sets still taints the property of the subclasses
     */
    public function testTaintsOfAPropertyPastAnOverrideInAnIgnoredFile(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <taintAnalysis>
                        <ignoreFiles>
                            <directory name="src/Psalm/Report" />
                        </ignoreFiles>
                    </taintAnalysis>
                    <issueHandlers>
                        <PossiblyInvalidCast errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );
        $this->project_analyzer->trackTaintedInputs();

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $override_path = $src . 'Psalm' . DIRECTORY_SEPARATOR . 'Report' . DIRECTORY_SEPARATOR . 'FileStorage.php';
        $this->addFile($override_path, '<?php
            class FileStorage extends ArrayStorage {
                public function setId(string $id): void {
                    parent::setId($id);
                }
            }');
        $file_path = $src . 'somefile.php';
        $this->addFile($file_path, '<?php
            class ArrayStorage {
                protected string $id = "";
                public function setId(string $id): void {
                    $this->id = $id;
                }
            }
            class LockedStorage extends FileStorage {
                public function show(): void {
                    echo $this->id;
                }
            }
            function start(ArrayStorage $storage): void {
                $storage->setId((string) $_GET["id"]);
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedHtml - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:21');

        $this->analyzeFile($file_path, new Context());
    }

    #[DataProvider('providerCustomTaintsOfTheConfig')]
    public function testCustomTaintsOfTheConfig(string $code, ?string $error): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <taintAnalysis>
                        <taints>
                            <taint name="nosql_json">
                                <alias name="input" />
                            </taint>
                            <taint name="session_id" />
                            <taint name="tainted_only">
                                <alias name="tainted" />
                            </taint>
                        </taints>
                    </taintAnalysis>
                </psalm>',
            ),
        );
        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, $code);

        if ($error !== null) {
            $this->expectException(CodeException::class);
            $this->expectExceptionMessageMatches('/\b' . $error . '\b/');
        }

        $this->analyzeFile($file_path, new Context());
    }

    #[DataProvider('providerStringsOfAFileTheTaintAnalysisIgnores')]
    public function testAStringOfAFileTheTaintAnalysisIgnoresIsNotAHardcodedSecret(string $tests, string $src): void
    {
        $this->analyzeIgnoredTestsAndSrc($tests, $src);

        self::assertSame(0, IssueBuffer::getErrorCount());
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerStringsOfAFileTheTaintAnalysisIgnores(): iterable
    {
        yield 'returned by an override' => [
            '<?php
                class TestSalt extends Salt {
                    public function get(): string { return "the salt of a test"; }
                }
            ',
            '<?php
                class Salt {
                    public function get(): string { return (string) getenv("SALT"); }
                }

                class Store {
                    public function hash(Salt $salt, string $data): string {
                        return hash_hmac("sha256", $data, $salt->get());
                    }
                }
            ',
        ];
        yield 'returned by a method' => [
            '<?php
                class TestKeys {
                    public static function salt(): string { return "the salt of a test"; }
                }
            ',
            '<?php
                function sign(string $data): string { return hash_hmac("sha256", $data, TestKeys::salt()); }
            ',
        ];
        yield 'in a constant' => [
            '<?php
                class TestKeys {
                    public const string SALT = "the salt of a test";
                }
            ',
            '<?php
                function sign(string $data): string { return hash_hmac("sha256", $data, TestKeys::SALT); }
            ',
        ];
        yield 'in a static property' => [
            '<?php
                class TestKeys {
                    public static string $salt = "the salt of a test";
                }
            ',
            '<?php
                function sign(string $data): string { return hash_hmac("sha256", $data, TestKeys::$salt); }
            ',
        ];
    }

    #[DataProvider('providerStringsOfATrackedFile')]
    public function testAStringOfATrackedFileIsAHardcodedSecretThroughAnIgnoredFile(
        string $tests,
        string $src,
        int $line,
    ): void {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'TaintedHardcodedSecret - src' . DIRECTORY_SEPARATOR . 'code.php:' . $line . ':',
        );

        $this->analyzeIgnoredTestsAndSrc($tests, $src);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     * @psalm-pure
     */
    public static function providerStringsOfATrackedFile(): iterable
    {
        yield 'next to an override' => [
            '<?php
                class TestSalt extends Salt {
                    public function get(): string { return "the salt of a test"; }
                }
            ',
            '<?php
                class Salt {
                    public function get(): string { return "the salt of the project"; }
                }

                function sign(Salt $salt, string $data): string {
                    return hash_hmac("sha256", $data, $salt->get());
                }
            ',
            7,
        ];
        yield 'returned by an override' => [
            '<?php
                class DefaultSalt extends Salt {
                    public function get(): string { return Example::SALT; }
                }
            ',
            '<?php
                class Example {
                    public const string SALT = "the salt of an example";
                }

                class Salt {
                    public function get(): string { return (string) getenv("SALT"); }
                }

                function sign(Salt $salt, string $data): string {
                    return hash_hmac("sha256", $data, $salt->get());
                }
            ',
            11,
        ];
        yield 'given to the parameter of an interface' => [
            '<?php
                interface Keys {
                    public function load(string &$key): void;
                }
            ',
            '<?php
                final class LocalKeys implements Keys {
                    public function load(string &$key): void { $key = "the key of the project"; }
                }

                function sign(Keys $keys, string $data): string {
                    $key = "";
                    $keys->load($key);
                    return hash_hmac("sha256", $data, $key);
                }
            ',
            9,
        ];
        yield 'given to the parameter of a function in a stub' => [
            '<?php',
            '<?php
                function sign(string $data): string {
                    $key = "the key of the project";
                    return hash_hmac("sha256", $data, hash("sha256", $key, true));
                }
            ',
            4,
        ];
        yield 'joined with one of an ignored file' => [
            '<?php
                class DefaultKey {
                    public const string KEY = "the key of a test" . Example::KEY;
                }
            ',
            '<?php
                class Example {
                    public const string KEY = "the key of an example";
                }

                function sign(string $data): string { return hash_hmac("sha256", $data, DefaultKey::KEY); }
            ',
            6,
        ];
    }

    public function testASuppressedTaintIssueOfAFileTheTaintAnalysisIgnoresIsNotUnused(): void
    {
        $code = '<?php
            /** @psalm-suppress TaintedHtml */
            echo "a";
        ';
        $this->analyzeIgnoredTestsAndSrc($code, $code, false);

        self::assertSame(
            [(string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'code.php'],
            array_keys(IssueBuffer::getUnusedSuppressions()),
        );
    }

    #[DataProvider('providerTaintAnalysis')]
    public function testASuppressedUnsuppressibleTaintIssueOfAnIgnoredFileIsUnusedInTheTaintAnalysis(
        bool $taint_analysis,
    ): void {
        $this->analyzeIgnoredTestsAndSrc(
            '<?php
                /** @psalm-suppress TaintedHtml */
                echo "a";
            ',
            '<?php',
            false,
            '<unsuppressibleIssues><issue name="TaintedHtml" /></unsuppressibleIssues>',
            $taint_analysis,
        );

        self::assertSame(
            $taint_analysis
                ? [(string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'code.php']
                : [],
            array_keys(IssueBuffer::getUnusedSuppressions()),
        );
    }

    /**
     * @return iterable<string, array{bool}>
     * @psalm-pure
     */
    public static function providerTaintAnalysis(): iterable
    {
        yield 'on' => [true];
        yield 'off' => [false];
    }

    /**
     * Analyses a file of tests/, which the taint analysis ignores along with the stubs of Psalm, and one of src/, both
     * named code.php
     */
    private function analyzeIgnoredTestsAndSrc(
        string $tests_code,
        string $src_code,
        bool $track_unused_suppressions = true,
        string $config = '',
        bool $taint_analysis = true,
    ): void {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                    <taintAnalysis>
                        <ignoreFiles>
                            <directory name="stubs" />
                            <directory name="tests" />
                        </ignoreFiles>
                    </taintAnalysis>
                    ' . $config . '
                </psalm>',
            ),
        );
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        if ($taint_analysis) {
            $this->project_analyzer->trackTaintedInputs();
        }

        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $tests = $directory . 'tests' . DIRECTORY_SEPARATOR . 'code.php';
        $src = $directory . 'src' . DIRECTORY_SEPARATOR . 'code.php';
        $this->addFile($src, $src_code);
        $this->addFile($tests, $tests_code);
        $this->project_analyzer->getCodebase()->scanner->addFilesToDeepScan([$src => $src, $tests => $tests]);

        $this->analyzeFile($tests, new Context(), $track_unused_suppressions);
        $this->analyzeFile($src, new Context(), $track_unused_suppressions);
    }

    #[DataProvider('providerDirectoriesAPluginLeavesOutOfTheTaintAnalysis')]
    public function testAPluginLeavesADirectoryOutOfTheTaintAnalysis(string $directory, string $config = ''): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                    ' . $config . '
                </psalm>',
            ),
        );
        $this->project_analyzer->trackTaintedInputs();
        $this->project_analyzer->getCodebase()->config->ignoreTaintsInDirectory($directory);

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'page.php';
        $tests = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'page.php';
        $code = '<?php
            $name = $_GET["name"] ?? "";
            echo is_string($name) ? $name : "";
        ';
        $this->addFile($src, $code);
        $this->addFile($tests, $code);

        $this->analyzeFile($tests, new Context());
        self::assertSame(0, IssueBuffer::getErrorCount());

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedHtml - src' . DIRECTORY_SEPARATOR . 'page.php:3:');
        $this->analyzeFile($src, new Context());
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     * @psalm-pure
     */
    public static function providerDirectoriesAPluginLeavesOutOfTheTaintAnalysis(): iterable
    {
        $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;

        yield 'absolute' => [$root . 'tests'];
        yield 'with a separator at the end' => [$root . 'tests' . DIRECTORY_SEPARATOR];
        yield 'relative to the config' => ['tests'];
        yield 'next to those of the config' => [
            $root . 'tests',
            '<taintAnalysis><ignoreFiles><directory name="docs" /></ignoreFiles></taintAnalysis>',
        ];
    }

    #[RequiresOperatingSystem('^(?!WIN)')]
    public function testAPluginLeavesOutTheDirectoryItsPathLeadsTo(): void
    {
        $root = (string) realpath(sys_get_temp_dir()) . '/psalm_ignored_taints_' . uniqid();
        foreach (['/docs', '/src', '/tests/inner'] as $directory) {
            mkdir($root . $directory, 0777, true);
        }
        file_put_contents($root . '/page.php', '<?php');
        symlink($root . '/tests/inner', $root . '/suite');

        $ignored = [
            '../' . basename($root) . '/tests/' => ['docs', 'tests', 'tests/inner'],
            'src/../tests' => ['docs', 'tests', 'tests/inner'],
            '*/inner' => ['docs', 'tests/inner'],
            'suite/..' => ['docs', 'tests', 'tests/inner'],
            'suite/../../src' => ['docs', 'src'],
            'missing' => ['docs'],
            'missing/..' => ['docs'],
        ];
        $xml = '<?xml version="1.0"?>
            <psalm>
                <taintAnalysis><ignoreFiles><directory name="docs" /></ignoreFiles></taintAnalysis>
            </psalm>';

        try {
            foreach ($ignored as $path => $expected) {
                $config = TestConfig::loadFromXML($root, $xml);
                $copy = clone $config;
                $config->ignoreTaintsInDirectory($path);

                self::assertSame($expected, self::getIgnoredTaintDirectories($config, $root), $path);
                self::assertSame(['docs'], self::getIgnoredTaintDirectories($copy, $root), $path);
            }

            foreach (['', 'page.php'] as $path) {
                $config = TestConfig::loadFromXML($root, $xml);
                try {
                    $config->ignoreTaintsInDirectory($path);
                    self::fail('Expected a ConfigException for "' . $path . '"');
                } catch (ConfigException $e) {
                    self::assertStringEndsWith($path . ' is not a directory', $e->getMessage());
                }
            }
        } finally {
            unlink($root . '/suite');
            unlink($root . '/page.php');
            foreach (['/tests/inner', '/tests', '/src', '/docs', ''] as $directory) {
                rmdir($root . $directory);
            }
        }
    }

    public function testAPluginLeavesOutADirectoryIfThatOfTheConfigIsRelative(): void
    {
        $config = TestConfig::loadFromXML(dirname(__DIR__, 2), '<?xml version="1.0"?><psalm></psalm>');
        $config->base_dir = '.';
        $config->ignoreTaintsInDirectory('tests');

        self::assertFalse($config->trackTaintsInPath(__FILE__));
        self::assertTrue($config->trackTaintsInPath((string) realpath('src') . DIRECTORY_SEPARATOR . 'page.php'));
    }

    /**
     * @return list<string>
     * @psalm-pure
     */
    private static function getIgnoredTaintDirectories(Config $config, string $root): array
    {
        $ignored = [];
        foreach (['', 'docs', 'src', 'tests', 'tests/inner'] as $directory) {
            if (!$config->trackTaintsInPath($root . '/' . $directory . '/a.php')) {
                $ignored[] = $directory;
            }
        }

        return $ignored;
    }

    public function testACallFromAFileTheTaintAnalysisIgnoresDoesntAnalyzeTheInheritedMethodAgain(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                    <taintAnalysis>
                        <ignoreFiles>
                            <directory name="tests" />
                        </ignoreFiles>
                    </taintAnalysis>
                </psalm>',
            ),
        );
        $this->project_analyzer->trackTaintedInputs();
        $this->project_analyzer->getCodebase()->reportUnusedVariables();

        $handler = new class implements AfterExpressionAnalysisInterface {
            public static int $analyses_of_the_body = 0;

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                $expr = $event->getExpr();

                if ($expr instanceof FuncCall && $expr->name instanceof Name
                    && $expr->name->toLowerString() === 'strtolower'
                ) {
                    self::$analyses_of_the_body++;
                }

                return null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($handler::class);
        $codebase->config->initializePlugins($this->project_analyzer);

        // the separator the project directories use, so the paths match them on Windows too
        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $tests = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR;
        $this->addFile($src . 'Base.php', '<?php
            class Base {
                public string $name = "";

                public function setName(string $name): string {
                    $this->name = strtolower($name);

                    return $this->name;
                }
            }
        ');
        $this->addFile($tests . 'ChildInATest.php', '<?php
            class ChildInATest extends Base {
                public function rename(string $name): string {
                    return $this->setName($name);
                }
            }
        ');
        $this->addFile($src . 'ChildInTheProject.php', '<?php
            class ChildInTheProject extends Base {
                public function rename(string $name): string {
                    return $this->setName($name);
                }
            }
        ');

        $this->analyzeFile($tests . 'ChildInATest.php', new Context());
        self::assertSame(0, $handler::$analyses_of_the_body);

        $this->analyzeFile($src . 'ChildInTheProject.php', new Context());
        self::assertSame(1, $handler::$analyses_of_the_body);
    }

    /**
     * A config of the project of this repository, which tests often use, without TestConfig loading only the
     * extension stubs a test uses
     */
    private function getProjectAnalyzerWithAConfigOfThisRepository(string $php_version): ProjectAnalyzer
    {
        $config = Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm errorLevel="1">
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );
        $config->throw_exception = true;

        $project_analyzer = $this->getProjectAnalyzerWithConfig($config);
        $project_analyzer->setPhpVersion($php_version, 'tests');

        return $project_analyzer;
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     * @psalm-pure
     */
    public static function providerStubsOfTheExtensionsTheCodeUses(): array
    {
        return [
            'class' => ['function f(Redis $r): void {}', ['redis'], ['mongodb']],
            'class of a docblock' => ['/** @param Redis $r */ function f($r): void {}', ['redis'], []],
            'function' => ['xdebug_get_code_coverage();', ['xdebug'], ['redis']],
            'function from a namespace' => ['namespace A; xdebug_get_code_coverage();', ['xdebug'], []],
            'constant' => ['echo ZSTD_COMPRESS_LEVEL_DEFAULT;', ['zstd'], ['redis']],
            'imported constant' => [
                'namespace A; use const ZSTD_COMPRESS_LEVEL_DEFAULT as LEVEL; echo LEVEL;',
                ['zstd'],
                [],
            ],
            'constant of a define()' => ['echo PGSQL_CONNECT_FORCE_NEW;', ['pgsql'], []],
            'class a builtin function returns' => ['$db = mysqli_connect("localhost");', ['mysqli'], []],
            'parent class' => ['final class Db extends PDO {}', ['pdo'], []],
            'class named as its extension in a string' => ['$class = "mysqli"; new $class();', ['mysqli'], []],
            'lowercase class in a string' => ['$class = "redis"; new $class();', ['redis'], []],
            'class in a string' => ['$class = "Redis"; new $class();', ['redis'], ['mongodb']],
            'qualified class in a string' => ['$class = "\\\\MongoDB\\\\Driver\\\\Query";', ['mongodb'], ['redis']],
            'method in a string' => ['$method = "PDO::connect";', ['pdo'], ['redis']],
            'function in a string' => ['call_user_func("xdebug_get_code_coverage");', ['xdebug'], []],
            'text naming a class' => ['echo "use Redis here";', [], ['redis']],
            'interface' => ['abstract class Key implements Ds\\Hashable {}', ['ds'], []],
            'parent interface' => ['interface Key extends Ds\\Hashable {}', ['ds'], []],
            'nothing' => ['echo 1;', [], ['redis', 'mongodb', 'xdebug', 'zstd', 'mysqli', 'pgsql']],
        ];
    }

    /**
     * @param list<string> $loaded
     * @param list<string> $not_loaded
     */
    #[DataProvider('providerStubsOfTheExtensionsTheCodeUses')]
    public function testStubsOfTheExtensionsTheCodeUses(string $code, array $loaded, array $not_loaded): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithAConfigOfThisRepository('8.4');
        $config = $this->project_analyzer->getConfig();
        $codebase = $this->project_analyzer->getCodebase();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php ' . $code);
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();
        $config->visitStubFiles($codebase);

        foreach ($loaded as $extension) {
            $this->assertContains(self::getExtensionStubPath($extension), $config->internal_stubs);
        }
        foreach ($not_loaded as $extension) {
            $this->assertNotContains(self::getExtensionStubPath($extension), $config->internal_stubs);
        }
    }

    /**
     * @return array<string, array{string, bool}>
     * @psalm-pure
     */
    public static function providerStubsOfTheExtensionsADependencyUses(): array
    {
        return [
            'constant' => ['final class Dependency { const CLASSES = ["Redis"]; }', true],
            'none' => ['final class Dependency {}', false],
            'body of a trait' => [
                'trait Dependency { public function connect(): void { $class = "Redis"; new $class(); } }',
                true,
            ],
            'signature' => ['final class Dependency { public function get(): Redis { return new Redis(); } }', true],
        ];
    }

    #[DataProvider('providerStubsOfTheExtensionsADependencyUses')]
    public function testStubsOfTheExtensionsADependencyUses(string $code, bool $loaded): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithAConfigOfThisRepository('8.4');
        $config = $this->project_analyzer->getConfig();
        $codebase = $this->project_analyzer->getCodebase();

        $file_path = implode(DIRECTORY_SEPARATOR, [(string) getcwd(), 'vendor', 'acme', 'dependency.php']);
        $this->addFile($file_path, '<?php ' . $code);
        $codebase->scanner->addFilesToDeepScan([$file_path => $file_path]);
        $codebase->scanFiles();
        $config->visitStubFiles($codebase);

        $this->assertSame($loaded, in_array(self::getExtensionStubPath('redis'), $config->internal_stubs, true));
    }

    /**
     * The language server visits the stubs once, before the code it sees changing uses an extension
     */
    public function testLanguageServerLoadsTheStubOfEveryExtension(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithAConfigOfThisRepository('8.4');
        $config = $this->project_analyzer->getConfig();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->language_server = true;

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php echo 1;');
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();
        $config->visitStubFiles($codebase);

        $this->assertContains(self::getExtensionStubPath('redis'), $config->internal_stubs);
        $this->assertContains(self::getExtensionStubPath('mongodb'), $config->internal_stubs);
    }

    /**
     * disableExtensions is deprecated: the stub of an extension the code uses is loaded
     */
    public function testStubOfADisabledExtensionIsLoaded(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <disableExtensions>
                        <extension name="redis" />
                    </disableExtensions>
                </psalm>',
            ),
        );
        $config = $this->project_analyzer->getConfig();
        $codebase = $this->project_analyzer->getCodebase();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php function f(Redis $r, Decimal\\Decimal $d): void {}');
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();
        $config->visitStubFiles($codebase);

        $this->assertContains(self::getExtensionStubPath('redis'), $config->internal_stubs);
        $this->assertContains(self::getExtensionStubPath('decimal'), $config->internal_stubs);
    }

    /**
     * @psalm-pure
     */
    private static function getExtensionStubPath(string $extension): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'extensions'
            . DIRECTORY_SEPARATOR . $extension . '.phpstub';
    }

    /**
     * @return array<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function providerSinksOfExtensionsComposerJsonDoesntRequire(): array
    {
        return [
            'PDO::query' => ['PDO $pdo', '$pdo->query($input)', 'TaintedSql'],
            'PDO::exec' => ['PDO $pdo', '$pdo->exec($input)', 'TaintedSql'],
            'PDO::prepare' => ['PDO $pdo', '$pdo->prepare($input)', 'TaintedSql'],
            'PDOStatement::fetchObject' => ['PDOStatement<*> $s', '$s->fetchObject($input)', 'TaintedCallable'],
            'mysqli::execute_query' => ['mysqli $db', '$db->execute_query($input)', 'TaintedSql'],
            'mysqli_execute_query' => ['mysqli $db', 'mysqli_execute_query($db, $input)', 'TaintedSql'],
            'mysqli_result::fetch_object' => ['mysqli_result<*> $r', '$r->fetch_object($input)', 'TaintedCallable'],
            'mysqli_fetch_object' => ['mysqli_result<*> $r', 'mysqli_fetch_object($r, $input)', 'TaintedCallable'],
            // a value in a string literal of the query keeps the taint of what can end it
            'DOMXPath::query in a string literal'
                => ['DOMXPath $x', '$x->query("//u[@id=\'" . $input . "\']")', 'TaintedXpath'],
            'DOMXPath::evaluate in a string literal'
                => ['DOMXPath $x', '$x->evaluate("//u[@id=\'" . $input . "\']")', 'TaintedXpath'],
            'SimpleXMLElement::xpath in a string literal'
                => ['SimpleXMLElement $x', '$x->xpath("//u[@id=\'" . $input . "\']")', 'TaintedXpath'],
            'SoapClient::__setLocation' => ['SoapClient $c', '$c->__setLocation($input)', 'TaintedSSRF'],
            'MongoDB\\Driver\\Query::__construct'
                => ['', 'new MongoDB\\Driver\\Query(json_decode($input, true))', 'TaintedNosql'],
            'MongoDB\\Driver\\Command::__construct'
                => ['', 'new MongoDB\\Driver\\Command(json_decode($input, true))', 'TaintedNosql'],
            'MongoDB\\Driver\\BulkWrite::insert'
                => ['MongoDB\\Driver\\BulkWrite $w', '$w->insert(json_decode($input, true))', 'TaintedNosql'],
            'MongoDB\\Driver\\BulkWrite::update'
                => ['MongoDB\\Driver\\BulkWrite $w', '$w->update([], json_decode($input, true))', 'TaintedNosql'],
            'MongoDB\\Driver\\BulkWrite::delete'
                => ['MongoDB\\Driver\\BulkWrite $w', '$w->delete(json_decode($input, true))', 'TaintedNosql'],
        ];
    }

    /**
     * The extensions of these sinks, which the composer.json of this repository doesn't require, may also be missing
     * from the PHP running the tests
     */
    #[DataProvider('providerSinksOfExtensionsComposerJsonDoesntRequire')]
    public function testSinksOfExtensionsComposerJsonDoesntRequire(string $param, string $call, string $error): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithAConfigOfThisRepository('8.4');
        $this->project_analyzer->getConfig()->declared_extensions = null;
        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /**
                 * ' . ($param === '' ? '' : '@param ' . $param) . '
                 * @psalm-suppress ArgumentTypeCoercion, MixedArgument, PossiblyUnusedReturnValue, UnusedFunctionCall
                 */
                function run(' . str_replace('<*>', '', $param) . '): void {
                    $input = $_GET["input"] ?? "";
                    if (!is_string($input)) {
                        return;
                    }
                    ' . $call . ';
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^' . $error . '\b/');

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * The code names only its own class, whose parent is the one of the extension
     */
    public function testSinkOfTheParentOfAClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithAConfigOfThisRepository('8.4');
        $this->project_analyzer->getConfig()->declared_extensions = null;
        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class Db extends PDO {}

                /** @psalm-suppress PossiblyUnusedReturnValue, UnusedMethodCall */
                function run(Db $db): void {
                    $input = $_GET["input"] ?? "";
                    if (is_string($input)) {
                        $db->query($input);
                    }
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^TaintedSql\b/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testClassOfAnExtensionComposerJsonDoesntRequire(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithAConfigOfThisRepository('8.4');

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function connect(): Redis {
                    return new Redis();
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32'
                . ' - Redis is part of the ext-redis extension',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testClassOfAnExtensionComposerJsonDoesntRequireBeforeItsPhpVersion(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithAConfigOfThisRepository('8.1');

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function connect(): object {
                    return Pdo\\Sqlite::connect("sqlite::memory:");
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:28 - Pdo\\Sqlite is not defined for the'
                . ' analysed PHP version 8.1 (it was introduced in PHP 8.4)',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testFetchOfAPdoStatementComposerJsonDoesntRequire(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithAConfigOfThisRepository('8.4');
        $this->project_analyzer->getConfig()->declared_extensions = null;

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                $statement = (new PDO("sqlite::memory:"))->query("SELECT 1");
                $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('array<string, null|resource|scalar>|false', $context->vars_in_scope['$row']->getId());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     * @psalm-pure
     */
    public static function providerInvalidCustomTaintsOfTheConfig(): array
    {
        return [
            'the name of a built-in taint' => ['<taint name="html" />', 'has the name of a built-in taint'],
            'pii added to an alias' => [
                '<taint name="pii"><alias name="input" /></taint>',
                'has the name of a built-in taint',
            ],
            'no taint' => ['<taint name="none" />', 'can\'t be named "none"'],
            'not a word' => ['<taint name="~html" />', 'Invalid custom taint name'],
            'declared twice' => ['<taint name="a" /><taint name="a" />', 'is declared twice'],
            'added to a built-in kind' => [
                '<taint name="a"><alias name="html" /></taint>',
                'can only be added to an alias of built-in taints',
            ],
        ];
    }

    #[DataProvider('providerInvalidCustomTaintsOfTheConfig')]
    public function testInvalidCustomTaintsOfTheConfig(string $taints, string $error): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($error);

        Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <taintAnalysis>
                    <taints>' . $taints . '</taints>
                </taintAnalysis>
            </psalm>',
        );
    }

    public function testCustomTaintsOfTheConfigThatBecameBuiltInGiveWarnings(): void
    {
        $config = Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <taintAnalysis>
                    <taints>
                        <taint name="pii" />
                        <taint name="log" />
                        <taint name="tenant_id" />
                    </taints>
                </taintAnalysis>
            </psalm>',
        );

        $this->assertSame(['tenant_id' => []], $config->custom_taints);
        $this->assertSame(
            [
                'The taint "pii" is built-in: remove its declaration from <taintAnalysis><taints> in the config',
                'The taint "log" is built-in: remove its declaration from <taintAnalysis><taints> in the config',
            ],
            array_values(array_filter(
                $config->config_warnings,
                static fn(string $warning): bool => str_starts_with($warning, 'The taint '),
            )),
        );
    }

    public function testGlobals(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <globals>
                        <var name="glob1" type="string" />
                        <var name="glob2" type="array{str:string}" />
                        <var name="glob3" type="ns\Clazz" />
                        <var name="glob4" type="string|null" />
                        <var name="_GET" type="array{str:string}" />
                    </globals>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace {
                    ord($glob1);
                    ord($glob2["str"]);
                    $glob3->func();
                    ord($_GET["str"]);

                    assert($glob4 !== null);
                    ord($glob4);

                    function example1(): void {
                        global $glob1, $glob2, $glob3, $glob4;
                        ord($glob1);
                        ord($glob2["str"]);
                        $glob3->func();
                        // the function can be called before the assert above: $glob4 has its declared type
                        ord($glob4 ?? "");
                        ord($_GET["str"]);
                    }

                    $z = $glob1;
                    $z = 0;
                    error_reporting($z);

                    $old = $_GET["str"];
                    $_GET["str"] = 0;
                    error_reporting($_GET["str"]);
                    $_GET["str"] = $old;

                    function example2(): void {
                        global $z, $glob2, $glob3;
                        error_reporting($z);
                        ord($glob2["str"]);
                        $glob3->func();
                        ord($_GET["str"]);
                    }
                }
                namespace ns {
                    ord($glob1);
                    ord($glob2["str"]);
                    $glob3->func();
                    ord($_GET["str"]);

                    class Clazz {
                        public function func(): void {}
                    }

                    function example3(): void {
                        global $glob1, $glob2, $glob3;
                        ord($glob1);
                        ord($glob2["str"]);
                        $glob3->func();
                        ord($_GET["str"]);
                    }
                }
                namespace ns2 {
                    /** @psalm-suppress InvalidGlobal */
                    global $glob1, $glob2, $glob3;
                    ord($glob1);
                    ord($glob2["str"]);
                    $glob3->func();
                }
                namespace {
                    ord($glob1 ?: "str");
                    ord($_GET["str"] ?? "str");

                    function example4(): void {
                        global $glob1;
                        ord($glob1 ?: "str");
                        ord($_GET["str"] ?? "str");
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function providerGlobalTypeOverFileScope(): iterable
    {
        yield 'coalesceAssignInFunction' => [
            'int|null',
            '$x = null;
            function f(): void {
                global $x;
                $x ??= 1;
            }',
            null,
        ];
        yield 'methodCallInFunction' => [
            'Foo',
            '$x = null;
            function f(): void {
                global $x;
                $x->test();
            }',
            null,
        ];
        yield 'fileScopeKeepsAssignedType' => [
            'Foo',
            '$x = null;
            $x->test();',
            'NullReference',
        ];
        yield 'globalAtFileScopeKeepsAssignedType' => [
            'Foo',
            '$x = null;
            /** @psalm-suppress InvalidGlobal */
            global $x;
            $x->test();',
            'NullReference',
        ];
        yield 'globalAtFileScopeReadsDeclaredTypeAfterCall' => [
            'Foo|null',
            'function clearX(): void {
                global $x;
                $x = null;
            }
            $x = new Foo();
            /** @psalm-suppress InvalidGlobal */
            global $x;
            clearX();
            $x->test();',
            'PossiblyNullReference',
        ];
        yield 'assignmentInFunctionWins' => [
            'Foo',
            'function f(): void {
                global $x;
                $x = null;
                $x->test();
            }',
            'NullReference',
        ];
        yield 'inlineVarWins' => [
            'Foo',
            'function f(): void {
                /** @var Foo|null */
                global $x;
                $x->test();
            }',
            'PossiblyNullReference',
        ];
    }

    #[DataProvider('providerGlobalTypeOverFileScope')]
    public function testGlobalTypeOverFileScope(string $type, string $code, ?string $error): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <globals>
                        <var name="x" type="' . $type . '" />
                    </globals>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class Foo {
                public function test(): void {}
            }
            ' . $code,
        );

        if ($error !== null) {
            $this->expectException(CodeException::class);
            $this->expectExceptionMessage($error . ' - ');
        }

        $this->analyzeFile($file_path, new Context());
    }

    public function testIgnoreExceptions(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm checkForThrowsDocblock="true" checkForThrowsInGlobalScope="true">
                    <ignoreExceptions>
                        <class name="Exc1" />
                        <class name="Exc2" onlyGlobalScope="true" />
                        <classAndDescendants name="Exc3" />
                        <classAndDescendants name="Exc4" onlyGlobalScope="true" />
                        <classAndDescendants name="Exc5" />
                    </ignoreExceptions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class Exc1 extends Exception {}
                /** 
                 * @throws Exc1
                 *  @psalm-mutation-free 
                 */
                function throwsExc1(): void {}

                class Exc2 extends Exception {}
                /** @throws Exc2 */
                function throwsExc2(): void {}

                class Exc3 extends Exception {}
                /** @throws Exc3 */
                function throwsExc3(): void {}

                class Exc4 extends Exception {}
                /** @throws Exc4 */
                function throwsExc4(): void {}

                interface Exc5 {}
                interface Exc6 extends Exc5 {}
                /**
                 * @psalm-suppress InvalidThrow
                 * @throws Exc6
                 */
                function throwsExc6() : void {}

                throwsExc1();
                throwsExc2();
                throwsExc3();
                throwsExc4();
                throwsExc6();

                function example() : void {
                    throwsExc6();
                    throwsExc1();
                    throwsExc3();
                    throwsExc6();
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testNotIgnoredException(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MissingThrowsDocblock');

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm checkForThrowsDocblock="true" checkForThrowsInGlobalScope="true">
                    <ignoreExceptions>
                        <class name="Exc1" />
                        <class name="Exc2" onlyGlobalScope="true" />
                        <classAndDescendants name="Exc3" />
                        <classAndDescendants name="Exc4" onlyGlobalScope="true" />
                    </ignoreExceptions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class Exc2 extends Exception {}

                function example() : void {
                    throw new Exc2();
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testGetPossiblePsr4Path(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $classloader = new ClassLoader();
        $classloader->addPsr4(
            'Psalm\\',
            [
                dirname(__DIR__, 2)
                    . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR
                    . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR
                    . 'src' . DIRECTORY_SEPARATOR . 'Psalm',
            ],
        );

        $classloader->addPsr4(
            'Psalm\\Tests\\',
            [
                dirname(__DIR__, 2)
                    . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR
                    . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR
                    . 'tests',
            ],
        );

        $config->setComposerClassLoader([$classloader]);

        $this->assertSame(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Psalm' . DIRECTORY_SEPARATOR . 'Foo.php',
            $config->getPotentialComposerFilePathForClassLike('Psalm\\Foo'),
        );

        $this->assertSame(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'Foo.php',
            $config->getPotentialComposerFilePathForClassLike('Psalm\\Tests\\Foo'),
        );
    }

    public function testTakesPhpVersionFromConfigFile(): void
    {
        $cfg = Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?><psalm phpVersion="7.1"></psalm>',
        );
        $this->assertSame('7.1', $cfg->getPhpVersion());
    }

    public function testReadsComposerJsonForPhpVersion(): void
    {

        $root = __DIR__ . '/../fixtures/ComposerPhpVersion';
        $cfg = Config::loadFromXML($root, "<?xml version=\"1.0\"?><psalm></psalm>");
        $this->assertSame('7.2', $cfg->getPhpVersion());

        $cfg = Config::loadFromXML($root, "<?xml version=\"1.0\"?><psalm phpVersion='8.0'></psalm>");
        $this->assertSame('8.0', $cfg->getPhpVersion());
    }

    public function testReadsThePhp64bitRequirementOfComposerJsonForPhpVersion(): void
    {
        $root = __DIR__ . '/../fixtures/ComposerPhp64bitVersion';
        $cfg = Config::loadFromXML($root, "<?xml version=\"1.0\"?><psalm></psalm>");
        $this->assertSame('8.1', $cfg->getPhpVersion());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerConfigDirectories(): iterable
    {
        yield 'next to composer.json' => [''];
        yield 'in a subdirectory' => ['/build'];
        yield 'two levels below' => ['/ci/psalm'];
    }

    #[DataProvider('providerConfigDirectories')]
    public function testReadsTheComposerJsonOfTheProjectWhereverTheConfigIs(string $config_dir): void
    {
        $root = TemporaryDirectory::create('PsalmConfigDirectory_');

        try {
            foreach (['/ci/psalm', '/build', '/lib/composer', '/packages/a/src'] as $dir) {
                mkdir($root . $dir, 0777, true);
            }
            file_put_contents(
                $root . '/composer.json',
                '{"config": {"vendor-dir": "lib"}, "require": {"php": "^8.1", "ext-redis": "*", "doctrine/orm": "^3"}}',
            );
            file_put_contents(
                $root . '/lib/composer/installed.json',
                self::providerLibraryPlugins()['installedPackageDeclaringAPlugin'][0]['vendor/composer/installed.json'],
            );
            file_put_contents($root . '/packages/a/composer.json', '{"require": {"php": "^8.3", "ext-pdo": "*"}}');

            $config = Config::loadFromXML($root . $config_dir, '<?xml version="1.0"?><psalm></psalm>');

            $this->assertSame('8.1', $config->getPhpVersion());
            $this->assertSame(8_01_00, $config->lowest_composer_php_version_id);
            $this->assertSame(
                ['Webmozart\Assert\PsalmPlugin', 'Weirdan\DoctrinePsalmPlugin\Plugin'],
                array_map(static fn(array $plugin): string => $plugin['class'], $config->getPluginClasses()),
            );
            $this->assertTrue($config->php_extensions['redis']);
            $this->assertSame(['redis' => true], $config->getDeclaredExtensionsOf($root . '/src/a.php'));
            $this->assertSame(['pdo' => true], $config->getDeclaredExtensionsOf($root . '/packages/a/src/a.php'));
            $this->assertSame(8_03_00, $config->getLowestComposerPhpVersionIdOf($root . '/packages/a/src/a.php'));
        } finally {
            Config::removeCacheDirectory($root);
        }
    }

    public function testReadsTheComposerJsonAboveAConfigWithARelativePath(): void
    {
        $root = TemporaryDirectory::create('PsalmConfigDirectory_');
        $cwd = (string) getcwd();

        try {
            mkdir($root . '/build');
            file_put_contents($root . '/composer.json', '{"require": {"php": "^8.1"}}');
            file_put_contents($root . '/build/psalm.xml', '<?xml version="1.0"?><psalm></psalm>');
            chdir($root);

            $config = Config::loadFromXMLFile('build/psalm.xml', __DIR__);

            $this->assertSame('8.1', $config->getPhpVersion());
        } finally {
            chdir($cwd);
            Config::removeCacheDirectory($root);
        }
    }

    public function testReadsTheComposerJsonOfTheConfigDirectoryBeforeTheOneAbove(): void
    {
        $root = TemporaryDirectory::create('PsalmConfigDirectory_');

        try {
            mkdir($root . '/package');
            file_put_contents($root . '/composer.json', '{"require": {"php": "^8.1"}}');
            file_put_contents($root . '/package/composer.json', '{"require": {"php": "^8.3"}}');

            $config = Config::loadFromXML($root . '/package', '<?xml version="1.0"?><psalm></psalm>');

            $this->assertSame('8.3', $config->getPhpVersion());
        } finally {
            Config::removeCacheDirectory($root);
        }
    }

    public function testIgnoresRequirementsThatAreNotAMap(): void
    {
        $root = TemporaryDirectory::create('PsalmConfigDirectory_');

        try {
            file_put_contents($root . '/composer.json', '{"require": "x", "require-dev": "y"}');

            $config = Config::loadFromXML($root, '<?xml version="1.0"?><psalm></psalm>');

            $this->assertSame([], $config->getPluginClasses());
            $this->assertSame([], $config->declared_extensions);
        } finally {
            Config::removeCacheDirectory($root);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerInvalidComposerJson(): iterable
    {
        yield 'not JSON' => ['{', 'Syntax error'];
        yield 'invalid PHP version' => [
            '{"require": {"php": "not a version"}}',
            'Could not parse version constraint',
        ];
    }

    #[DataProvider('providerInvalidComposerJson')]
    public function testNamesAnInvalidComposerJson(string $composer_json, string $cause): void
    {
        $root = TemporaryDirectory::create('PsalmConfigDirectory_');

        try {
            file_put_contents($root . '/composer.json', $composer_json);

            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessageMatches(
                '~^Invalid composer\.json at ' . preg_quote($root, '~') . '.*: ' . $cause . '~',
            );

            Config::loadFromXML($root, '<?xml version="1.0"?><psalm></psalm>');
        } finally {
            Config::removeCacheDirectory($root);
        }
    }

    public function testReadsComposerJsonForPhp86Version(): void
    {
        $root = __DIR__ . '/../fixtures/ComposerPhp86Version';
        $cfg = Config::loadFromXML($root, "<?xml version=\"1.0\"?><psalm></psalm>");
        $php_version = (string) $cfg->getPhpVersion();
        $this->assertSame('8.6', $php_version);

        $project_analyzer = $this->getProjectAnalyzerWithConfig($cfg);
        $project_analyzer->setPhpVersion($php_version, 'composer');
        $this->assertSame(8_06_00, $project_analyzer->getCodebase()->analysis_php_version_id);
    }

    public function testRejectsUnreleasedPhpVersion(): void
    {
        $project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(dirname(__DIR__, 2), '<?xml version="1.0"?><psalm></psalm>'),
        );

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('is either not supported or doesn\'t exist');
        $project_analyzer->setPhpVersion('8.7', 'tests');
    }

    /**
     * @return array<string, array{array<string, string>, string, list<string>}>
     * @psalm-pure
     */
    public static function providerLibraryPlugins(): array
    {
        $webmozart_assert = '{"packages": [{"name": "webmozart/assert", "extra": {"psalm": {"pluginClass": '
            . '"Webmozart\\\\Assert\\\\PsalmPlugin"}}}]}';

        return [
            'installedPackageDeclaringAPlugin' => [
                ['vendor/composer/installed.json' => $webmozart_assert],
                '<psalm></psalm>',
                ['Webmozart\Assert\PsalmPlugin'],
            ],
            'customVendorDir' => [
                [
                    'composer.json' => '{"config": {"vendor-dir": "lib"}}',
                    'lib/composer/installed.json' => $webmozart_assert,
                ],
                '<psalm></psalm>',
                ['Webmozart\Assert\PsalmPlugin'],
            ],
            'absoluteVendorDir' => [
                [
                    'composer.json' => '{"config": {"vendor-dir": "%root%/lib"}}',
                    'lib/composer/installed.json' => $webmozart_assert,
                ],
                '<psalm></psalm>',
                ['Webmozart\Assert\PsalmPlugin'],
            ],
            'numericVendorDir' => [
                [
                    'composer.json' => '{"config": {"vendor-dir": 7}}',
                    '7/composer/installed.json' => $webmozart_assert,
                ],
                '<psalm></psalm>',
                ['Webmozart\Assert\PsalmPlugin'],
            ],
            'vendorDirOfOtherProject' => [
                [
                    'composer.json' => '{"config": {"vendor-dir": "lib"}}',
                    'vendor/composer/installed.json' => $webmozart_assert,
                ],
                '<psalm></psalm>',
                [],
            ],
            'alreadyEnabled' => [
                ['vendor/composer/installed.json' => $webmozart_assert],
                '<psalm><plugins><pluginClass class="\webmozart\assert\PsalmPlugin"/></plugins></psalm>',
                ['\webmozart\assert\PsalmPlugin'],
            ],
            'otherPluginEnabled' => [
                ['vendor/composer/installed.json' => $webmozart_assert],
                '<psalm><plugins><pluginClass class="Psalm\PhpUnitPlugin\Plugin"/></plugins></psalm>',
                ['Psalm\PhpUnitPlugin\Plugin', 'Webmozart\Assert\PsalmPlugin'],
            ],
            'disabled' => [
                ['vendor/composer/installed.json' => $webmozart_assert],
                '<psalm loadLibraryPlugins="false"></psalm>',
                [],
            ],
            'packageVersionWithoutAPlugin' => [
                ['vendor/composer/installed.json' => '{"packages": [{"name": "webmozart/assert"}]}'],
                '<psalm></psalm>',
                [],
            ],
            'otherPackageDeclaringAPlugin' => [
                [
                    'vendor/composer/installed.json' => '{"packages": [{"name": "psalm/plugin-phpunit", "extra": '
                        . '{"psalm": {"pluginClass": "Psalm\\\\PhpUnitPlugin\\\\Plugin"}}}]}',
                ],
                '<psalm></psalm>',
                [],
            ],
            'pluginClassNotAString' => [
                [
                    'vendor/composer/installed.json' => '{"packages": [{"name": "webmozart/assert", "extra": '
                        . '{"psalm": {"pluginClass": 1}}}]}',
                ],
                '<psalm></psalm>',
                [],
            ],
            'packageNotAnObject' => [
                ['vendor/composer/installed.json' => '{"packages": [1]}'],
                '<psalm></psalm>',
                [],
            ],
            'packagesNotAList' => [
                ['vendor/composer/installed.json' => '{"packages": 1}'],
                '<psalm></psalm>',
                [],
            ],
            'withoutPackages' => [
                ['vendor/composer/installed.json' => '{}'],
                '<psalm></psalm>',
                [],
            ],
            'malformedInstalledJson' => [
                ['vendor/composer/installed.json' => '{'],
                '<psalm></psalm>',
                [],
            ],
            'notInstalled' => [
                [],
                '<psalm></psalm>',
                [],
            ],
            'requiredPhpUnit' => [
                ['composer.json' => '{"require-dev": {"phpunit/phpunit": "^12"}}'],
                '<psalm></psalm>',
                ['Psalm\PhpUnitPlugin\Plugin'],
            ],
            'requiredMockery' => [
                ['composer.json' => '{"require-dev": {"mockery/mockery": "^1"}}'],
                '<psalm></psalm>',
                ['Psalm\MockeryPlugin\Plugin'],
            ],
            'requiredSymfony' => [
                ['composer.json' => '{"require": {"symfony/framework-bundle": "^7"}}'],
                '<psalm></psalm>',
                ['Psalm\SymfonyPsalmPlugin\Plugin'],
            ],
            'requiredSymfonyComponent' => [
                ['composer.json' => '{"require": {"symfony/console": "^7"}}'],
                '<psalm></psalm>',
                ['Psalm\SymfonyPsalmPlugin\Plugin'],
            ],
            'requiredSymfonyAi' => [
                ['composer.json' => '{"require": {"symfony/ai-platform": "^1"}}'],
                '<psalm></psalm>',
                ['Psalm\SymfonyPsalmPlugin\Plugin'],
            ],
            'requiredSymfonyPolyfill' => [
                ['composer.json' => '{"require": {"symfony/polyfill-mbstring": "^1"}}'],
                '<psalm></psalm>',
                [],
            ],
            'requiredDoctrineOrm' => [
                ['composer.json' => '{"require": {"doctrine/orm": "^3"}}'],
                '<psalm></psalm>',
                ['Weirdan\DoctrinePsalmPlugin\Plugin'],
            ],
            'requiredDoctrineDbal' => [
                ['composer.json' => '{"require": {"doctrine/dbal": "^4"}}'],
                '<psalm></psalm>',
                ['Weirdan\DoctrinePsalmPlugin\Plugin'],
            ],
            'requiredSeveralDoctrineLibraries' => [
                [
                    'composer.json' => '{"require": {"doctrine/orm": "^3", "doctrine/dbal": "^4", '
                        . '"doctrine/collections": "^2", "doctrine/persistence": "^4"}}',
                ],
                '<psalm></psalm>',
                ['Weirdan\DoctrinePsalmPlugin\Plugin'],
            ],
            'requiredLaravel' => [
                ['composer.json' => '{"require": {"laravel/framework": "^12"}}'],
                '<psalm></psalm>',
                ['Psalm\LaravelPlugin\Plugin'],
            ],
            'requiredTestbench' => [
                ['composer.json' => '{"require-dev": {"orchestra/testbench": "^11"}}'],
                '<psalm></psalm>',
                ['Psalm\LaravelPlugin\Plugin'],
            ],
            'requiredLibrariesOfSeveralPlugins' => [
                [
                    'composer.json' => '{"require": {"laravel/framework": "^12", "psr/log": "^3"}, '
                        . '"require-dev": {"phpunit/phpunit": "^12"}}',
                    'vendor/composer/installed.json' => $webmozart_assert,
                ],
                '<psalm></psalm>',
                ['Webmozart\Assert\PsalmPlugin', 'Psalm\LaravelPlugin\Plugin', 'Psalm\PhpUnitPlugin\Plugin'],
            ],
            'requiredLibraryInAnotherCase' => [
                ['composer.json' => '{"require-dev": {"PHPUnit/PHPUnit": "^12"}}'],
                '<psalm></psalm>',
                ['Psalm\PhpUnitPlugin\Plugin'],
            ],
            'requiredLibraryInBothSections' => [
                [
                    'composer.json' => '{"require": {"mockery/mockery": "^1"}, '
                        . '"require-dev": {"mockery/mockery": "^1"}}',
                ],
                '<psalm></psalm>',
                ['Psalm\MockeryPlugin\Plugin'],
            ],
            'requiredLibraryOfAnEnabledPlugin' => [
                ['composer.json' => '{"require-dev": {"phpunit/phpunit": "^12"}}'],
                '<psalm><plugins><pluginClass class="\psalm\phpunitplugin\plugin"/></plugins></psalm>',
                ['\psalm\phpunitplugin\plugin'],
            ],
            'requiredLibraryDisabled' => [
                ['composer.json' => '{"require-dev": {"phpunit/phpunit": "^12"}}'],
                '<psalm loadLibraryPlugins="false"></psalm>',
                [],
            ],
            'requiredOtherLibraries' => [
                ['composer.json' => '{"require": {"monolog/monolog": "^3", "guzzlehttp/guzzle": "^7"}}'],
                '<psalm></psalm>',
                [],
            ],
        ];
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $expected_plugin_classes
     */
    #[DataProvider('providerLibraryPlugins')]
    public function testEnablesThePluginsOfInstalledLibraries(
        array $files,
        string $config_xml,
        array $expected_plugin_classes,
    ): void {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-library-plugins-');
        mkdir($root);
        // the root inside a JSON string, whose backslashes on Windows need escaping
        $json_root = substr(json_encode($root, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 1, -1);
        $dirs = [$root];
        $paths = [];
        foreach ($files as $path => $contents) {
            $path = $root . DIRECTORY_SEPARATOR . $path;
            for ($dir = dirname($path); !is_dir($dir); $dir = dirname($dir)) {
                $dirs[] = $dir;
            }
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, str_replace('%root%', $json_root, $contents));
            $paths[] = $path;
        }

        try {
            $config = Config::loadFromXML($root, '<?xml version="1.0"?>' . $config_xml);
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
            rsort($dirs);
            foreach ($dirs as $dir) {
                rmdir($dir);
            }
        }

        $this->assertSame(
            $expected_plugin_classes,
            array_map(static fn(array $plugin): string => $plugin['class'], $config->getPluginClasses()),
        );
    }

    /** Composer reads COMPOSER_VENDOR_DIR before the vendor-dir of composer.json */
    public function testEnablesThePluginsOfLibrariesInstalledInComposerVendorDir(): void
    {
        $work_dir = TemporaryDirectory::create('PsalmVendorDirPlugins_');
        mkdir($work_dir . '/deps/composer', 0777, true);
        mkdir($work_dir . '/proj/build', 0777, true);
        file_put_contents(
            $work_dir . '/deps/composer/installed.json',
            self::providerLibraryPlugins()['installedPackageDeclaringAPlugin'][0]['vendor/composer/installed.json'],
        );
        file_put_contents($work_dir . '/proj/composer.json', '{"config": {"vendor-dir": "lib"}}');
        $saved = getenv('COMPOSER_VENDOR_DIR');

        try {
            $plugins = [];
            foreach ([
                [$work_dir . '/deps', '/proj'],
                ['../deps', '/proj'],
                // relative to composer.json, not to the config file
                ['../deps', '/proj/build'],
            ] as [$vendor_dir, $config_dir]) {
                putenv('COMPOSER_VENDOR_DIR=' . $vendor_dir);
                $config = Config::loadFromXML($work_dir . $config_dir, '<?xml version="1.0"?><psalm></psalm>');
                $plugins[] = array_map(
                    static fn(array $plugin): string => $plugin['class'],
                    $config->getPluginClasses(),
                );
            }
        } finally {
            putenv($saved === false ? 'COMPOSER_VENDOR_DIR' : 'COMPOSER_VENDOR_DIR=' . $saved);
            Config::removeCacheDirectory($work_dir);
        }

        $this->assertSame(array_fill(0, 3, ['Webmozart\Assert\PsalmPlugin']), $plugins);
    }

    /** On Windows, an absolute path starts with a drive */
    public function testAutoloaderCanBeAnAbsolutePath(): void
    {
        $autoloader = realpath(dirname(__DIR__) . '/fixtures/stubs/custom_functions.phpstub');
        $this->assertNotFalse($autoloader);

        foreach ([$autoloader, str_replace('\\', '/', $autoloader)] as $path) {
            $config = Config::loadFromXML(__DIR__, '<?xml version="1.0"?><psalm autoloader="' . $path . '"></psalm>');
            $this->assertSame($autoloader, $config->autoloader);
        }
    }

    /**
     * Psalm's process defines Amp\async(), which Psalm's own dependency amphp/amp declares
     *
     * @return array<string, array{array<string, string>, bool}>
     * @psalm-pure
     */
    public static function providerPackageFunctions(): array
    {
        $amp = '{"name": "amphp/amp", "install-path": "../amphp/amp"}';

        return [
            'noComposerProject' => [[], false],
            'notRequired' => [
                ['composer.json' => '{"require": {}}', 'vendor/composer/installed.json' => '{"packages": []}'],
                false,
            ],
            'required' => [
                [
                    'composer.json' => '{"require": {"amphp/amp": "^3"}}',
                    'vendor/composer/installed.json' => '{"packages": [' . $amp . ']}',
                ],
                true,
            ],
            'requiredForDevelopment' => [
                [
                    'composer.json' => '{"require-dev": {"amphp/amp": "^3"}}',
                    'vendor/composer/installed.json' => '{"packages": [' . $amp . ']}',
                ],
                true,
            ],
            'requiredThroughAnotherPackage' => [
                [
                    'composer.json' => '{"require": {"acme/lib": "^1"}}',
                    'vendor/composer/installed.json' => '{"packages": [{"name": "acme/lib", '
                        . '"require": {"amphp/amp": "^3"}}, ' . $amp . ']}',
                ],
                true,
            ],
            'requiredThroughAReplacedName' => [
                [
                    'composer.json' => '{"require": {"acme/amp": "^1"}}',
                    'vendor/composer/installed.json' => '{"packages": [{"name": "acme/amp-fork", '
                        . '"replace": {"acme/amp": "*"}, "require": {"amphp/amp": "^3"}}, ' . $amp . ']}',
                ],
                true,
            ],
            'requiredWithACustomVendorDirectory' => [
                [
                    'composer.json' => '{"config": {"vendor-dir": "lib"}, "require": {"amphp/amp": "^3"}}',
                    'lib/composer/installed.json' => '{"packages": [' . $amp . ']}',
                ],
                true,
            ],
            'requiredOnlyThroughPsalm' => [
                [
                    'composer.json' => '{"require-dev": {"vimeo/psalm": "^7"}}',
                    'vendor/composer/installed.json' => '{"packages": [{"name": "vimeo/psalm", '
                        . '"require": {"amphp/amp": "^3"}}, ' . $amp . ']}',
                ],
                false,
            ],
            'requiredThroughAPsalmPlugin' => [
                [
                    'composer.json' => '{"require-dev": {"acme/psalm-plugin": "^1"}}',
                    'vendor/composer/installed.json' => '{"packages": [{"name": "acme/psalm-plugin", '
                        . '"require": {"vimeo/psalm": "^7"}}, {"name": "vimeo/psalm", '
                        . '"require": {"amphp/amp": "^3"}}, ' . $amp . ']}',
                ],
                false,
            ],
            'malformedInstalledJson' => [
                ['composer.json' => '{"require": {"amphp/amp": "^3"}}', 'vendor/composer/installed.json' => '{'],
                false,
            ],
        ];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('providerPackageFunctions')]
    public function testOnlyThePackagesTheProjectRequiresDefineFunctions(array $files, bool $defined): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-package-functions-');
        mkdir($root);
        $dirs = [$root];
        $paths = [];
        foreach ($files as $path => $contents) {
            $path = $root . DIRECTORY_SEPARATOR . $path;
            for ($dir = dirname($path); !is_dir($dir); $dir = dirname($dir)) {
                $dirs[] = $dir;
            }
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $contents);
            $paths[] = $path;
        }

        try {
            $config = Config::loadFromXML($root, '<?xml version="1.0"?><psalm></psalm>');
            $config->collectPredefinedFunctions();
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
            rsort($dirs);
            foreach ($dirs as $dir) {
                rmdir($dir);
            }
        }

        $this->assertSame($defined, isset($config->getPredefinedFunctions()['amp\async']));
        // a function of the PHP runtime is always defined
        $this->assertArrayHasKey('strlen', $config->getPredefinedFunctions());
    }

    public function testIsInUnrequiredPackage(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-unrequired-package-');
        $composer_dir = $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer';
        mkdir($composer_dir, 0777, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'composer.json', '{"require": {}}');
        file_put_contents(
            $composer_dir . DIRECTORY_SEPARATOR . 'installed.json',
            '{"packages": [{"name": "acme/lib", "install-path": "../acme/lib"}]}',
        );

        try {
            $config = Config::loadFromXML($root, '<?xml version="1.0"?><psalm></psalm>');

            $package = $root . '/vendor/acme/lib';
            $this->assertTrue($config->isInUnrequiredPackage($package . '/src/functions.php'));
            $this->assertTrue($config->isInUnrequiredPackage($package));
            $this->assertTrue($config->isInUnrequiredPackage(
                str_replace('/', DIRECTORY_SEPARATOR, $package . '/functions.php'),
            ));
            $this->assertFalse($config->isInUnrequiredPackage($root . '/vendor/acme/lib-extra/functions.php'));
            $this->assertFalse($config->isInUnrequiredPackage($root . '/vendor/acme'));
            $this->assertFalse($config->isInUnrequiredPackage($root . '/src/functions.php'));

            $config->setProjectPackages(['acme/lib' => true]);
            $this->assertFalse($config->isInUnrequiredPackage($package . '/src/functions.php'));
        } finally {
            unlink($composer_dir . DIRECTORY_SEPARATOR . 'installed.json');
            unlink($root . DIRECTORY_SEPARATOR . 'composer.json');
            rmdir($composer_dir);
            rmdir(dirname($composer_dir));
            rmdir($root);
        }
    }

    /**
     * @param array<string, string> $files
     * @param list<string>|null $expected
     */
    #[DataProvider('providerDeclaredExtensions')]
    public function testCollectsTheDeclaredExtensions(array $files, string $config_xml, ?array $expected): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-declared-extensions-');
        mkdir($root);
        $dirs = [$root];
        $paths = [];
        foreach ($files as $path => $contents) {
            $path = $root . DIRECTORY_SEPARATOR . $path;
            for ($dir = dirname($path); !is_dir($dir); $dir = dirname($dir)) {
                $dirs[] = $dir;
            }
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $contents);
            $paths[] = $path;
        }

        try {
            $config = Config::loadFromXML($root, '<?xml version="1.0"?>' . $config_xml);
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
            rsort($dirs);
            foreach ($dirs as $dir) {
                rmdir($dir);
            }
        }

        $declared = $config->declared_extensions === null ? null : array_keys($config->declared_extensions);
        if ($declared !== null) {
            sort($declared);
        }

        $this->assertSame($expected, $declared);
    }

    #[DataProvider('providerLowestComposerPhpVersion')]
    public function testReadsTheLowestPhpVersionComposerAllows(string $composer_json, ?int $expected): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-lowest-php-');
        mkdir($root);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'composer.json', $composer_json);

        try {
            $config = Config::loadFromXML($root, '<?xml version="1.0"?><psalm/>');
            // the version the CLI analyses at when neither --php-version nor phpVersion is set
            $analysis_version = $config->getPHPVersionFromComposerJson();
        } finally {
            unlink($root . DIRECTORY_SEPARATOR . 'composer.json');
            rmdir($root);
        }

        $this->assertSame($expected, $config->lowest_composer_php_version_id);
        $this->assertSame(
            $expected === null ? null : intdiv($expected, 10_000) . '.' . intdiv($expected, 100) % 100,
            $analysis_version,
        );
    }

    /**
     * @return iterable<string, array{string, ?int}>
     * @psalm-pure
     */
    public static function providerLowestComposerPhpVersion(): iterable
    {
        yield 'empty composer.json' => ['{}', null];
        yield 'no php requirement' => ['{"require": {}}', null];
        yield 'one major version' => ['{"require": {"php": "^8.2"}}', 8_02_00];
        yield 'several major versions' => ['{"require": {"php": "^7.3 || ^8.0"}}', 7_03_00];
        yield 'config.platform.php' => ['{"config": {"platform": {"php": "8.3.0"}}}', 8_03_00];
        yield 'config.platform.php with a patch version' => ['{"config": {"platform": {"php": "7.4.33"}}}', 7_04_00];
        yield 'config.platform.php-64bit' => ['{"config": {"platform": {"php-64bit": "8.2"}}}', 8_02_00];
        yield 'php requirement before config.platform.php' => [
            '{"require": {"php": "^8.1"}, "config": {"platform": {"php": "8.3.0"}}}',
            8_01_00,
        ];
        yield 'config.platform.php disabled' => ['{"config": {"platform": {"php": false}}}', null];
    }

    /**
     * @return iterable<string, array{array<string, string>, string, list<string>|null}>
     * @psalm-pure
     */
    public static function providerDeclaredExtensions(): iterable
    {
        yield 'no composer.json' => [[], '<psalm/>', null];

        yield 'require, require-dev and suggest' => [
            ['composer.json' => '{"require": {"php": "^8.2", "ext-SimpleXML": "*", "psr/log": "^3"},'
                . ' "require-dev": {"ext-curl": "*"}, "suggest": {"ext-igbinary": "faster cache"}}'],
            '<psalm/>',
            ['curl', 'igbinary', 'simplexml'],
        ];

        yield 'provided and replaced by installed packages' => [
            [
                'composer.json' => '{"require": {}}',
                'vendor/composer/installed.json' => '{"packages": [{"name": "symfony/polyfill-mbstring",'
                    . ' "provide": {"ext-mbstring": "*"}}, {"name": "a/b", "replace": {"ext-ctype": "*"}}]}',
            ],
            '<psalm/>',
            ['ctype', 'mbstring'],
        ];

        yield 'installed.json of Composer 1' => [
            [
                'composer.json' => '{"require": {}}',
                'vendor/composer/installed.json' => '[{"name": "a/b", "provide": {"ext-iconv": "*"}}]',
            ],
            '<psalm/>',
            ['iconv'],
        ];

        yield 'custom vendor-dir' => [
            [
                'composer.json' => '{"config": {"vendor-dir": "lib"}}',
                'lib/composer/installed.json' => '{"packages": [{"name": "a/b", "provide": {"ext-iconv": "*"}}]}',
            ],
            '<psalm/>',
            ['iconv'],
        ];

        yield 'composer.lock without installed packages' => [
            [
                'composer.json' => '{"require": {}}',
                'composer.lock' => '{"packages": [], "packages-dev": [{"name": "a/b", "provide": {"ext-intl": "*"}}]}',
            ],
            '<psalm/>',
            ['intl'],
        ];

        yield 'enableExtensions' => [
            ['composer.json' => '{"require": {"ext-pdo": "*"}}'],
            '<psalm><enableExtensions><extension name="redis"/></enableExtensions></psalm>',
            ['pdo', 'redis'],
        ];
    }

    /**
     * @param array<string, string> $files
     * @param list<string>|null $expected_extensions
     */
    #[DataProvider('providerExtensionsOfAPackage')]
    public function testCollectsTheExtensionsThePackageOfAFileDeclares(
        array $files,
        string $config_xml,
        string $file,
        ?array $expected_extensions,
        ?int $expected_lowest_php_version_id,
    ): void {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-package-extensions-');
        mkdir($root);
        $dirs = [$root];
        $paths = [];
        foreach ($files as $path => $contents) {
            $path = $root . DIRECTORY_SEPARATOR . $path;
            for ($dir = dirname($path); !is_dir($dir); $dir = dirname($dir)) {
                $dirs[] = $dir;
            }
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $contents);
            $paths[] = $path;
        }

        try {
            $config = Config::loadFromXML($root, '<?xml version="1.0"?>' . $config_xml);
            $file_path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file);

            $declared = $config->getDeclaredExtensionsOf($file_path);
            $lowest_php_version_id = $config->getLowestComposerPhpVersionIdOf($file_path);
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
            rsort($dirs);
            foreach ($dirs as $dir) {
                rmdir($dir);
            }
        }

        // the composer.json files are gone: the second lookup comes from the cache
        $this->assertSame($declared, $config->getDeclaredExtensionsOf($file_path));

        $declared = $declared === null ? null : array_keys($declared);
        if ($declared !== null) {
            sort($declared);
        }

        $this->assertSame($expected_extensions, $declared);
        $this->assertSame($expected_lowest_php_version_id, $lowest_php_version_id);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string, list<string>|null, int|null}>
     * @psalm-pure
     */
    public static function providerExtensionsOfAPackage(): iterable
    {
        $root = '{"require": {"php": "^7.4", "ext-mbstring": "*"}}';

        yield 'file of the project' => [
            ['composer.json' => $root, 'packages/a/composer.json' => '{"require": {"ext-pdo": "*"}}'],
            '<psalm/>',
            'src/Foo.php',
            ['mbstring'],
            7_04_00,
        ];

        yield 'file of a package' => [
            [
                'composer.json' => $root,
                'packages/a/composer.json' => '{"require": {"php": "^8.1", "ext-pdo": "*"},'
                    . ' "require-dev": {"ext-curl": "*"}, "suggest": {"ext-igbinary": "faster cache"}}',
            ],
            '<psalm/>',
            'packages/a/src/Deep/Foo.php',
            ['curl', 'igbinary', 'pdo'],
            8_01_00,
        ];

        yield 'package without a php requirement' => [
            ['composer.json' => $root, 'packages/a/composer.json' => '{"require": {"ext-pdo": "*"}}'],
            '<psalm/>',
            'packages/a/Foo.php',
            ['pdo'],
            7_04_00,
        ];

        yield 'nearest package' => [
            [
                'composer.json' => $root,
                'packages/a/composer.json' => '{"require": {"ext-pdo": "*"}}',
                'packages/a/bridge/composer.json' => '{"require": {"ext-redis": "*"}}',
            ],
            '<psalm/>',
            'packages/a/bridge/src/Foo.php',
            ['redis'],
            7_04_00,
        ];

        yield 'polyfill the package requires, directly or not' => [
            [
                'composer.json' => '{"require": {}}',
                'vendor/composer/installed.json' => '{"packages": ['
                    . '{"name": "acme/lib", "require": {"symfony/polyfill-mbstring": "^1"}},'
                    . '{"name": "symfony/polyfill-mbstring", "provide": {"ext-mbstring": "*"}},'
                    . '{"name": "acme/polyfills", "replace": {"acme/polyfill-ctype": "*", "ext-ctype": "*"}},'
                    . '{"name": "acme/other", "provide": {"ext-iconv": "*"}}]}',
                'packages/a/composer.json' => '{"require": {"acme/lib": "^1"},'
                    . ' "require-dev": {"acme/polyfill-ctype": "^1"}}',
            ],
            '<psalm/>',
            'packages/a/src/Foo.php',
            ['ctype', 'mbstring'],
            null,
        ];

        yield 'enableExtensions' => [
            ['composer.json' => $root, 'packages/a/composer.json' => '{"require": {}}'],
            '<psalm><enableExtensions><extension name="redis"/></enableExtensions></psalm>',
            'packages/a/src/Foo.php',
            ['redis'],
            7_04_00,
        ];

        yield 'polyfill installed in the package' => [
            [
                'composer.json' => $root,
                'packages/a/composer.json' => '{"require": {"symfony/polyfill-ctype": "^1"}}',
                'packages/a/vendor/composer/installed.json' => '{"packages": ['
                    . '{"name": "symfony/polyfill-ctype", "provide": {"ext-ctype": "*"}},'
                    . '{"name": "acme/other", "provide": {"ext-iconv": "*"}}]}',
            ],
            '<psalm/>',
            'packages/a/src/Foo.php',
            ['ctype'],
            7_04_00,
        ];

        yield 'invalid php requirement of a package' => [
            [
                'composer.json' => $root,
                'packages/a/composer.json' => '{"require": {"php": "not a version", "ext-pdo": "*"}}',
            ],
            '<psalm/>',
            'packages/a/src/Foo.php',
            ['pdo'],
            7_04_00,
        ];

        yield 'file in the vendor directory of another name' => [
            [
                'composer.json' => '{"require": {"ext-mbstring": "*"}, "config": {"vendor-dir": "./lib/../deps/"}}',
                'deps/acme/lib/composer.json' => '{"require": {"ext-zip": "*"}}',
            ],
            '<psalm/>',
            'deps/acme/lib/src/Foo.php',
            ['mbstring'],
            null,
        ];

        yield 'file in the vendor directory' => [
            ['composer.json' => $root, 'vendor/acme/lib/composer.json' => '{"require": {"ext-zip": "*"}}'],
            '<psalm/>',
            'vendor/acme/lib/src/Foo.php',
            ['mbstring'],
            7_04_00,
        ];

        yield 'unreadable composer.json of a package' => [
            ['composer.json' => $root, 'packages/a/composer.json' => '{'],
            '<psalm/>',
            'packages/a/src/Foo.php',
            ['mbstring'],
            7_04_00,
        ];

        yield 'no composer.json in the project' => [
            ['packages/a/composer.json' => '{"require": {"ext-pdo": "*"}}'],
            '<psalm/>',
            'packages/a/src/Foo.php',
            null,
            null,
        ];
    }

    public function testDisablesArrayCache(): void
    {
        $config = Config::loadFromXML(dirname(__DIR__, 2), '<?xml version="1.0"?><psalm arrayCache="false"></psalm>');

        $this->assertFalse($config->array_cache);
    }

    public function testSetsUsePhpStormMetaPath(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm usePhpStormMetaPath="false">
                </psalm>',
            ),
        );

        $this->assertFalse($this->project_analyzer->getConfig()->use_phpstorm_meta_path);
    }

    public function testSetsUniversalObjectCrates(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <universalObjectCrates>
                        <class name="DateTime" />
                    </universalObjectCrates>
                </psalm>',
            ),
        );

        $this->assertContains('datetime', $this->project_analyzer->getConfig()->getUniversalObjectCrates());
    }

    public function testSetsUniversalObjectCratesOfAnInterface(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <universalObjectCrates>
                        <class name="Countable" />
                    </universalObjectCrates>
                </psalm>',
            ),
        );

        $this->assertContains('countable', $this->project_analyzer->getConfig()->getUniversalObjectCrates());
    }

    public function testNamesOfTheConfigMayStartWithABackslash(): void
    {
        $config = Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm>
                <mockClasses>
                    <class name="\App\Mock" />
                </mockClasses>
                <universalObjectCrates>
                    <class name="\Countable" />
                </universalObjectCrates>
                <ignoreExceptions>
                    <class name="\App\Ignored" />
                    <classAndDescendants name="\App\Parent" />
                </ignoreExceptions>
                <forbiddenConstants>
                    <constant name="\App\FORBIDDEN" />
                </forbiddenConstants>
            </psalm>',
        );

        $this->assertSame(['app\mock'], $config->getMockClasses());
        $this->assertContains('countable', $config->getUniversalObjectCrates());
        $this->assertSame(['App\Ignored' => true], $config->ignored_exceptions);
        $this->assertSame(['App\Ignored' => true], $config->ignored_exceptions_in_global_scope);
        $this->assertSame(['App\Parent' => true], $config->ignored_exceptions_and_descendants);
        $this->assertSame(['App\Parent' => true], $config->ignored_exceptions_and_descendants_in_global_scope);
        $this->assertSame(['App\FORBIDDEN' => true], $config->forbidden_constants);
    }

    public function testRejectsAnUnknownUniversalObjectCrate(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('NoSuchUniversalObjectCrate is not a known class');

        TestConfig::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm>
                <universalObjectCrates>
                    <class name="NoSuchUniversalObjectCrate" />
                </universalObjectCrates>
            </psalm>',
        );
    }

    public function testClassesComparedByValueAreComparedWithoutAnIssue(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <classesComparedByValue>
                        <class name="\App\Money" />
                        <class name="App\NotAutoloadable" />
                    </classesComparedByValue>
                    <issueHandlers>
                        <LooseEqualityComparison errorLevel="error" />
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace App;
                class Money {}
                final class Euro extends Money {}
                function f(Money $a, Euro $b): bool { return $a == $b; }
                function g(Euro $a): bool { return $a == null; }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^LooseEqualityComparison - .*somefile\.php:6:/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testUnsuppressibleLooseEqualityComparisonIsReportedWhateverItsHandler(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <issueHandlers>
                        <LooseEqualityComparison errorLevel="suppress" />
                    </issueHandlers>
                    <unsuppressibleIssues>
                        <issue name="LooseEqualityComparison" />
                    </unsuppressibleIssues>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(int $a): bool { return $a == 1; }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^LooseEqualityComparison - .*somefile\.php:2:/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testInferPropertyTypesFromConstructorIsRead(): void
    {
        $cfg = Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?><psalm inferPropertyTypesFromConstructor="false"></psalm>',
        );
        $this->assertFalse($cfg->infer_property_types_from_constructor);
    }

    /**
     * @return array<string, array{0: int, 1: int|null}>
     * @psalm-pure
     */
    public static function pluginRegistersScannerAndAnalyzerDataProvider(): array
    {
        return [
            'regular' => [0, null], // flags, expected exception code
            'invalid scanner class' => [FileTypeSelfRegisteringPlugin::FLAG_SCANNER_INVALID, 1_622_727_271],
            'invalid analyzer class' => [FileTypeSelfRegisteringPlugin::FLAG_ANALYZER_INVALID, 1_622_727_281],
            'override scanner' => [FileTypeSelfRegisteringPlugin::FLAG_SCANNER_TWICE, 1_622_727_272],
            'override analyzer' => [FileTypeSelfRegisteringPlugin::FLAG_ANALYZER_TWICE, 1_622_727_282],
        ];
    }

    #[DataProvider('pluginRegistersScannerAndAnalyzerDataProvider')]
    #[Test]
    public function pluginRegistersScannerAndAnalyzer(int $flags, ?int $expectedExceptionCode): void
    {
        $extension = uniqid('test');
        /** @var array{scanner: class-string, analyzer: class-string, extension: string} $names */
        $names = [
            'scanner' => uniqid('PsalmTestFileTypeScanner'),
            'analyzer' => uniqid('PsalmTestFileTypeAnalyzer'),
            'extension' => $extension,
        ];
        $scannerMock = $this->getMockBuilder(FileScanner::class)
            ->setMockClassName($names['scanner'])
            ->disableOriginalConstructor()
            ->getMock();
        $analyzerMock = $this->getMockBuilder(FileAnalyzer::class)
            ->setMockClassName($names['analyzer'])
            ->disableOriginalConstructor()
            ->getMock();

        FileTypeSelfRegisteringPlugin::$names = $names;
        FileTypeSelfRegisteringPlugin::$flags = $flags;

        $xml = sprintf(
            '<?xml version="1.0"?>
            <psalm><plugins><pluginClass class="%s"/></plugins></psalm>',
            FileTypeSelfRegisteringPlugin::class,
        );

        try {
            $projectAnalyzer = $this->getProjectAnalyzerWithConfig(
                TestConfig::loadFromXML(dirname(__DIR__, 2), $xml),
            );
            $config = $projectAnalyzer->getConfig();
            $config->initializePlugins($projectAnalyzer);
        } catch (ConfigException $exception) {
            $actualExceptionCode = $exception->getPrevious()
                ? $exception->getPrevious()->getCode()
                : null;
            self::assertSame(
                $expectedExceptionCode,
                $actualExceptionCode,
                'Exception code did not match.',
            );
            return;
        }

        self::assertContains($extension, $config->getFileExtensions());
        self::assertSame($scannerMock::class, $config->getFiletypeScanners()[$extension] ?? null);
        self::assertSame($analyzerMock::class, $config->getFiletypeAnalyzers()[$extension] ?? null);
        self::assertNull($expectedExceptionCode, 'Expected exception code was not thrown');
    }

    public function testTypeStatsForFileReporting(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                (string) getcwd(),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory ignoreTypeStats="true" name="src/Psalm/Config" />
                        <directory ignoreTypeStats="1" name="src/Psalm/Internal" />
                        <directory ignoreTypeStats="true1" name="src/Psalm/Issue" />
                        <directory ignoreTypeStats="false" name="src/Psalm/Node" />
                        <directory ignoreTypeStats="invalid" name="src/Psalm/Plugin" />
                        <directory ignoreTypeStats="0" name="src/Psalm/Progress" />
                        <directory ignoreTypeStats="" name="src/Psalm/Report" />
                        <directory name="src/Psalm/SourceControl" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertFalse($config->reportTypeStatsForFile((string) realpath('src/Psalm/Config') . DIRECTORY_SEPARATOR));
        $this->assertTrue($config->reportTypeStatsForFile((string) realpath('src/Psalm/Internal') . DIRECTORY_SEPARATOR));
        $this->assertTrue($config->reportTypeStatsForFile((string) realpath('src/Psalm/Issue') . DIRECTORY_SEPARATOR));
        $this->assertTrue($config->reportTypeStatsForFile((string) realpath('src/Psalm/Node') . DIRECTORY_SEPARATOR));
        $this->assertTrue($config->reportTypeStatsForFile((string) realpath('src/Psalm/Plugin') . DIRECTORY_SEPARATOR));
        $this->assertTrue($config->reportTypeStatsForFile((string) realpath('src/Psalm/Progress') . DIRECTORY_SEPARATOR));
        $this->assertTrue($config->reportTypeStatsForFile((string) realpath('src/Psalm/Report') . DIRECTORY_SEPARATOR));
        $this->assertTrue($config->reportTypeStatsForFile((string) realpath('src/Psalm/SourceControl') . DIRECTORY_SEPARATOR));
    }

    public function testStrictTypesForFileReporting(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                (string) getcwd(),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory useStrictTypes="true" name="src/Psalm/Config" />
                        <directory useStrictTypes="1" name="src/Psalm/Internal" />
                        <directory useStrictTypes="true1" name="src/Psalm/Issue" />
                        <directory useStrictTypes="false" name="src/Psalm/Node" />
                        <directory useStrictTypes="invalid" name="src/Psalm/Plugin" />
                        <directory useStrictTypes="0" name="src/Psalm/Progress" />
                        <directory useStrictTypes="" name="src/Psalm/Report" />
                        <directory name="src/Psalm/SourceControl" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->useStrictTypesForFile((string) realpath('src/Psalm/Config') . DIRECTORY_SEPARATOR));
        $this->assertFalse($config->useStrictTypesForFile((string) realpath('src/Psalm/Internal') . DIRECTORY_SEPARATOR));
        $this->assertFalse($config->useStrictTypesForFile((string) realpath('src/Psalm/Issue') . DIRECTORY_SEPARATOR));
        $this->assertFalse($config->useStrictTypesForFile((string) realpath('src/Psalm/Node') . DIRECTORY_SEPARATOR));
        $this->assertFalse($config->useStrictTypesForFile((string) realpath('src/Psalm/Plugin') . DIRECTORY_SEPARATOR));
        $this->assertFalse($config->useStrictTypesForFile((string) realpath('src/Psalm/Progress') . DIRECTORY_SEPARATOR));
        $this->assertFalse($config->useStrictTypesForFile((string) realpath('src/Psalm/Report') . DIRECTORY_SEPARATOR));
        $this->assertFalse($config->useStrictTypesForFile((string) realpath('src/Psalm/SourceControl') . DIRECTORY_SEPARATOR));
    }

    public function testConfigFileWithXIncludeWithoutFallbackShouldThrowException(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches('/and no fallback was found/');
        ErrorHandler::install();
        Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm xmlns:xi="http://www.w3.org/2001/XInclude">
                <projectFiles>
                    <directory name="src" />
                    <directory name="tests" />
                </projectFiles>

                <issueHandlers>
                    <xi:include href="zz.xml" />
                </issueHandlers>
            </psalm>',
        );
    }

    public function testConfigFileWithXIncludeWithFallback(): void
    {
        ErrorHandler::install();
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
            <psalm xmlns:xi="http://www.w3.org/2001/XInclude">
                <projectFiles>
                    <directory name="src" />
                    <directory name="tests" />
                </projectFiles>

                <issueHandlers>
                    <xi:include href="zz.xml">
                        <xi:fallback>
                            <MixedAssignment>
                                <errorLevel type="suppress">
                                    <file name="src/Psalm/Type.php" />
                                </errorLevel>
                            </MixedAssignment>
                        </xi:fallback>
                    </xi:include>
                </issueHandlers>
            </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertFalse($config->reportIssueInFile('MixedAssignment', (string) realpath('src/Psalm/Type.php')));
    }

    public function testTheCacheIdentityCoversTheFilesTheConfigIncludes(): void
    {
        $filesystem = new Filesystem();
        $dir = sys_get_temp_dir() . '/PsalmIncludedConfig_' . uniqid();
        $filesystem->dumpFile($dir . '/A.php', '<?php');
        $filesystem->dumpFile($dir . '/included.xml', '<projectFiles><file name="A.php"/></projectFiles>');
        $filesystem->dumpFile(
            $dir . '/psalm.xml',
            '<psalm xmlns:xi="http://www.w3.org/2001/XInclude"><xi:include href="included.xml"/></psalm>',
        );

        try {
            $hash = Config::loadFromXMLFile($dir . '/psalm.xml', $dir)->computeHash();

            $filesystem->dumpFile($dir . '/included.xml', '<projectFiles><file name="./A.php"/></projectFiles>');

            $this->assertNotSame($hash, Config::loadFromXMLFile($dir . '/psalm.xml', $dir)->computeHash());
        } finally {
            $filesystem->remove($dir);
        }
    }

    public function testConfigFileWithWildcardPathIssueHandler(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        <directory name="tests" />
                    </projectFiles>

                    <issueHandlers>
                        <MissingReturnType>
                            <errorLevel type="suppress">
                                <file name="src/**/*TypeAlias.php" />
                                <directory name="src/**/BinaryOp*" />
                            </errorLevel>
                        </MissingReturnType>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getConfig();

        $this->assertTrue($config->reportIssueInFile('MissingReturnType', (string) realpath(__FILE__)));
        $this->assertTrue($config->reportIssueInFile('MissingReturnType', (string) realpath('src/Psalm/Type.php')));
        $this->assertTrue($config->reportIssueInFile('MissingReturnType', (string) realpath('src/Psalm/Internal/Analyzer/Statements/ReturnAnalyzer.php')));

        $this->assertFalse($config->reportIssueInFile('MissingReturnType', (string) realpath('src/Psalm/Node/Expr/BinaryOp/VirtualPlus.php')));
        $this->assertFalse($config->reportIssueInFile('MissingReturnType', (string) realpath('src/Psalm/Internal/Analyzer/Statements/Expression/BinaryOp/OrAnalyzer.php')));
        $this->assertFalse($config->reportIssueInFile('MissingReturnType', (string) realpath('src/Psalm/Internal/Type/TypeAlias.php')));
        $this->assertFalse($config->reportIssueInFile('MissingReturnType', (string) realpath('src/Psalm/Internal/Type/TypeAlias/ClassTypeAlias.php')));
    }

    /**
     * @deprecated Remove in Psalm 6.
     */
    #[RequiresPhpExtension('apcu')]
    public function testConfigWarnsAboutDeprecatedWayToLoadStubsButLoadsTheStub(): void
    {
        $config_xml = Config::loadFromXML(
            (string)getcwd(),
            '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
        );
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig($config_xml);
        $codebase = $this->project_analyzer->getCodebase();
        $config = $this->project_analyzer->getConfig();

        $config->visitStubFiles($codebase);

        $this->assertContains((string) realpath('stubs/extensions/apcu.phpstub'), $config->internal_stubs);
        $this->assertContains(
            'Psalm 6 will not automatically load stubs for ext-apcu. You should explicitly enable or disable this ext in composer.json or Psalm config.',
            $config->config_warnings,
        );
    }

    /**
     * @deprecated Remove deprecation warning part in Psalm 6.
     */
    #[RequiresPhpExtension('apcu')]
    public function testConfigWithDisableExtensionsDoesNotLoadExtensionStubsAndHidesDeprecationWarning(): void
    {
        $config_xml = Config::loadFromXML(
            (string)getcwd(),
            '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <disableExtensions>
                        <extension name="apcu"/>
                    </disableExtensions>
                </psalm>',
        );
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig($config_xml);
        $codebase = $this->project_analyzer->getCodebase();
        $config = $this->project_analyzer->getConfig();

        $config->visitStubFiles($codebase);

        $this->assertNotContains((string) realpath('stubs/extensions/apcu.phpstub'), $config->internal_stubs);
        $this->assertNotContains(
            'Psalm 6 will not automatically load stubs for ext-apcu. You should explicitly enable or disable this ext in composer.json or Psalm config.',
            $config->internal_stubs,
        );
    }

    public function testReferencedFunctionAllowsMethods(): void
    {
        $config_xml = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm>
                <issueHandlers>
                    <TooManyArguments>
                        <errorLevel type="suppress">
                            <referencedFunction name="Foo\Bar::baz" />
                        </errorLevel>
                    </TooManyArguments>
                </issueHandlers>
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_SUPPRESS,
            $config_xml->getReportingLevelForIssue(
                new TooManyArguments(
                    'too many',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                    'Foo\Bar::baZ',
                ),
            ),
        );
    }

    public function testReferencedFunctionSuppressesANullArgumentForANewVariablePassedByReference(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <issueHandlers>
                        <NullArgument>
                            <errorLevel type="suppress">
                                <referencedFunction name="check" />
                                <referencedFunction name="C::check" />
                            </errorLevel>
                        </NullArgument>
                    </issueHandlers>
                </psalm>',
            ),
        );

        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param string $error */
                function check(string $value, &$error): bool { $error = "bad " . $value; return false; }

                /** @param string $error */
                function other(string $value, &$error): bool { $error = "bad " . $value; return false; }

                final class C {
                    /** @param string $error */
                    public static function check(&$error): void { $error = "bad"; }
                }

                function f(): void {
                    check("a", $a);
                    C::check($b);
                    other("a", $c);
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            ['NullArgument: Argument 2 of other cannot be null, undefined variable passed by reference to parameter with type string'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string, bool}>
     */
    public static function providerReferencedFunctionSelectors(): iterable
    {
        return [
            'regex for a function' => ['/^my_/', 'my_function', true],
            'regex for another function' => ['/^my_/', 'not_my_function', false],
            'regex with another delimiter' => ['#^my_#', 'my_function', true],
            'regex ignores the case of the name' => ['/^My_[A-Z]+$/', 'my_Function', true],
            'regex with modifiers' => ['/^my_ \w+$/xi', 'my_function', true],
            'regex for a method' => ['/^foo\\\\bar::get/', 'Foo\Bar::getName', true],
            'regex keeps the case of its escapes' => ['/^foo::\S+$/', 'Foo::getName', true],
            'regex with a negated digit' => ['/^foo::get\D+$/', 'Foo::get12', false],
            'method of any class' => ['*::getName', 'Foo\Bar::getName', true],
            'other method of any class' => ['*::getName', 'Foo\Bar::getNames', false],
            'names that are also valid regexes: __' => ['__', 'my_function', false],
            'names that are also valid regexes: _f_' => ['_f_', 'my_function', false],
            'names that are also valid regexes: *::get*' => ['*::get*', 'Foo::getName', false],
            'function named __' => ['__', '__', true],
        ];
    }

    #[DataProvider('providerReferencedFunctionSelectors')]
    public function testReferencedFunctionSelectors(string $selector, string $function_id, bool $suppressed): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            '<?xml version="1.0"?>
            <psalm>
                <issueHandlers>
                    <TooManyArguments>
                        <errorLevel type="suppress">
                            <referencedFunction name="' . $selector . '" />
                        </errorLevel>
                    </TooManyArguments>
                </issueHandlers>
            </psalm>',
        );

        $this->assertSame(
            $suppressed ? Config::REPORT_SUPPRESS : null,
            $config->getReportingLevelForArgument('TooManyArguments', $function_id),
        );
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string, string}>
     */
    public static function providerInvalidReferencedMethodsAndFunctions(): iterable
    {
        return [
            'invalid regex for a method' => ['UndefinedMethod', 'referencedMethod', '/^Foo::(get/'],
            'invalid regex for a method of a function issue' => [
                'TooManyArguments',
                'referencedFunction',
                '/^Foo::(get/',
            ],
            'wildcards for a function' => ['TooManyArguments', 'referencedFunction', '*foo*'],
        ];
    }

    #[DataProvider('providerInvalidReferencedMethodsAndFunctions')]
    public function testInvalidReferencedMethodsAndFunctionsAreRejected(
        string $issue_type,
        string $element_name,
        string $selector,
    ): void {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Invalid ' . $element_name . ' ' . $selector);

        Config::loadFromXML(
            (string) getcwd(),
            '<?xml version="1.0"?>
            <psalm>
                <issueHandlers>
                    <' . $issue_type . '>
                        <errorLevel type="suppress">
                            <' . $element_name . ' name="' . $selector . '" />
                        </errorLevel>
                    </' . $issue_type . '>
                </issueHandlers>
            </psalm>',
        );
    }

    public function testReferencedMethodRegexKeepsTheCaseOfItsEscapes(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            '<?xml version="1.0"?>
            <psalm>
                <issueHandlers>
                    <UndefinedMethod>
                        <errorLevel type="suppress">
                            <referencedMethod name="/^Foo::\S+$/" />
                        </errorLevel>
                    </UndefinedMethod>
                </issueHandlers>
            </psalm>',
        );

        $this->assertSame('suppress', $config->getReportingLevelForMethod('UndefinedMethod', 'Foo::getName'));
        $this->assertNull($config->getReportingLevelForMethod('UndefinedMethod', 'Bar::getName'));
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string, bool}>
     */
    public static function providerReferencedClassWildcards(): iterable
    {
        return [
            'class of the namespace' => ['App\*', 'App\Foo\Bar', true],
            'same namespace name inside another one' => ['App\*', 'Other\App\Foo', false],
            'class name end' => ['*Exception', 'App\MyException', true],
            'class name continuing after the end' => ['*Exception', 'App\ExceptionHandler', false],
            'wildcards on both sides' => ['*Exception*', 'App\ExceptionHandler', true],
            'other case' => ['app\*handler', 'App\ExceptionHandler', true],
        ];
    }

    #[DataProvider('providerReferencedClassWildcards')]
    public function testReferencedClassWildcards(string $selector, string $class_name, bool $suppressed): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            '<?xml version="1.0"?>
            <psalm>
                <issueHandlers>
                    <UndefinedClass>
                        <errorLevel type="suppress">
                            <referencedClass name="' . $selector . '" />
                        </errorLevel>
                    </UndefinedClass>
                </issueHandlers>
            </psalm>',
        );

        $this->assertSame(
            $suppressed ? Config::REPORT_SUPPRESS : null,
            $config->getReportingLevelForClass('UndefinedClass', $class_name),
        );
    }

    public function testReferencedFunctionAllowsNamespacedFunctions(): void
    {
        $config_xml = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm>
                <issueHandlers>
                    <UndefinedFunction>
                        <errorLevel type="suppress">
                            <referencedFunction name="Foo\Bar\baz" />
                        </errorLevel>
                    </UndefinedFunction>
                </issueHandlers>
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_SUPPRESS,
            $config_xml->getReportingLevelForIssue(
                new UndefinedFunction(
                    'Function Foo\Bar\baz does not exist',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                    'foo\bar\baz',
                ),
            ),
        );
    }

    public function testUnsuppressibleIssuesIgnoreTheErrorLevelAndIssueHandlers(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm errorLevel="8">
                <issueHandlers>
                    <PossiblyNullReference errorLevel="suppress" />
                </issueHandlers>
                <unsuppressibleIssues>
                    <issue name="PossiblyNullReference" />
                </unsuppressibleIssues>
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_ERROR,
            $config->getReportingLevelForIssue(
                new PossiblyNullReference(
                    'Cannot call method on possibly null value',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                ),
            ),
        );
        $this->assertFalse($config->isSuppressible('PossiblyNullReference'));
        $this->assertTrue($config->isSuppressible('NullReference'));
    }

    public function testUnsuppressibleClassOfIssues(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm>
                <unsuppressibleIssues>
                    <issue name="TaintedInput" />
                    <issue name="MixedIssue" />
                </unsuppressibleIssues>
            </psalm>
            XML,
        );

        $this->assertFalse($config->isSuppressible('TaintedInput'));
        $this->assertFalse($config->isSuppressible('TaintedHtml'));
        $this->assertFalse($config->isSuppressible('TaintedSql'));
        $this->assertFalse($config->isSuppressible('MixedArgument'));
        $this->assertTrue($config->isSuppressible('InvalidArgument'));
    }

    public function testUnsuppressibleSecurityIssues(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm errorLevel="8">
                <issueHandlers>
                    <WeakHash errorLevel="suppress" />
                </issueHandlers>
                <unsuppressibleIssues>
                    <issue name="SecurityIssue" />
                </unsuppressibleIssues>
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_ERROR,
            $config->getReportingLevelForIssue(
                new WeakHash(
                    'md5 is a weak hash',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                ),
            ),
        );
        $this->assertFalse($config->isSuppressible('WeakHash'));
        $this->assertFalse($config->isSuppressible('InsecureCookie'));
        $this->assertFalse($config->isSuppressible('TaintedInput'));
        $this->assertFalse($config->isSuppressible('TaintedSql'));
        $this->assertTrue($config->isSuppressible('InvalidArgument'));
    }

    public function testUnsuppressibleIssuesTheBaselineCanHold(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm errorLevel="8">
                <issueHandlers>
                    <WeakHash errorLevel="suppress" />
                </issueHandlers>
                <unsuppressibleIssues>
                    <issue name="SecurityIssue" allowBaseline="true" />
                    <issue name="PossiblyNullReference" />
                </unsuppressibleIssues>
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_ERROR,
            $config->getReportingLevelForIssue(
                new WeakHash(
                    'md5 is a weak hash',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                ),
            ),
        );
        $this->assertFalse($config->isSuppressible('WeakHash'));
        $this->assertFalse($config->isSuppressible('TaintedInput'));
        $this->assertTrue($config->isBaselinable('WeakHash'));
        $this->assertTrue($config->isBaselinable('TaintedSql'));
        $this->assertFalse($config->isSuppressible('PossiblyNullReference'));
        $this->assertFalse($config->isBaselinable('PossiblyNullReference'));
        $this->assertTrue($config->isSuppressible('InvalidArgument'));
        $this->assertTrue($config->isBaselinable('InvalidArgument'));
    }

    public function testUnsuppressibleIssuesTheBaselineCantHoldOnly(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm errorLevel="8">
                <issueHandlers>
                    <WeakHash errorLevel="suppress" />
                </issueHandlers>
                <unsuppressibleIssues>
                    <issue name="SecurityIssue" allowSuppressions="true" />
                </unsuppressibleIssues>
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_SUPPRESS,
            $config->getReportingLevelForIssue(
                new WeakHash(
                    'md5 is a weak hash',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                ),
            ),
        );
        $this->assertTrue($config->isSuppressible('WeakHash'));
        $this->assertFalse($config->isBaselinable('WeakHash'));
        $this->assertFalse($config->isBaselinable('TaintedInput'));
        $this->assertTrue($config->isBaselinable('InvalidArgument'));
    }

    public function testAnUnsuppressibleIssueCantAllowBothSuppressionsAndTheBaseline(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('allows both suppressions and the baseline');

        Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm>
                <unsuppressibleIssues>
                    <issue name="WeakHash" allowSuppressions="true" allowBaseline="true" />
                </unsuppressibleIssues>
            </psalm>
            XML,
        );
    }

    public function testIssuesOfAClassCantAllBeSuppressedIfOneIsUnsuppressible(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm>
                <unsuppressibleIssues>
                    <issue name="TaintedHtml" />
                </unsuppressibleIssues>
            </psalm>
            XML,
        );

        $this->assertFalse($config->isSuppressible('TaintedHtml'));
        $this->assertFalse($config->isSuppressible('TaintedInput'));
        $this->assertTrue($config->isSuppressible('TaintedSql'));
    }

    public function testUnsuppressiblePluginIssue(): void
    {
        foreach ([TestPluginIssue::class, 'PluginIssue'] as $name) {
            $config = Config::loadFromXML(
                (string) getcwd(),
                <<<XML
                <?xml version="1.0"?>
                <psalm errorLevel="3">
                    <unsuppressibleIssues>
                        <issue name="$name" />
                    </unsuppressibleIssues>
                </psalm>
                XML,
            );

            $this->assertSame(
                Config::REPORT_ERROR,
                $config->getReportingLevelForIssue(
                    new TestPluginIssue(
                        'test message',
                        new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                    ),
                ),
                $name,
            );
        }
    }

    public function testUnknownUnsuppressibleIssue(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Unknown issue type NotAnIssue');

        Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm>
                <unsuppressibleIssues>
                    <issue name="NotAnIssue" />
                </unsuppressibleIssues>
            </psalm>
            XML,
        );
    }

    public function testPluginIssueErrorLevelReportedAsInfoWhenBelowConfigLevel(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm errorLevel="3">
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_INFO,
            $config->getReportingLevelForIssue(
                new TestPluginIssue(
                    'test message',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                ),
            ),
        );
    }

    public function testPluginIssueErrorLevelReportedAsErrorWhenAtConfigLevel(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm errorLevel="2">
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_ERROR,
            $config->getReportingLevelForIssue(
                new TestPluginIssue(
                    'test message',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                ),
            ),
        );
    }

    public function testPluginIssueDefaultErrorLevelRemainsError(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm errorLevel="3">
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_ERROR,
            $config->getReportingLevelForIssue(
                new TestPluginIssueDefaultLevel(
                    'test message',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                ),
            ),
        );
    }

    public function testReportInfoFalseSuppressesAnIssueThatTakesInfoFromItsParent(): void
    {
        $config = Config::loadFromXML(
            (string) getcwd(),
            <<<XML
            <?xml version="1.0"?>
            <psalm reportInfo="false">
                <issueHandlers>
                    <NullReference errorLevel="info" />
                </issueHandlers>
            </psalm>
            XML,
        );

        $this->assertSame(
            Config::REPORT_SUPPRESS,
            $config->getReportingLevelForIssue(
                new PossiblyNullReference(
                    'Cannot call method on possibly null value',
                    new Raw('aaa', 'aaa.php', 'aaa.php', 1, 2),
                ),
            ),
        );
    }

    public function testIssueKeepsItsDefaultLevelWhenItsParentHasALowerOne(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm errorLevel="7">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Counter {
                    public int $count;

                    public function __construct() {
                        echo $this->count; // UninitializedProperty
                        $this->count = 1;
                    }
                }

                function f(): void {
                    $items = null;
                    echo $items[0]; // NullArrayAccess
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $levels = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $levels[$issue->type] = $issue->severity;
        }

        $this->assertSame(IssueData::SEVERITY_ERROR, $levels['UninitializedProperty'] ?? null);
        $this->assertSame(IssueData::SEVERITY_ERROR, $levels['NullArrayAccess'] ?? null);
    }

    /**
     * @return iterable<string, array{int, string, Config::REPORT_*}>
     * @psalm-pure
     */
    public static function providerHandlersOfTheIssueOrItsParent(): iterable
    {
        yield 'suppress' => [7, '<InvalidArrayAccess errorLevel="suppress" />', Config::REPORT_SUPPRESS];
        yield 'info' => [1, '<InvalidArrayAccess errorLevel="info" />', Config::REPORT_INFO];
        yield 'error' => [7, '<InvalidArrayAccess errorLevel="error" />', Config::REPORT_ERROR];
        yield 'suppress in the file' => [
            7,
            '<InvalidArrayAccess><errorLevel type="suppress"><file name="src/Psalm/Type.php" /></errorLevel></InvalidArrayAccess>',
            Config::REPORT_SUPPRESS,
        ];
        yield 'error on the issue itself' => [7, '<NullArrayAccess errorLevel="error" />', Config::REPORT_ERROR];
        yield 'suppress in another file' => [
            7,
            '<InvalidArrayAccess><errorLevel type="suppress"><file name="src/Psalm/Config.php" /></errorLevel></InvalidArrayAccess>',
            Config::REPORT_ERROR,
        ];
    }

    /**
     * @param Config::REPORT_* $expected
     */
    #[DataProvider('providerHandlersOfTheIssueOrItsParent')]
    public function testHandlerOfTheIssueOrItsParentApplies(int $level, string $handler, string $expected): void
    {
        $config = Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm errorLevel="' . $level . '"><issueHandlers>' . $handler . '</issueHandlers></psalm>',
        );
        $file_path = (string) realpath(dirname(__DIR__, 2) . '/src/Psalm/Type.php');

        $this->assertSame(
            $expected,
            $config->getReportingLevelForIssue(
                new NullArrayAccess(
                    'Cannot access array value on null variable $items',
                    new Raw('aaa', $file_path, 'src/Psalm/Type.php', 1, 2),
                ),
            ),
        );
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerCacheAttributes(): iterable
    {
        yield 'compressor' => ['compressor'];
        yield 'serializer' => ['serializer'];
    }

    #[DataProvider('providerCacheAttributes')]
    public function testUnknownValueOfACacheAttributeFailsValidation(string $attribute): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("attribute '$attribute'");

        Config::loadFromXML((string) getcwd(), '<?xml version="1.0"?><psalm ' . $attribute . '="zip"/>');
    }

    /**
     * @return iterable<string, array{string, non-empty-string|null, string|null}> compressor, what it needs, a function of it
     * @psalm-pure
     */
    public static function providerCompressorsThatAreResolvedLikeAnAbsentAttribute(): iterable
    {
        yield 'auto' => ['auto', null, null];
        yield 'zstd' => ['zstd', 'ext-zstd', 'zstd_compress'];
        yield 'lz4' => ['lz4', 'ext-lz4', 'lz4_compress'];
        yield 'deflate' => ['deflate', 'ext-zlib', 'gzdeflate'];
    }

    /**
     * `auto` and a compressor that is not available give what no attribute gives, `auto` without a warning
     *
     * @param non-empty-string|null $requirement
     */
    #[DataProvider('providerCompressorsThatAreResolvedLikeAnAbsentAttribute')]
    public function testAutoOrUnavailableCompressorIsResolvedLikeAnAbsentAttribute(
        string $compressor,
        ?string $requirement,
        ?string $function,
    ): void {
        if ($function !== null && function_exists($function)) {
            $this->markTestSkipped("$function exists");
        }

        $absent = Config::loadFromXML((string) getcwd(), '<?xml version="1.0"?><psalm/>');
        $config = Config::loadFromXML(
            (string) getcwd(),
            '<?xml version="1.0"?><psalm compressor="' . $compressor . '"/>',
        );

        $this->assertSame($absent->compressor, $config->compressor);
        if ($requirement === null) {
            $this->assertSame($absent->config_warnings, $config->config_warnings);

            return;
        }

        $warnings = $config->config_warnings;
        $warning = array_pop($warnings);
        $this->assertSame($absent->config_warnings, $warnings);
        $this->assertNotNull($warning);
        $this->assertStringStartsWith($requirement, $warning);
        $this->assertStringContainsString(' is missing, ', $warning);
        $this->assertStringContainsString('compressor="' . $compressor . '"', $warning);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerAttributesOfTheZstdCompressor(): iterable
    {
        yield 'absent' => [''];
        yield 'auto' => [' compressor="auto"'];
        yield 'zstd' => [' compressor="zstd"'];
    }

    #[DataProvider('providerAttributesOfTheZstdCompressor')]
    #[RequiresPhpExtension('zstd', '>=0.15.0')]
    public function testCompressorIsZstdByDefaultAndWhenAskedFor(string $attributes): void
    {
        $config = Config::loadFromXML((string) getcwd(), '<?xml version="1.0"?><psalm' . $attributes . '/>');

        $this->assertSame('zstd', $config->compressor);
        $this->assertSame([], $config->config_warnings);
    }

    public function testRemoveCacheDirectoryToleratesAFileWrittenByAnotherProcess(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-cache-removal-', true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'classlike_cache', 0777, true);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'classlike_cache' . DIRECTORY_SEPARATOR . 'cached', 'x');

        // as in the CLI, where PHP warnings are turned into exceptions
        set_error_handler(static function (int $severity, string $message): never {
            throw new RuntimeException('PHP Error: ' . $message);
        });

        ConcurrentWriterStreamWrapper::register();

        try {
            // while this removes the cache, another Psalm process (a second language server on the same project)
            // writes a file into the directory, which can then no longer be removed
            Config::removeCacheDirectory(ConcurrentWriterStreamWrapper::PROTOCOL . '://' . $dir);

            $this->assertFileDoesNotExist($dir . DIRECTORY_SEPARATOR . 'classlike_cache' . DIRECTORY_SEPARATOR . 'cached');
        } finally {
            ConcurrentWriterStreamWrapper::unregister();
            restore_error_handler();
            Config::removeCacheDirectory($dir);
        }

        $this->assertDirectoryDoesNotExist($dir);
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function providerAssumeGettersMutationFree(): iterable
    {
        $open = 'class Lib { private string $name = ""; public function getName(): string { return $this->name; } }';
        $final = 'final class Lib { private string $name = ""; public function getName(): string { return $this->name; } }';
        $annotated = 'final class Lib { private string $name = "";'
            . ' /** @psalm-mutation-free */ public function getName(): string { return $this->name; } }';

        yield 'a getter of an open class, assumed' => [$open, true, false];
        yield 'a getter of an open class, not assumed' => [$open, false, true];
        yield 'a getter of a final class, assumed' => [$final, true, false];
        yield 'a getter of a final class, not assumed' => [$final, false, true];
        yield 'an annotated getter, not assumed' => [$annotated, false, false];
    }

    #[DataProvider('providerAssumeGettersMutationFree')]
    public function testAssumeGettersMutationFree(string $class, bool $assume, bool $is_reported): void
    {
        if ($is_reported) {
            $this->expectException(CodeException::class);
            $this->expectExceptionMessage('ImpureMethodCall');
        }

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm assumeGettersMutationFree="' . ($assume ? 'true' : 'false') . '">
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                ' . $class . '

                /** @psalm-pure */
                function name(Lib $lib): string {
                    return $lib->getName();
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // an accepted call: the analysis went through without an exception
        $this->addToAssertionCount(1);
    }

    /**
     * @param array<string, string> $installed_plugins package => plugin class, of the project's installed.json
     * @param list<string> $file_plugins
     * @return list<string>
     */
    private static function getPluginNamesOfProject(
        array $installed_plugins,
        string $composer_json,
        string $config_xml,
        array $file_plugins = [],
    ): array {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-plugin-names-');
        mkdir($root . '/vendor/composer', 0777, true);
        $composer_json_path = $root . '/composer.json';
        $installed_path = $root . '/vendor/composer/installed.json';
        file_put_contents($composer_json_path, $composer_json);
        file_put_contents($installed_path, json_encode(['packages' => array_map(
            static fn(string $name, string $class): array => [
                'name' => $name,
                'extra' => ['psalm' => ['pluginClass' => $class]],
            ],
            array_keys($installed_plugins),
            $installed_plugins,
        )], JSON_THROW_ON_ERROR));

        try {
            $config = Config::loadFromXML($root, '<?xml version="1.0"?>' . $config_xml);
            foreach ($file_plugins as $file_plugin) {
                $config->addPluginPath($file_plugin);
            }

            return $config->getPluginNames();
        } finally {
            unlink($composer_json_path);
            unlink($installed_path);
            rmdir($root . '/vendor/composer');
            rmdir($root . '/vendor');
            rmdir($root);
        }
    }

    public function testPluginNamesArePackagesWithoutPluginAffixes(): void
    {
        $names = self::getPluginNamesOfProject(
            [
                'psalm/plugin-laravel' => 'Psalm\\LaravelPlugin\\Plugin',
                'weirdan/doctrine-psalm-plugin' => 'Weirdan\\Doctrine\\Plugin',
                'vendor/library-plugin' => 'Vendor\\Library\\Plugin',
                'vendor/psalm-plugin-psalm-plugin-extra' => 'Vendor\\Extra\\Plugin',
                'foo/psalm-plugin' => 'Foo\\Plugin',
            ],
            '{}',
            '<psalm loadLibraryPlugins="false">
                <plugins>
                    <pluginClass class="\\psalm\\laravelplugin\\plugin" />
                    <pluginClass class="Weirdan\\Doctrine\\Plugin" />
                    <pluginClass class="Vendor\\Library\\Plugin" />
                    <pluginClass class="Vendor\\Extra\\Plugin" />
                    <pluginClass class="Foo\\Plugin" />
                    <pluginClass class="Acme\\One\\MyPlugin" />
                    <pluginClass class="Other\\MyPlugin" />
                    <pluginClass class="Acme\\PLUGIN" />
                    <pluginClass class="Psalm\\LaravelPlugin\\Plugin" />
                </plugins>
            </psalm>',
            // as the --plugin option adds them: relative to the working directory
            ['examples/plugins/InternalChecker.php', './examples/plugins/InternalChecker.php'],
        );

        $this->assertSame(
            [
                'psalm/laravel',
                'weirdan/doctrine',
                'vendor/library',
                'vendor/extra',
                'foo/psalm-plugin',
                'MyPlugin',
                'MyPlugin',
                'Acme\\PLUGIN',
                'examples/plugins/InternalChecker.php',
            ],
            $names,
        );
    }

    /**
     * @param array<string, string> $installed_plugins
     * @param list<string> $expected
     */
    #[DataProvider('providerNamesOfAutoEnabledPlugins')]
    public function testAutoEnabledPluginsAreNamedByTheirPackages(array $installed_plugins, array $expected): void
    {
        $this->assertSame(
            $expected,
            self::getPluginNamesOfProject(
                $installed_plugins,
                '{"require": {"symfony/framework-bundle": "^7", "laravel/framework": "^12", "doctrine/orm": "^3"},'
                . ' "require-dev": {"phpunit/phpunit": "^12", "mockery/mockery": "^1"}}',
                '<psalm></psalm>',
            ),
        );
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}>
     * @psalm-pure
     */
    public static function providerNamesOfAutoEnabledPlugins(): array
    {
        $own = ['psalm/symfony', 'psalm/laravel', 'weirdan/doctrine', 'psalm/phpunit', 'psalm/mockery'];

        return [
            // Psalm is not in the vendor directory of the project: the packages of its own installation name them
            'pluginPackagesNotInTheProject' => [[], $own],
            'pluginPackageInTheProject' => [
                ['acme/phpunit-plugin' => 'Psalm\\PhpUnitPlugin\\Plugin'],
                ['psalm/symfony', 'psalm/laravel', 'weirdan/doctrine', 'acme/phpunit', 'psalm/mockery'],
            ],
        ];
    }
}
