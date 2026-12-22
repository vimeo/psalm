<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\Mcp\Worker;
use Symfony\Component\Process\Process;

use function array_diff_key;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function basename;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function get_extension_funcs;
use function get_loaded_extensions;
use function glob;
use function hash;
use function implode;
use function json_decode;
use function json_encode;
use function ksort;
use function mkdir;
use function preg_replace;
use function realpath;
use function sort;
use function str_contains;
use function str_replace;
use function strtolower;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const FILE_APPEND;
use const GLOB_ONLYDIR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * A run on a warm cache gives the answer of a run without a cache, whatever PHP the runs before it were given
 */
final class PsalmCacheKeyEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $project;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-cache-key-' . uniqid('', true);
        mkdir($this->project . '/src', 0o777, true);
    }

    #[Override]
    public function tearDown(): void
    {
        Config::removeCacheDirectory($this->project);

        parent::tearDown();
    }

    public function testACacheOfARuntimeWithOtherDisabledFunctionsIsNotRead(): void
    {
        $this->writeConfig();
        file_put_contents(
            $this->project . '/src/A.php',
            "<?php\n\nif (!function_exists('phpinfo')) {\n    final class A { public const VALUE = 'polyfill'; }\n"
                . "} else {\n    final class A { public const VALUE = 123; }\n}\n",
        );
        file_put_contents($this->project . '/src/b.php', "<?php\n\nfunction value(): int\n{\n    return A::VALUE;\n}\n");

        $this->psalm([]);

        $this->assertWarmIsCold([], ['-d', 'disable_functions=phpinfo']);
    }

    public function testRuntimesWithOtherNativeSymbolsShareOnlyTheParsedStatements(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");

        $this->psalm([]);
        $this->psalm([], ['-d', 'disable_functions=phpinfo']);

        $this->assertSame(
            [
                'classlike_cache' => 2,
                'file_cache' => 2,
                'file_reference' => 2,
                'library-stubs' => 1,
                'php-parser' => 1,
            ],
            $this->countKeys(),
        );
    }

    public function testRunsWithOtherIssueSettingsShareOnlyTheParsedStatements(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");

        $this->psalm([]);
        $this->psalm(['--error-level=3']);
        $this->writeConfig('<issueHandlers><UnusedClass errorLevel="info"/></issueHandlers>');
        $this->psalm([]);

        $this->assertSame(
            [
                'classlike_cache' => 3,
                'file_cache' => 3,
                'file_reference' => 3,
                'library-stubs' => 1,
                'php-parser' => 1,
            ],
            $this->countKeys(),
        );
    }

    #[TestWith(['--find-unused-code'])]
    #[TestWith(['--find-dead-code'])]
    #[TestWith(['--find-unused-variables'])]
    #[TestWith(['--find-unused-psalm-suppress'])]
    public function testRunsWithAndWithoutUnusedCodeShareAllButTheIssues(string $option): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");

        $this->psalm([]);
        $this->psalm([$option]);

        $this->assertSame(
            [
                'classlike_cache' => 1,
                'file_cache' => 1,
                'file_reference' => 2,
                'library-stubs' => 1,
                'php-parser' => 1,
            ],
            $this->countKeys(),
        );
    }

    public function testConsolidatesTheCacheOfARunWithTheSameOptions(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        $options = ['--taint-analysis', '--find-unused-code'];

        $this->psalm($options);
        $keys = $this->getKeys('');
        $this->runScript($this->psalm, ['--consolidate-cache', ...$options]);

        $this->assertSame($keys, $this->getKeys(''));
        foreach (['classlike_cache', 'file_cache', 'file_reference', 'php-parser'] as $layer) {
            $this->assertFileExists(
                $this->getCacheDirectory('') . '/' . $layer . '/' . $keys[$layer][0] . '/consolidated',
            );
        }
    }

    public function testEveryEntryPointOpensTheSameCaches(): void
    {
        $this->writeConfig('', 'phpVersion="8.1"');
        file_put_contents(
            $this->project . '/src/A.php',
            "<?php\n\nfinal class A\n{\n    public function before(): void\n    {\n    }\n}\n",
        );

        $this->assertSame([], $this->psalm([]));
        $keys = $this->getKeys('');
        $this->assertSame(
            ['classlike_cache', 'file_cache', 'file_reference', 'library-stubs', 'php-parser'],
            array_keys($keys),
        );
        $this->assertSame([], $this->psalm([]));
        $this->assertSame($keys, $this->getKeys(''));

        $storage_keys = array_intersect_key($keys, ['classlike_cache' => true, 'file_cache' => true]);
        $server = dirname($this->psalm) . '/psalm-language-server';
        foreach ([
            'psalm with a path' => [$this->psalm, [$this->project . '/src/A.php', '--threads=1'], 0, '', $keys],
            'psalter' => [
                $this->psalter,
                ['--dry-run', '--issues=MissingReturnType', '--threads=1'],
                0,
                '',
                $storage_keys,
            ],
            'psalm-refactor' => [
                $this->psalmRefactor,
                ['--dry-run', '--rename', 'A::before', '--to', 'A::after', '--threads=1'],
                2,
                '',
                $storage_keys,
            ],
            // at the end of its input, before the analysis
            'psalm-language-server' => [$server, [], 0, '-s', array_diff_key($keys, ['library-stubs' => true])],
        ] as $name => [$script, $args, $exit_code, $suffix, $expected_keys]) {
            Config::removeCacheDirectory($this->project . '/cache');
            $process = $this->runScript($script, $args);
            $this->assertSame($exit_code, $process->getExitCode(), $name . ': ' . $process->getErrorOutput());
            $this->assertSame($expected_keys, $this->getKeys($suffix), $name);
        }
    }

    public function testTheMcpServerCreatesNoCache(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class Answered {}\n");

        $process = $this->runScript(dirname($this->psalm) . '/psalm-mcp', ['--worker', '--threads=1'], [], json_encode([
            'name' => 'psalm_symbols',
            'arguments' => ['query' => 'Answered'],
            'report_path' => sys_get_temp_dir() . '/psalm-mcp-0123456789abcdef/check-1.json',
        ], JSON_THROW_ON_ERROR) . "\n");

        $this->assertStringContainsString(Worker::ANSWER . '{"status":"text"', $process->getOutput());
        $this->assertStringContainsString('Answered', $process->getOutput());
        $this->assertSame([], $this->getKeys(''));
        $this->assertSame([], $this->getKeys('-s'));
    }

    public function testAStubOfAPluginThatBecomesAProjectFileIsParsedAgain(): void
    {
        $this->writeConfig('<plugins><plugin filename="tools/StubPlugin.php"/></plugins>', 'phpVersion="7.4"');
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        mkdir($this->project . '/lib');
        file_put_contents(
            $this->project . '/lib/stub.php',
            "<?php\n\nfunction stubbed(int \$a): int\n{\n    return match (\$a) {\n        default => 1,\n    };\n}\n",
        );
        mkdir($this->project . '/tools');
        file_put_contents(
            $this->project . '/tools/StubPlugin.php',
            <<<'PHP'
                <?php

                use Psalm\Config;

                Config::getInstance()->addStubFile(dirname(__DIR__) . '/lib/stub.php');

                final class StubPlugin {}
                PHP,
        );

        $this->psalm([]);
        $config = str_replace(
            ['<directory name="src"/>', '<plugins><plugin filename="tools/StubPlugin.php"/></plugins>'],
            ['<directory name="src"/><directory name="lib"/>', ''],
            (string) file_get_contents($this->project . '/psalm.xml'),
        );
        file_put_contents($this->project . '/psalm.xml', $config);

        // PHP 7.4 has no match, which is parsed in a stub
        $issues = $this->psalm(['--no-cache']);
        $this->assertStringContainsString('ParseError lib/stub.php', implode("\n", $issues));
        $this->assertWarmIsCold([]);
    }

    /**
     * What the entry point of the plugin sets is there before the first scan of every run: only its hook is named
     *
     * @param list<string> $args
     */
    #[TestWith([[], 'config.issue_handlers, config.find_unused_variables, config.max_string_length'])]
    #[TestWith([
        ['--no-reflection-cache'],
        'config.issue_handlers, config.find_unused_variables, config.max_string_length',
    ])]
    #[TestWith([['--no-reference-cache'], 'config.issue_handlers, config.max_string_length'])]
    public function testDebugOutputNamesTheSettingsAPluginChanges(array $args, string $names): void
    {
        $this->writeConfig('<plugins><plugin filename="tools/SettingChanger.php"/></plugins>');
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        mkdir($this->project . '/tools');
        file_put_contents($this->project . '/tools/stub.phpstub', "<?php\n\nfinal class Stubbed {}\n");
        file_put_contents(
            $this->project . '/tools/SettingChanger.php',
            <<<'PHP'
                <?php

                use Psalm\Config;
                use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
                use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;

                Config::getInstance()->addStubFile(__DIR__ . '/stub.phpstub');
                Config::getInstance()->setCustomErrorLevel('UnusedClass', Config::REPORT_INFO);
                Config::getInstance()->addUniversalObjectCrate(ArrayObject::class);

                final class SettingChanger implements AfterClassLikeVisitInterface
                {
                    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
                    {
                        $event->getCodebase()->config->max_string_length = 5;
                        $event->getCodebase()->config->find_unused_variables = true;
                        $event->getCodebase()->config->setCustomErrorLevel('UnusedClass', Config::REPORT_ERROR);
                    }
                }
                PHP,
        );

        $output = $this->runScript($this->psalm, ['--debug', '--threads=1', ...$args])->getErrorOutput();

        $this->assertStringContainsString(
            "Changed after the caches were opened: $names\n",
            str_replace("\r\n", "\n", $output),
        );
    }

    public function testDebugOutputNamesNothingThatAFileScannerSetsWhileItIsLoaded(): void
    {
        $this->writeConfig(
            '<fileExtensions>'
                . '<extension name=".php"/><extension name=".tpl" scanner="tools/TemplateScanner.php"/>'
                . '</fileExtensions>',
        );
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        mkdir($this->project . '/tools');
        $this->writeTemplateScanner('getInt');
        file_put_contents(
            $this->project . '/tools/TemplateScanner.php',
            "\nPsalm\\Config::getInstance()->max_string_length = 5;\n",
            FILE_APPEND,
        );

        $output = $this->runScript($this->psalm, ['--debug', '--threads=1'])->getErrorOutput();

        $this->assertStringContainsString('Scanning files', $output);
        $this->assertStringNotContainsString('Changed after the caches were opened', $output);
    }

    public function testACacheOfARuntimeWithAnotherExtensionIsNotRead(): void
    {
        $extension = $this->findExtensionToDisable();
        if ($extension === null) {
            $this->markTestSkipped('No shared extension with a function that Psalm runs the same without');
        }
        [$name, $function] = $extension;
        $this->writeConfig();
        file_put_contents(
            $this->project . '/src/A.php',
            "<?php\n\nif (!function_exists('$function')) {\n    final class A { public const VALUE = 'polyfill'; }\n"
                . "} else {\n    final class A { public const VALUE = 123; }\n}\n",
        );
        file_put_contents($this->project . '/src/b.php', "<?php\n\nfunction value(): int\n{\n    return A::VALUE;\n}\n");
        $disable = '--disable-extension=' . $name;
        $this->assertNotSame($this->psalm(['--no-cache']), $this->psalm(['--no-cache', $disable]));

        $this->psalm([]);

        $this->assertWarmIsCold([$disable]);
    }

    public function testAChangedFileOfAPluginDirectoryIsSeen(): void
    {
        $this->writeConfig('<plugins><plugin filename="tools/Deprecator.php"/></plugins>');
        file_put_contents($this->project . '/src/A.php', "<?php\n\nnamespace App;\n\nfinal class A {}\n");
        file_put_contents($this->project . '/src/b.php', "<?php\n\nnew \\App\\A();\n");
        mkdir($this->project . '/tools');
        file_put_contents(
            $this->project . '/tools/Deprecator.php',
            <<<'PHP'
                <?php

                use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
                use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;

                require_once __DIR__ . '/Deprecation.php';

                final class Deprecator implements AfterClassLikeVisitInterface
                {
                    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
                    {
                        $event->getStorage()->deprecated = Deprecation::DEPRECATED;
                    }
                }
                PHP,
        );
        $this->writeDeprecation('true');

        $this->psalm([]);
        // within the second of the previous write
        $this->writeDeprecation('false');

        $this->assertWarmIsCold([]);
    }

    public function testACacheBelowThePluginDirectoryIsNotPartOfThePlugin(): void
    {
        $this->writeConfig('<plugins><plugin filename="tools/Deprecator.php"/></plugins>');
        file_put_contents(
            $this->project . '/psalm.xml',
            str_replace(
                'cacheDirectory="cache"',
                'cacheDirectory="tools/cache"',
                (string) file_get_contents($this->project . '/psalm.xml'),
            ),
        );
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        mkdir($this->project . '/tools');
        file_put_contents($this->project . '/tools/Deprecator.php', "<?php\n\nfinal class Deprecator {}\n");

        foreach (['cold', 'warm'] as $run) {
            $this->psalm([]);
            foreach (['classlike_cache', 'file_cache'] as $layer) {
                $keys = (array) glob($this->project . '/tools/cache/*/' . $layer . '/*', GLOB_ONLYDIR);
                $this->assertCount(1, $keys, $layer . ' of the ' . $run . ' run');
            }
        }
    }

    public function testAChangedFileScannerIsSeen(): void
    {
        $this->writeConfig(
            '<fileExtensions>'
                . '<extension name=".php"/><extension name=".tpl" scanner="tools/TemplateScanner.php"/>'
                . '</fileExtensions>',
        );
        file_put_contents($this->project . '/src/A.tpl', "<?php\n\nfinal class A {}\n");
        file_put_contents(
            $this->project . '/src/b.php',
            "<?php\n\nfunction value(): int\n{\n    return \\N\\TPL;\n}\n",
        );
        mkdir($this->project . '/tools');
        $this->writeTemplateScanner('getInt');

        $this->psalm([]);
        $this->writeTemplateScanner('getString');

        $this->assertWarmIsCold([]);
    }

    /**
     * @param list<string> $args
     * @param list<string> $php_options
     */
    private function assertWarmIsCold(array $args, array $php_options = []): void
    {
        $this->assertSame($this->psalm([...$args, '--no-cache'], $php_options), $this->psalm($args, $php_options));
    }

    /** @return array<string, int> the number of keys of each layer in the cache directory */
    private function countKeys(): array
    {
        return array_map(count(...), $this->getKeys(''));
    }

    /** @return array<string, list<string>> the keys of each layer in the cache directory with the suffix */
    private function getKeys(string $suffix): array
    {
        $keys = [];
        foreach ((array) glob($this->getCacheDirectory($suffix) . '/*/*', GLOB_ONLYDIR) as $directory) {
            $keys[basename(dirname((string) $directory))][] = basename((string) $directory);
        }
        // the compiled code of Psalm, not a layer of the cache
        unset($keys['opcache']);
        ksort($keys);

        return $keys;
    }

    private function getCacheDirectory(string $suffix): string
    {
        return $this->project . '/cache/' . hash('xxh3', (string) realpath($this->project)) . $suffix;
    }

    /** The file of a plugin directory, beside its entry file, that decides what the plugin does */
    private function writeDeprecation(string $deprecated): void
    {
        file_put_contents(
            $this->project . '/tools/Deprecation.php',
            "<?php\n\nfinal class Deprecation\n{\n    public const DEPRECATED = $deprecated;\n}\n",
        );
    }

    /** A scanner that declares the constant N\TPL, whose type is what the method of Psalm\Type gives */
    private function writeTemplateScanner(string $type_method): void
    {
        file_put_contents(
            $this->project . '/tools/TemplateScanner.php',
            <<<PHP
                <?php

                use Psalm\\Codebase;
                use Psalm\\Internal\\Scanner\\FileScanner;
                use Psalm\\Progress\\Progress;
                use Psalm\\Storage\\FileStorage;
                use Psalm\\Type;

                final class TemplateScanner extends FileScanner
                {
                    public function scan(
                        Codebase \$codebase,
                        FileStorage \$file_storage,
                        bool \$storage_from_cache = false,
                        ?Progress \$progress = null,
                    ): void {
                        parent::scan(\$codebase, \$file_storage, \$storage_from_cache, \$progress);
                        if (!\$storage_from_cache) {
                            \$file_storage->constants['N\\\\TPL'] = Type::$type_method();
                            \$codebase->addGlobalConstantType('N\\\\TPL', Type::$type_method());
                        }
                    }
                }
                PHP,
        );
    }

    /**
     * @return array{string, string}|null an extension that php.ini loads and that neither Psalm nor its restart
     *     needs, and one of its functions
     */
    private function findExtensionToDisable(): ?array
    {
        $process = self::newProcess([PHP_BINARY, '-n', '-r', 'echo json_encode(get_loaded_extensions());']);
        $process->mustRun();
        $composer_json = (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json');

        $kept = array_flip([
            // the serializer and the compressor of the caches
            'igbinary', 'zstd', 'lz4',
            // what Psalm restarts for, or without
            'zend opcache', 'xdebug', 'pcov', 'grpc', 'uopz', 'blackfire', 'uv',
        ]);
        /** @var string $name */
        foreach (json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR) as $name) {
            $kept[strtolower($name)] = true;
        }
        /** @var array{require: array<string, string>} $composer */
        $composer = json_decode($composer_json, true, 512, JSON_THROW_ON_ERROR);
        foreach ($composer['require'] as $package => $_) {
            $kept[strtolower((string) preg_replace('/^ext-/', '', $package))] = true;
        }

        // the restart drops every extension whose ini line contains the name: `xml` takes `simplexml` with it
        $kept_names = implode("\n", array_keys($kept));
        foreach (get_loaded_extensions() as $name) {
            $functions = get_extension_funcs($name);
            if (!str_contains($kept_names, strtolower($name)) && $functions !== false && $functions !== []) {
                return [$name, $functions[0]];
            }
        }

        return null;
    }

    private function writeConfig(string $elements = '', string $attributes = ''): void
    {
        file_put_contents(
            $this->project . '/psalm.xml',
            <<<XML
                <?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    resolveFromConfigFile="true"
                    cacheDirectory="cache"
                    findUnusedCode="false"
                    runTaintAnalysis="false"
                    $attributes
                    xmlns="https://getpsalm.org/schema/config"
                >
                    <projectFiles><directory name="src"/></projectFiles>
                    $elements
                </psalm>
                XML,
        );
    }

    /**
     * @param list<string> $args
     * @param list<string> $php_options
     */
    private function runScript(
        string $script,
        array $args,
        array $php_options = [],
        ?string $input = null,
    ): Process {
        $process = self::newProcess(
            [PHP_BINARY, ...$php_options, $script, '-c=' . $this->project . '/psalm.xml', ...$args],
            $this->project,
            self::agentEnvVarsToUnset(),
            $input,
        );
        $process->run();

        return $process;
    }

    /**
     * @param list<string> $args
     * @param list<string> $php_options
     * @return list<string> the issues, sorted
     */
    private function psalm(array $args, array $php_options = []): array
    {
        $process = $this->runScript(
            $this->psalm,
            ['--no-progress', '--output-format=json', '--threads=1', ...$args],
            $php_options,
        );

        $output = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($output, $process->getErrorOutput());

        $issues = [];
        /** @var array{type: string, file_name: string, line_from: int, message: string} $issue */
        foreach ($output as $issue) {
            $issues[] = $issue['type'] . ' ' . $issue['file_name'] . ':' . $issue['line_from'] . ' ' . $issue['message'];
        }
        sort($issues);

        return $issues;
    }
}
