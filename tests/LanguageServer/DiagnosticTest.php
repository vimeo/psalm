<?php

declare(strict_types=1);

namespace Psalm\Tests\LanguageServer;

use AdvancedJsonRpc\Notification;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use LanguageServerProtocol\ClientCapabilities;
use LanguageServerProtocol\DiagnosticSeverity;
use LanguageServerProtocol\FileChangeType;
use LanguageServerProtocol\FileEvent;
use LanguageServerProtocol\MessageType;
use LanguageServerProtocol\TextDocumentContentChangeEvent;
use LanguageServerProtocol\TextDocumentIdentifier;
use LanguageServerProtocol\TextDocumentItem;
use LanguageServerProtocol\VersionedTextDocumentIdentifier;
use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\LanguageServer\ClientConfiguration;
use Psalm\Internal\LanguageServer\LanguageServer;
use Psalm\Internal\LanguageServer\Message;
use Psalm\Internal\LanguageServer\PathMapper;
use Psalm\Internal\LanguageServer\Progress;
use Psalm\Internal\LanguageServer\Server\TextDocument as ServerTextDocument;
use Psalm\Internal\LanguageServer\Server\Workspace as ServerWorkspace;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Tests\AsyncTestCase;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\LanguageServer\Message as MessageBody;
use Psalm\Tests\LanguageServer\MockProtocolStream;
use Psalm\Tests\TestConfig;

use function Amp\delay;
use function array_keys;
use function array_map;
use function defined;
use function file_put_contents;
use function getcwd;
use function json_decode;
use function json_encode;
use function rand;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

final class DiagnosticTest extends AsyncTestCase
{
    protected Codebase $codebase;
    /** @psalm-suppress UnusedProperty used only by the parked jestRun helper */
    private int $increment = 0;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->file_provider = new FakeFileProvider();

        $config = new TestConfig();

        $providers = new Providers(
            $this->file_provider,
            new ParserCacheProvider($config, '', CacheMode::Memory),
            null,
            null,
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );

        $this->codebase = new Codebase($config, $providers);

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
            null,
            [],
            1,
            1,
            null,
            $this->codebase,
        );

        $this->project_analyzer->setPhpVersion('7.4', 'tests');
        $this->project_analyzer->getCodebase()->store_node_types = true;
    }

    public function testSnippetSupportDisabled(): void
    {
        // Create a new promisor
        $deferred = new DeferredFuture;

        $clientConfiguration = new ClientConfiguration();

        $read = new MockProtocolStream();
        $write = new MockProtocolStream();

        $array = $this->generateInitializeRequest();
        /**  @psalm-suppress MixedArrayAssignment */
        $array['params']['capabilities']['textDocument']['completion']['completionItem']['snippetSupport'] = false;
        $read->write(new Message(MessageBody::parseArray($array)));

        $server = new LanguageServer(
            $read,
            $write,
            $this->project_analyzer,
            $this->codebase,
            $clientConfiguration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );

        $write->on('message', function (Message $message) use ($deferred, $server): void {
            /** @psalm-suppress NullPropertyFetch,PossiblyNullPropertyFetch,UndefinedPropertyFetch */
            if ($message->body->method === 'telemetry/event' && ($message->body->params->message ?? null) === 'initialized') {
                $this->assertFalse($server->clientCapabilities->textDocument->completion->completionItem->snippetSupport);
                $deferred->complete(null);
                return;
            }

            /** @psalm-suppress NullPropertyFetch,PossiblyNullPropertyFetch */
            if ($message->body->method === '$/progress'
                && ($message->body->params->value->kind ?? null) === 'end'
                && ($message->body->params->value->message ?? null) === 'initialized'
            ) {
                $this->assertFalse($server->clientCapabilities->textDocument->completion->completionItem->snippetSupport);
                $deferred->complete(null);
                return;
            }
        });

        $deferred->getFuture()->await(new TimeoutCancellation(5));
    }

    public function testTheCapabilitiesHaveNoNullField(): void
    {
        $server = new LanguageServer(
            new MockProtocolStream(),
            new MockProtocolStream(),
            $this->project_analyzer,
            $this->codebase,
            new ClientConfiguration(),
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );

        $result = json_encode($server->initialize(new ClientCapabilities()), JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('"hoverProvider":true', $result);
        $this->assertStringNotContainsString('null', $result);
    }

    public function testADiagnosticHasNoNullField(): void
    {
        if (defined('PHP_WINDOWS_VERSION_MAJOR')) {
            $this->markTestSkipped('Flaky on Windows');
        }

        $deferred = new DeferredFuture;

        $this->codebase->config->throw_exception = false;

        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onChangeDebounceMs = 100;
        $clientConfiguration->provideDiagnostics = true;

        $read = new MockProtocolStream();
        $write = new MockProtocolStream();

        $array = $this->generateInitializeRequest();
        /** @psalm-suppress MixedArrayAssignment */
        $array['params']['capabilities']['textDocument']['publishDiagnostics']['codeDescriptionSupport'] = true;
        $read->write(new Message(MessageBody::parseArray($array)));
        $array = $this->generateDidChangeRequest();
        /** @psalm-suppress MixedArrayAssignment */
        $array['params']['contentChanges'][0]['text'] = '<?php
            class SomeClass
            {
                public function f(): void
                {
                    echo $undefined;
                }
            }';
        $read->write(new Message(MessageBody::parseArray($array)));

        $server = new LanguageServer(
            $read,
            $write,
            $this->project_analyzer,
            $this->codebase,
            $clientConfiguration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );

        $write->on('message', function (Message $message) use ($deferred): void {
            /** @psalm-suppress PossiblyNullPropertyFetch,UndefinedPropertyFetch */
            if ($message->body->method === 'textDocument/publishDiagnostics') {
                $body = (string) $message->body;

                $this->assertStringContainsString('UndefinedVariable', $body);
                $this->assertStringContainsString('"codeDescription"', $body);
                $this->assertStringNotContainsString('null', $body);
                $deferred->complete(null);
            }
        });

        delay(0.5); // Wait for debounce

        $deferred->getFuture()->await(new TimeoutCancellation(5));

        $this->assertTrue($server->client->clientConfiguration->provideDiagnostics);
    }

    public function testAnUnsuppressibleIssueInTheBaselineIsPublishedAsAnError(): void
    {
        $this->codebase->config->addUnsuppressibleIssue('UndefinedFunction');
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Baselined'
            . DIRECTORY_SEPARATOR . 'file.php';

        $this->assertSame([['UndefinedFunction', DiagnosticSeverity::ERROR]], $this->publishBaselined($file_path));
    }

    public function testABaselinedIssueIsPublishedAsAWarningWhateverTheSeparators(): void
    {
        // the separator of Windows, on every system
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Baselined\\file.php';

        $this->assertSame([['UndefinedFunction', DiagnosticSeverity::WARNING]], $this->publishBaselined($file_path));
    }

    /**
     * @return list<array{string, int}> the type and the severity of each diagnostic published for the file
     */
    private function publishBaselined(string $file_path): array
    {
        $baseline = (string) tempnam(sys_get_temp_dir(), 'psalm-baseline');
        file_put_contents($baseline, '<?xml version="1.0" encoding="UTF-8"?>
            <files psalm-version="dev">
              <file src="src/Baselined/file.php">
                <UndefinedFunction>
                  <code><![CDATA[undefined_function()]]></code>
                </UndefinedFunction>
              </file>
            </files>');
        $this->codebase->config->throw_exception = false;
        $this->file_provider->registerFile($file_path, '<?php
            function f(): void
            {
                undefined_function();
            }');

        $client_configuration = new ClientConfiguration();
        $client_configuration->provideDiagnostics = true;
        $client_configuration->hideWarnings = false;
        $client_configuration->baseline = $baseline;
        $write = new MockProtocolStream();
        $server = new LanguageServer(
            new MockProtocolStream(),
            $write,
            $this->project_analyzer,
            $this->codebase,
            $client_configuration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );

        /** @var DeferredFuture<string> $published */
        $published = new DeferredFuture;
        $write->on('message', static function (Message $message) use ($published): void {
            if ($message->body instanceof Notification && $message->body->method === 'textDocument/publishDiagnostics') {
                $published->complete((string) $message->body);
            }
        });

        try {
            $server->initialize(new ClientCapabilities());
            $server->doVersionedAnalysis([$file_path => 'file://' . $file_path], 1);
            $json = $published->getFuture()->await(new TimeoutCancellation(5));
        } finally {
            unlink($baseline);
        }

        /** @var array{params: array{diagnostics: list<array{severity: int, data: array{type: string}}>}} $body */
        $body = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return array_map(
            static fn(array $diagnostic): array => [$diagnostic['data']['type'], $diagnostic['severity']],
            $body['params']['diagnostics'],
        );
    }

    public function testOpenDocumentsArePublishedWithTheirOwnVersionsAndADeletedFileIsInvalidated(): void
    {
        $this->codebase->config->throw_exception = false;
        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $base = $src . 'LspBase.php';
        $child = $src . 'LspChild.php';
        $caller = $src . 'LspCaller.php';
        $base_returning = static fn(string $type, string $value): string
            => '<?php class LspBase { public function value(): ' . $type . ' { return ' . $value . '; } }';
        $caller_contents = '<?php function lspCaller(LspBase $base): int { return $base->value(); }';
        $this->addFile($base, $base_returning('int', '1'));
        $this->addFile($child, '<?php final class LspChild extends LspBase {}');
        $this->addFile($caller, $caller_contents);

        [$server, $write, $document, $workspace] = $this->startServer();

        $caller_uri = $server->pathToUri($caller);
        $base_uri = $server->pathToUri($base);
        $child_uri = $server->pathToUri($child);

        $opened = $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($caller_uri, 'php', 63, $caller_contents),
        ));
        $this->assertSame([$caller_uri], array_keys($opened));
        $this->assertSame(63, $opened[$caller_uri][0]);

        $opened = $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($base_uri, 'php', 5, $base_returning('int', '1')),
        ));
        $this->assertSame([$base_uri], array_keys($opened));
        $this->assertSame(5, $opened[$base_uri][0]);

        // a change analyses only the changed document, a save every open one
        $changed = $this->publishedFor($write, static fn() => $document->didChange(
            new VersionedTextDocumentIdentifier($base_uri, 6),
            [new TextDocumentContentChangeEvent(text: $base_returning('string', '""'))],
        ));
        $this->assertSame([$base_uri], array_keys($changed));
        $this->assertSame(6, $changed[$base_uri][0]);

        $saved = $this->publishedFor($write, static fn() => $document->didSave(
            new TextDocumentIdentifier($base_uri),
            $base_returning('string', '""'),
        ));
        $this->assertSame(6, $saved[$base_uri][0] ?? null);
        $this->assertSame(63, $saved[$caller_uri][0] ?? null);
        $this->assertContains('InvalidReturnStatement', $saved[$caller_uri][1]);

        $changed = $this->publishedFor($write, static fn() => $document->didChange(
            new VersionedTextDocumentIdentifier($base_uri, 7),
            [new TextDocumentContentChangeEvent(text: $base_returning('int', '2'))],
        ));
        $this->assertSame([$base_uri], array_keys($changed));
        $this->assertSame(7, $changed[$base_uri][0]);

        $saved = $this->publishedFor($write, static fn() => $document->didSave(
            new TextDocumentIdentifier($base_uri),
            $base_returning('int', '2'),
        ));
        $this->assertSame(7, $saved[$base_uri][0] ?? null);
        $this->assertSame(63, $saved[$caller_uri][0] ?? null);
        $this->assertNotContains('InvalidReturnStatement', $saved[$caller_uri][1]);

        // it had no issue published
        $this->file_provider->deleteFile($child);
        $deleted = $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($child_uri, FileChangeType::DELETED),
        ]));
        $this->assertSame([], $deleted);

        // the deleted file still inherits from the changed one in the reference cache
        $changed = $this->publishedFor($write, static fn() => $document->didChange(
            new VersionedTextDocumentIdentifier($base_uri, 8),
            [new TextDocumentContentChangeEvent(text: $base_returning('int', '3'))],
        ));
        $this->assertSame([$base_uri], array_keys($changed));
        $this->assertSame(8, $changed[$base_uri][0]);

        $document->didClose(new TextDocumentIdentifier($base_uri));
        $document->didClose(new TextDocumentIdentifier($caller_uri));
    }

    public function testAFileDeletedAndCreatedAgainReportsItsIssuesAgain(): void
    {
        $this->codebase->config->throw_exception = false;
        $restored = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'LspRestored.php';
        $contents = '<?php final class LspRestored { public function value(): int { return ""; } }';
        $this->addFile($restored, $contents);

        [$server, $write, , $workspace] = $this->startServer();
        $uri = $server->pathToUri($restored);

        $changed = $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($uri, FileChangeType::CHANGED),
        ]));
        $this->assertContains('InvalidReturnStatement', $changed[$uri][1] ?? []);

        $this->file_provider->deleteFile($restored);
        $deleted = $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($uri, FileChangeType::DELETED),
        ]));
        $this->assertSame([$uri => [null, []]], $deleted);

        $this->file_provider->registerFile($restored, $contents);
        $created = $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($uri, FileChangeType::CREATED),
        ]));
        $this->assertContains('InvalidReturnStatement', $created[$uri][1] ?? []);
    }

    public function testADeletionLeavesThePendingAnalysisOfAnEditedDocument(): void
    {
        $this->codebase->config->throw_exception = false;
        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $edited = $src . 'LspEdited.php';
        $gone = $src . 'LspGone.php';
        $this->addFile($edited, '<?php final class LspEdited {}');
        $this->addFile($gone, '<?php final class LspGone {}');

        [$server, $write, $document, $workspace] = $this->startServer(50);
        $edited_uri = $server->pathToUri($edited);
        $gone_uri = $server->pathToUri($gone);
        $file_provider = $this->file_provider;

        $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($edited_uri, 'php', 1, '<?php final class LspEdited {}'),
        ));

        $published = $this->publishedFor(
            $write,
            static function () use ($document, $workspace, $file_provider, $edited_uri, $gone, $gone_uri): void {
                $document->didChange(
                    new VersionedTextDocumentIdentifier($edited_uri, 2),
                    [new TextDocumentContentChangeEvent(text: '<?php lspUndefinedFunction();')],
                );
                $file_provider->deleteFile($gone);
                $workspace->didChangeWatchedFiles([new FileEvent($gone_uri, FileChangeType::DELETED)]);
            },
            0.5,
        );
        $this->assertSame([$edited_uri], array_keys($published));
        $this->assertSame(2, $published[$edited_uri][0]);
        $this->assertContains('UndefinedFunction', $published[$edited_uri][1]);

        $document->didClose(new TextDocumentIdentifier($edited_uri));
    }

    public function testTheEventsAboutOneWatchedFileAreAnalysedOnce(): void
    {
        $this->codebase->config->throw_exception = false;
        $watched = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'LspWatched.php';
        $this->addFile($watched, '<?php lspUndefinedFunction();');

        [$server, $write, , $workspace] = $this->startServer();
        $uri = $server->pathToUri($watched);

        $published = $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($uri, FileChangeType::CHANGED),
            new FileEvent($uri, FileChangeType::DELETED),
            new FileEvent($uri, FileChangeType::CREATED),
        ]));
        $this->assertSame([$uri], array_keys($published));
        $this->assertContains('UndefinedFunction', $published[$uri][1]);
    }

    public function testASaveAfterAChangeOverTheLineLimitAnalysesTheChangedContents(): void
    {
        $this->codebase->config->throw_exception = false;
        $this->project_analyzer->onchange_line_limit = 1;
        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $limited = $src . 'LspLimited.php';
        $saved_file = $src . 'LspSaved.php';
        $this->addFile($limited, '<?php echo 1;');
        $this->addFile($saved_file, '<?php echo 2;');

        [$server, $write, $document] = $this->startServer();
        $limited_uri = $server->pathToUri($limited);
        $saved_uri = $server->pathToUri($saved_file);

        $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($limited_uri, 'php', 1, '<?php echo 1;'),
        ));
        $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($saved_uri, 'php', 1, '<?php echo 2;'),
        ));
        $changed = $this->publishedFor($write, static fn() => $document->didChange(
            new VersionedTextDocumentIdentifier($limited_uri, 2),
            [new TextDocumentContentChangeEvent(text: "<?php\nlspUndefinedFunction();\necho 1;")],
        ));
        $this->assertSame([], $changed);

        $saved = $this->publishedFor($write, static fn() => $document->didSave(
            new TextDocumentIdentifier($saved_uri),
            '<?php echo 2;',
        ));
        $this->assertSame(2, $saved[$limited_uri][0] ?? null);
        $this->assertContains('UndefinedFunction', $saved[$limited_uri][1] ?? []);

        $document->didClose(new TextDocumentIdentifier($limited_uri));
        $document->didClose(new TextDocumentIdentifier($saved_uri));
    }

    public function testADeletionClearsOnlyTheFilesWhoseLastDiagnosticsWereNotEmpty(): void
    {
        $this->codebase->config->throw_exception = false;
        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $broken = $src . 'LspBroken.php';
        $closed = $src . 'LspClosed.php';
        $this->addFile($broken, '<?php lspBroken(');
        $this->addFile($closed, '<?php lspUndefinedFunction();');

        [$server, $write, $document, $workspace] = $this->startServer();
        $broken_uri = $server->pathToUri($broken);
        $closed_uri = $server->pathToUri($closed);

        // the issue cache never stores a ParseError
        $changed = $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($broken_uri, FileChangeType::CHANGED),
        ]));
        $this->assertContains('ParseError', $changed[$broken_uri][1] ?? []);

        $opened = $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($closed_uri, 'php', 1, '<?php lspUndefinedFunction();'),
        ));
        $this->assertContains('UndefinedFunction', $opened[$closed_uri][1] ?? []);
        $this->assertSame(
            [$closed_uri => [null, []]],
            $this->publishedFor($write, static fn() => $document->didClose(new TextDocumentIdentifier($closed_uri))),
        );

        $this->file_provider->deleteFile($broken);
        $this->file_provider->deleteFile($closed);
        $deleted = $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($broken_uri, FileChangeType::DELETED),
            new FileEvent($closed_uri, FileChangeType::DELETED),
        ]));
        $this->assertSame([$broken_uri => [null, []]], $deleted);
    }

    public function testAClosedFileOutsideTheProjectDeletedAndCreatedAgainIsNotUsedAsItWasBefore(): void
    {
        $this->codebase->config->throw_exception = false;
        $extra = (string) getcwd() . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'lsp-extra'
            . DIRECTORY_SEPARATOR . 'LspExtra.php';
        $caller = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'LspExtraCaller.php';
        $caller_contents = '<?php function lspExtraCaller(LspExtra $extra): int { return $extra->value(); }';
        $this->addFile($extra, '<?php final class LspExtra { public function value(): int { return 1; } }');
        $this->addFile($caller, $caller_contents);

        [$server, $write, $document, $workspace] = $this->startServer();
        $extra_uri = $server->pathToUri($extra);
        $caller_uri = $server->pathToUri($caller);

        $opened = $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($caller_uri, 'php', 1, $caller_contents),
        ));
        $this->assertSame([], $opened[$caller_uri][1] ?? null);

        // a file outside the project is not analysed
        $this->file_provider->registerFile($extra, '<?php final class LspExtra {}');
        $recreated = $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($extra_uri, FileChangeType::DELETED),
            new FileEvent($extra_uri, FileChangeType::CREATED),
        ]));
        $this->assertSame([], $recreated);

        $changed = $this->publishedFor($write, static fn() => $document->didChange(
            new VersionedTextDocumentIdentifier($caller_uri, 2),
            [new TextDocumentContentChangeEvent(text: $caller_contents . "\n")],
        ));
        $this->assertNotSame([], $changed[$caller_uri][1] ?? []);

        $document->didClose(new TextDocumentIdentifier($caller_uri));
    }

    public function testADelayedChangeAnalysisSkipsADocumentChangedAgainSince(): void
    {
        $this->codebase->config->throw_exception = false;
        $this->project_analyzer->onchange_line_limit = 1;
        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $first = $src . 'LspDelayedFirst.php';
        $second = $src . 'LspDelayedSecond.php';
        $this->addFile($first, '<?php echo 1;');
        $this->addFile($second, '<?php echo 2;');

        [$server, $write, $document] = $this->startServer(50);
        $first_uri = $server->pathToUri($first);
        $second_uri = $server->pathToUri($second);
        $over_the_limit = "<?php\necho 1;\necho 2;";

        $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($first_uri, 'php', 1, '<?php echo 1;'),
        ));
        $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($second_uri, 'php', 1, '<?php echo 2;'),
        ));

        // the change over the limit leaves the pending analysis of the other document
        $published = $this->publishedFor(
            $write,
            static function () use ($document, $first_uri, $second_uri, $over_the_limit): void {
                $document->didChange(
                    new VersionedTextDocumentIdentifier($first_uri, 2),
                    [new TextDocumentContentChangeEvent(text: '<?php lspUndefinedFunction();')],
                );
                $document->didChange(
                    new VersionedTextDocumentIdentifier($second_uri, 2),
                    [new TextDocumentContentChangeEvent(text: $over_the_limit)],
                );
            },
            0.3,
        );
        $this->assertSame([$first_uri], array_keys($published));
        $this->assertSame(2, $published[$first_uri][0]);
        $this->assertContains('UndefinedFunction', $published[$first_uri][1]);

        // the contents of version 4 are not published as version 3
        $published = $this->publishedFor(
            $write,
            static function () use ($document, $first_uri, $over_the_limit): void {
                $document->didChange(
                    new VersionedTextDocumentIdentifier($first_uri, 3),
                    [new TextDocumentContentChangeEvent(text: '<?php echo 3;')],
                );
                $document->didChange(
                    new VersionedTextDocumentIdentifier($first_uri, 4),
                    [new TextDocumentContentChangeEvent(text: $over_the_limit)],
                );
            },
            0.3,
        );
        $this->assertSame([], $published);

        $document->didClose(new TextDocumentIdentifier($first_uri));
        $document->didClose(new TextDocumentIdentifier($second_uri));
    }

    public function testAnOpenDocumentClearedForItsDeletionIsNotClearedAgainWhenClosed(): void
    {
        $this->codebase->config->throw_exception = false;
        $deleted_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'LspOpenDeleted.php';
        $this->addFile($deleted_file, '<?php lspUndefinedFunction();');

        [$server, $write, $document, $workspace] = $this->startServer();
        $uri = $server->pathToUri($deleted_file);

        $opened = $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($uri, 'php', 1, '<?php lspUndefinedFunction();'),
        ));
        $this->assertContains('UndefinedFunction', $opened[$uri][1] ?? []);

        $this->file_provider->deleteFile($deleted_file);
        $deleted = $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($uri, FileChangeType::DELETED),
        ]));
        $this->assertSame([$uri => [1, []]], $deleted);

        $this->assertSame([], $this->publishedFor($write, static fn() => $document->didClose(
            new TextDocumentIdentifier($uri),
        )));
    }

    public function testDiagnosticsTheClientDidNotGetAreNotClearedOnceItGetsThem(): void
    {
        $this->codebase->config->throw_exception = false;
        $unsent = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'LspUnsent.php';
        $this->addFile($unsent, '<?php lspUndefinedFunction();');

        [$server, $write, , $workspace] = $this->startServer();
        $uri = $server->pathToUri($unsent);

        $server->client->clientConfiguration->provideDiagnostics = false;
        $this->assertSame([], $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($uri, FileChangeType::CHANGED),
        ])));

        $server->client->clientConfiguration->provideDiagnostics = true;
        $this->file_provider->deleteFile($unsent);
        $this->assertSame([], $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($uri, FileChangeType::DELETED),
        ])));
    }

    public function testAnOpenFileOutsideTheProjectReplacedOnDiskIsUsedAsItWasUntilClosed(): void
    {
        $this->codebase->config->throw_exception = false;
        $extra = (string) getcwd() . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'lsp-open-extra'
            . DIRECTORY_SEPARATOR . 'LspOpenExtra.php';
        $extra_contents = '<?php final class LspOpenExtra { public function value(): int { return 1; } }';
        $caller = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'LspOpenExtraCaller.php';
        $caller_contents = '<?php function lspOpenExtraCaller(LspOpenExtra $extra): int { return $extra->value(); }';
        $this->addFile($extra, $extra_contents);
        $this->addFile($caller, $caller_contents);

        [$server, $write, $document, $workspace] = $this->startServer();
        $extra_uri = $server->pathToUri($extra);
        $caller_uri = $server->pathToUri($caller);

        $opened = $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($caller_uri, 'php', 1, $caller_contents),
        ));
        $this->assertSame([], $opened[$caller_uri][1] ?? null);
        $this->publishedFor($write, static fn() => $document->didOpen(
            new TextDocumentItem($extra_uri, 'php', 1, $extra_contents),
        ));

        $this->file_provider->registerFile($extra, '<?php final class LspOpenExtra {}');
        $this->assertSame([], $this->publishedFor($write, static fn() => $workspace->didChangeWatchedFiles([
            new FileEvent($extra_uri, FileChangeType::DELETED),
            new FileEvent($extra_uri, FileChangeType::CREATED),
        ])));

        $changed = $this->publishedFor($write, static fn() => $document->didChange(
            new VersionedTextDocumentIdentifier($caller_uri, 2),
            [new TextDocumentContentChangeEvent(text: $caller_contents . "\n")],
        ));
        $this->assertSame([], $changed[$caller_uri][1] ?? null);

        $document->didClose(new TextDocumentIdentifier($extra_uri));
        $changed = $this->publishedFor($write, static fn() => $document->didChange(
            new VersionedTextDocumentIdentifier($caller_uri, 3),
            [new TextDocumentContentChangeEvent(text: $caller_contents . "\n\n")],
        ));
        $this->assertNotSame([], $changed[$caller_uri][1] ?? []);

        $document->didClose(new TextDocumentIdentifier($caller_uri));
    }

    /**
     * @return array{LanguageServer, MockProtocolStream, ServerTextDocument, ServerWorkspace}
     */
    private function startServer(?int $on_change_debounce_ms = null): array
    {
        $configuration = new ClientConfiguration();
        $configuration->provideDiagnostics = true;
        $configuration->onChangeDebounceMs = $on_change_debounce_ms;
        $write = new MockProtocolStream();
        $server = new LanguageServer(
            new MockProtocolStream(),
            $write,
            $this->project_analyzer,
            $this->codebase,
            $configuration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );
        $server->initialize(new ClientCapabilities());
        $this->assertNotNull($server->textDocument);
        $this->assertNotNull($server->workspace);

        return [$server, $write, $server->textDocument, $server->workspace];
    }

    /**
     * @param callable(): void $notify
     * @return array<string, array{?int, list<string>}> the version and the issue types published for each uri
     */
    private function publishedFor(MockProtocolStream $write, callable $notify, float $wait = 0.01): array
    {
        /** @var list<array{string, ?int, list<string>}> $published */
        $published = [];
        $listener = static function (Message $message) use (&$published): void {
            if ($message->body instanceof Notification && $message->body->method === 'textDocument/publishDiagnostics') {
                /** @var array{params: array{uri: string, version?: ?int, diagnostics: list<array{data: array{type: string}}>}} $body */
                $body = json_decode((string) $message->body, true, 512, JSON_THROW_ON_ERROR);
                $published[] = [
                    $body['params']['uri'],
                    $body['params']['version'] ?? null,
                    array_map(static fn(array $diagnostic): string => $diagnostic['data']['type'], $body['params']['diagnostics']),
                ];
            }
        };
        $write->on('message', $listener);

        try {
            $notify();
            delay($wait);
        } finally {
            $this->assertTrue($write->removeListener('message', $listener));
        }

        $by_uri = [];
        foreach ($published as [$uri, $version, $types]) {
            $this->assertArrayNotHasKey($uri, $by_uri, 'published twice');
            $by_uri[$uri] = [$version, $types];
        }

        return $by_uri;
    }

    public function testOnChangeDebounceMs(): void
    {
        if (defined('PHP_WINDOWS_VERSION_MAJOR')) {
            $this->markTestSkipped('Flaky on Windows');
        }
        // Create a new promisor
        $deferred = new DeferredFuture;

        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onChangeDebounceMs = 100;
        $clientConfiguration->provideDiagnostics = true;

        $read = new MockProtocolStream();
        $write = new MockProtocolStream();

        $array = $this->generateInitializeRequest();
        $read->write(new Message(MessageBody::parseArray($array)));
        $array = $this->generateDidChangeRequest();
        $read->write(new Message(MessageBody::parseArray($array)));

        $server = new LanguageServer(
            $read,
            $write,
            $this->project_analyzer,
            $this->codebase,
            $clientConfiguration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );

        $write->on('message', function (Message $message) use ($server, $deferred): void {
          /** @psalm-suppress NullPropertyFetch,PossiblyNullPropertyFetch,UndefinedPropertyFetch */
            if ($message->body->method === 'telemetry/event' && ($message->body->params->message ?? null) === 'initialized') {
                $this->assertEquals(100, $server->client->clientConfiguration->onChangeDebounceMs);
                $this->assertTrue($server->client->clientConfiguration->provideDiagnostics);
                return;
            }

          /** @psalm-suppress NullPropertyFetch */
            if ($message->body->method === '$/progress'
            && ($message->body->params->value->kind ?? null) === 'end'
            && ($message->body->params->value->message ?? null) === 'initialized'
            ) {
                $this->assertEquals(100, $server->client->clientConfiguration->onChangeDebounceMs);
                $this->assertTrue($server->client->clientConfiguration->provideDiagnostics);
                return;
            }

          /** @psalm-suppress PossiblyNullPropertyFetch,MixedPropertyFetch,UndefinedPropertyFetch */
            if ($message->body->method === 'textDocument/publishDiagnostics') {
                $this->assertEquals('file://' . (string)getcwd() . '/tests/somefile.php', $message->body->params->uri);
                $this->assertIsArray($message->body->params->diagnostics);
                $this->assertCount(0, $message->body->params->diagnostics);
                $this->assertEquals(1, $message->body->params->version);
                $deferred->complete(null);
                return;
            }
        });
        delay(0.5); // Wait for debounce

        $deferred->getFuture()->await(new TimeoutCancellation(5));
    }

    public function testACancelledRequestIsNotReportedAsAnError(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->logLevel = MessageType::ERROR;

        $read = new MockProtocolStream();
        $write = new MockProtocolStream();

        $read->write(new Message(MessageBody::parseArray($this->generateInitializeRequest())));
        $read->write(new Message(MessageBody::parseArray(['method' => '$/cancelRequest', 'params' => ['id' => 3]])));

        new LanguageServer(
            $read,
            $write,
            $this->project_analyzer,
            $this->codebase,
            $clientConfiguration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );

        $errors = [];
        $initialized = new DeferredFuture;
        $write->on('message', static function (Message $message) use (&$errors, $initialized): void {
            if (!$message->body instanceof Notification) {
                return;
            }
            /** @var object{message?: string, value?: object{kind?: string, message?: string}} $params */
            $params = $message->body->params;
            if ($message->body->method === '$/progress'
                && ($params->value->kind ?? null) === 'end'
                && ($params->value->message ?? null) === 'initialized'
            ) {
                $initialized->complete(null);
            } elseif ($message->body->method === 'window/logMessage') {
                $errors[] = $params->message ?? '';
            }
        });

        $initialized->getFuture()->await(new TimeoutCancellation(30));
        delay(0.1);

        $this->assertSame([], $errors);
    }

    /**
     * @psalm-suppress UnusedMethod
     */
    public function jestRun(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '',
        );

        $issues = $this->changeFile(
            'somefile.php',
            '<?php
            class SomeController
            {
                public function __construct()
                {
                }
            }',
        );

        $this->assertEmpty($issues);

        $issues = $this->changeFile(
            'somefile.php',
            '<?php
            class SomeController
            {
                public function __construct()
                {
                    strpos("", "");
                }
            }',
        );

        $this->assertArrayHasKey('somefile.php', $issues);
        $this->assertSame('Argument 1 of strpos expects a non-literal value, "" provided', $issues['somefile.php'][0]->message);

        $issues = $this->changeFile(
            'somefile.php',
            '<?php
            class SomeController
            {
                public function __construct()
                {
                    strpos("", "");

                    strpos("", "");
                }

                public function foobar(): void {}
            }',
        );

        $this->assertArrayHasKey('somefile.php', $issues);
        $this->assertSame('Argument 1 of strpos expects a non-literal value, "" provided', $issues['somefile.php'][0]->message);
        $this->assertSame('Argument 1 of strpos expects a non-literal value, "" provided', $issues['somefile.php'][1]->message);

        $issues = $this->changeFile(
            'somefile.php',
            '<?php
            class SomeController
            {
                public function __construct()
                {
                    $str = __DIR__;

                    strpos("", "");

                    strpos("", "");

                }

                public function foobar(): void {}
            }',
        );

        $this->assertArrayHasKey('somefile.php', $issues);

        $issues = $this->changeFile(
            'somefile.php',
            '<?php
            class SomeController
            {
                public function __construct()
                {
                    $str = __DIR__;

                    strpos($str, "");

                    strpos("", "");

                }

                public function foobar(): void {}
            }',
        );

        $this->assertArrayHasKey('somefile.php', $issues);

        $issues = $this->changeFile(
            'somefile.php',
            '<?php
            class SomeController
            {
                public function __construct()
                {
                    $str = __DIR__;
                    echo strpos($str, "");
                    strpos("", "");
                }

                public function foobar(): void {}
            }',
        );

        $this->assertArrayHasKey('somefile.php', $issues);

        $issues = $this->changeFile(
            'somefile.php',
            '<?php
            class SomeController
            {
                public function __construct()
                {





                    echo __DIR__;
                }

                public function foobar(): void {}
            }',
        );

        $this->assertEmpty($issues);
    }

     /**
     * @return array<string, list<IssueData>>
     * @psalm-suppress UnusedMethod used only by the parked jestRun method (itself @psalm-suppress UnusedMethod)
     */
    private function changeFile(string $file_path, string $contents): array
    {
        $this->codebase->addTemporaryFileChanges(
            $file_path,
            $contents,
            $this->increment,
        );

        $this->codebase->reloadFiles(
            $this->project_analyzer,
            [$file_path],
        );
        $this->codebase->analyzer->addFilesToAnalyze(
            [$file_path => $file_path],
        );
        $this->codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->increment++;

        return IssueBuffer::clear();
    }

    private function generateInitializeRequest(): array
    {
        return [
          'method' => 'initialize',
          'params' => [
              'processId' => rand(),
              'locale' => 'en-us',
              'capabilities' => [
                'workspace' => [
                  'applyEdit' => true,
                  'workspaceEdit' => [
                    'documentChanges' => true,
                    'resourceOperations' => [
                      0 => 'create',
                      1 => 'rename',
                      2 => 'delete',
                    ],
                    'failureHandling' => 'textOnlyTransactional',
                    'normalizesLineEndings' => true,
                    'changeAnnotationSupport' => [
                      'groupsOnLabel' => true,
                    ],
                  ],
                  'didChangeConfiguration' => [
                    'dynamicRegistration' => true,
                  ],
                  'didChangeWatchedFiles' => [
                    'dynamicRegistration' => true,
                  ],
                  'symbol' => [
                    'dynamicRegistration' => true,
                    'symbolKind' => [
                      'valueSet' => [
                        0 => 1,
                        1 => 2,
                        2 => 3,
                        3 => 4,
                        4 => 5,
                        5 => 6,
                        6 => 7,
                        7 => 8,
                        8 => 9,
                        9 => 10,
                        10 => 11,
                        11 => 12,
                        12 => 13,
                        13 => 14,
                        14 => 15,
                        15 => 16,
                        16 => 17,
                        17 => 18,
                        18 => 19,
                        19 => 20,
                        20 => 21,
                        21 => 22,
                        22 => 23,
                        23 => 24,
                        24 => 25,
                        25 => 26,
                      ],
                    ],
                    'tagSupport' => [
                      'valueSet' => [
                        0 => 1,
                      ],
                    ],
                  ],
                  'codeLens' => [
                    'refreshSupport' => true,
                  ],
                  'executeCommand' => [
                    'dynamicRegistration' => true,
                  ],
                  'configuration' => true,
                  'workspaceFolders' => true,
                  'semanticTokens' => [
                    'refreshSupport' => true,
                  ],
                  'fileOperations' => [
                    'dynamicRegistration' => true,
                    'didCreate' => true,
                    'didRename' => true,
                    'didDelete' => true,
                    'willCreate' => true,
                    'willRename' => true,
                    'willDelete' => true,
                  ],
                ],
                'textDocument' => [
                  'publishDiagnostics' => [
                    'relatedInformation' => true,
                    'versionSupport' => false,
                    'tagSupport' => [
                      'valueSet' => [
                        0 => 1,
                        1 => 2,
                      ],
                    ],
                    'codeDescriptionSupport' => true,
                    'dataSupport' => true,
                  ],
                  'synchronization' => [
                    'dynamicRegistration' => true,
                    'willSave' => true,
                    'willSaveWaitUntil' => true,
                    'didSave' => true,
                  ],
                  'completion' => [
                    'dynamicRegistration' => true,
                    'contextSupport' => true,
                    'completionItem' => [
                      'snippetSupport' => true,
                      'commitCharactersSupport' => true,
                      'documentationFormat' => [
                        0 => 'markdown',
                        1 => 'plaintext',
                      ],
                      'deprecatedSupport' => true,
                      'preselectSupport' => true,
                      'tagSupport' => [
                        'valueSet' => [
                          0 => 1,
                        ],
                      ],
                      'insertReplaceSupport' => true,
                      'resolveSupport' => [
                        'properties' => [
                          0 => 'documentation',
                          1 => 'detail',
                          2 => 'additionalTextEdits',
                        ],
                      ],
                      'insertTextModeSupport' => [
                        'valueSet' => [
                          0 => 1,
                          1 => 2,
                        ],
                      ],
                    ],
                    'completionItemKind' => [
                      'valueSet' => [
                        0 => 1,
                        1 => 2,
                        2 => 3,
                        3 => 4,
                        4 => 5,
                        5 => 6,
                        6 => 7,
                        7 => 8,
                        8 => 9,
                        9 => 10,
                        10 => 11,
                        11 => 12,
                        12 => 13,
                        13 => 14,
                        14 => 15,
                        15 => 16,
                        16 => 17,
                        17 => 18,
                        18 => 19,
                        19 => 20,
                        20 => 21,
                        21 => 22,
                        22 => 23,
                        23 => 24,
                        24 => 25,
                      ],
                    ],
                  ],
                  'hover' => [
                    'dynamicRegistration' => true,
                    'contentFormat' => [
                      0 => 'markdown',
                      1 => 'plaintext',
                    ],
                  ],
                  'signatureHelp' => [
                    'dynamicRegistration' => true,
                    'signatureInformation' => [
                      'documentationFormat' => [
                        0 => 'markdown',
                        1 => 'plaintext',
                      ],
                      'parameterInformation' => [
                        'labelOffsetSupport' => true,
                      ],
                      'activeParameterSupport' => true,
                    ],
                    'contextSupport' => true,
                  ],
                  'definition' => [
                    'dynamicRegistration' => true,
                    'linkSupport' => true,
                  ],
                  'references' => [
                    'dynamicRegistration' => true,
                  ],
                  'documentHighlight' => [
                    'dynamicRegistration' => true,
                  ],
                  'documentSymbol' => [
                    'dynamicRegistration' => true,
                    'symbolKind' => [
                      'valueSet' => [
                        0 => 1,
                        1 => 2,
                        2 => 3,
                        3 => 4,
                        4 => 5,
                        5 => 6,
                        6 => 7,
                        7 => 8,
                        8 => 9,
                        9 => 10,
                        10 => 11,
                        11 => 12,
                        12 => 13,
                        13 => 14,
                        14 => 15,
                        15 => 16,
                        16 => 17,
                        17 => 18,
                        18 => 19,
                        19 => 20,
                        20 => 21,
                        21 => 22,
                        22 => 23,
                        23 => 24,
                        24 => 25,
                        25 => 26,
                      ],
                    ],
                    'hierarchicalDocumentSymbolSupport' => true,
                    'tagSupport' => [
                      'valueSet' => [
                        0 => 1,
                      ],
                    ],
                    'labelSupport' => true,
                  ],
                  'codeAction' => [
                    'dynamicRegistration' => true,
                    'isPreferredSupport' => true,
                    'disabledSupport' => true,
                    'dataSupport' => true,
                    'resolveSupport' => [
                      'properties' => [
                        0 => 'edit',
                      ],
                    ],
                    'codeActionLiteralSupport' => [
                      'codeActionKind' => [
                        'valueSet' => [
                          0 => '',
                          1 => 'quickfix',
                          2 => 'refactor',
                          3 => 'refactor.extract',
                          4 => 'refactor.inline',
                          5 => 'refactor.rewrite',
                          6 => 'source',
                          7 => 'source.organizeImports',
                        ],
                      ],
                    ],
                    'honorsChangeAnnotations' => false,
                  ],
                  'codeLens' => [
                    'dynamicRegistration' => true,
                  ],
                  'formatting' => [
                    'dynamicRegistration' => true,
                  ],
                  'rangeFormatting' => [
                    'dynamicRegistration' => true,
                  ],
                  'onTypeFormatting' => [
                    'dynamicRegistration' => true,
                  ],
                  'rename' => [
                    'dynamicRegistration' => true,
                    'prepareSupport' => true,
                    'prepareSupportDefaultBehavior' => 1,
                    'honorsChangeAnnotations' => true,
                  ],
                  'documentLink' => [
                    'dynamicRegistration' => true,
                    'tooltipSupport' => true,
                  ],
                  'typeDefinition' => [
                    'dynamicRegistration' => true,
                    'linkSupport' => true,
                  ],
                  'implementation' => [
                    'dynamicRegistration' => true,
                    'linkSupport' => true,
                  ],
                  'colorProvider' => [
                    'dynamicRegistration' => true,
                  ],
                  'foldingRange' => [
                    'dynamicRegistration' => true,
                    'rangeLimit' => 5000,
                    'lineFoldingOnly' => true,
                  ],
                  'declaration' => [
                    'dynamicRegistration' => true,
                    'linkSupport' => true,
                  ],
                  'selectionRange' => [
                    'dynamicRegistration' => true,
                  ],
                  'callHierarchy' => [
                    'dynamicRegistration' => true,
                  ],
                  'semanticTokens' => [
                    'dynamicRegistration' => true,
                    'tokenTypes' => [
                      0 => 'namespace',
                      1 => 'type',
                      2 => 'class',
                      3 => 'enum',
                      4 => 'interface',
                      5 => 'struct',
                      6 => 'typeParameter',
                      7 => 'parameter',
                      8 => 'variable',
                      9 => 'property',
                      10 => 'enumMember',
                      11 => 'event',
                      12 => 'function',
                      13 => 'method',
                      14 => 'macro',
                      15 => 'keyword',
                      16 => 'modifier',
                      17 => 'comment',
                      18 => 'string',
                      19 => 'number',
                      20 => 'regexp',
                      21 => 'operator',
                    ],
                    'tokenModifiers' => [
                      0 => 'declaration',
                      1 => 'definition',
                      2 => 'readonly',
                      3 => 'static',
                      4 => 'deprecated',
                      5 => 'abstract',
                      6 => 'async',
                      7 => 'modification',
                      8 => 'documentation',
                      9 => 'defaultLibrary',
                    ],
                    'formats' => [
                      0 => 'relative',
                    ],
                    'requests' => [
                      'range' => true,
                      'full' => [
                        'delta' => true,
                      ],
                    ],
                    'multilineTokenSupport' => false,
                    'overlappingTokenSupport' => false,
                  ],
                  'linkedEditingRange' => [
                    'dynamicRegistration' => true,
                  ],
                ],
                'window' => [
                  'showMessage' => [
                    'messageActionItem' => [
                      'additionalPropertiesSupport' => true,
                    ],
                  ],
                  'showDocument' => [
                    'support' => true,
                  ],
                  'workDoneProgress' => true,
                ],
                'general' => [
                  'regularExpressions' => [
                    'engine' => 'ECMAScript',
                    'version' => 'ES2020',
                  ],
                  'markdown' => [
                    'parser' => 'marked',
                    'version' => '1.1.0',
                  ],
                ],
              ],
              'trace' => 'off',
            ],
        ];
    }

    private function generateDidChangeRequest(): array
    {
        return [
          'method' => 'textDocument/didChange',
          'params' => [
            'textDocument' => [
              'uri' => 'file://' . (string)getcwd() . '/tests/somefile.php',
              'version' => 1,
            ],
            "contentChanges" => [[
              "range" => null,
              "text" => <<<PHP
              <?php
              class SomeClass
              {
                  public function __construct()
                  {
                  }
              }
              PHP,
              "rangeLength" => null,
            ]],
          ],
        ];
    }
}
