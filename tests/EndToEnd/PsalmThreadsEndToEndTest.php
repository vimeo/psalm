<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psalm\Tests\Config\Plugin\ReportableFilePlugin;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_values;
use function basename;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function in_array;
use function json_decode;
use function mkdir;
use function preg_replace;
use function sort;
use function str_contains;
use function str_replace;
use function substr_count;
use function ucfirst;
use function unlink;

use const FILE_APPEND;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Runs the psalm command with several threads, and with one
 */
final class PsalmThreadsEndToEndTest extends PsalmEndToEndTestCase
{
    // Psalm forks its workers only with these extensions (never on Windows)
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testFilesAPluginMakesReportableAtBootAreReportedByEveryWorker(): void
    {
        $this->runPsalmInit(1);
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            ['<psalm', '</psalm>'],
            [
                '<psalm runTaintAnalysis="false"',
                '<plugins><pluginClass class="' . ReportableFilePlugin::class . '" /></plugins></psalm>',
            ],
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        unlink(self::$tmpDir . '/src/FileWithErrors.php');

        // enough files for scanning and analysis to fork worker processes
        for ($i = 0; $i < 520; $i++) {
            file_put_contents(self::$tmpDir . "/src/f$i.php", "<?php\n\nfunction f$i(): void {}\n");
        }

        mkdir(self::$tmpDir . '/compiled');
        file_put_contents(
            self::$tmpDir . '/compiled/view.php',
            "<?php\n\nfunction orderTotal(): int\n{\n    return 'total';\n}\n",
        );
        file_put_contents(
            self::$tmpDir . '/compiled/partial.php',
            "<?php\n\nfunction orderRow(): void {}\n\nfunction orderRow(): void {}\n",
        );

        $process = new Process(
            [
                PHP_BINARY,
                $this->psalm,
                '--no-cache',
                '--debug',
                '--threads=2',
                '--scan-threads=2',
                '--output-format=json',
            ],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->setTimeout(self::PROCESS_TIMEOUT);
        $process->run();

        $this->assertStringContainsString('Forking process for scanning', $process->getErrorOutput());
        // once for the scan and the analysis, which both fork
        $this->assertSame(1, substr_count($process->getErrorOutput(), 'Preloading'));

        /** @var list<array{type: string, file_name: string}> $issues */
        $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $compiled_issues = [];
        foreach ($issues as $issue) {
            if (str_contains($issue['file_name'], 'compiled')) {
                $compiled_issues[] = basename($issue['file_name']) . ': ' . $issue['type'];
            }
        }
        sort($compiled_issues);

        // DuplicateFunction is raised while scanning, the others while analyzing
        $this->assertSame(
            ['partial.php: DuplicateFunction', 'view.php: InvalidReturnStatement', 'view.php: InvalidReturnType'],
            $compiled_issues,
        );
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{int, int}>
     */
    public static function providerFilesAndPreloads(): iterable
    {
        yield 'as many files as threads: nothing forks' => [2, 0];
        yield 'more files than threads: the analysis forks' => [3, 1];
    }

    #[DataProvider('providerFilesAndPreloads')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testClassesArePreloadedOnlyWhenAPoolForks(int $files, int $preloads): void
    {
        $this->runPsalmInit(1);
        unlink(self::$tmpDir . '/src/FileWithErrors.php');

        for ($i = 0; $i < $files; $i++) {
            file_put_contents(self::$tmpDir . "/src/f$i.php", "<?php\n\nfunction f$i(): void {}\n");
        }

        $process = new Process(
            [PHP_BINARY, $this->psalm, '--no-cache', '--debug', '--threads=2', '--scan-threads=2'],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->setTimeout(self::PROCESS_TIMEOUT);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput());
        $this->assertSame($preloads, substr_count($process->getErrorOutput(), 'Preloading'));
        $this->assertSame($preloads, substr_count($process->getErrorOutput(), 'Forking analysis'));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testClassesArePreloadedWhenOnlyTheScanForks(): void
    {
        $this->runPsalmInit(1);
        unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(self::$tmpDir . '/src/f.php', "<?php\n\nfunction f(): void {}\n");
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '</psalm>',
            '<extraFiles><directory name="extra"/></extraFiles></psalm>',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        mkdir(self::$tmpDir . '/extra');

        for ($i = 0; $i < 520; $i++) {
            file_put_contents(self::$tmpDir . "/extra/e$i.php", "<?php\n\nfunction e$i(): void {}\n");
        }

        $process = new Process(
            [PHP_BINARY, $this->psalm, '--no-cache', '--debug', '--threads=2', '--scan-threads=2'],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->setTimeout(self::PROCESS_TIMEOUT);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput());
        $this->assertStringContainsString('Forking process for scanning', $process->getErrorOutput());
        $this->assertStringNotContainsString('Forking analysis', $process->getErrorOutput());
        $this->assertSame(1, substr_count($process->getErrorOutput(), 'Preloading'));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testTheScanPoolReportsTheSameIssuesAsASingleProcess(): void
    {
        $this->runPsalmInit(1);
        unlink(self::$tmpDir . '/src/FileWithErrors.php');

        // The file of A gets f() through B if B's file is populated before it, and g() takes the constant of the last
        // of A and B. 201 of each, as an odd number puts A and B in different workers when two take turns.
        for ($i = 0; $i < 201; $i++) {
            file_put_contents(
                self::$tmpDir . "/src/A$i.php",
                "<?php\nconst K{$i}_X = 1;\nfunction a$i(B$i \$_b): int { return f$i(); }\n",
            );
            file_put_contents(
                self::$tmpDir . "/src/B$i.php",
                "<?php\nconst K{$i}_X = 'b';\nclass B$i { public function c(C$i \$_c): void {} }\n",
            );
            file_put_contents(
                self::$tmpDir . "/src/C$i.php",
                "<?php\nclass C$i {}\nfunction f$i(): int { return 1; }\n"
                    . "/** @param K{$i}_* \$k */\nfunction g$i(\$k): int { return \$k; }\n",
            );
        }

        $messages = [];

        foreach ([1, 2] as $threads) {
            $process = $this->runPsalmInTheProject(
                ['--no-cache', '--debug', "--threads=$threads", "--scan-threads=$threads", '--output-format=json'],
            );
            $this->assertSame(
                $threads - 1,
                substr_count($process->getErrorOutput(), 'Forking process for scanning'),
            );

            /** @var list<array{type: string, message: string}> $issues */
            $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $messages[$threads] = [];
            foreach ($issues as $issue) {
                $messages[$threads][] = $issue['type'] . ': ' . $issue['message'];
            }
            sort($messages[$threads]);
        }

        $this->assertSame($messages[1], $messages[2]);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testTheScanPoolReportsARedeclaredNativeClassLikeASingleProcess(): void
    {
        $this->runPsalmInit(1, '8.1');
        unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm autoloader="bootstrap.php"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        // names the native classes before the files of the project are scanned
        file_put_contents(
            self::$tmpDir . '/bootstrap.php',
            "<?php\n/**\n * @throws JsonException\n * @throws Random\\RandomException\n * @param StreamBucket \$b\n */\nfunction boot(\$b): void {}\n",
        );
        file_put_contents(
            self::$tmpDir . '/src/JsonException.php',
            "<?php\nclass JsonException extends Exception {}\n",
        );
        file_put_contents(
            self::$tmpDir . '/src/RandomException.php',
            "<?php\nnamespace Random;\n\nfinal class RandomException extends \\Exception {}\n",
        );
        file_put_contents(self::$tmpDir . '/src/StreamBucket.php', "<?php\nfinal class StreamBucket {}\n");
        file_put_contents(
            self::$tmpDir . '/src/use.php',
            "<?php\nthrow new Random\\RandomException(StreamBucket::class);\n",
        );
        for ($i = 0; $i < 520; $i++) {
            file_put_contents(self::$tmpDir . "/src/f$i.php", "<?php\n\nfunction f$i(): void {}\n");
        }

        foreach ([1, 2] as $threads) {
            $process = $this->runPsalmInTheProject(
                ['--no-cache', '--debug', "--threads=$threads", "--scan-threads=$threads", '--output-format=json'],
            );
            $this->assertSame(
                $threads - 1,
                substr_count($process->getErrorOutput(), 'Forking process for scanning'),
            );

            /** @var list<array{type: string, file_name: string}> $issues */
            $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $types = [];
            foreach ($issues as $issue) {
                $types[] = basename($issue['file_name']) . ': ' . $issue['type'];
            }
            $this->assertSame(['JsonException.php: DuplicateClass'], $types, "$threads threads");
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testTheScanPoolReportsTheDuplicatesAProcessDroppedLikeASingleProcess(): void
    {
        $this->runPsalmInit(1);
        unlink(self::$tmpDir . '/src/FileWithErrors.php');

        $expected = [];
        for ($i = 0; $i < 20; $i++) {
            file_put_contents(self::$tmpDir . "/src/a$i.php", "<?php\nfinal class Item$i {}\n");
            // the process that scans this file without the other one keeps the first declaration, and drops the second
            file_put_contents(
                self::$tmpDir . "/src/z$i.php",
                "<?php\nfinal class Item$i {}\nfinal class Item$i {}\n",
            );
            $expected[] = "z$i.php:2: Item$i in a$i.php";
            $expected[] = "z$i.php:3: Item$i in a$i.php";
        }
        sort($expected);

        for ($i = 0; $i < 520; $i++) {
            file_put_contents(self::$tmpDir . "/src/f$i.php", "<?php\n\nfunction f$i(): void {}\n");
        }

        foreach ([1, 2] as $threads) {
            $process = $this->runPsalmInTheProject(
                ['--no-cache', '--debug', "--threads=$threads", "--scan-threads=$threads", '--output-format=json'],
            );
            $this->assertSame(
                $threads - 1,
                substr_count($process->getErrorOutput(), 'Forking process for scanning'),
            );

            /** @var list<array{type: string, file_name: string, line_from: int, message: string}> $issues */
            $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $duplicates = [];
            foreach ($issues as $issue) {
                if ($issue['type'] === 'DuplicateClass') {
                    $duplicates[] = basename($issue['file_name']) . ':' . $issue['line_from'] . ': '
                        . preg_replace('~^Class (\w+) has already been defined in .*/~', '$1 in ', $issue['message']);
                }
            }
            sort($duplicates);
            $this->assertSame($expected, $duplicates, "$threads threads");
        }
    }

    /**
     * The classes the autoloader's file names are scanned before the files of the project, so they keep the
     * declaration the autoloader gives: another one in a smaller or larger path is the duplicate.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testTheKeptDeclarationOfAClassIsAnalysedWhateverTheProcessesAndTheCache(): void
    {
        $this->runPsalmInit(1, '8.1');
        unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm autoloader="bootstrap.php"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));

        $kinds = [
            'class' => ['final class', ''],
            'enum' => ['enum', 'case A;'],
            'trait' => ['trait', ''],
        ];
        $params = $expected = [];

        foreach ($kinds as $kind => [$declaration, $members]) {
            foreach (['Before' => ['a'], 'After' => ['z'], 'Both' => ['a', 'z']] as $place => $duplicates) {
                $name = ucfirst($kind) . $place;
                // a docblock, as a trait is no type
                $params[] = " * @throws $name\n";
                file_put_contents(
                    self::$tmpDir . "/src/m$name.php",
                    "<?php\n$declaration $name {\n$members\npublic function f(): int { return 'kept'; }\n}\n",
                );
                $expected[] = "m$name.php:4: InvalidReturnType";

                foreach ($duplicates as $prefix) {
                    file_put_contents(
                        self::$tmpDir . "/src/$prefix$name.php",
                        "<?php\n$declaration $name {\n$members\npublic function g(): int { return 'dropped'; }\n}\n",
                    );
                    $expected[] = "$prefix$name.php:2: DuplicateClass";
                }

                if ($kind === 'trait') {
                    file_put_contents(
                        self::$tmpDir . "/src/u$name.php",
                        "<?php\nfinal class Uses$name { use $name; }\n",
                    );
                }
            }
        }
        sort($expected);

        file_put_contents(
            self::$tmpDir . '/bootstrap.php',
            "<?php\nspl_autoload_register(static function (string \$class): void {\n"
                . "    if (is_file(\$file = __DIR__ . \"/src/m\$class.php\")) {\n        require \$file;\n    }\n});\n"
                . "/**\n" . implode('', $params) . " */\nfunction boot(): void {}\n",
        );
        for ($i = 0; $i < 520; $i++) {
            file_put_contents(self::$tmpDir . "/src/f$i.php", "<?php\n\nfunction f$i(): void {}\n");
        }

        foreach ([1, 2] as $threads) {
            foreach (['no cache', 'empty cache', 'full cache', 'partial cache'] as $cache) {
                if ($cache === 'empty cache') {
                    $this->runPsalmInTheProject(['--clear-cache']);
                } elseif ($cache === 'partial cache') {
                    // enough changed files for the scan to fork, while the duplicates come from the cache
                    for ($i = 0; $i < 400; $i++) {
                        file_put_contents(self::$tmpDir . "/src/f$i.php", "\n", FILE_APPEND);
                    }
                }

                $process = $this->runPsalmInTheProject([
                    $cache === 'no cache' ? '--no-cache' : '--no-diff',
                    '--debug',
                    "--threads=$threads",
                    "--scan-threads=$threads",
                    '--output-format=json',
                ]);
                $this->assertSame(
                    $threads === 2 && $cache !== 'full cache' ? 1 : 0,
                    substr_count($process->getErrorOutput(), 'Forking process for scanning'),
                    "$threads threads, $cache",
                );
                /** @var list<array{type: string, file_name: string, line_from: int}> $issues */
                $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
                $reported = [];
                foreach ($issues as $issue) {
                    if (in_array($issue['type'], ['DuplicateClass', 'InvalidReturnType'], true)) {
                        $reported[] = basename($issue['file_name']) . ":{$issue['line_from']}: {$issue['type']}";
                    }
                }
                sort($reported);
                $this->assertSame($expected, $reported, "$threads threads, $cache");
            }
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testClassesArePreloadedWhenTheFilesOfAPluginMakeTheAnalysisFork(): void
    {
        $this->runPsalmInit(1);
        unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><pluginClass class="' . ReportableFilePlugin::class . '" /></plugins></psalm>',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        file_put_contents(self::$tmpDir . '/src/f.php', "<?php\n\nfunction f(): void {}\n");
        mkdir(self::$tmpDir . '/compiled');
        file_put_contents(self::$tmpDir . '/compiled/view.php', "<?php\n\nfunction view(): void {}\n");
        file_put_contents(self::$tmpDir . '/compiled/partial.php', "<?php\n\nfunction partial(): void {}\n");

        $process = new Process(
            [PHP_BINARY, $this->psalm, '--no-cache', '--debug', '--threads=2'],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->setTimeout(self::PROCESS_TIMEOUT);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput());
        $this->assertStringContainsString('Forking analysis', $process->getErrorOutput());
        $this->assertSame(1, substr_count($process->getErrorOutput(), 'Preloading'));
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{list<string>}>
     */
    public static function providerCheckedPaths(): iterable
    {
        yield 'the whole project' => [[]];
        yield 'a path' => [['src']];
    }

    /** @param list<string> $paths */
    #[DataProvider('providerCheckedPaths')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testWorkersDoNotLoadAPackageOfTheProjectAutoloader(array $paths): void
    {
        $this->runPsalmInit(1);
        unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm autoloader="bootstrap.php"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        // the Task of amphp/parallel 1, found before the one Psalm's tasks implement
        file_put_contents(
            self::$tmpDir . '/bootstrap.php',
            "<?php\nspl_autoload_register(static function (string \$class): void {\n"
                . "    if (\$class === 'Amp\\\\Parallel\\\\Worker\\\\Task') {\n"
                . "        require __DIR__ . '/Task.php';\n    }\n}, true, true);\n",
        );
        file_put_contents(
            self::$tmpDir . '/Task.php',
            "<?php\nnamespace Amp\\Parallel\\Worker;\n\ninterface Task\n{\n"
                . "    public function run(Environment \$environment);\n}\n",
        );

        for ($i = 0; $i < 3; $i++) {
            file_put_contents(self::$tmpDir . "/src/f$i.php", "<?php\n\nfunction f$i(): void {}\n");
        }

        $process = new Process(
            [PHP_BINARY, $this->psalm, '--no-cache', '--debug', '--threads=2', ...$paths],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->setTimeout(self::PROCESS_TIMEOUT);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString('Forking analysis', $process->getErrorOutput());
    }

    /** @param list<string> $paths */
    #[DataProvider('providerCheckedPaths')]
    public function testRunWithOneThreadDoesNotLoadThePhpParserOfTheProjectAutoloader(array $paths): void
    {
        $this->runPsalmInit(1);
        unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm autoloader="bootstrap.php"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        // FuncCall as php-parser 5.6 has it, found before the one of Psalm like the one rector/rector bundles
        file_put_contents(
            self::$tmpDir . '/bootstrap.php',
            "<?php\nspl_autoload_register(static function (string \$class): void {\n"
                . "    if (\$class === 'PhpParser\\\\Node\\\\Expr\\\\FuncCall') {\n"
                . "        require __DIR__ . '/FuncCall.php';\n    }\n}, true, true);\n",
        );
        file_put_contents(self::$tmpDir . '/FuncCall.php', <<<'PHP'
            <?php
            namespace PhpParser\Node\Expr;

            class FuncCall extends \PhpParser\Node\Expr
            {
                public function __construct(public $name, public array $args = [], array $attributes = [])
                {
                    $this->attributes = $attributes;
                }

                public function getSubNodeNames(): array { return ['name', 'args']; }
                public function getType(): string { return 'Expr_FuncCall'; }
                public function isFirstClassCallable(): bool { return false; }
                public function getArgs(): array { return $this->args; }
            }
            PHP);
        file_put_contents(self::$tmpDir . '/src/f.php', "<?php\n\nclass_alias(ArrayObject::class, 'Items');\n");

        $process = new Process(
            [PHP_BINARY, $this->psalm, '--no-cache', '--threads=1', ...$paths],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->setTimeout(self::PROCESS_TIMEOUT);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testThreadedAnalysisKeepsTheParameterUsesOfEveryWorker(): void
    {
        $this->runPsalmInit(1);
        unlink(self::$tmpDir . '/src/FileWithErrors.php');

        // The worker that analyses Counter finishes first, and sees $step unused. The override that uses it is slower.
        file_put_contents(self::$tmpDir . '/src/ACounter.php', <<<'PHP'
            <?php
            class Counter
            {
                public function printCount(int $count, int $step): void
                {
                    echo $count;
                }

                public function reset(int $to): void
                {
                    echo 'reset';
                }
            }

            (new Counter())->reset(0);
            PHP);
        $slow = '';
        for ($i = 0; $i < 500; $i++) {
            $slow .= "        \$x .= strlen(\$x) . '$i';\n";
        }
        file_put_contents(self::$tmpDir . '/src/BStepCounter.php', <<<PHP
            <?php
            final class StepCounter extends Counter
            {
                #[Override]
                public function printCount(int \$count, int \$step): void
                {
                    echo \$step;
                }

                public function slow(string \$x): string
                {
            $slow        return \$x;
                }
            }

            echo (new StepCounter())->slow('');
            (new StepCounter())->printCount(1, 2);
            PHP);
        for ($i = 0; $i < 6; $i++) {
            file_put_contents(self::$tmpDir . "/src/f$i.php", "<?php\nfunction f$i(): void {}\nf$i();\n");
        }

        $process = new Process(
            [PHP_BINARY, $this->psalm, '--no-cache', '--threads=2', '--find-unused-code', '--output-format=json'],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->setTimeout(self::PROCESS_TIMEOUT);
        $process->run();
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());

        /** @var list<array{type: string, file_name: string, line_from: int}> $issues */
        $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $unused_params = array_values(array_filter(
            $issues,
            static fn(array $issue): bool => $issue['type'] === 'PossiblyUnusedParam',
        ));
        $this->assertCount(1, $unused_params);
        $this->assertSame('ACounter.php', basename($unused_params[0]['file_name']));
        $this->assertSame(9, $unused_params[0]['line_from']);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testUnusedSuppressionsOfAFileAnalysedByTwoWorkersAreAllReported(): void
    {
        $this->runPsalmInit(1);
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm runTaintAnalysis="false" findUnusedPsalmSuppress="true"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        unlink(self::$tmpDir . '/src/FileWithErrors.php');

        // The worker that analyses Child also analyses the constructor of ParentClass, and finishes first
        file_put_contents(self::$tmpDir . '/src/A_Child.php', "<?php\nfinal class Child extends ParentClass {}\n");
        $slow = '';
        for ($i = 0; $i < 500; $i++) {
            $slow .= "        \$a$i = strlen(\$x) + $i;\n        if (\$a$i > 3) { \$x .= 'y'; }\n";
        }
        file_put_contents(
            self::$tmpDir . '/src/B_Parent.php',
            "<?php\nclass ParentClass\n{\n    public int \$count;\n\n"
                . "    /** @psalm-suppress InvalidReturnType */\n    public function __construct()\n    {\n"
                . "        \$this->count = 1;\n    }\n\n"
                . "    /** @psalm-suppress InvalidArgument */\n    public function other(): void {}\n\n"
                . "    public function slow(string \$x): string\n    {\n$slow        return \$x;\n    }\n}\n",
        );
        for ($i = 0; $i < 6; $i++) {
            file_put_contents(self::$tmpDir . "/src/f$i.php", "<?php\n\nfunction f$i(): void {}\n");
        }

        $process = $this->runPsalmInTheProject(['--no-cache', '--threads=2', '--output-format=json']);

        /** @var list<array{type: string, line_from: int}> $issues */
        $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $lines = [];
        foreach ($issues as $issue) {
            if ($issue['type'] === 'UnusedPsalmSuppress') {
                $lines[] = $issue['line_from'];
            }
        }
        sort($lines);
        $this->assertSame([6, 12], $lines);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testABaselineEntryForOneOfTwoIssuesAtALocationCoversTheSameOneWithThreads(): void
    {
        $this->runPsalmInit(1);
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm runTaintAnalysis="false"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        unlink(self::$tmpDir . '/src/FileWithErrors.php');

        // The method of T is analysed in A and in B, by different workers. A is slower, so B is merged first.
        file_put_contents(self::$tmpDir . '/src/T.php', "<?php\ntrait T\n{\n    public function f(): void\n    {\n        \$this->missing();\n    }\n}\n");
        $slow = '';
        for ($i = 0; $i < 500; $i++) {
            $slow .= "        \$x .= strlen(\$x) . '$i';\n";
        }
        file_put_contents(
            self::$tmpDir . '/src/A.php',
            "<?php\nfinal class A\n{\n    use T;\n\n    public function slow(string \$x): string\n    {\n$slow        return \$x;\n    }\n}\n",
        );
        file_put_contents(self::$tmpDir . '/src/B.php', "<?php\nfinal class B\n{\n    use T;\n}\n");
        for ($i = 0; $i < 6; $i++) {
            file_put_contents(self::$tmpDir . "/src/f$i.php", "<?php\n\nfunction f$i(): void {}\n");
        }
        file_put_contents(
            self::$tmpDir . '/baseline.xml',
            '<?xml version="1.0"?><files><file src="src/T.php"><UndefinedMethod>'
                . '<code>missing</code></UndefinedMethod></file></files>',
        );

        foreach (['--threads=1', '--threads=2'] as $threads) {
            $process = $this->runPsalmInTheProject(
                ['--no-cache', $threads, '--use-baseline=baseline.xml', '--output-format=json'],
            );

            /** @var list<array{type: string, message: string}> $issues */
            $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $messages = [];
            foreach ($issues as $issue) {
                if ($issue['type'] === 'UndefinedMethod') {
                    $messages[] = $issue['message'];
                }
            }
            $this->assertSame(['Method B::missing does not exist'], $messages, $threads);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAPurityAnnotationIsSuggestedForATraitThatOnlyWorkersSawUsed(): void
    {
        $this->runPsalmInit(1);
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm runTaintAnalysis="false" suggestPurityAnnotations="true"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        unlink(self::$tmpDir . '/src/FileWithErrors.php');

        file_put_contents(self::$tmpDir . '/src/T.php', "<?php\ntrait T\n{\n    public function one(): int\n    {\n        return 1;\n    }\n}\n");
        file_put_contents(self::$tmpDir . '/src/Unused.php', "<?php\ntrait Unused\n{\n    public function two(): int\n    {\n        return 2;\n    }\n}\n");
        foreach (['A', 'B', 'C'] as $class) {
            file_put_contents(self::$tmpDir . "/src/$class.php", "<?php\nfinal class $class\n{\n    use T;\n}\n");
        }

        foreach (['--threads=1', '--threads=2'] as $threads) {
            $process = $this->runPsalmInTheProject(['--no-cache', $threads, '--output-format=json']);

            /** @var list<array{type: string, file_name: string}> $issues */
            $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $traits = [];
            foreach ($issues as $issue) {
                $file_name = basename($issue['file_name']);
                if ($issue['type'] === 'MissingImmutableAnnotation' && in_array($file_name, ['T.php', 'Unused.php'], true)) {
                    $traits[] = $file_name;
                }
            }
            // the methods of a trait that no class uses are not analysed, so nothing is known of them
            $this->assertSame(['T.php'], $traits, $threads);
        }
    }
}
