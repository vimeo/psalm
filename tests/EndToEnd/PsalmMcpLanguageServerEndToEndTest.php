<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Amp\Ipc\Sync\ChannelException;
use Amp\Ipc\Sync\ChannelledSocket;
use Amp\Serialization\PassthroughSerializer;
use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Mcp\SharedSession;
use Psalm\Internal\Mcp\Worker;
use Psalm\Internal\VersionUtils;
use Psalm\Tests\Config\Plugin\FileHooksPlugin;
use RuntimeException;

use function Amp\Ipc\connect;
use function basename;
use function count;
use function define;
use function defined;
use function dirname;
use function extension_loaded;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function fread;
use function fwrite;
use function getmypid;
use function is_dir;
use function is_file;
use function is_resource;
use function json_encode;
use function posix_kill;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function realpath;
use function rmdir;
use function serialize;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_set_blocking;
use function strlen;
use function strrpos;
use function strtr;
use function substr;
use function sys_get_temp_dir;
use function time;
use function touch;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * psalm-mcp next to a running language server, whose codebase it uses
 */
final class PsalmMcpLanguageServerEndToEndTest extends PsalmMcpEndToEndTestCase
{
    public function testTheCodebaseOfARunningLanguageServerIsUsed(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        file_put_contents(self::$tmpDir . '/src/Greeter.php', self::GREETER);
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = (string) file_get_contents($file);
        [$language_server, $pipes] = $this->startLanguageServer($file, str_replace("return 'bar';", 'return 12345;', $contents));

        try {
            $this->startServer();

            // the text on disk, not the unsaved one of the editor
            $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
            $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);

            // also if the editor wasn't told of the change
            file_put_contents($file, str_replace("return 'bar';", 'return 1;', $contents));
            $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
            $this->assertStringContainsString('No issues found in 1 file.', $output);
            file_put_contents($file, str_replace("return 'bar';", "return 'baz';", $contents));
            $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
            $this->assertStringContainsString("inferred type ''baz''", $output);

            // in a file that the editor has analysed with another text
            file_put_contents($file, str_replace("return 'bar';", "\$_s = 'baz'; return \$_s;", $contents));
            $output = $this->callTool('psalm_inspect', [
                'file' => 'src/FileWithErrors.php',
                'line' => 7,
                'text' => '$_s',
            ]);
            $this->assertStringContainsString("type: 'baz'", $output);

            // the editor keeps its own text
            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file)],
                'position' => ['line' => 5, 'character' => 12],
            ]]);
            $output = $this->readFromLanguageServer($pipes[1], '"id":2');
            $this->assertStringNotContainsString('publishDiagnostics', $output);

            $output = $this->callTool('psalm_inspect', ['file' => 'src/Greeter.php', 'line' => 8, 'text' => 'getName']);
            $this->assertStringContainsString('type: string', $output);

            // a file that the editor doesn't have open
            file_put_contents(self::$tmpDir . '/src/Greeter.php', str_replace('?User', 'User', self::GREETER));
            $output = $this->callTool('psalm_check', ['paths' => ['src/Greeter.php']]);
            $this->assertStringContainsString('No issues found in 1 file.', $output);

            $this->assertStringContainsString(
                'public function getName(): string',
                $this->callTool('psalm_members', ['type' => 'Acme\SampleProject\User']),
            );
            $this->assertStringContainsString(
                'User::getName (method, src/Greeter.php:14)',
                $this->callTool('psalm_symbols', ['query' => 'getname']),
            );
            $this->assertStringContainsString(
                'Nothing extends, implements or uses',
                $this->callTool('psalm_implementations', ['symbol' => 'Acme\SampleProject\User']),
            );
            $this->assertStringContainsString(
                'There is nothing to change.',
                $this->callTool('psalm_fix', ['types' => ['RedundantCast'], 'paths' => ['src/Greeter.php']]),
            );

            $this->assertSame(0, $this->countWorkers());

            // in a process of its own
            $output = $this->callTool('psalm_references', ['symbol' => 'Acme\SampleProject\User::getName']);
            $this->assertStringContainsString('1 reference to', $output);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
        $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
    }

    public function testTheScanIssuesOfALanguageServerAreReportedThroughItsSession(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        // before any file is opened
        [$language_server, $pipes] = $this->startLanguageServer(null, '');

        try {
            $this->startServer();

            $this->assertStringContainsString('DuplicateClass', $this->callTool('psalm_check', ['paths' => ['src']]));
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testAScanIssueOfALanguageServerResolvedOnDiskIsNoLongerReportedThroughItsSession(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        [$language_server, $pipes] = $this->startLanguageServer(null, '');

        try {
            $this->startServer();

            $output = $this->callTool('psalm_check', ['paths' => ['src']]);
            $this->assertMatchesRegularExpression('/DuplicateClass - src.(Copy|CopyAgain)\.php/', $output);
            // scanned again with another file that changed, it still has the issue
            file_put_contents(self::$tmpDir . '/src/Other.php', "<?php\nnamespace Acme\\SampleProject;\n");
            $this->assertStringContainsString('DuplicateClass', $this->callTool('psalm_check', ['paths' => ['src']]));
            // the other file, so that the one with the issue is still checked
            unlink(self::$tmpDir . (str_contains($output, 'DuplicateClass - src' . DIRECTORY_SEPARATOR . 'Copy.php')
                ? '/src/CopyAgain.php'
                : '/src/Copy.php'));

            $this->assertStringNotContainsString(
                'DuplicateClass',
                $this->callTool('psalm_check', ['paths' => ['src']]),
            );
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testTheFilesInheritingFromAFileWithScanIssuesKeepTheirParentInALanguageServer(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $root = (string) realpath(self::$tmpDir);
        $a = "<?php\nfinal class Foo {}\n";
        $b = "<?php\nfinal class Foo {}\nclass Base {\n    private ?string \$name = 'a';\n"
            . "    public function getName(): ?string { return \$this->name; }\n}\n";
        file_put_contents($root . '/src/A.php', $a);
        file_put_contents($root . '/src/B.php', $b);
        file_put_contents(
            $root . '/src/C.php',
            "<?php\nfinal class Child extends Base {\n    #[Override]\n"
                . "    public function getName(): ?string { return rand(0, 1) ? 'b' : null; }\n}\n",
        );
        file_put_contents(
            $root . '/src/D.php',
            "<?php\n/** @psalm-mutation-free */\n"
                . "function pureUse(Base \$b): ?string { return \$b->getName(); }\n",
        );
        [$language_server, $pipes] = $this->startLanguageServer($root . '/src/A.php', $a);

        try {
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => 'file://' . $root . '/src/B.php',
                'languageId' => 'php',
                'version' => 1,
                'text' => $b,
            ]]]);
            $this->assertStringContainsString('DuplicateClass', $this->readDiagnostics($pipes[1]));
            $this->startServer();

            $this->assertStringContainsString(
                'ImpureMethodCall',
                $this->callTool('psalm_check', ['paths' => ['src/D.php']]),
            );
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testTheFilesInheritingFromAFileWithScanIssuesKeepTheirParentWhenAnotherFileIsOpen(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $root = (string) realpath(self::$tmpDir);
        $a = "<?php\nfinal class Foo {}\n";
        file_put_contents($root . '/src/A.php', $a);
        file_put_contents(
            $root . '/src/B.php',
            "<?php\nfinal class Foo {}\nclass Base {\n    private ?string \$name = 'a';\n"
                . "    public function getName(): ?string { return \$this->name; }\n}\n",
        );
        file_put_contents(
            $root . '/src/C.php',
            "<?php\nfinal class Child extends Base {\n    #[Override]\n"
                . "    public function getName(): ?string { return rand(0, 1) ? 'b' : null; }\n}\n",
        );
        file_put_contents(
            $root . '/src/D.php',
            "<?php\n/** @psalm-mutation-free */\n"
                . "function pureUse(Base \$b): ?string { return \$b->getName(); }\n",
        );
        [$language_server, $pipes] = $this->startLanguageServer($root . '/src/A.php', $a);

        try {
            $this->startServer();

            $this->assertStringContainsString(
                'ImpureMethodCall',
                $this->callTool('psalm_check', ['paths' => ['src/D.php']]),
            );
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testABaselineChangedWhileTheLanguageServerRunsIsLoadedAgain(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm errorBaseline="psalm-baseline.xml"', $config),
        );
        $baseline = self::$tmpDir . '/psalm-baseline.xml';
        file_put_contents($baseline, '<?xml version="1.0" encoding="UTF-8"?><files/>');
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = (string) file_get_contents($file);
        [$language_server, $pipes] = $this->startLanguageServer($file, str_replace("return 'bar';", 'return 12345;', $contents));

        try {
            $this->startServer();

            $output = $this->callTool('psalm_check', ['paths' => ['src']]);
            $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
            $this->assertSame(0, $this->countWorkers());

            file_put_contents($baseline, '<?xml version="1.0" encoding="UTF-8"?><files>'
                . '<file src="src/FileWithErrors.php">'
                . '<InvalidReturnType><code><![CDATA[int]]></code></InvalidReturnType></file></files>');

            $output = $this->callTool('psalm_check', ['paths' => ['src']]);
            $this->assertStringNotContainsString('InvalidReturnType', $output);
            $this->assertStringContainsString('InvalidReturnStatement', $output);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    /**
     * A plugin whose analysis of src/Slow.php writes the id of its process to started.txt and lasts until go.txt exists
     */
    private function writeSlowPlugin(): void
    {
        $dir = (string) realpath(self::$tmpDir);
        // of another data set
        @unlink($dir . '/started.txt');
        @unlink($dir . '/go.txt');
        file_put_contents($dir . '/SlowPlugin.php', strtr(<<<'PHP'
        <?php
        use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
        use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;

        final class SlowPlugin implements AfterFileAnalysisInterface
        {
            public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
            {
                if (basename($event->getStatementsSource()->getFilePath()) === 'Slow.php') {
                    file_put_contents('DIR/started.txt', (string) getmypid());
                    for ($i = 0; $i < 600 && !is_file('DIR/go.txt'); $i++) {
                        usleep(100_000);
                        clearstatcache();
                    }
                }
            }
        }
        PHP, ['DIR' => $dir]));
        // a server loads the project again if one of these was written in the second it started
        touch($dir . '/SlowPlugin.php', time() - 60);
        file_put_contents($dir . '/src/Slow.php', "<?php\nnamespace Acme\\SampleProject;\nfinal class Slow {}\n");
        $config = (string) file_get_contents($dir . '/psalm.xml');
        file_put_contents($dir . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins>' . FileHooksPlugin::getDeclaration('SlowPlugin', $dir . '/SlowPlugin.php') . '</plugins></psalm>',
            $config,
        ));
    }

    /**
     * The process of the analysis that started
     */
    private function waitForSlowAnalysis(): int
    {
        $started = self::$tmpDir . '/started.txt';
        $this->waitFor(static fn(): bool => is_file($started) && file_get_contents($started) !== '', 60);
        $pid = (int) file_get_contents($started);
        $this->assertGreaterThan(0, $pid);

        return $pid;
    }

    private function waitForTheEndOf(int $pid): void
    {
        $this->waitFor(static fn(): bool => !posix_kill($pid, 0));
        $this->assertFalse(posix_kill($pid, 0));
    }

    /**
     * @return iterable<string, array{int}>
     * @psalm-pure
     */
    public static function providerOtherFiles(): iterable
    {
        yield 'one file' => [0];
        // more than the threads, which then analyse them
        yield 'a directory' => [100];
    }

    #[DataProvider('providerOtherFiles')]
    public function testALongCheckDoesNotBlockTheLanguageServer(int $other_files): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $this->writeSlowPlugin();
        for ($i = 0; $i < $other_files; $i++) {
            file_put_contents(
                self::$tmpDir . "/src/Other$i.php",
                "<?php\nnamespace Acme\\SampleProject;\nfunction other$i(): int { return 'a'; }\n",
            );
        }
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);

        try {
            $this->startServer();
            $this->send(['jsonrpc' => '2.0', 'id' => 99, 'method' => 'tools/call', 'params' => [
                'name' => 'psalm_check',
                'arguments' => ['paths' => [$other_files === 0 ? 'src/Slow.php' : 'src']],
            ]]);
            $pid = $this->waitForSlowAnalysis();

            // a request and an edit of the open file
            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file)],
                'position' => ['line' => 5, 'character' => 12],
            ]]);
            $this->assertStringContainsString('"id":2', $this->readFromLanguageServer($pipes[1], '"id":2'));
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didChange', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file), 'version' => 2],
                'contentChanges' => [['text' => str_replace('12345', "'text'", $contents)]],
            ]]);
            $this->assertStringContainsString('InvalidReturn', $this->readDiagnostics($pipes[1]));
            $this->assertTrue(posix_kill($pid, 0));

            file_put_contents(self::$tmpDir . '/go.txt', '');
            $response = $this->readResponse();
            $this->assertSame(99, self::at($response, 'id'));
            $this->assertStringContainsString(
                $other_files === 0 ? 'No issues found in 1 file.' : 'issues',
                self::string($response, 'result', 'content', 0, 'text'),
            );
            if ($other_files !== 0) {
                // of the workers
                $this->assertStringContainsString(
                    'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'Other9.php:3:',
                    self::string($response, 'result', 'content', 0, 'text'),
                );
            }
            $this->assertSame(0, $this->countWorkers());
            $this->waitForTheEndOf($pid);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testALongAnalysisOfAnOpenFileDoesNotBlockTheLanguageServer(): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $this->writeSlowPlugin();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);
        $uri = 'file://' . (string) realpath($file);
        $slow_uri = 'file://' . (string) realpath(self::$tmpDir . '/src/Slow.php');
        $slow = (string) file_get_contents(self::$tmpDir . '/src/Slow.php');

        try {
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => $slow_uri,
                'languageId' => 'php',
                'version' => 1,
                'text' => $slow . "undefined_function_1();\n",
            ]]]);
            $pid = $this->waitForSlowAnalysis();

            // the other file
            $hover = ['textDocument' => ['uri' => $uri], 'position' => ['line' => 5, 'character' => 12]];
            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => $hover]);
            $output = $this->readFromLanguageServer($pipes[1], '"id":2');
            $this->assertStringContainsString('"id":2', $output);
            $this->assertStringNotContainsString('undefined_function_1', $output);

            // a request about the file waits for its analysis
            $this->sendToLanguageServer($pipes[0], ['id' => 3, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => $slow_uri],
                'position' => ['line' => 3, 'character' => 3],
            ]]);
            // a change of the file is analysed afterwards
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didChange', 'params' => [
                'textDocument' => ['uri' => $slow_uri, 'version' => 2],
                'contentChanges' => [['text' => $slow . "undefined_function_2();\n"]],
            ]]);
            $this->sendToLanguageServer($pipes[0], ['id' => 4, 'method' => 'textDocument/hover', 'params' => $hover]);
            $output = $this->readFromLanguageServer($pipes[1], '"id":4');
            $this->assertStringContainsString('"id":4', $output);
            $this->assertStringNotContainsString('"id":3', $output);
            $this->assertTrue(posix_kill($pid, 0));

            file_put_contents(self::$tmpDir . '/go.txt', '');
            $output = $this->readFromLanguageServer($pipes[1], 'undefined_function_2');
            $this->assertStringContainsString('"id":3', $output);
            $this->assertMatchesRegularExpression('/undefined_function_1.*"version":1.*undefined_function_2/s', $output);
            $this->waitForTheEndOf($pid);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    /**
     * Psalm only analyses the changed methods again, with what it knows from the analysis before
     */
    public function testTheUnchangedMethodsOfAChangedFileKeepTheirIssuesAndTypes(): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $file = self::$tmpDir . '/src/Methods.php';
        $code = "<?php\nnamespace Acme\\SampleProject;\nfinal class Methods\n{\n"
            . "    public function one(): int { return 1; }\n"
            . "    public function two(): int { \$two = 'b'; return \$two; }\n"
            . "    public function three(): int { return \$this->one(); }\n}\n";
        file_put_contents($file, str_replace("'b'", '2', $code));
        [$language_server, $pipes] = $this->startLanguageServer($file, str_replace("'b'", '2', $code));
        $uri = 'file://' . (string) realpath($file);

        $change = function (int $version, string $text) use ($pipes, $uri): string {
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didChange', 'params' => [
                'textDocument' => ['uri' => $uri, 'version' => $version],
                'contentChanges' => [['text' => $text]],
            ]]);

            return $this->readDiagnostics($pipes[1]);
        };

        try {
            $output = $change(2, $code);
            $this->assertStringContainsString('"line":5', $output);
            $this->assertStringNotContainsString('"line":4', $output);

            $output = $change(3, str_replace('return 1;', "return 'a';", $code));
            $this->assertStringContainsString('"line":4', $output);
            $this->assertStringContainsString('"line":5', $output);

            $output = $change(4, $code);
            $this->assertStringNotContainsString('"line":4', $output);
            $this->assertStringContainsString('"line":5', $output);

            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => $uri],
                'position' => ['line' => 6, 'character' => 51],
            ]]);
            $this->assertStringContainsString(
                'function one',
                $this->readFromLanguageServer($pipes[1], '"id":2'),
            );

            $this->assertStringContainsString('"diagnostics":[]', $change(5, str_replace("'b'", '2', $code)));
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testAFileClosedDuringItsAnalysisGetsNoDiagnostics(): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $this->writeSlowPlugin();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);
        $slow_uri = 'file://' . (string) realpath(self::$tmpDir . '/src/Slow.php');

        try {
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => $slow_uri,
                'languageId' => 'php',
                'version' => 1,
                'text' => (string) file_get_contents(self::$tmpDir . '/src/Slow.php') . "undefined_function_1();\n",
            ]]]);
            $this->waitForSlowAnalysis();
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didClose', 'params' => [
                'textDocument' => ['uri' => $slow_uri],
            ]]);
            $this->assertStringContainsString('"diagnostics":[]', $this->readDiagnostics($pipes[1]));
            file_put_contents(self::$tmpDir . '/go.txt', '');

            // the analysis of the other file comes after it
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didChange', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file), 'version' => 2],
                'contentChanges' => [['text' => str_replace('12345', "'text'", $contents)]],
            ]]);
            $output = $this->readFromLanguageServer($pipes[1], 'InvalidReturn');
            $this->assertStringContainsString('InvalidReturn', $output);
            $this->assertStringNotContainsString('undefined_function_1', $output);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerEndsOfACheck(): iterable
    {
        yield 'the call is cancelled' => ['cancel'];
        yield 'the client is killed' => ['client'];
        yield 'the language server is killed' => ['language server'];
    }

    #[DataProvider('providerEndsOfACheck')]
    public function testNoProcessOfACheckInTheLanguageServerIsLeft(string $end): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $this->writeSlowPlugin();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);

        try {
            $this->startServer();
            $this->send(['jsonrpc' => '2.0', 'id' => 99, 'method' => 'tools/call', 'params' => [
                'name' => 'psalm_check',
                'arguments' => ['paths' => ['src/Slow.php']],
            ]]);
            $pid = $this->waitForSlowAnalysis();

            if ($end === 'cancel') {
                $this->send([
                    'jsonrpc' => '2.0',
                    'method' => 'notifications/cancelled',
                    'params' => ['requestId' => 99],
                ]);
            } elseif ($end === 'client') {
                $this->assertIsResource($this->process);
                proc_terminate($this->process, 9);
            } else {
                proc_terminate($language_server, 9);
                // not the process that replaces it
                file_put_contents(self::$tmpDir . '/go.txt', '');
            }

            $this->waitForTheEndOf($pid);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    private function skipWithoutFork(): void
    {
        if (!extension_loaded('posix') || !extension_loaded('pcntl')) {
            $this->markTestSkipped('Needs posix and pcntl');
        }
    }

    public function testAClassThatIsDeletedIsUndefinedInTheLanguageServer(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $user = self::$tmpDir . '/src/User.php';
        file_put_contents($user, "<?php\nnamespace Acme\\SampleProject;\nfinal class User {}\n");
        $file = self::$tmpDir . '/src/UsesUser.php';
        $code = "<?php\nnamespace Acme\\SampleProject;\nfunction same(User \$user): User { return \$user; }\n";
        file_put_contents($file, $code);
        [$language_server, $pipes] = $this->startLanguageServer($file, $code);

        try {
            $this->startServer();

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesUser.php']]);
            $this->assertStringContainsString('No issues found in 1 file.', $output);

            unlink($user);

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesUser.php']]);
            $this->assertStringContainsString('UndefinedClass - src/UsesUser.php:3:15', $output);
            $this->assertSame(0, $this->countWorkers());

            // for the editor too, which tells of it
            $this->sendToLanguageServer($pipes[0], ['method' => 'workspace/didChangeWatchedFiles', 'params' => [
                'changes' => [['uri' => 'file://' . dirname((string) realpath($file)) . '/User.php', 'type' => 3]],
            ]]);
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didSave', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file)],
                'text' => $code,
            ]]);
            $this->assertStringContainsString('UndefinedClass', $this->readDiagnostics($pipes[1]));
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testAClientThatDoesNotReadDoesNotBlockTheLanguageServer(): void
    {
        $this->skipWithoutFork();

        $code = "<?php\nnamespace Acme\\SampleProject;\n";
        for ($i = 0; $i < 300; $i++) {
            $code .= "undefined_function_with_a_long_name_$i('a long argument, so that the snippet is long');\n";
        }
        file_put_contents(self::$tmpDir . '/src/Long.php', $code);
        $this->initPsalm();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        $report_path = sys_get_temp_dir() . '/psalm-mcp-0123456789abcdef/check-1.json';
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);

        try {
            if (!defined('PSALM_VERSION')) {
                define('PSALM_VERSION', VersionUtils::getPsalmVersion());
            }
            $path = SharedSession::getPath(self::$tmpDir . '/psalm.xml');
            $this->assertNotNull($path);
            $client = SharedSession::connect($path);
            $this->assertInstanceOf(ChannelledSocket::class, $client);

            // more than the socket holds
            for ($i = 0; $i < 20; $i++) {
                $client->send(json_encode([
                    'name' => 'psalm_check',
                    'arguments' => ['paths' => ['src/Long.php']],
                    'report_path' => $report_path,
                ], JSON_THROW_ON_ERROR));
            }
            $this->waitFor(static fn(): bool => is_file($report_path), 60);
            $this->assertFileExists($report_path);

            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file)],
                'position' => ['line' => 4, 'character' => 10],
            ]]);
            $this->assertStringContainsString('"id":2', $this->readFromLanguageServer($pipes[1], '"id":2'));

            $client->disconnect();
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
            // the checks still queued write the report again until the server stops, a check it started even after
            $this->waitFor(static function () use ($report_path): bool {
                @unlink($report_path);

                return @rmdir(dirname($report_path)) || !is_dir(dirname($report_path));
            });
        }
    }

    public function testTheLanguageServerAcceptsOnlyTextOfThisUser(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);

        try {
            if (!defined('PSALM_VERSION')) {
                define('PSALM_VERSION', VersionUtils::getPsalmVersion());
            }
            $path = SharedSession::getPath(self::$tmpDir . '/psalm.xml');
            $this->assertNotNull($path);
            $perms = fileperms($path);
            $this->assertIsInt($perms);
            $this->assertSame(0600, $perms & 0777);

            // the bytes as they come: a call, not an object
            $client = connect($path, serializer: new PassthroughSerializer());
            $client->send(serialize(new ArrayObject()));
            $this->assertSame(Worker::encode(Worker::ACCEPTED, ''), $client->receive());
            $client->disconnect();

            $client = connect($path, serializer: new PassthroughSerializer());
            try {
                $client->send(serialize(str_repeat(' ', 16_000_000)));
                $answer = $client->receive();
            } catch (ChannelException) {
                $answer = null;
            }
            $this->assertNull($answer);
            $client->disconnect();
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testTheCodebaseOfALanguageServerIsNotUsedWithOtherOptions(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = (string) file_get_contents($file);
        [$language_server, $pipes] = $this->startLanguageServer($file, str_replace("return 'bar';", 'return 12345;', $contents));

        try {
            $this->startServer([__DIR__ . '/../../psalm-mcp', '--ignore-baseline']);

            $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
            $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testTheLanguageServerDoesNotReportUnusedVariablesTurnedOffInTheConfig(): void
    {
        $file = $this->initPsalmWithoutUnusedVariables();

        // checks that the file has no diagnostics
        [$language_server, $pipes] = $this->startLanguageServer($file, (string) file_get_contents($file));

        proc_terminate($language_server);
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($language_server);
    }

    /**
     * @param resource $input
     * @param array<string, mixed> $message
     */
    private function sendToLanguageServer(mixed $input, array $message): void
    {
        $body = json_encode($message + ['jsonrpc' => '2.0'], JSON_THROW_ON_ERROR);
        fwrite($input, 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
    }

    /**
     * The messages that the language server sent, up to its last diagnostics
     *
     * @param resource $output
     */
    private function readDiagnostics(mixed $output, int $seconds = 60): string
    {
        $messages = $this->readFromLanguageServer($output, '"diagnostics":', $seconds);

        return substr($messages, (int) strrpos($messages, 'publishDiagnostics'));
    }

    /**
     * What the language server sends until it sends the text
     *
     * @param resource $output
     */
    private function readFromLanguageServer(mixed $output, string $text, int $seconds = 30): string
    {
        $messages = '';
        $this->waitFor(static function () use ($output, $text, &$messages): bool {
            $messages .= (string) fread($output, 65_536);
            return str_contains($messages, $text);
        }, $seconds);

        return $messages;
    }

    /**
     * The number of processes that the server runs
     */
    private function countWorkers(): int
    {
        return count($this->workerPids());
    }

    /**
     * A language server whose editor has the file open with this text, or no file when it is null
     *
     * @return array{resource, array{resource, resource}} the process, and its pipes, since it stops when they close
     */
    private function startLanguageServer(?string $file, string $text): array
    {
        $this->skipWithoutFork();

        $root = (string) realpath(self::$tmpDir);
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../psalm-language-server', '--root=' . $root],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', self::$tmpDir . '/lsp-stderr.txt', 'w']],
            $pipes,
            $root,
            self::getServerEnvironment(),
        );

        if (!is_resource($process) || !isset($pipes[0], $pipes[1])) {
            throw new RuntimeException('Could not start psalm-language-server');
        }

        $messages = [
            ['id' => 1, 'method' => 'initialize', 'params' => [
                'processId' => getmypid(),
                'rootUri' => 'file://' . $root,
                'capabilities' => (object) [],
            ]],
            ['method' => 'initialized', 'params' => (object) []],
        ];

        if ($file !== null) {
            $messages[] = ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => 'file://' . $root . '/src/' . basename($file),
                'languageId' => 'php',
                'version' => 1,
                'text' => $text,
            ]]];
        }

        foreach ($messages as $message) {
            $this->sendToLanguageServer($pipes[0], $message);
        }

        // a message doesn't end with a line break
        stream_set_blocking($pipes[1], false);

        if ($file === null) {
            // the server answers once it has scanned the project
            $this->readFromLanguageServer($pipes[1], '"id":1', 60);
        } else {
            $this->assertStringContainsString('"diagnostics":[]', $this->readDiagnostics($pipes[1]));
        }

        return [$process, [$pipes[0], $pipes[1]]];
    }
}
