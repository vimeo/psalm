<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psalm\Tests\Config\Plugin\ReportableFilePlugin;
use Psalm\Tests\TemporaryDirectory;
use ReflectionClass;
use Symfony\Component\Process\Process;

use function array_column;
use function array_diff_key;
use function array_filter;
use function array_map;
use function array_reverse;
use function array_values;
use function assert;
use function basename;
use function dirname;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function getenv;
use function getmypid;
use function glob;
use function in_array;
use function is_link;
use function json_decode;
use function json_encode;
use function link;
use function ltrim;
use function microtime;
use function mkdir;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function realpath;
use function scandir;
use function sort;
use function str_contains;
use function str_repeat;
use function str_replace;
use function strlen;
use function substr;
use function substr_count;
use function symlink;
use function time;
use function touch;
use function unlink;
use function usleep;
use function var_export;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_EOL;
use const PREG_OFFSET_CAPTURE;

/**
 * Tests some of the most important use cases of the psalm command,
 * by launching a new process as if invoked by a real user.
 */
final class PsalmEndToEndTest extends PsalmEndToEndTestCase
{
    public function testHelpReturnsMessage(): void
    {
        $this->assertStringContainsString('Usage:', $this->runPsalm(['--help'], self::$tmpDir)['STDOUT']);
    }

    public function testVersionIsPrintedWithoutTheAutoloadersOfTheProject(): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndVersion_');

        try {
            file_put_contents($project_dir . '/composer.json', '{"require": {}}');

            $long = self::newProcess([PHP_BINARY, $this->psalm, '--version'], $project_dir, self::agentEnvVarsToUnset());
            $long->run();
            $short = self::newProcess([PHP_BINARY, $this->psalm, '-v'], $project_dir, self::agentEnvVarsToUnset());
            $short->run();
            $language_server = self::newProcess(
                [PHP_BINARY, __DIR__ . '/../../psalm-language-server', '--version'],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $language_server->run();
            $analysis = self::newProcess([PHP_BINARY, $this->psalm], $project_dir, self::agentEnvVarsToUnset());
            $analysis->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame(0, $long->getExitCode());
        $this->assertStringStartsWith('Psalm ', $long->getOutput());
        $this->assertSame('', $long->getErrorOutput());
        $this->assertSame($long->getOutput(), $short->getOutput());
        $this->assertSame($long->getOutput(), $language_server->getOutput());
        $this->assertSame(1, $analysis->getExitCode());
        $this->assertStringContainsString('Could not find any composer autoloaders', $analysis->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideThrowingAutoloaders(): iterable
    {
        yield 'a file of the autoloader' => ["<?php\nthrow new RuntimeException('boot failed');\n"];
        yield 'an autoloader that throws for any class' => [
            "<?php\nspl_autoload_register(static function (string \$class): void {\n"
            . "    throw new LogicException('no autoloading of ' . \$class);\n}, true, true);\n"
            . "throw new RuntimeException('boot failed');\n",
        ];
    }

    #[DataProvider('provideThrowingAutoloaders')]
    public function testAProjectAutoloaderThatThrowsIsReported(string $boot): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndThrowingAutoloader_');
        mkdir($project_dir . '/src');

        try {
            file_put_contents($project_dir . '/composer.json', '{"autoload":{"files":["boot.php"]}}');
            file_put_contents($project_dir . '/boot.php', $boot);
            file_put_contents(
                $project_dir . '/psalm.xml',
                '<?xml version="1.0"?><psalm><projectFiles><directory name="src"/></projectFiles></psalm>',
            );

            self::newProcess(['composer', 'dump-autoload', '--no-interaction', '--no-plugins'], $project_dir)
                ->mustRun();

            $analysis = self::newProcess(
                [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress'],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $analysis->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame(1, $analysis->getExitCode(), $analysis->getOutput() . $analysis->getErrorOutput());
        $this->assertStringContainsString(
            'Uncaught RuntimeException: boot failed in ',
            $analysis->getErrorOutput(),
            $analysis->getOutput(),
        );
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     * @psalm-pure
     */
    public static function provideProjectCodeThatEndsTheProcess(): iterable
    {
        $autoloader = "<?php\nspl_autoload_register(static function (string \$class): void {\n"
            . "    if (is_file(__DIR__ . \"/lib/\$class.php\")) {\n"
            . "        require __DIR__ . \"/lib/\$class.php\";\n    }\n});\n";
        $exit = "<?php\nif (!defined('BASEPATH')) {\n    exit;\n}\n";
        $config = static fn(string $plugin): string => '<?xml version="1.0"?><psalm autoloader="autoloader.php">'
            . '<projectFiles><directory name="src"/></projectFiles><plugins>' . $plugin . '</plugins></psalm>';

        yield 'exit in the file of a class' => [
            ['autoloader.php' => $autoloader, 'lib/Child.php' => $exit . "class Child {}\n"],
            'loading the class Child with the autoloader of the project: the code it ran called exit() or die().'
                . ' The last file it included is %aChild.php',
        ];
        yield 'exit in the autoloader itself' => [
            [
                'autoloader.php' => "<?php\nspl_autoload_register(static function (string \$class): void {\n"
                    . "    if (\$class === 'Child') {\n        die();\n    }\n});\n",
            ],
            'loading the class Child with the autoloader of the project: the code it ran called exit() or die().',
        ];
        yield 'fatal error in the file of a class' => [
            [
                'autoloader.php' => $autoloader,
                'lib/Base.php' => "<?php\nclass Base { final public function delete(): void {} }\n",
                'lib/Child.php' => "<?php\nclass Child extends Base { public function delete(): void {} }\n",
            ],
            'loading the class Child with the autoloader of the project:'
                . ' Cannot override final method Base::delete() in %aChild.php:2',
        ];
        yield 'exit in the autoloader of the config' => [
            ['autoloader.php' => $exit],
            'loading the autoloader %aautoloader.php: the code it ran called exit() or die().'
                . ' The last file it included is %aautoloader.php',
        ];
        yield 'exit in a file of the Composer autoloader' => [
            ['boot.php' => $exit],
            'loading the autoloader %aautoload.php: the code it ran called exit() or die().'
                . ' The last file it included is %aboot.php',
        ];
        yield 'exit in the file of a plugin' => [
            [
                'psalm.xml' => $config('<plugin filename="lib/Plugin.php"/>'),
                'lib/Plugin.php' => $exit . "class Plugin {}\n",
            ],
            'loading the plugin file %aPlugin.php: the code it ran called exit() or die().'
                . ' The last file it included is %aPlugin.php',
        ];
        yield 'exit in the class of a plugin Composer finds' => [
            [
                'composer.json' => '{"autoload":{"classmap":["lib/"],"files":["boot.php"]}}',
                'psalm.xml' => $config('<pluginClass class="Plugin"/>'),
                'lib/Plugin.php' => $exit . "class Plugin {}\n",
            ],
            'loading the plugin file %aPlugin.php: the code it ran called exit() or die().'
                . ' The last file it included is %aPlugin.php',
        ];
        yield 'exit in the class of a plugin another autoloader finds' => [
            [
                'boot.php' => $autoloader,
                'psalm.xml' => $config('<pluginClass class="Plugin"/>'),
                'lib/Plugin.php' => $exit . "class Plugin {}\n",
            ],
            'loading the plugin Plugin: the code it ran called exit() or die().'
                . ' The last file it included is %aPlugin.php',
        ];
    }

    public function testADeprecationInAPackageDoesNotFailThePluginThatLoadsIt(): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndDeprecatedPackage_');
        mkdir($project_dir . '/src');
        mkdir($project_dir . '/lib');

        try {
            $files = [
                'composer.json' => '{"autoload":{"classmap":["lib/Plugin.php"]}}',
                'src/a.php' => "<?php\nfunction f(): int { return 1; }\n",
                // PHP reports it when it compiles the file, so not in a run that has the file from opcache
                'lib/Package.php' => "<?php\nfunction optional_first(\$a = 1, \$b) { return \$b; }\n",
                'lib/Plugin.php' => <<<'PHP'
                    <?php
                    final class Plugin implements \Psalm\Plugin\PluginEntryPointInterface
                    {
                        public function __invoke(
                            \Psalm\Plugin\RegistrationInterface $registration,
                            ?SimpleXMLElement $config = null,
                        ): void {
                            require_once __DIR__ . '/Package.php';
                            trigger_error('the package will change', E_USER_DEPRECATED);
                        }
                    }

                    PHP,
                'psalm.xml' => '<?xml version="1.0"?><psalm findUnusedCode="false">'
                    . '<projectFiles><directory name="src"/></projectFiles>'
                    . '<plugins><pluginClass class="Plugin"/></plugins></psalm>',
            ];
            foreach ($files as $file => $contents) {
                file_put_contents($project_dir . '/' . $file, $contents);
            }

            self::newProcess(['composer', 'dump-autoload', '--no-interaction', '--no-plugins'], $project_dir)
                ->mustRun();

            $analysis = self::newProcess(
                [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress', '--threads=1'],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $analysis->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame(0, $analysis->getExitCode(), $analysis->getOutput() . $analysis->getErrorOutput());
        // before PHP 8.5 the compiler prints its deprecation itself, whatever the error handler does
        $this->assertStringNotContainsString(
            'the package will change',
            $analysis->getOutput() . $analysis->getErrorOutput(),
        );
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('provideProjectCodeThatEndsTheProcess')]
    public function testProjectCodeThatEndsTheProcessIsReported(array $files, string $expected): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndExitingAutoloader_');
        mkdir($project_dir . '/src');
        mkdir($project_dir . '/lib');

        try {
            $files += [
                'autoloader.php' => "<?php\n",
                'boot.php' => "<?php\n",
                'composer.json' => '{"autoload":{"files":["boot.php"]}}',
                'src/a.php' => "<?php\nfunction f(): Child { return new Child(); }\n",
                'psalm.xml' => '<?xml version="1.0"?><psalm autoloader="autoloader.php">'
                    . '<projectFiles><directory name="src"/></projectFiles></psalm>',
            ];
            foreach ($files as $file => $contents) {
                file_put_contents($project_dir . '/' . $file, $contents);
            }

            self::newProcess(['composer', 'dump-autoload', '--no-interaction', '--no-plugins'], $project_dir)
                ->mustRun();

            $analysis = self::newProcess(
                [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress'],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $analysis->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame(1, $analysis->getExitCode(), $analysis->getOutput() . $analysis->getErrorOutput());
        $this->assertStringMatchesFormat(
            "%APsalm stopped while $expected\n",
            $analysis->getErrorOutput(),
            $analysis->getOutput(),
        );
    }

    /**
     * @return iterable<string, array{string|null, string}>
     * @psalm-pure
     */
    public static function providerPhpVersions(): iterable
    {
        yield 'of composer.json' => [null, 'ParseError'];
        yield 'of the config' => ['8.1', '"diagnostics":[]'];
    }

    #[DataProvider('providerPhpVersions')]
    public function testTheLanguageServerUsesThePhpVersionOfTheProject(?string $php_version, string $expected): void
    {
        $this->runPsalmInit(1);
        if ($php_version !== null) {
            $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
            file_put_contents(
                self::$tmpDir . '/psalm.xml',
                str_replace('<psalm', '<psalm phpVersion="' . $php_version . '"', $config),
            );
        }

        $root = (string) realpath(self::$tmpDir);
        $code = "<?php\nnamespace Acme\\SampleProject;\nenum Suit: string { case Hearts = 'h'; }\n";
        file_put_contents($root . '/src/Suit.php', $code);

        // the three slashes of a Windows path too
        $uri = 'file:///' . ltrim(str_replace('\\', '/', $root), '/');
        $input = '';
        foreach ([
            ['id' => 1, 'method' => 'initialize', 'params' => [
                'processId' => getmypid(),
                'rootUri' => $uri,
                'capabilities' => (object) [],
            ]],
            ['method' => 'initialized', 'params' => (object) []],
            ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => $uri . '/src/Suit.php',
                'languageId' => 'php',
                'version' => 1,
                'text' => $code,
            ]]],
        ] as $message) {
            $body = json_encode($message + ['jsonrpc' => '2.0'], JSON_THROW_ON_ERROR);
            $input .= 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;
        }

        [$server, $server_input] = $this->startLanguageServer($root);
        fwrite($server_input, $input);
        $output = self::waitForLanguageServer(
            $server,
            static fn(string $output): bool => str_contains($output, '"diagnostics":'),
        );
        self::stopLanguageServer($server, $server_input);

        $this->assertStringContainsString($expected, $output, self::languageServerErrors());
    }

    public function testTheLanguageServerKeepsADuplicateClassOfTheProjectScanForTheFileOpenedSecond(): void
    {
        $this->runPsalmInit(1);
        $root = (string) realpath(self::$tmpDir);
        $code = "<?php\nfinal class Foo {}\n";
        file_put_contents($root . '/src/A.php', $code);
        file_put_contents($root . '/src/B.php', $code);

        $uri = 'file:///' . ltrim(str_replace('\\', '/', $root), '/');
        [$server, $server_input] = $this->startLanguageServer($root);
        $send = static function (array $message) use ($server_input): void {
            $body = json_encode($message + ['jsonrpc' => '2.0'], JSON_THROW_ON_ERROR);
            fwrite($server_input, 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
        };
        $open = static fn(string $file_name): array => ['method' => 'textDocument/didOpen', 'params' => [
            'textDocument' => ['uri' => $uri . '/src/' . $file_name, 'languageId' => 'php', 'version' => 1, 'text' => $code],
        ]];
        $send(['id' => 1, 'method' => 'initialize', 'params' => [
            'processId' => getmypid(),
            'rootUri' => $uri,
            'capabilities' => (object) [],
        ]]);
        $send(['method' => 'initialized', 'params' => (object) []]);
        foreach (['A.php', 'B.php'] as $file_name) {
            $send($open($file_name));
            $output = self::waitForLanguageServer(
                $server,
                static fn(string $output): bool => isset(self::publishedIssueTypes($output)[$file_name]),
            );
        }
        self::stopLanguageServer($server, $server_input);

        $this->assertContains(
            'DuplicateClass',
            self::publishedIssueTypes($output)['B.php'] ?? [],
            $output . self::languageServerErrors(),
        );
    }

    /**
     * Not newProcess(): the server stops at the end of its input, and Symfony may never write to a pipe on Windows
     *
     * @return array{resource, resource} the process and its input
     */
    private function startLanguageServer(string $root): array
    {
        $server = proc_open(
            [PHP_BINARY, __DIR__ . '/../../psalm-language-server', '--root=' . $root],
            [
                0 => ['pipe', 'r'],
                1 => ['file', self::$tmpDir . '/lsp-stdout.txt', 'w'],
                2 => ['file', self::$tmpDir . '/lsp-stderr.txt', 'w'],
            ],
            $pipes,
            $root,
            array_diff_key(getenv(), self::agentEnvVarsToUnset()),
        );
        $this->assertIsResource($server);
        /** @var array{resource} $pipes */
        return [$server, $pipes[0]];
    }

    /**
     * @param resource $server
     * @param callable(string): bool $done
     * @return string the output of the server when $done holds of it, the server stopped or the timeout passed
     */
    private static function waitForLanguageServer($server, callable $done): string
    {
        $give_up = microtime(true) + (float) self::PROCESS_TIMEOUT;
        do {
            usleep(20_000);
            $running = proc_get_status($server)['running'];
            $output = (string) file_get_contents(self::$tmpDir . '/lsp-stdout.txt');
        } while (!$done($output) && $running && microtime(true) < $give_up);

        return $output;
    }

    /**
     * Lets the server stop by itself at the end of its input: on Windows, what a killed server leaves running or open
     * prevents the removal of the project directory
     *
     * @param resource $server
     * @param resource $input
     */
    private static function stopLanguageServer($server, $input): void
    {
        fclose($input);
        $give_up = microtime(true) + 30.0;
        while (($running = proc_get_status($server)['running']) && microtime(true) < $give_up) {
            usleep(20_000);
        }
        if ($running) {
            proc_terminate($server);
        }
        proc_close($server);
    }

    private static function languageServerErrors(): string
    {
        return (string) file_get_contents(self::$tmpDir . '/lsp-stderr.txt');
    }

    /**
     * @return array<string, list<string>> the issue types last published for each file
     * @psalm-pure
     */
    private static function publishedIssueTypes(string $output): array
    {
        $issue_types = [];
        $offset = 0;
        while (preg_match('/Content-Length: (\d+)\r\n\r\n/', $output, $matches, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $matches[0][1] + strlen($matches[0][0]);
            $offset = $start + (int) $matches[1][0];
            if (strlen($output) < $offset) {
                break;
            }
            /** @var object{method?: string, params?: object{uri?: string, diagnostics?: list<object{data?: object{type?: string}}>}} $message */
            $message = json_decode(substr($output, $start, $offset - $start), flags: JSON_THROW_ON_ERROR);
            if (($message->method ?? null) === 'textDocument/publishDiagnostics' && isset($message->params)) {
                $issue_types[basename($message->params->uri ?? '')] = array_map(
                    static fn(object $diagnostic): string => $diagnostic->data->type ?? '',
                    $message->params->diagnostics ?? [],
                );
            }
        }

        return $issue_types;
    }

    public function testExplainIgnoresTheProjectInTheCurrentDirectory(): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndExplain_');
        mkdir($project_dir . '/vendor');

        try {
            file_put_contents($project_dir . '/composer.json', '{');
            file_put_contents($project_dir . '/vendor/autoload.php', '<?php echo "project autoloader"; exit(3);');

            $known = self::newProcess([PHP_BINARY, $this->psalm, '--explain=83'], $project_dir, self::agentEnvVarsToUnset());
            $known->run();
            $unknown = self::newProcess(
                [PHP_BINARY, $this->psalm, '--explain=NotAnIssue'],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $unknown->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame(0, $known->getExitCode(), $known->getErrorOutput());
        $this->assertStringStartsWith('# PossiblyNullReference', $known->getOutput());
        $this->assertSame(1, $unknown->getExitCode());
        $this->assertSame('', $unknown->getOutput());
        $this->assertStringContainsString('Unknown issue: NotAnIssue', $unknown->getErrorOutput());
    }

    public function testInit(): void
    {
        $this->assertStringContainsString(
            'Created psalm.xml with errorLevel ',
            $this->runPsalmInit()['STDOUT'],
        );
        $this->assertFileExists(self::$tmpDir . '/psalm.xml');
    }

    public function testInitSaysALenientLevelIsWhereTheProjectStarts(): void
    {
        $output = $this->runPsalmInit(3)['STDOUT'];

        $this->assertStringContainsString('Created psalm.xml with errorLevel 3', $output);
        $this->assertStringContainsString('errorLevel 3 is where the project starts', $output);
        $this->assertStringContainsString('until it is 1', $output);
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideInitArguments')]
    public function testInitReportsAConfigItCannotWrite(array $args): void
    {
        // a link to a file of a directory that doesn't exist: no such config, and it can't be created
        if (!@symlink(self::$tmpDir . '/missing/psalm.xml', self::$tmpDir . '/psalm.xml')) {
            $this->markTestSkipped('Cannot create a symlink');
        }

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--init', ...$args],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Could not write to psalm.xml' . PHP_EOL, $process->getErrorOutput());
        $this->assertStringNotContainsString('Uncaught', $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function provideInitArguments(): iterable
    {
        yield 'level picked from the issues' => [[]];
        yield 'level given' => [['src', '3']];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideInitArgumentsWithOptions')]
    public function testInitTakesOtherOptionsAroundItsArguments(array $args): void
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--init', ...$args],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('Created psalm.xml with errorLevel 3', $process->getOutput());
        $this->assertStringContainsString(
            '<directory name="src" />',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        );
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function provideInitArgumentsWithOptions(): iterable
    {
        yield 'flags' => [['--no-cache', '-m', 'src', '3']];
        yield 'an option with a value' => [['src', '3', '--threads=1']];
        yield 'a value after a space' => [['-r', '.', 'src', '3']];
        yield 'the level as an option' => [['--error-level=3']];
        yield 'the level as an option, with a source directory' => [['src', '--error-level', '3']];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideInvalidInitArguments')]
    public function testInitRejectsInvalidArguments(array $args, string $message): void
    {
        $process = self::newProcess([PHP_BINARY, $this->psalm, ...$args], self::$tmpDir, self::agentEnvVarsToUnset());
        $process->run();

        $this->assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString($message . PHP_EOL, $process->getErrorOutput());
        $this->assertFileDoesNotExist(self::$tmpDir . '/psalm.xml');
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function provideInvalidInitArguments(): iterable
    {
        $level = '--error-level expects a number from 1 to 8';

        yield 'a value' => [
            ['--init=3'],
            '--init takes no value: use psalm --init [source_dir] [--error-level=LEVEL]',
        ];
        yield 'an error level out of range' => [['--init', '--error-level=9'], $level];
        yield 'two error levels' => [['--init', '--error-level=1', '--error-level=2'], $level];
        yield 'an argument out of range' => [
            ['--init', 'src', '9'],
            'Config strictness must be a number between 1 and 8 inclusive',
        ];
        yield 'the level as an argument and an option' => [
            ['--init', 'src', '3', '--error-level=3'],
            'Give the level of --init once: as its second argument or with --error-level',
        ];
        yield 'a value of one of several' => [
            ['--init=3', '--init', '--error-level=5'],
            '--init takes no value: use psalm --init [source_dir] [--error-level=LEVEL]',
        ];
        yield 'force without init' => [['--force'], '--force needs --init'];
        yield 'two roots' => [
            ['--init', '--error-level=3', '--root=src', '--root=src'],
            'Only one --root can be given',
        ];
    }

    #[DataProvider('provideConfigNames')]
    public function testInitReplacesAConfigOnlyWithForce(string $name): void
    {
        $config = self::$tmpDir . '/' . $name;
        file_put_contents($config, 'old');

        try {
            $command = [PHP_BINARY, $this->psalm, '--init', '--error-level=3'];
            $refused = self::newProcess($command, self::$tmpDir, self::agentEnvVarsToUnset());
            $refused->run();
            $after_refused = file_get_contents($config);

            $forced = self::newProcess([...$command, '--force'], self::$tmpDir, self::agentEnvVarsToUnset());
            $forced->run();
            $after_forced = (string) file_get_contents($config);
            $configs = glob(self::$tmpDir . '/psalm*xml*');
        } finally {
            unlink($config);
        }

        $this->assertSame(1, $refused->getExitCode());
        $this->assertStringContainsString(
            $name . ' already exists in the current directory: add --force to replace it' . PHP_EOL,
            $refused->getErrorOutput(),
        );
        $this->assertSame('old', $after_refused);

        $this->assertSame(0, $forced->getExitCode(), $forced->getErrorOutput());
        $this->assertStringContainsString('Created ' . $name . ' with errorLevel 3', $forced->getOutput());
        $this->assertStringContainsString('errorLevel="3"', $after_forced);
        $this->assertSame([$config], $configs);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideConfigNames(): iterable
    {
        yield 'psalm.xml' => ['psalm.xml'];
        yield 'psalm.xml.dist' => ['psalm.xml.dist'];
        yield 'psalm.dist.xml' => ['psalm.dist.xml'];
    }

    #[DataProvider('provideConfigNames')]
    public function testInitPicksTheLevelWhenItReplacesAConfig(string $name): void
    {
        $config = self::$tmpDir . '/' . $name;
        file_put_contents($config, 'old');

        try {
            $output = $this->runPsalm(['--init', '--force'], self::$tmpDir, false, false)['STDOUT'];
            $contents = (string) file_get_contents($config);
        } finally {
            unlink($config);
        }

        $this->assertStringContainsString('Created ' . $name . ' with errorLevel ', $output);
        $this->assertStringContainsString('(picked from the issues found', $output);
        $this->assertStringContainsString('<projectFiles>', $contents);
        $this->assertFileDoesNotExist(self::$tmpDir . '/psalm.xml');
    }

    public function testInitDoesNotTakeAValueOfForceForConsent(): void
    {
        file_put_contents(self::$tmpDir . '/psalm.xml', 'old');

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--init', '--error-level=3', '--force=false'],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('--force takes no value' . PHP_EOL, $process->getErrorOutput());
        $this->assertSame('old', file_get_contents(self::$tmpDir . '/psalm.xml'));
    }

    public function testInitKeepsAConfigThatAppearsDuringTheAnalysis(): void
    {
        // the class loader is asked for the class while Psalm scans the file that uses it
        $project_dir = self::createNestedProject(<<<'PHP'
            return new class extends Composer\Autoload\ClassLoader {
                public function findFile($class)
                {
                    if ($class === 'MissingClass') {
                        file_put_contents(dirname(__DIR__) . '/psalm.xml.dist', 'new');
                    }
                    return parent::findFile($class);
                }
            };
            PHP);
        file_put_contents($project_dir . '/src/a.php', '<?php new MissingClass();');

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--init', '--no-cache', '--threads=1'],
            $project_dir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertStringContainsString('Scanning files', $process->getErrorOutput());
        $this->assertStringContainsString('psalm.xml.dist already exists', $process->getErrorOutput());
        $this->assertSame(1, $process->getExitCode());
        $this->assertSame('new', file_get_contents($project_dir . '/psalm.xml.dist'));
        $this->assertFileDoesNotExist($project_dir . '/psalm.xml');
    }

    public function testInitReplacesAConfigAtOnce(): void
    {
        $project_dir = self::createNestedProject('return $loader;');
        file_put_contents($project_dir . '/psalm.xml', 'old');
        // another name of the same file: it would show a write into it
        link($project_dir . '/psalm.xml', $project_dir . '/old.xml');

        $this->runPsalm(['--init', '--error-level=3', '--force'], $project_dir, false, false);

        $this->assertSame('old', file_get_contents($project_dir . '/old.xml'));
        $this->assertStringContainsString(
            'errorLevel="3"',
            (string) file_get_contents($project_dir . '/psalm.xml'),
        );
    }

    public function testInitReplacesTheConfigALinkPointsTo(): void
    {
        $project_dir = self::createNestedProject('return $loader;');
        mkdir($project_dir . '/config');
        file_put_contents($project_dir . '/config/shared.xml', 'old');
        if (!@symlink('config/shared.xml', $project_dir . '/psalm.xml')) {
            $this->markTestSkipped('Cannot create a symlink');
        }

        $this->runPsalm(['--init', '--error-level=3', '--force'], $project_dir, false, false);

        $this->assertTrue(is_link($project_dir . '/psalm.xml'));
        $this->assertStringContainsString(
            'errorLevel="3"',
            (string) file_get_contents($project_dir . '/config/shared.xml'),
        );
    }

    public function testInitIgnoresTheConfigOfAParentDirectory(): void
    {
        $project_dir = self::createNestedProject('return $loader;');
        file_put_contents(self::$tmpDir . '/psalm.xml', 'parent');

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--init', '--error-level=3'],
            $project_dir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertFileExists($project_dir . '/psalm.xml');
        $this->assertSame('parent', file_get_contents(self::$tmpDir . '/psalm.xml'));
    }

    public function testInitMergesWhatThePluginsContributeInAnyOrder(): void
    {
        $plugins = [
            'mockery/mockery' => <<<'PHP'
                new PluginInitConfig(
                    projectFiles: ['tests', 'app'],
                    findUnusedCode: true,
                    issueLevels: [Issue\REDUNDANTCAST::class => 'suppress', Issue\MixedAssignment::class => 'info'],
                    notes: ['A note of Mockery'],
                )
                PHP,
            'laravel/framework' => <<<'PHP'
                new PluginInitConfig(
                    projectFiles: [$context->projectDir . '/app/', 'missing', 'artisan'],
                    ignoreFiles: ['storage'],
                    findUnusedCode: false,
                    ensureOverrideAttribute: false,
                    issueLevels: [Issue\RedundantCast::class => 'info', Issue\ClassMustBeFinal::class => 'info'],
                    forbiddenFunctions: ['var_dump', 'dd'],
                    notes: ['A note of Laravel with errorLevel="1"'],
                )
                PHP,
        ];

        foreach ([
            [$plugins, ['--error-level=3']],
            // an empty source directory is none
            [array_reverse($plugins), ['', '3']],
        ] as [$ordered_plugins, $args]) {
            $project_dir = self::createProjectWithInitPlugins($ordered_plugins);
            mkdir($project_dir . '/app');
            mkdir($project_dir . '/storage');
            mkdir($project_dir . '/tests');
            file_put_contents($project_dir . '/artisan', '');

            $process = self::newProcess(
                [PHP_BINARY, $this->psalm, '--init', ...$args],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $process->run();
            $contents = file_get_contents($project_dir . '/psalm.xml');
            self::recursiveRemoveDirectory($project_dir);

            // an analysis would show its progress there
            $this->assertSame('', $process->getErrorOutput());
            $this->assertStringContainsString(
                'A note of Laravel with errorLevel="1"' . PHP_EOL
                    . 'A note of Mockery' . PHP_EOL
                    . 'The plugins disagree about findUnusedCode, so it keeps the default of Psalm:'
                    . ' false (Psalm\LaravelPlugin\Plugin) or true (Psalm\MockeryPlugin\Plugin)' . PHP_EOL
                    . 'The plugins disagree about the level of RedundantCast, so it keeps the default of Psalm:'
                    . ' info (Psalm\LaravelPlugin\Plugin) or suppress (Psalm\MockeryPlugin\Plugin)' . PHP_EOL,
                $process->getOutput(),
            );
            $this->assertSame(<<<'XML'
                <?xml version="1.0"?>
                <psalm
                    errorLevel="3"
                    resolveFromConfigFile="true"
                    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                    xmlns="https://getpsalm.org/schema/config"
                    xsi:schemaLocation="https://getpsalm.org/schema/config vendor/vimeo/psalm/config.xsd"
                    findUnusedBaselineEntry="true"
                    findUnusedCode="true"
                    ensureOverrideAttribute="false"
                >
                    <projectFiles>
                        <directory name="app" />
                        <directory name="src" />
                        <directory name="tests" />
                        <file name="artisan" />
                        <ignoreFiles allowMissingFiles="true">
                            <directory name="storage" />
                            <directory name="vendor" />
                        </ignoreFiles>
                    </projectFiles>
                    <issueHandlers>
                        <ClassMustBeFinal errorLevel="info" />
                        <MixedAssignment errorLevel="info" />
                    </issueHandlers>
                    <forbiddenFunctions>
                        <function name="dd" />
                        <function name="var_dump" />
                    </forbiddenFunctions>
                </psalm>

                XML, $contents);
        }
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $args
     */
    #[DataProvider('providePluginsThatChangeTheLevelOfInit')]
    public function testInitPicksTheLevelWithTheConfigItWrites(
        string $init_config,
        array $files,
        array $args,
        int $level,
    ): void {
        $project_dir = self::createProjectWithInitPlugins(['mockery/mockery' => $init_config]);
        mkdir($project_dir . '/src/cache');
        foreach ($files as $file => $contents) {
            file_put_contents($project_dir . '/src/' . $file, $contents);
        }

        $output = $this->runPsalm(['--init', '--no-cache', ...$args], $project_dir, false, false)['STDOUT'];

        $this->assertStringContainsString('Created psalm.xml with errorLevel ' . $level . ' (picked', $output);
        $this->assertStringContainsString(
            "<psalm\n    errorLevel=\"" . $level . "\"\n",
            (string) file_get_contents($project_dir . '/psalm.xml'),
        );
    }

    /**
     * @return iterable<string, array{string, array<string, string>, list<string>, int}>
     * @psalm-pure
     */
    public static function providePluginsThatChangeTheLevelOfInit(): iterable
    {
        yield 'an issue it makes info' => [
            'new PluginInitConfig(issueLevels: [Issue\ClassMustBeFinal::class => "info"])',
            ['a.php' => '<?php class A {} class B {} class C {} class D {} class E {} class F {}'],
            [],
            1,
        ];
        yield 'files it ignores in the source directory given' => [
            'new PluginInitConfig(ignoreFiles: ["src/cache"])',
            [
                'a.php' => '<?php final class A { public function f(array $a): int { return $a["b"]; } }',
                // if they counted, these typed expressions would make the issue of the other file rare
                'cache/b.php' => '<?php ' . str_repeat('echo strlen("a"); ', 600),
            ],
            ['src'],
            2,
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideInitPluginsThatFail')]
    public function testInitKeepsTheConfigWhenAPluginFails(
        string $init_config,
        string $constructor_code,
        array $args,
        string $message,
    ): void {
        $project_dir = self::createProjectWithInitPlugins(['mockery/mockery' => $init_config], $constructor_code);
        file_put_contents($project_dir . '/psalm.xml', 'old');

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--init', '--force', ...$args],
            $project_dir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString($message, $process->getErrorOutput());
        $this->assertSame('old', file_get_contents($project_dir . '/psalm.xml'));
    }

    /**
     * @return iterable<string, array{string, string, list<string>, string}>
     * @psalm-pure
     */
    public static function provideInitPluginsThatFail(): iterable
    {
        $throw = '(throw new \Exception("boom"))';
        $failed = 'Failed to get the init config of plugin Psalm\MockeryPlugin\Plugin: ';

        yield 'an exception' => [$throw, '', [], $failed . 'boom' . PHP_EOL];
        yield 'an exception the message around it ends with, with the level given' => [
            '(throw new \Exception("Plugin"))',
            '',
            ['--error-level=3'],
            $failed . 'Plugin' . PHP_EOL,
        ];
        yield 'an exit in the constructor' => [
            'new PluginInitConfig()',
            'exit(0);',
            ['--error-level=3'],
            'Psalm stopped while loading the plugin Psalm\MockeryPlugin\Plugin: the code it ran called exit() or die().',
        ];
        yield 'an exception without a message in the constructor' => [
            'new PluginInitConfig()',
            'throw new \LogicException();',
            ['--error-level=3'],
            'Failed to load plugin Psalm\MockeryPlugin\Plugin: LogicException' . PHP_EOL,
        ];
        yield 'a class that cannot be loaded' => [
            '+',
            '',
            ['--error-level=3'],
            'Failed to load plugin Psalm\MockeryPlugin\Plugin: syntax error',
        ];
        yield 'a pattern' => [
            'new PluginInitConfig(ignoreFiles: ["backup*"])',
            '',
            ['--error-level=3'],
            $failed . '$ignoreFiles takes paths, and the config would read backup* as a pattern' . PHP_EOL,
        ];
        yield 'a value Psalm cannot write' => [
            'new PluginInitConfig(projectFiles: ["a\nb"])',
            '',
            ['--error-level=3'],
            $failed . '$projectFiles takes non-empty UTF-8 strings of one line, not "a\nb"' . PHP_EOL,
        ];
        yield 'an unknown issue' => [
            'new PluginInitConfig(issueLevels: [Issue\RedundantCats::class => "info"])',
            '',
            ['--error-level=3'],
            $failed . 'Psalm\Issue\RedundantCats is not a concrete Psalm\Issue\CodeIssue class' . PHP_EOL,
        ];
        yield 'a missing source directory is reported before a plugin runs' => [
            $throw,
            '',
            ['missing', '3'],
            'missing" does not appear to be a directory' . PHP_EOL,
        ];
    }

    public function testInitDoesNotConstructAPluginThatAddsNothing(): void
    {
        $project_dir = self::createProjectWithInitPlugins(['mockery/mockery' => '']);
        file_put_contents($project_dir . '/vendor/mockery.php', <<<'PHP'
            <?php
            namespace Psalm\MockeryPlugin;

            final class Plugin implements \Psalm\Plugin\PluginInterface
            {
                public function __construct() { throw new \Exception('constructed'); }
            }
            PHP);

        $this->runPsalm(['--init', '--error-level=3'], $project_dir, false, false);

        $this->assertFileExists($project_dir . '/psalm.xml');
    }

    public function testInitReportsWhyTheConfigDoesNotLoadOnce(): void
    {
        $project_dir = self::createNestedProject('return $loader;');
        file_put_contents($project_dir . '/composer.json', '{"require": {"php": "banana"}}');

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--init', '--error-level=3'],
            $project_dir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertSame(1, substr_count($process->getErrorOutput(), 'Invalid version string "banana"'));
    }

    /**
     * @param string $autoload_code the end of its vendor/autoload.php, after $loader is set
     * @return string a project in the src directory, which tearDown() removes
     */
    private static function createNestedProject(string $autoload_code): string
    {
        $project_dir = self::$tmpDir . '/src/project';
        mkdir($project_dir . '/src', 0777, true);
        mkdir($project_dir . '/vendor');
        file_put_contents($project_dir . '/composer.json', '{}');
        file_put_contents(
            $project_dir . '/vendor/autoload.php',
            '<?php $loader = require ' . var_export(self::$tmpDir . '/vendor/autoload.php', true) . ";\n"
                . $autoload_code,
        );

        return $project_dir;
    }

    /**
     * @param array<string, string> $plugins the package that enables a plugin => what its getInitConfig() returns
     * @param string $constructor_code what the constructor of the plugins does
     * @return string a project with these plugins, in the order of $plugins, which tearDown() removes
     */
    private static function createProjectWithInitPlugins(array $plugins, string $constructor_code = ''): string
    {
        $project_dir = self::createNestedProject(<<<'PHP'
            $loader->addClassMap([
                'Psalm\MockeryPlugin\Plugin' => __DIR__ . '/mockery.php',
                'Psalm\LaravelPlugin\Plugin' => __DIR__ . '/laravel.php',
            ]);
            return $loader;
            PHP);
        file_put_contents(
            $project_dir . '/composer.json',
            json_encode(['require' => array_map(static fn(string $_): string => '*', $plugins)], JSON_THROW_ON_ERROR),
        );

        foreach ($plugins as $package => $init_config) {
            [$file, $namespace] = $package === 'mockery/mockery'
                ? ['mockery', 'MockeryPlugin']
                : ['laravel', 'LaravelPlugin'];
            file_put_contents($project_dir . '/vendor/' . $file . '.php', <<<PHP
                <?php
                namespace Psalm\\$namespace;

                use Psalm\\Issue;
                use Psalm\\Plugin\\PluginInitConfig;

                final class Plugin implements \\Psalm\\Plugin\\PluginEntryPointInterface, \\Psalm\\Plugin\\PluginInitInterface
                {
                    public function __construct() { $constructor_code }

                    public function __invoke(
                        \\Psalm\\Plugin\\RegistrationInterface \$registration,
                        ?\\SimpleXMLElement \$config = null,
                    ): void {
                    }

                    public function getInitConfig(\\Psalm\\Plugin\\PluginInitContext \$context): PluginInitConfig
                    {
                        return $init_config;
                    }
                }
                PHP);
        }

        return $project_dir;
    }

    public function testInitCiReportsADirectoryItCannotCreate(): void
    {
        file_put_contents(self::$tmpDir . '/.github', '');

        try {
            $process = self::newProcess(
                [PHP_BINARY, $this->psalm, '--init-ci'],
                self::$tmpDir,
                self::agentEnvVarsToUnset(),
            );
            $process->run();
        } finally {
            unlink(self::$tmpDir . '/.github');
        }

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Could not create directory ', $process->getErrorOutput());
        $this->assertStringNotContainsString('Uncaught', $process->getErrorOutput());
    }

    public function testInitCiReportsAWorkflowItCannotWrite(): void
    {
        mkdir(self::$tmpDir . '/.github/workflows', 0777, true);

        try {
            if (!@symlink(
                self::$tmpDir . '/missing/psalm.yml',
                self::$tmpDir . '/.github/workflows/psalm.yml',
            )) {
                $this->markTestSkipped('Cannot create a symlink');
            }

            $process = self::newProcess(
                [PHP_BINARY, $this->psalm, '--init-ci'],
                self::$tmpDir,
                self::agentEnvVarsToUnset(),
            );
            $process->run();
        } finally {
            self::recursiveRemoveDirectory(self::$tmpDir . '/.github');
        }

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Could not write to ', $process->getErrorOutput());
        $this->assertStringNotContainsString('Uncaught', $process->getErrorOutput());
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideUnusableTcpAddresses')]
    public function testTheLanguageServerReportsATcpAddressItCannotUse(array $args, string $expected): void
    {
        $this->runPsalmInit(1);

        $process = self::newProcess(
            [
                PHP_BINARY,
                __DIR__ . '/../../psalm-language-server',
                '--config=' . self::$tmpDir . '/psalm.xml',
                '--root=' . self::$tmpDir,
                ...$args,
            ],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString($expected, $process->getErrorOutput());
        $this->assertStringEndsWith(PHP_EOL, $process->getErrorOutput());
        $this->assertStringNotContainsString('Uncaught', $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function provideUnusableTcpAddresses(): iterable
    {
        yield 'no client listens there' => [['--tcp=127.0.0.1:1'], 'Could not connect to language client. Error '];
        // an address reserved for documentation, which no machine has
        yield 'address the server cannot listen on' => [
            ['--tcp-server', '--tcp=192.0.2.1:0'],
            'Could not listen on 192.0.2.1:0. Error ',
        ];
    }

    public function testInitReportsMissingAutoloadDirectoriesWithoutCrashing(): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndMissingAutoload_');

        try {
            file_put_contents(
                $project_dir . '/composer.json',
                '{"autoload": {"psr-4": {"App\\\\": "missing/"}}}',
            );
            mkdir($project_dir . '/vendor');
            file_put_contents($project_dir . '/vendor/autoload.php', "<?php\n");

            $process = self::newProcess([PHP_BINARY, $this->psalm, '--init'], $project_dir, self::agentEnvVarsToUnset());
            $process->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString(
            'Could not located any PSR-0 or PSR-4-compatible paths',
            $process->getErrorOutput(),
        );
        $this->assertStringNotContainsString('Uncaught', $process->getErrorOutput());
    }

    public function testAnInvalidComposerJsonAboveTheConfigIsReportedWithoutACrash(): void
    {
        $work_dir = TemporaryDirectory::create('PsalmEndToEndInvalidComposerJson_');
        $project_dir = $work_dir . '/proj';

        try {
            mkdir($project_dir . '/src', 0777, true);
            file_put_contents($work_dir . '/composer.json', '{');
            file_put_contents($project_dir . '/src/a.php', "<?php\necho 1;\n");
            file_put_contents(
                $project_dir . '/psalm.xml',
                '<?xml version="1.0"?><psalm><projectFiles><directory name="src"/></projectFiles></psalm>',
            );

            $analysis = self::newProcess(
                [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress'],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $analysis->run();
        } finally {
            self::recursiveRemoveDirectory($work_dir);
        }

        $output = $analysis->getOutput() . $analysis->getErrorOutput();
        $this->assertStringNotContainsString('crashed', $output);
        $this->assertStringContainsString('Invalid composer.json at ', $output);
        $this->assertStringContainsString('Syntax error', $output);
        $this->assertSame(1, $analysis->getExitCode(), $output);
    }

    public function testEmptyComposerJsonIsAValidProject(): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndEmptyComposerJson_');

        try {
            file_put_contents($project_dir . '/composer.json', '{}');
            mkdir($project_dir . '/vendor');
            file_put_contents($project_dir . '/vendor/autoload.php', "<?php\n");

            $init = self::newProcess([PHP_BINARY, $this->psalm, '--init'], $project_dir, self::agentEnvVarsToUnset());
            $init->run();

            mkdir($project_dir . '/src');
            file_put_contents($project_dir . '/src/a.php', "<?php\necho strlen('a');\n");
            file_put_contents(
                $project_dir . '/psalm.xml',
                '<?xml version="1.0"?><psalm><projectFiles><directory name="src"/></projectFiles></psalm>',
            );

            $analysis = self::newProcess(
                [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress'],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $analysis->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertStringNotContainsString('Invalid composer.json', $init->getErrorOutput());
        $this->assertStringContainsString(
            'Could not located any PSR-0 or PSR-4-compatible paths',
            $init->getErrorOutput(),
        );
        $this->assertSame(0, $analysis->getExitCode(), $analysis->getOutput() . $analysis->getErrorOutput());
        $this->assertStringContainsString('No errors found!', $analysis->getOutput());
    }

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

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string}>
     */
    public static function providerConfigDirectoryOfARequiredPackageProject(): iterable
    {
        return [
            'config next to composer.json' => ['psalm.xml', '.'],
            'config in a subdirectory' => ['build/psalm.xml', '..'],
            'config two levels below' => ['ci/psalm/psalm.xml', '../..'],
        ];
    }

    #[DataProvider('providerConfigDirectoryOfARequiredPackageProject')]
    public function testFunctionsOfARequiredPackageAreKnownWhereverTheConfigIs(
        string $config_path,
        string $root_from_config,
    ): void {
        $work_dir = TemporaryDirectory::create('PsalmEndToEndRequiredPackage_');

        try {
            $package_dir = $work_dir . '/pkg';
            $project_dir = $work_dir . '/proj';
            mkdir($package_dir . '/src', 0777, true);
            mkdir(dirname($project_dir . '/' . $config_path), 0777, true);
            mkdir($project_dir . '/src');

            file_put_contents(
                $package_dir . '/composer.json',
                '{"name":"acme/helpers","autoload":{"files":["src/helpers.php"]}}',
            );
            file_put_contents(
                $package_dir . '/src/helpers.php',
                "<?php\nfunction acme_helper(): int { return 1; }\n",
            );
            file_put_contents(
                $project_dir . '/composer.json',
                '{"name":"acme/app","require":{"acme/helpers":"*"},"repositories":[{"type":"path","url":"../pkg",'
                    . '"options":{"symlink":false}}],"minimum-stability":"dev"}',
            );
            file_put_contents(
                $project_dir . '/src/a.php',
                "<?php\nfunction f(): int { return acme_helper(); }\n",
            );
            file_put_contents(
                $project_dir . '/' . $config_path,
                '<?xml version="1.0"?><psalm errorLevel="1" autoloader="' . $root_from_config . '/vendor/autoload.php">'
                    . '<projectFiles><directory name="' . $root_from_config . '/src"/></projectFiles></psalm>',
            );

            $install = self::newProcess(['composer', 'install', '--no-interaction', '--no-plugins'], $project_dir);
            $install->mustRun();

            $analysis = self::newProcess(
                [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress', '--config=' . $config_path],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $analysis->run();
        } finally {
            self::recursiveRemoveDirectory($work_dir);
        }

        $this->assertStringNotContainsString('UndefinedFunction', $analysis->getOutput());
        $this->assertSame(0, $analysis->getExitCode(), $analysis->getOutput() . $analysis->getErrorOutput());
    }

    /**
     * @return iterable<string, array{bool}>
     * @psalm-pure
     */
    public static function provideComposerPlatformChecks(): iterable
    {
        yield 'Composer 2.8 and later throw' => [false];
        yield 'Composer before 2.8 triggers an error' => [true];
    }

    #[DataProvider('provideComposerPlatformChecks')]
    public function testThePlatformCheckOfTheProjectDoesNotStopPsalm(bool $check_triggers_an_error): void
    {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndPlatformCheck_');
        mkdir($project_dir . '/src');
        mkdir($project_dir . '/lib');
        mkdir($project_dir . '/inc');

        try {
            file_put_contents(
                $project_dir . '/composer.json',
                '{"require":{"php":">=99.0"},"autoload":{"psr-4":{"App\\\\":"src/","Lib\\\\":"lib/"},'
                    . '"files":["lib/functions.php"]},"include-path":["inc/"]}',
            );
            file_put_contents($project_dir . '/inc/helpers.php', "<?php\nfunction inc_three(): int { return 3; }\n");
            file_put_contents(
                $project_dir . '/lib/Helper.php',
                "<?php\nnamespace Lib;\n\nfinal class Helper\n{\n    public static function one(): int\n    {\n"
                    . "        return 1;\n    }\n}\n",
            );
            file_put_contents(
                $project_dir . '/lib/functions.php',
                "<?php\nrequire_once 'helpers.php';\n\nfunction lib_two(): int { return 2; }\n",
            );
            file_put_contents(
                $project_dir . '/src/A.php',
                "<?php\nnamespace App;\n\nfinal class A\n{\n    public function f(): int\n    {\n"
                    . "        return \\Lib\\Helper::one() + \\lib_two() + \\inc_three();\n    }\n}\n",
            );
            file_put_contents(
                $project_dir . '/psalm.xml',
                '<?xml version="1.0"?><psalm errorLevel="1" findUnusedCode="false"><projectFiles>'
                    . '<directory name="src"/></projectFiles></psalm>',
            );

            self::newProcess(['composer', 'dump-autoload', '--no-interaction', '--no-plugins'], $project_dir)
                ->mustRun();

            $platform_check = $project_dir . '/vendor/composer/platform_check.php';
            $this->assertStringContainsString('PHP_VERSION_ID >= 990000', (string) file_get_contents($platform_check));
            if ($check_triggers_an_error) {
                file_put_contents(
                    $platform_check,
                    (string) preg_replace(
                        '/throw new \\\\RuntimeException\((.*?)\);/s',
                        'trigger_error($1, E_USER_ERROR);',
                        (string) file_get_contents($platform_check),
                    ),
                );
                $this->assertStringContainsString('E_USER_ERROR', (string) file_get_contents($platform_check));
            }

            $analysis = self::newProcess(
                [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress'],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $analysis->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertStringContainsString('No errors found!', $analysis->getOutput(), $analysis->getErrorOutput());
        $this->assertSame(0, $analysis->getExitCode(), $analysis->getOutput() . $analysis->getErrorOutput());
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideReviewInvocations')]
    public function testPsalmReviewReadsTheReportWhereverReviewIsGiven(array $args): void
    {
        $report = self::$tmpDir . '/report.json';
        file_put_contents($report, '[]');

        try {
            $process = self::newProcess([PHP_BINARY, $this->psalm, ...$args], self::$tmpDir, self::agentEnvVarsToUnset());
            $process->run();

            $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        } finally {
            unlink($report);
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function provideReviewInvocations(): iterable
    {
        yield 'review first' => [['--review', 'report.json', 'code']];
        yield 'review after the report' => [['report.json', '--review', 'code']];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideConfigPathsThatAreNotFiles')]
    public function testAConfigPathThatIsNotAFileIsReportedWithoutACrash(array $args, string $expected_suffix): void
    {
        $process = self::newProcess([PHP_BINARY, $this->psalm, ...$args], self::$tmpDir, self::agentEnvVarsToUnset());
        $process->run();

        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertSame(1, $process->getExitCode(), $output);
        $this->assertStringContainsString(
            'Cannot read the config file ' . (string) realpath(self::$tmpDir) . $expected_suffix,
            $process->getErrorOutput(),
        );
        $this->assertStringNotContainsString('Uncaught', $output);
        $this->assertStringNotContainsString('crashed', $output);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function provideConfigPathsThatAreNotFiles(): iterable
    {
        yield 'a directory' => [['-c', 'src'], DIRECTORY_SEPARATOR . 'src'];
        yield 'an empty path' => [['-c', ''], ''];
    }

    public function testPsalm(): void
    {
        $this->runPsalmInit(1);
        $psalmXml = file_get_contents(self::$tmpDir . '/psalm.xml');
        $psalmXml = str_replace('<psalm', '<psalm runTaintAnalysis="false"', (string)$psalmXml);
        file_put_contents(self::$tmpDir . '/psalm.xml', $psalmXml);

        $result = $this->runPsalm([], self::$tmpDir, true);
        $this->assertStringContainsString(
            'Target PHP version: 7.1 (inferred from composer.json)',
            $result['STDERR'],
        );
        $this->assertStringContainsString('InvalidReturnType', $result['STDOUT']);
        $this->assertStringContainsString('InvalidReturnStatement', $result['STDOUT']);
        $this->assertStringContainsString('2 errors', $result['STDOUT']);
        $this->assertSame(2, $result['CODE']);
    }

    /**
     * @param array<string, string|false> $env
     */
    #[DataProvider('provideDefaultOutputFormats')]
    public function testTheOutputFormatOnStdoutWithoutTheFlag(array $env, bool $is_compact): void
    {
        $process = $this->runPsalmWithoutAnOutputFormat([], $env);

        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        if ($is_compact) {
            $this->assertMatchesRegularExpression(
                '#^ERROR \S*FileWithErrors\.php:\d+:\d+ InvalidReturnStatement: #m',
                $process->getOutput(),
            );
            $this->assertStringNotContainsString('2 errors', $process->getOutput());
        } else {
            $this->assertStringContainsString('ERROR: InvalidReturnStatement - ', $process->getOutput());
            $this->assertStringContainsString('2 errors', $process->getOutput());
        }
    }

    /**
     * @return iterable<string, array{array<string, string|false>, bool}>
     * @psalm-pure
     */
    public static function provideDefaultOutputFormats(): iterable
    {
        yield 'no agent' => [[], false];
        yield 'agent' => [['CLAUDECODE' => '1'], true];
        yield 'agent in GitHub Actions' => [['CLAUDECODE' => '1', 'GITHUB_ACTIONS' => 'true'], true];
    }

    public function testAnExplicitOutputFormatBeatsTheAgentDefault(): void
    {
        $process = $this->runPsalmWithoutAnOutputFormat(['--output-format=console'], ['CLAUDECODE' => '1']);

        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('ERROR: InvalidReturnStatement - ', $process->getOutput());
    }

    public function testAReportIsNotAffectedByTheAgentDefault(): void
    {
        $report = self::$tmpDir . '/report.json';

        try {
            $process = $this->runPsalmWithoutAnOutputFormat(['--report=' . $report], ['CLAUDECODE' => '1']);

            $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
            $this->assertMatchesRegularExpression('#^ERROR \S*FileWithErrors\.php:\d+:\d+ #m', $process->getOutput());
            $this->assertFileExists($report);
            $issues = json_decode((string) file_get_contents($report), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($issues);
            $this->assertContains('InvalidReturnStatement', array_column($issues, 'type'));
        } finally {
            @unlink($report);
        }
    }

    public function testTheJsonMapOfInvalidUtf8IsWritten(): void
    {
        $this->runPsalmInit(1);
        $file = self::$tmpDir . '/src/Latin1.php';
        $map = self::$tmpDir . '/map.json';
        file_put_contents($file, "<?php\nclass Caf\xe9 {}\nfunction latin1(): Caf\xe9\n{\n    return new Caf\xe9();\n}\n");

        try {
            $this->runPsalm(['--no-cache', '--generate-json-map=' . $map, $file], self::$tmpDir);

            $this->assertFileExists($map);
            $decoded = json_decode((string) file_get_contents($map), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $this->assertIsArray($decoded['references']);
            $this->assertArrayHasKey("Caf\u{FFFD}", $decoded['references']);
        } finally {
            @unlink($file);
            @unlink($map);
        }
    }

    /**
     * @param list<string> $args
     * @param array<string, string|false> $env
     */
    #[DataProvider('provideRunsWithoutAConfig')]
    public function testTheInitHintOfAMissingConfigIsPrintedUnderAnAgent(
        array $args,
        array $env,
        bool $hint_is_printed,
    ): void {
        // self::$tmpDir has a composer project but, between tests, no psalm.xml
        $process = $this->runPsalmInTheProject(
            ['--no-cache', ...$args],
            [
                'CI' => false,
                'GITHUB_ACTIONS' => false,
                'GITHUB_WORKFLOW' => false,
                'TERMINAL_EMULATOR' => false,
                ...$env,
            ],
        );

        $this->assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        if ($hint_is_printed) {
            $this->assertStringContainsString('psalm --init', $process->getErrorOutput());
        } else {
            $this->assertStringNotContainsString('psalm --init', $process->getErrorOutput());
        }
    }

    /**
     * @return iterable<string, array{list<string>, array<string, string|false>, bool}>
     * @psalm-pure
     */
    public static function provideRunsWithoutAConfig(): iterable
    {
        yield 'agent with the default format' => [[], ['CLAUDECODE' => '1'], true];
        yield 'no agent with an explicit compact format' => [['--output-format=compact'], [], false];
    }

    /**
     * @param list<string> $args
     * @param array<string, string|false> $env
     */
    private function runPsalmWithoutAnOutputFormat(array $args, array $env): Process
    {
        $this->runPsalmInit(1);
        $psalmXml = file_get_contents(self::$tmpDir . '/psalm.xml');
        $psalmXml = str_replace('<psalm', '<psalm runTaintAnalysis="false"', (string) $psalmXml);
        file_put_contents(self::$tmpDir . '/psalm.xml', $psalmXml);

        // Whatever CI or IDE the tests run in must not pick the format
        $no_guesses = [
            'CI' => false,
            'GITHUB_ACTIONS' => false,
            'GITHUB_WORKFLOW' => false,
            'TERMINAL_EMULATOR' => false,
        ];

        return $this->runPsalmInTheProject(['--no-cache', '--monochrome', ...$args], [...$no_guesses, ...$env]);
    }

    public function testStatisticsOfANonConsoleFormatGoToStderr(): void
    {
        $this->runPsalmInit(1);
        $psalmXml = file_get_contents(self::$tmpDir . '/psalm.xml');
        $psalmXml = str_replace('<psalm', '<psalm runTaintAnalysis="false"', (string) $psalmXml);
        file_put_contents(self::$tmpDir . '/psalm.xml', $psalmXml);

        /** @param list<string> $args */
        $run = function (array $args): Process {
            $process = self::newProcess(
                [PHP_BINARY, $this->psalm, '-c=' . self::$tmpDir . '/psalm.xml', '--no-cache', '--output-format=json', ...$args],
                null,
                self::agentEnvVarsToUnset(),
            );
            $process->run();
            $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());

            return $process;
        };

        $plain = $run([]);
        $with_stats = $run(['--stats', '--debug-performance']);

        $this->assertNotNull(json_decode($with_stats->getOutput(), true));
        $this->assertSame($plain->getOutput(), $with_stats->getOutput());
        $this->assertStringContainsString('Checks took', $with_stats->getErrorOutput());
        $this->assertStringContainsString('Psalm was able to infer types for', $with_stats->getErrorOutput());
        $this->assertStringContainsString("-----------------\n", $with_stats->getErrorOutput());
        $this->assertStringContainsString("\nPerformance\n", $with_stats->getErrorOutput());
        $this->assertStringNotContainsString("\e[", $with_stats->getErrorOutput());
        $this->assertStringContainsString('Checks took', $plain->getErrorOutput());
        $this->assertStringNotContainsString("-----------------\n", $plain->getErrorOutput());
        $this->assertStringNotContainsString('Performance', $plain->getErrorOutput());

        $quiet = $run(['--no-progress', '--stats', '--debug-performance']);

        $this->assertSame($plain->getOutput(), $quiet->getOutput());
        $this->assertSame('', $quiet->getErrorOutput());
    }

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

    public function testUnusedVariablesTurnedOffInTheConfigAreNotReported(): void
    {
        @unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            '<?xml version="1.0"?>
            <psalm errorLevel="3" findUnusedVariablesAndParams="false">
                <projectFiles><directory name="src"/></projectFiles>
            </psalm>',
        );
        file_put_contents(
            self::$tmpDir . '/src/Unused.php',
            "<?php\nfunction f(int \$a): int { \$unused = 5; return \$a; }\nfinal class Unused {}\n",
        );

        $process = $this->runPsalmInTheProject(['--no-cache', '--output-format=json']);

        /** @var list<array{type: string}> $issues */
        $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['UnusedClass'], array_column($issues, 'type'));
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

    public function testTruncatedEllipsisInDocblockReportsInvalidDocblock(): void
    {
        $this->runPsalmInit(1);
        $file = self::$tmpDir . '/src/TruncatedEllipsis.php';
        file_put_contents($file, <<<'PHP'
            <?php
            /** @param int.. $a */
            function f($a): void {}
            PHP);

        $result = $this->runPsalm(['--no-cache', '--no-progress', $file], self::$tmpDir, true);
        $this->assertStringContainsString('InvalidDocblock', $result['STDOUT']);
        $this->assertStringContainsString('Unexpected token . in docblock for f', $result['STDOUT']);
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

    public function testSetBaselineIsAnErrorWhenTheConfigForbidsAddingBaselineEntries(): void
    {
        $this->runPsalmInit(1);
        $config = str_replace(
            '<psalm',
            '<psalm runTaintAnalysis="false" allowAddBaselineEntries="false"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        );
        file_put_contents(self::$tmpDir . '/psalm.xml', $config);

        $process = $this->runPsalmInTheProject(['--no-cache', '--set-baseline=psalm-baseline.xml']);

        $this->assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(
            'Cannot create the baseline: the config sets allowAddBaselineEntries="false". Fix the issues instead;'
                . ' --update-baseline removes the fixed ones from the baseline' . PHP_EOL,
            $process->getErrorOutput(),
        );
        $this->assertFileDoesNotExist(self::$tmpDir . '/psalm-baseline.xml');
        $this->assertSame($config, file_get_contents(self::$tmpDir . '/psalm.xml'));
    }

    public function testUpdateBaselineRemovesFixedIssuesWhenTheConfigForbidsAddingBaselineEntries(): void
    {
        $this->runPsalmInit(1);
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm runTaintAnalysis="false" allowAddBaselineEntries="false" errorBaseline="baseline.xml"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        file_put_contents(
            self::$tmpDir . '/baseline.xml',
            '<?xml version="1.0"?><files><file src="src/Gone.php"><UndefinedClass>'
                . '<code>Missing</code></UndefinedClass></file></files>',
        );

        $process = $this->runPsalmInTheProject(['--no-cache', '--update-baseline']);

        $this->assertSame(2, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString('Baseline updated: 1 fixed issue removed', $process->getErrorOutput());
        $this->assertStringNotContainsString('Gone.php', (string) file_get_contents(self::$tmpDir . '/baseline.xml'));
    }

    public function testUpdateBaselineCountsTheFixedIssuesOfTheConfiguredBaselineWhenAnotherOneIsSet(): void
    {
        $this->runPsalmInit(1);

        foreach (['new.xml' => 1, 'configured.xml' => 2] as $baseline => $count) {
            file_put_contents(
                self::$tmpDir . '/' . $baseline,
                '<?xml version="1.0"?><files><file src="src/Gone.php"><UndefinedClass>'
                    . str_repeat('<code>Missing</code>', $count) . '</UndefinedClass></file></files>',
            );
        }

        $process = $this->runPsalmInTheProject(
            ['--no-cache', '--use-baseline=configured.xml', '--set-baseline=new.xml', '--update-baseline'],
        );

        $this->assertStringContainsString('Baseline updated: 2 fixed issues removed', $process->getErrorOutput());
    }

    public function testARunOfSomeFilesLeavesTheBaselineEntriesOfIssuesOnlyAFullRunReports(): void
    {
        $this->runPsalmInit(1);
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '<psalm',
            '<psalm runTaintAnalysis="false" errorBaseline="baseline.xml"',
            (string) file_get_contents(self::$tmpDir . '/psalm.xml'),
        ));
        file_put_contents(self::$tmpDir . '/src/Service.php', "<?php\nclass Service\n{\n}\n");
        file_put_contents(
            self::$tmpDir . '/src/Done.php',
            "<?php\nfinal class Done\n{\n    public function f(): void\n    {\n        new Gone();\n    }\n}\n",
        );
        file_put_contents(
            self::$tmpDir . '/baseline.xml',
            '<?xml version="1.0"?><files>'
                . '<file src="src/Service.php"><ClassMustBeFinal><code>Service</code></ClassMustBeFinal></file>'
                . '<file src="src/Done.php"><ClassMustBeFinal><code>Done</code></ClassMustBeFinal>'
                . '<UndefinedClass><code>Gone</code><code>Gone</code></UndefinedClass></file>'
                . '</files>',
        );

        /**
         * @param list<string> $args
         * @return list<string>
         */
        $unused_baseline_entries = function (array $args): array {
            $process = $this->runPsalmInTheProject(['--no-cache', '--output-format=json', ...$args]);

            /** @var list<array{type: string, severity: string, message: string, file_name: string}> $issues */
            $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $messages = [];
            foreach ($issues as $issue) {
                if ($issue['type'] === 'UnusedBaselineEntry'
                    || ($issue['type'] === 'UndefinedClass' && $issue['severity'] === 'error')
                ) {
                    $messages[] = basename($issue['file_name']) . ': ' . $issue['message'];
                }
            }

            return $messages;
        };

        $this->assertSame(
            ['Done.php: Baseline for issue "UndefinedClass" has 1 extra entry.'],
            $unused_baseline_entries(['src/Service.php', 'src/Done.php']),
        );
        $this->assertSame(
            ['Done.php: Baseline for issue "UndefinedClass" has 1 extra entry.'],
            $unused_baseline_entries(['src']),
        );
        $this->assertSame(
            [
                'Done.php: Baseline for issue "ClassMustBeFinal" has 1 extra entry.',
                'Done.php: Baseline for issue "UndefinedClass" has 1 extra entry.',
            ],
            $unused_baseline_entries([]),
        );
    }

    public function testPsalmWithPHPVersionOverride(): void
    {
        $this->runPsalmInit(1);
        $result = $this->runPsalm(['--php-version=8.0'], self::$tmpDir, true);
        $this->assertStringContainsString(
            'Target PHP version: 8.0 (set by CLI argument)',
            $result['STDERR'],
        );
    }

    public function testPsalmWithPHPVersionFromConfig(): void
    {
        $this->runPsalmInit(1, '7.4');
        $result = $this->runPsalm([], self::$tmpDir, true);
        $this->assertStringContainsString(
            'Target PHP version: 7.4 (set by config file)',
            $result['STDERR'],
        );
    }

    public function testPsalmWithPHP86VersionOverride(): void
    {
        $this->runPsalmInit(1);
        $result = $this->runPsalm(['--php-version=8.6'], self::$tmpDir, true);
        $this->assertStringContainsString(
            'Target PHP version: 8.6 (set by CLI argument)',
            $result['STDERR'],
        );
    }

    public function testPsalmWithPHP86VersionFromConfig(): void
    {
        $this->runPsalmInit(1, '8.6');
        $result = $this->runPsalm([], self::$tmpDir, true);
        $this->assertStringContainsString(
            'Target PHP version: 8.6 (set by config file)',
            $result['STDERR'],
        );
    }

    public function testThePolyfillsPsalmRequiresDontDefineFunctionsForTheProject(): void
    {
        @unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            '<?xml version="1.0"?>
            <psalm errorLevel="8" runTaintAnalysis="false" findUnusedCode="false">
                <projectFiles><directory name="src"/></projectFiles>
            </psalm>',
        );
        file_put_contents(
            self::$tmpDir . '/src/Polyfilled.php',
            "<?php\narray_find([1], fn(int \$x): bool => \$x > 0);\nclamp(5, 0, 10);\n"
                . "echo RoundingMode::HalfEven->name;\n",
        );

        $process = $this->runPsalmInTheProject(['--no-cache', '--php-version=8.3', '--output-format=compact']);
        @unlink(self::$tmpDir . '/src/Polyfilled.php');

        $this->assertStringContainsString('UndefinedFunction: Function array_find ', $process->getOutput());
        $this->assertStringContainsString('UndefinedFunction: Function clamp ', $process->getOutput());
        $this->assertStringContainsString('RoundingMode is not defined', $process->getOutput());
        $this->assertSame(2, $process->getExitCode());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{array<string, string>, list<string>}>
     */
    public static function providerPolyfillsOfTheConfigAutoloader(): iterable
    {
        $register = static fn(string $vendor_dir, string $class, string $path): string => "<?php\n"
            . '$loader = new \Composer\Autoload\ClassLoader(' . $vendor_dir . ");\n"
            . '$loader->addClassMap([\'' . $class . '\' => __DIR__ . \'/' . $path . "']);\n"
            . "\$loader->register(true);\n";

        yield 'class map' => [
            [
                'autoload.php' => $register('__DIR__', 'DateInvalidTimeZoneException', 'polyfill/Exception.php'),
                'polyfill/Exception.php' => '<?php class DateInvalidTimeZoneException extends Exception {}',
            ],
            ['RoundingMode'],
        ];

        yield 'class map of a loader without a vendor directory' => [
            [
                'autoload.php' => $register('', 'DateInvalidTimeZoneException', 'polyfill/Exception.php'),
                'polyfill/Exception.php' => '<?php class DateInvalidTimeZoneException extends Exception {}',
            ],
            ['RoundingMode'],
        ];

        yield 'package in a vendor directory outside the root' => [
            [
                'autoload.php' => $register(
                    "__DIR__ . '/app/vendor'",
                    'DateInvalidTimeZoneException',
                    'app/vendor/composer/../symfony/polyfill-php83/Exception.php',
                ),
                'app/vendor/symfony/polyfill-php83/Exception.php' =>
                    '<?php class DateInvalidTimeZoneException extends Exception {}',
                'app/vendor/composer/installed.php' => "<?php return ['root' => ['name' => 'acme/app'], 'versions' => ["
                    . "'symfony/polyfill-php83' => ['install_path' => __DIR__ . '/../symfony/polyfill-php83']]];",
            ],
            ['RoundingMode'],
        ];

        // symfony/polyfill-php84, which Psalm requires, ships RoundingMode too
        yield 'class that a package of Psalm polyfills too' => [
            [
                'autoload.php' => $register('__DIR__', 'RoundingMode', 'polyfill/RoundingMode.php'),
                'polyfill/RoundingMode.php' => '<?php class RoundingMode {}',
            ],
            ['DateInvalidTimeZoneException', 'DateInvalidTimeZoneException'],
        ];

        yield 'no polyfill' => [
            ['autoload.php' => '<?php'],
            ['DateInvalidTimeZoneException', 'DateInvalidTimeZoneException', 'RoundingMode'],
        ];
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $undefined_classes
     */
    #[DataProvider('providerPolyfillsOfTheConfigAutoloader')]
    public function testTheClassLoadersOfTheConfigAutoloaderProvidePolyfills(
        array $files,
        array $undefined_classes,
    ): void {
        $project_dir = TemporaryDirectory::create('PsalmEndToEndConfigAutoloader_');

        try {
            $files += [
                'psalm.xml' => '<?xml version="1.0"?>'
                    . '<psalm errorLevel="1" autoloader="autoload.php" runTaintAnalysis="false" findUnusedCode="false">'
                    . '<projectFiles><directory name="src"/></projectFiles></psalm>',
                'src/a.php' => <<<'PHP'
                    <?php
                    /** @throws DateInvalidTimeZoneException */
                    function fail(): void {
                        throw new DateInvalidTimeZoneException('x');
                    }
                    echo RoundingMode::HalfEven->name;
                    PHP,
            ];
            foreach ($files as $path => $contents) {
                if (!file_exists(dirname($project_dir . '/' . $path))) {
                    mkdir(dirname($project_dir . '/' . $path), 0777, true);
                }
                file_put_contents($project_dir . '/' . $path, $contents);
            }

            $analysis = self::newProcess(
                [
                    PHP_BINARY,
                    $this->psalm,
                    '--no-cache',
                    '--no-progress',
                    '--php-version=8.1',
                    '--output-format=json',
                ],
                $project_dir,
                self::agentEnvVarsToUnset(),
            );
            $analysis->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $output = $analysis->getOutput() . $analysis->getErrorOutput();
        /** @var list<array{selected_text: string}> $issues */
        $issues = json_decode($analysis->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($undefined_classes, array_column($issues, 'selected_text'), $output);
        $this->assertSame(2, $analysis->getExitCode(), $output);
    }

    /*
    public function testPsalmDiff(): void
    {
        copy(__DIR__ . '/../fixtures/DummyProjectWithErrors/diff_composer.lock', self::$tmpDir . '/composer.lock');

        $this->runPsalmInit(1);
        $psalmXml = file_get_contents(self::$tmpDir . '/psalm.xml');
        $psalmXml = str_replace('<psalm', '<psalm runTaintAnalysis="false"', (string)$psalmXml);
        file_put_contents(self::$tmpDir . '/psalm.xml', $psalmXml);

        $result = $this->runPsalm(['--diff', '-m'], self::$tmpDir, true);
        $this->assertStringContainsString('InvalidReturnType', $result['STDOUT']);
        $this->assertStringContainsString('InvalidReturnStatement', $result['STDOUT']);
        $this->assertStringContainsString('2 errors', $result['STDOUT']);
        $this->assertStringContainsString('E', $result['STDERR']);

        $this->assertSame(2, $result['CODE']);

        $result = $this->runPsalm(['--diff', '-m'], self::$tmpDir, true);

        $this->assertStringContainsString('InvalidReturnType', $result['STDOUT']);
        $this->assertStringContainsString('InvalidReturnStatement', $result['STDOUT']);
        $this->assertStringContainsString('2 errors', $result['STDOUT']);
        $this->assertStringNotContainsString('E', $result['STDERR']);

        $this->assertSame(2, $result['CODE']);

        @unlink(self::$tmpDir . '/composer.lock');
    }*/

    public function testLegacyConfigWithoutresolveFromConfigFile(): void
    {
        $this->runPsalmInit(1);
        $psalmXmlContent = file_get_contents(self::$tmpDir . '/psalm.xml');
        assert($psalmXmlContent !== false);
        $count = 0;
        $psalmXmlContent = (string) preg_replace('/resolveFromConfigFile="true"/', 'resolveFromConfigFile="false"', $psalmXmlContent, -1, $count);
        $this->assertSame(1, $count);

        file_put_contents(self::$tmpDir . '/src/psalm.xml', $psalmXmlContent);

        $process = self::newProcess([PHP_BINARY, $this->psalm, '--config=src/psalm.xml'], self::$tmpDir);
        $process->run();
        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('InvalidReturnType', $process->getOutput());
    }

    public function testPsalmWithNoProgressDoesNotProduceOutputOnStderr(): void
    {
        $this->runPsalmInit();

        $psalmXml = file_get_contents(self::$tmpDir . '/psalm.xml');
        assert($psalmXml !== false);
        $psalmXml = (string) preg_replace('/findUnusedCode="(true|false)"/', 'runTaintAnalysis="false"', $psalmXml, 1);
        file_put_contents(self::$tmpDir . '/psalm.xml', $psalmXml);

        $result = $this->runPsalm(['--no-progress'], self::$tmpDir);

        $this->assertSame('', $result['STDERR']);
    }

    public function testRefactorAcceptsNoProgressOption(): void
    {
        $process = self::newProcess(
            [
                PHP_BINARY,
                __DIR__ . '/../../psalm-refactor',
                '--no-progress',
                '--help',
            ],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     * @psalm-pure
     */
    public static function providerRefactorings(): iterable
    {
        yield 'renamed method' => [
            ['--rename', 'Acme\\SampleProject\\Moved::old', '--to', 'Acme\\SampleProject\\Moved::new'],
            ['+echo Moved::new();', '2 files would be changed (dry run)'],
        ];
        // changes both files once for the calls and again for the method itself
        yield 'moved method' => [
            ['--move', 'Acme\\SampleProject\\Moved::old', '--into', 'Acme\\SampleProject\\Target'],
            [
                '-public static function old(): int { return 1; }',
                '+public static function old(): int { return 1; }',
                '+echo Target::old();',
                '2 files would be changed (dry run)',
            ],
        ];
        yield 'moved class' => [
            ['--rename', 'Acme\\SampleProject\\Moved', '--to', 'Acme\\SampleProject\\Sub\\Other'],
            [
                '+final class Other ',
                'src/Moved.php would be moved to src/Sub/Other.php',
                '2 files would be changed (dry run)',
            ],
        ];
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('providerRefactorings')]
    public function testRefactorDryRunPrintsTheChangesAndWritesNothing(array $arguments, array $expected): void
    {
        $this->runPsalmInit(1);
        $namespace = "<?php\nnamespace Acme\\SampleProject;\n";
        $files = [
            'Moved' => "final class Moved {\npublic static function old(): int { return 1; }\n}\n",
            'Target' => "final class Target {\n}\nfunction call(): void {\necho Moved::old();\n}\n",
        ];
        foreach ($files as $name => $code) {
            file_put_contents(self::$tmpDir . '/src/' . $name . '.php', $namespace . $code);
        }

        $process = self::newProcess(
            [
                PHP_BINARY,
                __DIR__ . '/../../psalm-refactor',
                ...$arguments,
                '--dry-run',
                '--monochrome',
                '--no-progress',
            ],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(2, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $output = str_replace('\\', '/', $process->getOutput());
        foreach ($expected as $text) {
            $this->assertStringContainsString($text, $output);
        }
        foreach ($files as $name => $code) {
            $this->assertStringEqualsFile(self::$tmpDir . '/src/' . $name . '.php', $namespace . $code);
        }
        $this->assertDirectoryDoesNotExist(self::$tmpDir . '/src/Sub');
    }

    public function testRefactorMovesAFileDeclaringSeveralMovedClassesOnce(): void
    {
        $this->runPsalmInit(1);
        mkdir(self::$tmpDir . '/src/Old');
        file_put_contents(
            self::$tmpDir . '/src/Old/Main.php',
            "<?php\nnamespace Acme\\SampleProject\\Old;\nfinal class Helper {\npublic function make(): object { return new class {}; }\n}\nfinal class Main {\n}\nfinal class Other {\n}\n",
        );

        $process = self::newProcess(
            [
                PHP_BINARY,
                __DIR__ . '/../../psalm-refactor',
                '--move',
                'Acme\\SampleProject\\Old\\*',
                '--into',
                'Acme\\SampleProject\\Fresh',
                '--no-progress',
            ],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertFileDoesNotExist(self::$tmpDir . '/src/Old/Main.php');
        $this->assertSame(['.', '..', 'Main.php'], scandir(self::$tmpDir . '/src/Fresh'));
        $this->assertStringContainsString(
            'namespace Acme\\SampleProject\\Fresh;',
            (string) file_get_contents(self::$tmpDir . '/src/Fresh/Main.php'),
        );
    }

    public function testRefactorHelpListsMonochromeOnceAndRejectsTheUnusedFileOption(): void
    {
        $help = self::newProcess([PHP_BINARY, $this->psalmRefactor, '--help'], self::$tmpDir, self::agentEnvVarsToUnset());
        $help->run();

        $this->assertSame(0, $help->getExitCode(), $help->getErrorOutput());
        $this->assertSame(1, substr_count($help->getOutput(), '-m, --monochrome'));
        $this->assertDoesNotMatchRegularExpression('/^\s*-m\s*$/m', $help->getOutput());

        $file = self::newProcess(
            [PHP_BINARY, $this->psalmRefactor, '-f', 'src/Foo.php', '--help'],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $file->run();

        $this->assertSame(1, $file->getExitCode());
        $this->assertStringContainsString('Unrecognised argument "-f"', $file->getErrorOutput());
    }

    public function testRefactorAcceptsMemoryLimitAndUseIniDefaultsOptions(): void
    {
        $process = self::newProcess(
            [
                PHP_BINARY,
                __DIR__ . '/../../psalm-refactor',
                '--memory-limit=1G',
                '--use-ini-defaults',
                '--help',
            ],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getErrorOutput());
        $this->assertStringContainsString('--memory-limit=LIMIT', $process->getOutput());
        $this->assertStringContainsString('--use-ini-defaults', $process->getOutput());
        $this->assertStringContainsString('Cannot be combined with --use-ini-defaults', $process->getOutput());
    }

    public function testRefactorAppliesMemoryLimitBeforeProjectSetup(): void
    {
        $memory_limit_file = self::$tmpDir . '/refactor-memory-limit.txt';
        $prepend_file = self::$tmpDir . '/refactor-memory-limit-prepend.php';
        file_put_contents(
            $prepend_file,
            "<?php\nregister_shutdown_function(static function (): void {\n"
                . "    file_put_contents(\n"
                . "        " . var_export($memory_limit_file, true) . ", (string) ini_get('memory_limit')\n"
                . "    );\n"
                . "});\n",
        );

        try {
            $process = self::newProcess(
                [
                    PHP_BINARY,
                    '-d',
                    'auto_prepend_file=' . $prepend_file,
                    __DIR__ . '/../../psalm-refactor',
                    '--memory-limit=32M',
                    '--root=missing-project',
                ],
                self::$tmpDir,
                self::agentEnvVarsToUnset(),
            );
            $process->run();

            $this->assertSame('32M', file_get_contents($memory_limit_file));
            $this->assertStringContainsString('Could not locate root directory', $process->getErrorOutput());
        } finally {
            unlink($prepend_file);
            if (file_exists($memory_limit_file)) {
                unlink($memory_limit_file);
            }
        }
    }

    #[DataProvider('provideCommandsWithAMemoryLimit')]
    public function testRepeatedMemoryLimitIsAnError(string $command): void
    {
        $process = self::newProcess(
            [PHP_BINARY, __DIR__ . '/../../' . $command, '--memory-limit=1G', '--memory-limit=2G'],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode(), $process->getOutput());
        $this->assertSame('Only one --memory-limit can be given' . PHP_EOL, $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideCommandsWithAMemoryLimit(): iterable
    {
        yield 'psalm' => ['psalm'];
        yield 'psalter' => ['psalter'];
        yield 'psalm-refactor' => ['psalm-refactor'];
    }

    public function testRefactorHonoursUseIniDefaults(): void
    {
        $memory_limit_file = self::$tmpDir . '/refactor-ini-defaults-memory-limit.txt';
        $prepend_file = self::$tmpDir . '/refactor-ini-defaults-prepend.php';
        file_put_contents(
            $prepend_file,
            "<?php\nregister_shutdown_function(static function (): void {\n"
                . "    file_put_contents(\n"
                . "        " . var_export($memory_limit_file, true) . ", (string) ini_get('memory_limit')\n"
                . "    );\n"
                . "});\n",
        );

        try {
            $process = self::newProcess(
                [
                    PHP_BINARY,
                    '-d',
                    'memory_limit=64M',
                    '-d',
                    'auto_prepend_file=' . $prepend_file,
                    __DIR__ . '/../../psalm-refactor',
                    '--use-ini-defaults',
                    '--root=missing-project',
                ],
                self::$tmpDir,
                self::agentEnvVarsToUnset(),
            );
            $process->run();

            $this->assertSame('64M', file_get_contents($memory_limit_file));
            $this->assertStringContainsString('Could not locate root directory', $process->getErrorOutput());
        } finally {
            unlink($prepend_file);
            if (file_exists($memory_limit_file)) {
                unlink($memory_limit_file);
            }
        }
    }

    public function testPsalterHonoursUseIniDefaults(): void
    {
        $memory_limit_file = self::$tmpDir . '/psalter-ini-defaults-memory-limit.txt';
        $prepend_file = self::$tmpDir . '/psalter-ini-defaults-prepend.php';
        file_put_contents(
            $prepend_file,
            "<?php\nregister_shutdown_function(static function (): void {\n"
                . "    file_put_contents(\n"
                . "        " . var_export($memory_limit_file, true) . ", (string) ini_get('memory_limit')\n"
                . "    );\n"
                . "});\n",
        );

        try {
            $process = self::newProcess(
                [
                    PHP_BINARY,
                    '-d',
                    'memory_limit=64M',
                    '-d',
                    'auto_prepend_file=' . $prepend_file,
                    $this->psalter,
                    '--use-ini-defaults',
                    '--issues=all',
                    '--root=missing-project',
                ],
                self::$tmpDir,
                self::agentEnvVarsToUnset(),
            );
            $process->run();

            $this->assertStringContainsString('Could not locate root directory', $process->getErrorOutput());
            $this->assertSame('64M', file_get_contents($memory_limit_file));
        } finally {
            unlink($prepend_file);
            if (file_exists($memory_limit_file)) {
                unlink($memory_limit_file);
            }
        }
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideInvalidOptionValues')]
    public function testAnInvalidOptionIsAUsageErrorBeforeTheAnalysis(array $args, string $message): void
    {
        $this->runPsalmInit(1);

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-cache', ...$args],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString($message, $process->getErrorOutput());
        $this->assertStringNotContainsString('Uncaught', $process->getErrorOutput());
        $this->assertStringNotContainsString('Scanning files', $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function provideInvalidOptionValues(): iterable
    {
        $level = '--error-level expects a number from 1 to 8';
        $paths = ' baseline when checking specific files';

        yield 'an unknown output format' => [['--output-format=jso'], 'Unknown --output-format jso. Available formats: '];
        yield 'an error level that is no number' => [['--error-level=abc'], $level];
        yield 'an error level out of range' => [['--error-level=9'], $level];
        yield 'two error levels' => [['--error-level=1', '--error-level=2'], $level];
        yield 'two baselines' => [['--use-baseline=a.xml', '--use-baseline=b.xml'], '--use-baseline must be a string'];
        yield 'a missing baseline' => [['--use-baseline=a.xml'], 'Could not read the baseline: '];
        yield 'an update of a missing baseline' => [
            ['--use-baseline=a.xml', '--update-baseline'],
            'Could not update the baseline: ',
        ];
        yield 'an update of a missing baseline when creating another one' => [
            ['--use-baseline=a.xml', '--set-baseline=b.xml', '--update-baseline'],
            'Could not update the baseline: ',
        ];
        yield 'an update without a baseline' => [['--update-baseline'], 'No baseline file is configured'];
        yield 'a new baseline with a path' => [['--set-baseline', 'src'], 'Cannot generate a' . $paths];
        yield 'an update with a path' => [['--update-baseline', 'src'], 'Cannot update the' . $paths];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideErrorDisplayArguments')]
    public function testTheErrorsOfPhpStayOutOfTheProtocolOfTheLanguageServer(array $args): void
    {
        $display_errors_file = self::$tmpDir . '/display-errors';
        $prepend_file = self::$tmpDir . '/capture-display-errors.php';
        file_put_contents(
            $prepend_file,
            '<?php register_shutdown_function(static fn() => file_put_contents('
                . var_export($display_errors_file, true) . ', ini_get("display_errors")));',
        );

        try {
            $process = self::newProcess(
                [
                    PHP_BINARY,
                    '-d',
                    'auto_prepend_file=' . $prepend_file,
                    __DIR__ . '/../../psalm-language-server',
                    '--root=missing-project',
                    ...$args,
                ],
                self::$tmpDir,
                self::agentEnvVarsToUnset(),
            );
            $process->run();

            $this->assertStringContainsString('Could not locate root directory', $process->getErrorOutput());
            $this->assertSame('stderr', file_get_contents($display_errors_file));
        } finally {
            @unlink($prepend_file);
            @unlink($display_errors_file);
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function provideErrorDisplayArguments(): iterable
    {
        yield 'by default' => [[]];
        yield 'with the ini defaults' => [['--use-ini-defaults']];
    }

    public function testPsalterPrintsTheNoticeOfAThreadCountThatPsalmChanged(): void
    {
        $this->runPsalmInit(1);

        $process = self::newProcess(
            [PHP_BINARY, $this->psalter, '--issues=all', '--dry-run', '--threads=1%'],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertStringContainsString('Warning: Using 1 thread', $process->getOutput() . $process->getErrorOutput());
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideInvalidThreadsArguments')]
    public function testInvalidThreadsIsAUsageError(string $cli, array $args, string $message): void
    {
        $this->runPsalmInit(1);

        $process = self::newProcess(
            [PHP_BINARY, $cli === 'psalter' ? $this->psalter : $this->psalm, '--no-progress', ...$args],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString($message, $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     * @psalm-pure
     */
    public static function provideInvalidThreadsArguments(): iterable
    {
        $message = ' must be a positive integer, "auto", "-N" or "N%", got ';

        yield 'psalm --threads=abc' => ['psalm', ['--threads=abc'], '--threads' . $message . '"abc"'];
        yield 'psalm --threads=0' => ['psalm', ['--threads=0'], '--threads' . $message . '"0"'];
        yield 'psalm --threads=101%' => ['psalm', ['--threads=101%'], '--threads' . $message . '"101%"'];
        yield 'psalm --scan-threads=12.5%' => ['psalm', ['--scan-threads=12.5%'], '--scan-threads' . $message . '"12.5%"'];
        yield 'psalter --threads=abc' => ['psalter', ['--issues=all', '--threads=abc'], '--threads' . $message . '"abc"'];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideTypeCoverageBelowTheMinimum')]
    public function testTypeCoverageBelowTheMinimumFailsAFullRun(string $attributes, array $args): void
    {
        $process = $this->runPsalmOnAProjectWithTypeCoverage($attributes, [...$args, '--output-format=json']);

        $this->assertSame(2, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame('Type coverage 71.42% is below the minimum of 95.00%' . PHP_EOL, $process->getErrorOutput());
        $this->assertSame("[]\n", $process->getOutput());
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function provideTypeCoverageBelowTheMinimum(): iterable
    {
        yield 'option' => ['', ['--min-type-coverage=95']];
        yield 'config' => ['minTypeCoverage="95"', []];
        yield 'option overrides config' => ['minTypeCoverage="50"', ['--min-type-coverage=95']];
    }

    public function testIssuesAndATypeCoverageBelowTheMinimumAreBothReported(): void
    {
        $this->writeAProjectWithTypeCoverage('minTypeCoverage="95"');
        file_put_contents(self::$tmpDir . '/src/WithAnIssue.php', "<?php\nnew Missing();\n");

        $process = $this->runPsalmInTheProject(['--no-cache', '--output-format=json']);

        $this->assertSame(2, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame('Type coverage 71.42% is below the minimum of 95.00%' . PHP_EOL, $process->getErrorOutput());
        $this->assertStringContainsString('UndefinedClass', $process->getOutput());
    }

    public function testTypeCoverageIsOnlyCheckedOnAFullRun(): void
    {
        $this->writeAProjectWithTypeCoverage('minTypeCoverage="95"');

        $full_run = $this->runPsalmInTheProject(['--no-cache', '--output-format=json']);

        $this->assertSame(2, $full_run->getExitCode(), $full_run->getOutput() . $full_run->getErrorOutput());
        $this->assertSame('Type coverage 71.42% is below the minimum of 95.00%' . PHP_EOL, $full_run->getErrorOutput());

        $partial_run = $this->runPsalmInTheProject(['--no-cache', '--output-format=json', 'src/Untyped.php']);

        $this->assertSame(0, $partial_run->getExitCode(), $partial_run->getOutput() . $partial_run->getErrorOutput());
        $this->assertSame('', $partial_run->getErrorOutput());
    }

    public function testTypeCoverageOfAWarmRunDoesNotCountADeletedFile(): void
    {
        $this->writeAProjectWithTypeCoverage('minTypeCoverage="95" cacheDirectory="cache"');

        $cold_run = $this->runPsalmInTheProject(['--output-format=json']);

        $this->assertSame(2, $cold_run->getExitCode(), $cold_run->getOutput() . $cold_run->getErrorOutput());

        // the other file is fully typed
        unlink(self::$tmpDir . '/src/Untyped.php');
        $warm_run = $this->runPsalmInTheProject(['--output-format=json']);

        $this->assertSame(0, $warm_run->getExitCode(), $warm_run->getOutput() . $warm_run->getErrorOutput());
        $this->assertSame('', $warm_run->getErrorOutput());
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideTypeCoverageNotChecked')]
    public function testTypeCoverageNotBelowTheMinimumOrNotCheckedPasses(string $attributes, array $args): void
    {
        $process = $this->runPsalmOnAProjectWithTypeCoverage($attributes, ['--output-format=json', ...$args]);

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringNotContainsString('Type coverage', $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function provideTypeCoverageNotChecked(): iterable
    {
        yield 'option overrides config' => ['minTypeCoverage="95"', ['--min-type-coverage=71.42']];
        yield 'creating the baseline' => ['minTypeCoverage="95"', ['--set-baseline=psalm-baseline.xml']];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideInvalidMinTypeCoverage')]
    public function testInvalidMinTypeCoverageIsAnError(array $args, string $message): void
    {
        $process = $this->runPsalmOnAProjectWithTypeCoverage('', $args);

        $this->assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame($message . PHP_EOL, $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function provideInvalidMinTypeCoverage(): iterable
    {
        $message = '--min-type-coverage expects a percentage from 0 to 100 with at most two decimals';

        yield 'three decimals' => [['--min-type-coverage=95.555'], $message];
        yield 'above 100' => [['--min-type-coverage=100.01'], $message];
        yield 'not a number' => [['--min-type-coverage=abc'], $message];
        yield 'repeated' => [
            ['--min-type-coverage=90', '--min-type-coverage=95'],
            'Only one --min-type-coverage can be given',
        ];
        yield 'paths' => [
            ['--min-type-coverage=95', 'src/Untyped.php'],
            'Cannot check the minimum type coverage when checking specific files',
        ];
        yield 'paths after the terminator' => [
            ['--min-type-coverage=95', '--', 'src/Untyped.php'],
            'Cannot check the minimum type coverage when checking specific files',
        ];
        yield 'creating the baseline' => [
            ['--min-type-coverage=95', '--set-baseline=psalm-baseline.xml'],
            'Cannot check the minimum type coverage when creating or updating the baseline',
        ];
        yield 'updating the baseline' => [
            ['--min-type-coverage=95', '--update-baseline'],
            'Cannot check the minimum type coverage when creating or updating the baseline',
        ];
    }

    /**
     * @param array<string, string|false> $env
     */
    #[DataProvider('provideTaintRunWithASarifReport')]
    public function testTypeCoverageBelowTheMinimumOfATaintRunWithASarifReport(array $env, int $exit_code): void
    {
        $report = self::$tmpDir . '/report.sarif';

        try {
            $process = $this->runPsalmOnAProjectWithTypeCoverage(
                'minTypeCoverage="95"',
                ['--taint-analysis', '--report=' . $report, '--output-format=json'],
                $env,
            );

            $this->assertSame($exit_code, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            $this->assertSame('Type coverage 71.42% is below the minimum of 95.00%' . PHP_EOL, $process->getErrorOutput());
        } finally {
            @unlink($report);
        }
    }

    /**
     * @return iterable<string, array{array<string, string|false>, int}>
     * @psalm-pure
     */
    public static function provideTaintRunWithASarifReport(): iterable
    {
        // like for issues, so that a following step can upload the report
        yield 'in GitHub Actions' => [['GITHUB_WORKFLOW' => 'CI'], 0];
        yield 'elsewhere' => [['GITHUB_WORKFLOW' => false], 2];
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>, bool}>
     * @psalm-pure
     */
    public static function provideProgressUnderAnAgentAndCi(): iterable
    {
        yield 'CI only' => [['CI' => 'true'], [], true];
        yield 'agent only' => [['CLAUDECODE' => '1'], [], false];
        yield 'agent and CI: the agent wins' => [['CLAUDECODE' => '1', 'CI' => 'true'], [], false];
        yield 'agent and CI with --long-progress' => [
            ['CLAUDECODE' => '1', 'CI' => 'true'],
            ['--long-progress'],
            true,
        ];
        yield 'CI only with --no-progress' => [['CI' => 'true'], ['--no-progress'], false];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $args
     */
    #[DataProvider('provideProgressUnderAnAgentAndCi')]
    public function testAnAgentMarkerBeatsCiForTheProgress(array $env, array $args, bool $has_breadcrumbs): void
    {
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            '<?xml version="1.0"?>
            <psalm errorLevel="8" findUnusedCode="false">
                <projectFiles><directory name="src"/></projectFiles>
            </psalm>',
        );

        $unset_ci = [];
        foreach (['TRAVIS', 'CIRCLECI', 'APPVEYOR', 'JENKINS_URL', 'SCRUTINIZER', 'GITLAB_CI', 'CI', 'GITHUB_WORKFLOW', 'DRONE'] as $name) {
            $unset_ci[$name] = false;
        }

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-cache', '--output-format=compact', ...$args],
            self::$tmpDir,
            [...self::agentEnvVarsToUnset(), ...$unset_ci, ...$env],
        );
        $process->run();

        $this->assertSame(2, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        if ($has_breadcrumbs) {
            $this->assertStringContainsString('Scanning files', $process->getErrorOutput());
        } else {
            $this->assertStringNotContainsString('Scanning files', $process->getErrorOutput());
        }
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideRecordingReferencesWithoutWritingTheCache')]
    public function testRecordingReferencesWithoutWritingTheCacheIsAnError(string $attributes, array $args): void
    {
        $this->writeAProjectWithTypeCoverage($attributes);
        $process = $this->runPsalmInTheProject(['--record-references', ...$args]);

        $this->assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(
            '--record-references needs a full run that writes the cache: no paths, no --init, no --no-cache or'
                . ' --no-reference-cache, no noCache="true" in the config' . PHP_EOL,
            $process->getErrorOutput(),
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function provideRecordingReferencesWithoutWritingTheCache(): iterable
    {
        yield 'paths' => ['', ['src/Typed.php']];
        yield '--no-cache' => ['', ['--no-cache']];
        yield '--no-reference-cache' => ['', ['--no-reference-cache']];
        yield '--read-only-cache' => ['', ['--read-only-cache']];
        yield 'noCache in the config' => ['noCache="true"', []];
    }

    /**
     * @param list<string> $args
     * @param array<string, string|false> $env
     */
    private function runPsalmOnAProjectWithTypeCoverage(string $attributes, array $args, array $env = []): Process
    {
        $this->writeAProjectWithTypeCoverage($attributes);

        return $this->runPsalmInTheProject(['--no-cache', ...$args], $env);
    }

    private function writeAProjectWithTypeCoverage(string $attributes): void
    {
        @unlink(self::$tmpDir . '/src/FileWithErrors.php');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            '<?xml version="1.0"?>
            <psalm errorLevel="8" runTaintAnalysis="false" findUnusedCode="false" ' . $attributes . '>
                <projectFiles><directory name="src"/></projectFiles>
            </psalm>',
        );
        // Psalm infers the types of 5 of the 7 expressions: 71.4286%
        file_put_contents(self::$tmpDir . '/src/Typed.php', "<?php\nfunction typed(int \$a): int { \$b = \$a + 1; return \$b * 2; }\n");
        file_put_contents(self::$tmpDir . '/src/Untyped.php', "<?php\nfunction untyped(\$a) { return \$a->foo(\$a->bar); }\n");
    }

    /**
     * @param list<string> $args
     * @param array<string, string|false> $env
     */
    private function runPsalmInTheProject(array $args, array $env = []): Process
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-progress', ...$args],
            self::$tmpDir,
            [...self::agentEnvVarsToUnset(), ...$env],
        );
        $process->run();

        return $process;
    }
}
