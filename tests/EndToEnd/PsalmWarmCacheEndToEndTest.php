<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Tests\TemporaryDirectory;
use ReflectionClass;

use function array_filter;
use function array_values;
use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function mkdir;
use function preg_match_all;
use function str_contains;
use function str_replace;
use function substr_count;
use function time;
use function touch;
use function unlink;
use function var_export;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Runs the psalm command again with the cache of a previous run
 */
final class PsalmWarmCacheEndToEndTest extends PsalmEndToEndTestCase
{
    public function testTheScanCacheOfAnotherCliPhpVersionIsNotReused(): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndCliPhpVersion_');

        try {
            mkdir($project_dir . '/src');
            file_put_contents($project_dir . '/src/a.php', "<?php\ntrait T {\n    public const C = 1;\n}\n");
            file_put_contents(
                $project_dir . '/psalm.xml',
                '<?xml version="1.0"?><psalm errorLevel="1" cacheDirectory="cache">'
                    . '<projectFiles><directory name="src"/></projectFiles></psalm>',
            );

            $results = [];

            foreach (['8.2', '8.1', '8.2', '8.1'] as $version) {
                $analysis = self::newProcess(
                    [PHP_BINARY, $this->psalm, '--no-progress', '--php-version=' . $version],
                    $project_dir,
                    self::agentEnvVarsToUnset(),
                );
                $analysis->run();
                $results[] = [$analysis->getExitCode(), $analysis->getOutput(), $analysis->getErrorOutput()];
            }
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertConstantDeclarationInTraitReported([false, true, false, true], $results);
    }

    public function testTheScanCacheOfAnotherComposerPhpVersionIsNotReused(): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndComposerPhpVersion_');

        try {
            mkdir($project_dir . '/vendor');
            file_put_contents($project_dir . '/vendor/autoload.php', "<?php\n");
            mkdir($project_dir . '/src');
            file_put_contents($project_dir . '/src/a.php', "<?php\ntrait T {\n    public const C = 1;\n}\n");
            file_put_contents(
                $project_dir . '/psalm.xml',
                '<?xml version="1.0"?><psalm errorLevel="1" cacheDirectory="cache">'
                    . '<projectFiles><directory name="src"/></projectFiles></psalm>',
            );

            $results = [];

            foreach (['^8.2', '^8.1'] as $constraint) {
                file_put_contents($project_dir . '/composer.json', '{"require": {"php": "' . $constraint . '"}}');
                $analysis = self::newProcess(
                    [PHP_BINARY, $this->psalm, '--no-progress'],
                    $project_dir,
                    self::agentEnvVarsToUnset(),
                );
                $analysis->run();
                $results[] = [$analysis->getExitCode(), $analysis->getOutput(), $analysis->getErrorOutput()];
            }
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertConstantDeclarationInTraitReported([false, true], $results);
    }

    /** The statements of a file do not depend on the installed packages, what the storages hold can */
    public function testTheParserCacheIsReusedAfterTheLockFileChanges(): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndLockFile_');

        try {
            mkdir($project_dir . '/src');
            file_put_contents($project_dir . '/src/a.php', "<?php\nfunction f(): int {\n    return 1;\n}\n");
            file_put_contents(
                $project_dir . '/psalm.xml',
                '<?xml version="1.0"?><psalm errorLevel="1" cacheDirectory="cache">'
                    . '<projectFiles><directory name="src"/></projectFiles></psalm>',
            );

            $runs = [];

            foreach (['{"packages": []}', '{"packages": [], "content-hash": "another"}'] as $i => $lock_file) {
                file_put_contents($project_dir . '/composer.lock', $lock_file);
                $dump_path = $project_dir . '/perf' . $i . '.json';
                $analysis = self::newProcess(
                    [PHP_BINARY, $this->psalm, '--no-progress', '--threads=1', '--debug-performance=' . $dump_path],
                    $project_dir,
                    self::agentEnvVarsToUnset(),
                );
                $analysis->run();
                $this->assertSame(0, $analysis->getExitCode(), $analysis->getOutput() . $analysis->getErrorOutput());

                /**
                 * @var array{parser: array{parses: int}, files: list<array{op: string, path: string, storage?: string}>}
                 */
                $dump = json_decode((string) file_get_contents($dump_path), true, 512, JSON_THROW_ON_ERROR);
                $scans = array_values(array_filter(
                    $dump['files'],
                    static fn(array $file): bool => $file['op'] === 'scan' && $file['path'] === 'src/a.php',
                ));
                $runs[] = ['parses' => $dump['parser']['parses'] > 0, 'storage' => $scans[0]['storage'] ?? null];
            }
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame(
            [['parses' => true, 'storage' => 'cold'], ['parses' => false, 'storage' => 'cold']],
            $runs,
        );
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerPluginDeclarations(): iterable
    {
        yield 'pluginClass' => ['<pluginClass class="Acme\Plugin"/>', []];
        yield 'plugin filename' => ['<plugin filename="plugin/Visitor.php"/>', []];
        yield '--plugin' => ['', ['--plugin=plugin/Visitor.php']];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('providerPluginDeclarations')]
    public function testTheStorageCachesFollowAChangeOfAPlugin(string $plugins, array $args): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndPluginChange_');

        $visitor = static fn(string $hook_body): string => <<<PHP
            <?php
            namespace Acme;

            use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
            use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;

            final class Visitor implements AfterClassLikeVisitInterface
            {
                public static function afterClassLikeVisit(AfterClassLikeVisitEvent \$event): void
                {
                    $hook_body
                }
            }

            PHP;

        try {
            mkdir($project_dir . '/vendor');
            file_put_contents(
                $project_dir . '/vendor/autoload.php',
                '<?php require_once ' . var_export((new ReflectionClass(ClassLoader::class))->getFileName(), true)
                    . ";\n" . <<<'PHP'
                    $loader = new \Composer\Autoload\ClassLoader();
                    $loader->addPsr4('Acme\\', dirname(__DIR__) . '/plugin');
                    $loader->register();
                    return $loader;

                    PHP,
            );
            mkdir($project_dir . '/plugin');
            file_put_contents(
                $project_dir . '/plugin/Plugin.php',
                <<<'PHP'
                    <?php
                    namespace Acme;

                    use Psalm\Plugin\PluginEntryPointInterface;
                    use Psalm\Plugin\RegistrationInterface;
                    use SimpleXMLElement;

                    final class Plugin implements PluginEntryPointInterface
                    {
                        public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void
                        {
                            class_exists(Visitor::class);
                            $registration->registerHooksFromClass(Visitor::class);
                        }
                    }

                    PHP,
            );
            file_put_contents($project_dir . '/plugin/Visitor.php', $visitor(''));
            mkdir($project_dir . '/src');
            file_put_contents($project_dir . '/src/User.php', "<?php\nfinal class User\n{\n    public int \$id;\n}\n");
            file_put_contents(
                $project_dir . '/psalm.xml',
                '<?xml version="1.0"?><psalm errorLevel="1" cacheDirectory="cache" findUnusedCode="false">'
                    . '<projectFiles><directory name="src"/></projectFiles>'
                    . '<plugins>' . $plugins . '</plugins></psalm>',
            );

            $results = [];

            foreach (['', '$event->getStorage()->suppressed_issues[] = \'MissingConstructor\';'] as $hook_body) {
                if ($hook_body !== '') {
                    file_put_contents($project_dir . '/plugin/Visitor.php', $visitor($hook_body));
                    // a later mtime than the first run saw, whatever the resolution of the file system
                    touch($project_dir . '/plugin/Visitor.php', time() + 10);
                }

                $analysis = self::newProcess(
                    [PHP_BINARY, $this->psalm, '--no-progress', '--threads=1', ...$args],
                    $project_dir,
                    self::agentEnvVarsToUnset(),
                );
                $analysis->run();
                $results[] = [$analysis->getExitCode(), $analysis->getOutput() . $analysis->getErrorOutput()];
            }
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame(2, $results[0][0], $results[0][1]);
        $this->assertStringContainsString('MissingConstructor', $results[0][1]);
        $this->assertSame(0, $results[1][0], $results[1][1]);
    }

    /**
     * @param list<bool> $expected
     * @param list<array{?int, string, string}> $results exit code, stdout and stderr of each run
     */
    private function assertConstantDeclarationInTraitReported(array $expected, array $results): void
    {
        foreach ($expected as $i => $reported) {
            [$exit_code, $output, $error_output] = $results[$i];
            $this->assertSame($reported ? 2 : 0, $exit_code, "run $i: " . $output . $error_output);
            $this->assertSame(
                $reported,
                str_contains($output, 'ConstantDeclarationInTrait'),
                "run $i: " . $output . $error_output,
            );
        }
    }

    public function testParseErrorIsReportedOnEveryRunWithAWarmCache(): void
    {
        $this->runPsalmInit(1);
        file_put_contents(self::$tmpDir . '/src/Clean.php', "<?php\nfunction clean(): void {}\n");
        $broken_file = self::$tmpDir . '/src/Broken.php';
        file_put_contents($broken_file, "<?php\nfunction f() {\n    echo 1\n}\n");

        for ($run = 1; $run <= 3; $run++) {
            $result = $this->runPsalm(['--no-progress'], self::$tmpDir, true);

            $this->assertSame(1, substr_count($result['STDOUT'], 'ParseError'), "run $run");
        }

        file_put_contents($broken_file, "<?php\nfunction f() {\n    echo 1;\n}\n");

        $result = $this->runPsalm(['--no-progress'], self::$tmpDir, true);

        $this->assertSame(0, substr_count($result['STDOUT'], 'ParseError'));
    }

    public function testAnIncludePathFollowsAConstantOfTheAutoloader(): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndIncludeConstant_');

        try {
            mkdir($project_dir . '/src');
            mkdir($project_dir . '/i1');
            mkdir($project_dir . '/i2');
            file_put_contents($project_dir . '/i1/inc.php', '<?php $fromInc = "a";');
            file_put_contents($project_dir . '/i2/inc.php', '<?php $fromInc = [1];');
            file_put_contents(
                $project_dir . '/src/A.php',
                '<?php require MY_DIR . "/inc.php"; echo $fromInc;',
            );
            file_put_contents(
                $project_dir . '/psalm.xml',
                '<?xml version="1.0"?><psalm errorLevel="1" autoloader="boot.php" cacheDirectory="cache"'
                    . ' findUnusedVariablesAndParams="false"><projectFiles><directory name="src"/></projectFiles></psalm>',
            );

            $types = [];

            foreach (['i1', 'i1', 'i2', 'i2', 'i1'] as $dir) {
                file_put_contents($project_dir . '/boot.php', '<?php define("MY_DIR", __DIR__ . "/' . $dir . '");');
                $result = $this->runPsalm(['--no-progress', '--monochrome'], $project_dir, $dir === 'i2');
                preg_match_all('/^ERROR: (\w+)/m', $result['STDOUT'], $matches);
                $types[] = $matches[1];
            }
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame([[], [], ['InvalidArgument'], ['InvalidArgument'], []], $types);
    }

    public function testAParameterAMethodStopsUsingIsReportedWithAWarmCache(): void
    {
        $this->initUnusedCodeProject();
        $file = self::$tmpDir . '/src/Counter.php';
        $write = static fn(string $returned): int|false => file_put_contents($file, <<<PHP
            <?php
            final class Counter
            {
                public function next(int \$step): int
                {
                    return $returned;
                }
            }

            echo (new Counter())->next(1);

            PHP);

        $write('$step');
        $this->assertSame([], $this->unusedParamLines());

        $write('1');
        $this->assertSame([4], $this->unusedParamLines());
    }

    public function testAParameterOnlyADeletedOverrideUsedIsReportedWithAWarmCache(): void
    {
        $this->initUnusedCodeProject();
        file_put_contents(self::$tmpDir . '/src/Shape.php', <<<'PHP'
            <?php
            class Shape
            {
                public function draw(int $size): void
                {
                    echo 'shape';
                }
            }

            (new Shape())->draw(1);

            PHP);
        $square = self::$tmpDir . '/src/Square.php';
        file_put_contents($square, <<<'PHP'
            <?php
            final class Square extends Shape
            {
                #[Override]
                public function draw(int $size): void
                {
                    echo $size;
                }
            }

            PHP);
        $this->assertSame([], $this->unusedParamLines());

        unlink($square);
        $this->assertSame([4], $this->unusedParamLines());
    }

    private function initUnusedCodeProject(): void
    {
        $this->runPsalmInit(1);
        unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm runTaintAnalysis="false"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
    }

    /**
     * The lines of the parameters reported as unused, by a run reusing the cache of the previous one
     *
     * @return list<int>
     */
    private function unusedParamLines(): array
    {
        $process = $this->runPsalmInTheProject(['--threads=1', '--output-format=json']);

        $this->assertContains($process->getExitCode(), [0, 2], $process->getOutput() . $process->getErrorOutput());
        /** @var list<array{type: string, line_from: int}> $issues */
        $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $lines = [];
        foreach ($issues as $issue) {
            if ($issue['type'] === 'UnusedParam' || $issue['type'] === 'PossiblyUnusedParam') {
                $lines[] = $issue['line_from'];
            }
        }

        return $lines;
    }
}
