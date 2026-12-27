<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tests\TemporaryDirectory;

use function array_keys;
use function array_map;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_dir;
use function json_encode;
use function mkdir;
use function realpath;
use function rmdir;
use function unlink;

use const GLOB_BRACE;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Runs Psalm on projects whose autoloader requires files that declare functions of the packages Psalm requires.
 */
final class ConflictingAutoloaderTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $project_dir;

    #[Override]
    protected function setUp(): void
    {
        $this->project_dir = (string) realpath(TemporaryDirectory::create('PsalmConflictingAutoloader_'));
        $this->write('psalm.xml', <<<'XML'
            <?xml version="1.0"?>
            <psalm errorLevel="1" runTaintAnalysis="false" findUnusedCode="false" resolveFromConfigFile="true"
                autoloader="loaded.php" xmlns="https://getpsalm.org/schema/config">
                <projectFiles><directory name="src"/></projectFiles>
            </psalm>
            XML);
        $this->write('loaded.php', '<?php');
    }

    #[Override]
    protected function tearDown(): void
    {
        self::removeDirectory($this->project_dir);
    }

    public function testAnotherMajorVersionOfAPackageOfPsalmDeclaresAFunctionInAnotherFile(): void
    {
        // amphp/sync 2 declares createChannelPair(int): array and synchronized() in src/functions.php
        $this->installPackage('amphp/sync', ['lib/functions.php' => <<<'PHP'
            <?php
            namespace Amp\Sync
            {
                use function strlen;

                function &createChannelPair(string $two): string
                {
                    $two = "{$two}${two}";

                    return $two;
                }

                function call(): int
                {
                    return strlen('two');
                }
            }
            PHP]);
        $this->write('src/run.php', <<<'PHP'
            <?php
            namespace Acme;

            echo \Amp\Sync\createChannelPair('two'), \Amp\Sync\call();
            \Amp\Sync\synchronized();
            PHP);

        $output = $this->analyse(true);

        self::assertStringContainsString('UndefinedFunction', $output);
        self::assertStringContainsString('Function Amp\Sync\synchronized does not exist', $output);
        self::assertStringContainsString('1 errors', $output);
    }

    public function testPsalmLoadsItsOwnVersionOfAFileOfTheSameName(): void
    {
        // amphp/sync 2 declares createChannelPair(int): array in src/functions.php
        $this->installPackage('amphp/sync', [
            'lib/chars.php' => "<?php\nnamespace Amp\\Serialization;\n\nfunction encodeUnprintableChars(): void {}\n",
            'src/functions.php' => <<<'PHP'
                <?php
                namespace Amp\Sync;

                function createChannelPair(string $one): string
                {
                    return $one;
                }
                PHP,
        ]);
        $this->write('loaded.php', <<<'PHP'
            <?php
            file_put_contents(
                __DIR__ . '/loaded.txt',
                (new ReflectionFunction('Amp\Sync\createChannelPair'))->getFileName(),
            );
            PHP);
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho \\Amp\\Sync\\createChannelPair('one');\n");

        self::assertStringContainsString('No errors found!', $this->analyse());
        self::assertSame(
            realpath(dirname(__DIR__, 2) . '/vendor/amphp/sync/src/functions.php'),
            file_get_contents($this->project_dir . '/loaded.txt'),
        );
    }

    public function testAConstantIsNotDeclaredTwice(): void
    {
        // amphp/process 2 declares IS_WINDOWS in src/functions.php
        $this->installPackage('amphp/process', [
            'lib/functions.php' => "<?php\nnamespace Amp\\Process;\n\nconst OTHER = [1, 2], IS_WINDOWS = 'one';\n",
            'lib/sync.php' => "<?php\nnamespace Amp\\Sync;\n\nfunction synchronized(): void {}\n",
        ]);
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho strlen(\\Amp\\Process\\IS_WINDOWS);\n");

        $output = $this->analyse();

        self::assertStringNotContainsString('already defined', $output);
        self::assertStringContainsString('No errors found!', $output);
    }

    public function testAFunctionMovedToAFileOfTheSameNameAsAnotherOneOfPsalm(): void
    {
        // Psalm's file of this name only declares functions under conditions
        $this->installPackage('symfony/polyfill-mbstring', [
            'bootstrap.php' => "<?php\nnamespace Amp\\Sync;\n\nfunction synchronized(int \$i): int { return \$i; }\n",
        ]);
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho \\Amp\\Sync\\synchronized(1);\n");

        self::assertStringContainsString('No errors found!', $this->analyse());
    }

    public function testTheProjectCallsAFunctionOfAFileOfTheSameNameWhileItIsLoaded(): void
    {
        $this->installPackage('amphp/sync', [
            'src/functions.php' => <<<'PHP'
                <?php
                namespace Amp\Sync;

                \define('ACME_SYNC', 'x');

                function createChannelPair(string $one): string
                {
                    return $one;
                }
                PHP,
            'src/init.php' => "<?php\n\\define('ACME_PAIR', \\Amp\\Sync\\createChannelPair(\\ACME_SYNC));\n",
        ]);
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho \\Amp\\Sync\\createChannelPair('one');\n");

        self::assertStringContainsString('No errors found!', $this->analyse());
    }

    public function testATruncatedFileOfTheProjectIsReportedAsPhpReportsIt(): void
    {
        $this->write('composer.json', '{"autoload": {"files": ["init.php"]}}');
        $this->write('init.php', "<?php\nnamespace");
        $this->write('src/run.php', '<?php');
        $this->dumpAutoload();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress'],
            $this->project_dir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        self::assertStringContainsString(
            'syntax error, unexpected end of file',
            $process->getOutput() . $process->getErrorOutput(),
        );
    }

    public function testThePackageOfPsalmIsTheAnalysedProject(): void
    {
        $this->write('composer.json', '{"name": "amphp/sync", "autoload": {"files": ["src/functions.php"]}}');
        $this->write('src/functions.php', <<<'PHP'
            <?php
            namespace Amp\Sync;

            function createChannelPair(string $dev): string
            {
                return $dev;
            }

            echo createChannelPair('dev');
            PHP);
        $this->dumpAutoload();

        self::assertStringContainsString('No errors found!', $this->analyse());
    }

    public function testAFileThatDeclaresNoFunctionOfPsalmIsStillRequired(): void
    {
        $this->write('composer.json', '{"autoload": {"files": ["init.php"]}}');
        $this->write('init.php', <<<'PHP'
            <?php
            namespace Amp\Sync;

            use function Amp\Sync\createChannelPair;

            final class Channels
            {
                public function createChannelPair(): void {}
            }

            $create = function (): void {};

            if (!\function_exists('Amp\Sync\createChannelPair')) {
                \define('ACME_GUARDED', true);
            }

            function acme_helper(): int
            {
                return 1;
            }
            PHP);
        $this->write('loaded.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/loaded.txt', (string) \Amp\Sync\acme_helper());
            PHP);
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho \\Amp\\Sync\\acme_helper(), \\ACME_GUARDED;\n");
        $this->dumpAutoload();

        self::assertStringContainsString('No errors found!', $this->analyse());
        self::assertSame('1', file_get_contents($this->project_dir . '/loaded.txt'));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerCodeThatDoesNotDeclareTheFunction(): iterable
    {
        $function = 'function createChannelPair(int $_size = 0): void {}';

        yield 'if with braces' => ["if (\PHP_VERSION_ID < 80000) { $function }"];
        yield 'if' => ["if (\PHP_VERSION_ID < 80000): $function endif;"];
        yield 'if with parentheses and a closure in the condition' => [
            "if ((function (): bool { return \PHP_VERSION_ID < (int) '80000'; })()): $function endif;",
        ];
        yield 'elseif' => ["if (\PHP_VERSION_ID < 70000): elseif (\PHP_VERSION_ID < 80000): $function endif;"];
        yield 'else' => ["if (\PHP_VERSION_ID >= 80000): else: $function endif;"];
        yield 'else if' => [
            "if (\PHP_VERSION_ID >= 80000) {} else if (\PHP_VERSION_ID < 80000): $function endif;",
        ];
        yield 'nested if' => [
            "if (\PHP_VERSION_ID < 80000): if (\PHP_VERSION_ID > 1): endif; $function endif;",
        ];
        yield 'if after a loop and a ternary' => [
            "\$i = 0; do { ++\$i; } while (\$i < 2); \$i = \$i ? (1) : 2; if (\$i) \$i = 1; "
                . "if (\PHP_VERSION_ID < 80000): $function endif;",
        ];
        yield 'if around HTML' => ["if (\PHP_VERSION_ID < 80000): ?> <?php $function endif ?> <?php "];
        yield 'while' => ["while (\PHP_VERSION_ID < 80000): $function endwhile;"];
        yield 'for' => ["for (; \PHP_VERSION_ID < 80000;): $function endfor;"];
        yield 'foreach' => ["foreach ([] as \$_): $function endforeach;"];
        yield 'switch' => ["switch (\PHP_VERSION_ID): case 80000: $function endswitch;"];

        $method = 'public static function createChannelPair(): void {}';

        foreach (['EndIf', 'EndWhile', 'EndFor', 'EndForeach', 'EndSwitch'] as $name) {
            yield "method after an enum case $name" => ["enum Step { case $name; $method }"];
        }
        yield 'method after a constant and a method named like keywords' => [
            "final class Step { const ENDIF = 1; static function endWhile(): void {} $method }",
        ];
        yield 'method after uses of names that are keywords' => [
            'final class Step { const ENDIF = 1, ENDFOR = self::ENDIF; static function run(int $endif): void'
                . " { self::run(endif: self::ENDFOR); } $method }",
        ];
    }

    #[DataProvider('providerCodeThatDoesNotDeclareTheFunction')]
    public function testAFileThatOnlyDeclaresAFunctionOfPsalmUnderAConditionOrAsAMethodIsStillRequired(string $code): void
    {
        $this->write('composer.json', '{"autoload": {"files": ["init.php"]}}');
        $this->write(
            'init.php',
            "<?php\nnamespace Amp\\Sync;\n\n$code\n\nfunction acme_helper(): int { return 1; }\n",
        );
        $this->write('loaded.php', "<?php\nfile_put_contents(__DIR__ . '/loaded.txt', (string) \\Amp\\Sync\\acme_helper());\n");
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho \\Amp\\Sync\\acme_helper();\n");
        $this->dumpAutoload();

        self::assertStringContainsString('No errors found!', $this->analyse());
        self::assertSame('1', file_get_contents($this->project_dir . '/loaded.txt'));
    }

    public function testAFunctionAfterAnAlternativeSyntaxIsUnconditional(): void
    {
        // amphp/sync 2 declares createChannelPair() in src/functions.php
        $this->installPackage('amphp/sync', ['lib/functions.php' => <<<'PHP'
            <?php
            namespace Amp\Sync;

            foreach ([1] as $i):
                if ($i > 1):
                    \define('ACME_BIG', true);
                else:
                    \define('ACME_SMALL', true);
                endif;
            endforeach;

            function createChannelPair(string $two): string
            {
                return $two;
            }
            PHP]);
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho \\Amp\\Sync\\createChannelPair('two');\n");

        self::assertStringContainsString('No errors found!', $this->analyse());
    }

    public function testAFunctionAfterNamesThatAreKeywordsIsUnconditional(): void
    {
        // amphp/sync 2 declares createChannelPair() in src/functions.php
        $this->installPackage('amphp/sync', ['lib/functions.php' => <<<'PHP'
            <?php
            namespace Amp\Sync;

            final class Query
            {
                public static function if(bool $condition): bool
                {
                    return $condition;
                }

                public static function while(bool $condition): bool
                {
                    return $condition ? self::if(false) : true;
                }
            }

            function createChannelPair(string $two): string
            {
                return $two;
            }
            PHP]);
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho \\Amp\\Sync\\createChannelPair('two');\n");

        self::assertStringContainsString('No errors found!', $this->analyse());
    }

    /**
     * @param array<string, string> $files
     */
    private function installPackage(string $name, array $files): void
    {
        $this->write('package/composer.json', json_encode(
            ['name' => $name, 'version' => '1.0.0', 'autoload' => ['files' => array_keys($files)]],
            JSON_THROW_ON_ERROR,
        ));
        foreach ($files as $file => $code) {
            $this->write('package/' . $file, $code);
        }
        $this->write('composer.json', json_encode([
            'require' => [$name => '1.0.0'],
            'repositories' => [
                ['type' => 'path', 'url' => 'package', 'options' => ['symlink' => false]],
                ['packagist.org' => false],
            ],
        ], JSON_THROW_ON_ERROR));

        self::newProcess(['composer', 'install', '--no-interaction', '--no-plugins'], $this->project_dir)->mustRun();
    }

    private function dumpAutoload(): void
    {
        self::newProcess(['composer', 'dump-autoload', '--no-interaction', '--no-plugins'], $this->project_dir)
            ->mustRun();
    }

    private function analyse(bool $has_issues = false): string
    {
        $result = $this->runPsalm(['--no-cache', '--no-progress'], $this->project_dir, $has_issues, false);

        return $result['STDOUT'] . $result['STDERR'];
    }

    private function write(string $path, string $contents): void
    {
        $dir = dirname($this->project_dir . '/' . $path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($this->project_dir . '/' . $path, $contents);
    }

    private static function removeDirectory(string $dir): void
    {
        foreach (array_map('strval', (array) glob($dir . '/{,.}[!.]*', GLOB_BRACE)) as $entry) {
            if (is_dir($entry)) {
                self::removeDirectory($entry);
            } else {
                unlink($entry);
            }
        }

        rmdir($dir);
    }
}
