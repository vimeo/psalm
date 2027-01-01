<?php

declare(strict_types=1);

namespace Psalm\Tests\LanguageServer;

use AdvancedJsonRpc\Notification;
use AdvancedJsonRpc\SuccessResponse;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use LanguageServerProtocol\ClientCapabilities;
use LanguageServerProtocol\DiagnosticSeverity;
use LanguageServerProtocol\DocumentSymbolClientCapabilities;
use LanguageServerProtocol\DocumentSymbolClientCapabilitiesSymbolKind;
use LanguageServerProtocol\FileChangeType;
use LanguageServerProtocol\MessageType;
use LanguageServerProtocol\Position;
use LanguageServerProtocol\Range;
use LanguageServerProtocol\SymbolInformation;
use LanguageServerProtocol\TextDocumentClientCapabilities;
use LanguageServerProtocol\TextDocumentIdentifier;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Fork\Snapshot;
use Psalm\Internal\LanguageServer\ClientConfiguration;
use Psalm\Internal\LanguageServer\DocumentSymbol;
use Psalm\Internal\LanguageServer\LanguageServer;
use Psalm\Internal\LanguageServer\Message;
use Psalm\Internal\LanguageServer\PathMapper;
use Psalm\Internal\LanguageServer\Progress;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Tests\AsyncTestCase;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\LanguageServer\Message as MessageBody;
use Psalm\Tests\TestConfig;
use Revolt\EventLoop;
use Revolt\EventLoop\CallbackType;

use function Amp\delay;
use function array_column;
use function array_map;
use function array_slice;
use function basename;
use function count;
use function defined;
use function dirname;
use function file_put_contents;
use function getcwd;
use function hrtime;
use function is_int;
use function json_decode;
use function json_encode;
use function ltrim;
use function mkdir;
use function rand;
use function range;
use function realpath;
use function rmdir;
use function str_contains;
use function str_repeat;
use function str_replace;
use function symlink;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

final class DiagnosticTest extends AsyncTestCase
{
    private const BASELINED_A = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <files>
          <file src="src/a.php">
            <UndefinedFunction>
              <code><![CDATA[undefined_function()]]></code>
            </UndefinedFunction>
          </file>
        </files>
        XML;

    private Codebase $codebase;
    private FileReferenceCacheProvider $file_reference_cache;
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
            new ParserCacheProvider($config, CacheMode::Memory),
            new FileStorageCacheProvider($config, '', CacheMode::Memory),
            new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            $this->file_reference_cache = new FileReferenceCacheProvider($config, '', CacheMode::Memory),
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
            /** @psalm-suppress MixedPropertyFetch,PossiblyNullPropertyFetch,UndefinedPropertyFetch */
            if ($message->body->method === 'telemetry/event' && ($message->body->params->message ?? null) === 'initialized') {
                $this->assertFalse($server->clientCapabilities->textDocument->completion->completionItem->snippetSupport);
                $deferred->complete(null);
                return;
            }

            /** @psalm-suppress MixedPropertyFetch,PossiblyNullPropertyFetch */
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

    /**
     * @psalm-pure
     */
    public static function providerClientRoots(): iterable
    {
        yield 'encoded space' => ['file:///home/me/my%20project', 'file:///home/me/my%20project/a.php'];
        yield 'plus sign' => ['file:///home/me/c++', 'file:///home/me/c%2B%2B/a.php'];
        yield 'Windows' => ['file:///c%3A/my%20project', 'file:///c:/my%20project/a.php'];
        yield 'Windows with a trailing slash' => ['file:///C:/project/', 'file:///C:/project/a.php'];
    }

    #[DataProvider('providerClientRoots')]
    public function testTheRootOfTheClientIsMappedToTheServer(string $root_uri, string $file_uri): void
    {
        $server = new LanguageServer(
            new MockProtocolStream(),
            new MockProtocolStream(),
            $this->project_analyzer,
            $this->codebase,
            new ClientConfiguration(),
            new Progress,
            new PathMapper('/not/on/this/machine'),
        );
        $server->initialize(new ClientCapabilities(), rootUri: $root_uri);

        $this->assertSame('/not/on/this/machine/a.php', $server->uriToPath($file_uri));
        $this->assertSame($file_uri, $server->pathToUri('/not/on/this/machine/a.php'));
    }

    public function testThePathOfAFileUri(): void
    {
        $server = new LanguageServer(
            new MockProtocolStream(),
            new MockProtocolStream(),
            $this->project_analyzer,
            $this->codebase,
            new ClientConfiguration(),
            new Progress,
            new PathMapper('/', '/'),
        );

        $this->assertSame('/not/on/this/machine/c++/a.php', $server->uriToPath('file:///not/on/this/machine/c++/a.php'));
        // no drive letter
        $this->assertSame('/not/on/this/machine/a:b.php', $server->uriToPath('file:///not/on/this/machine/a%3Ab.php'));
        $this->assertSame('C:\\not\\here\\a.php', $server->uriToPath('file:///C%3A/not/here/a.php'));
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

        $deferred->getFuture()->await(new TimeoutCancellation(5));
        self::waitForUnexpectedEvents(0.5);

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
          /** @psalm-suppress MixedPropertyFetch,PossiblyNullPropertyFetch,UndefinedPropertyFetch */
            if ($message->body->method === 'telemetry/event' && ($message->body->params->message ?? null) === 'initialized') {
                $this->assertEquals(100, $server->client->clientConfiguration->onChangeDebounceMs);
                $this->assertTrue($server->client->clientConfiguration->provideDiagnostics);
                return;
            }

          /** @psalm-suppress MixedPropertyFetch */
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
        $deferred->getFuture()->await(new TimeoutCancellation(5));
        self::waitForUnexpectedEvents(0.5);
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
        self::waitForUnexpectedEvents(0.1);

        $this->assertSame([], $errors);
    }

    public function testTheChangesOfTwoFilesWithinTheDebounceAreBothAnalyzed(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didChange('a.php', 2),
            $this->didChange('b.php', 5),
        ], 2);

        $this->assertSame([['a.php', 2], ['b.php', 5]], $published);
    }

    public function testOpeningAFileKeepsThePendingChangeOfAnother(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didChange('a.php', 4),
            $this->didOpen('b.php', 1),
        ], 2);

        $this->assertSame([['b.php', 1], ['a.php', 4]], $published);
    }

    public function testABurstOfChangesIsAnalyzedOnceAtTheLatestVersion(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didChange('a.php', 1),
            $this->didChange('a.php', 2),
            $this->didChange('a.php', 3),
        ], 1);

        $this->assertSame([['a.php', 3]], $published);
    }

    public function testAnOpenDoesNotDelayThePendingChangeOfAnother(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onChangeDebounceMs = 100;
        $clientConfiguration->onOpenDebounceMs = 2000;

        $published = $this->publishedDiagnostics([
            $this->didChange('a.php', 2),
            $this->didOpen('b.php', 1),
        ], 2, $clientConfiguration, $times);

        $this->assertSame([['a.php', 2], ['b.php', 1]], $published);
        $this->assertGreaterThan(1.0, $times[1] - $times[0]);
    }

    public function testAChangeDoesNotDelayThePendingOpenOfAnother(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onChangeDebounceMs = 2000;
        $clientConfiguration->onOpenDebounceMs = 100;

        $published = $this->publishedDiagnostics([
            $this->didOpen('b.php', 1),
            $this->didChange('a.php', 2),
        ], 2, $clientConfiguration, $times);

        $this->assertSame([['b.php', 1], ['a.php', 2]], $published);
        $this->assertGreaterThan(1.0, $times[1] - $times[0]);
    }

    public function testAFileClosedBeforeItsDebouncedAnalysisGetsNoDiagnostics(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1),
            $this->didChange('a.php', 2),
            $this->didClose('a.php'),
        ], Snapshot::isSupported() ? 1 : 2);

        // the didClose notification clears the diagnostics, without a version, and comes during the analysis of the
        // opened file if that does not block
        $this->assertSame(
            Snapshot::isSupported() ? [['a.php', null]] : [['a.php', 1], ['a.php', null]],
            $published,
        );
    }

    public function testASaveAfterAChangeOverTheLineLimitPublishesNoVersion(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onChangeDebounceMs = 100;
        $clientConfiguration->onchangeLineLimit = 5;

        $published = $this->publishedDiagnostics([
            $this->didChange('a.php', 2),
            $this->didChange('a.php', 3, str_repeat("\n", 10)),
            $this->didSave('a.php', 3, str_repeat("\n", 10)),
        ], 1, $clientConfiguration);

        $this->assertSame([['a.php', null]], $published);
    }

    public function testTheLanguageServerDoesNotPersistTheReferenceCache(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1),
            $this->didChange('a.php', 2),
        ], 2);

        $this->assertSame([['a.php', 1], ['a.php', 2]], $published);
        $this->assertNull($this->file_reference_cache->getCachedFileReferences());
        $this->assertFalse($this->file_reference_cache->getFileMapCache());
    }

    public function testASavePublishesTheDiagnosticsUnderTheUriTheClientOpened(): void
    {
        $open = $this->didOpen('a.php', 1);
        $save = $this->didSave('a.php', 2, '');
        // another spelling of a.php
        $uri = str_replace('a.php', '%61.php', self::fileUri('a.php'));
        /** @psalm-suppress MixedArrayAssignment */
        $open['params']['textDocument']['uri'] = $uri;
        /** @psalm-suppress MixedArrayAssignment */
        $save['params']['textDocument']['uri'] = $uri;

        $published = $this->publishedDiagnostics([$open], 2, after_published: [$save], published_before: 1);

        $this->assertSame([['%61.php', 1], ['%61.php', null]], $published);
    }

    public function testAHoverOverADocblockThatIsNotUtf8IsAnswered(): void
    {
        $this->publishedDiagnostics(
            [
                $this->didChangeWatchedFile('a.php', FileChangeType::CHANGED),
                $this->didOpen('b.php', 1, "\n(new A)->foo();"),
                $this->request(1, 'textDocument/hover', 'b.php', ['line' => 2, 'character' => 10]),
            ],
            2,
            responses: $responses,
            disk: ['a.php' => "\nclass A\n{\n    /** Pr\xE9pare */\n    public function foo(): void {}\n}"],
        );

        $this->assertStringContainsString(
            'Pr\ufffdpare',
            json_encode($responses[1] ?? null, JSON_THROW_ON_ERROR),
        );
    }

    public function testASaveReanalyzesTheOpenSubclassesOfTheSavedClass(): void
    {
        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('a.php', 1, "\nclass A { public function m(): void {} }"),
                $this->didOpen('b.php', 1, "\nclass B extends A {}\n(new B)->m();"),
            ],
            4,
            null,
            $times,
            issue_types: $issue_types,
            // after the first analysis, which would otherwise read the saved class along with the opened files
            after_published: [$this->didSave('a.php', 2, "\nclass A {}")],
            published_before: 2,
        );

        $this->assertSame([['a.php', 1], ['b.php', 1], ['a.php', null], ['b.php', null]], $published);
        $this->assertSame(['UndefinedMethod'], $issue_types['b.php'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerInheritedMemberChanges(): iterable
    {
        $uses_constant = "\nclass B extends A { public function f(): int { return self::C; } }";
        yield 'removed constant' => ["\nclass A { const C = 1; }", "\nclass A {}", $uses_constant, ['UndefinedConstant', 'MixedReturnStatement']];
        yield 'added constant' => ["\nclass A {}", "\nclass A { const C = 1; }", $uses_constant, []];
        yield 'removed constant of a grandparent' => [
            "\nclass A { const C = 1; }",
            "\nclass A {}",
            "\nclass M extends A {}\nclass B extends M { public function f(): int { return self::C; } }",
            ['UndefinedConstant', 'MixedReturnStatement'],
        ];
        yield 'removed interface constant' => [
            "\ninterface A { const C = 1; }",
            "\ninterface A {}",
            "\nclass B implements A { public function f(): int { return self::C; } }",
            ['UndefinedConstant', 'MixedReturnStatement'],
        ];
        yield 'added constant fetched in a closure' => [
            "\nclass A {}",
            "\nclass A { const C = 1; }",
            "\nclass B extends A { public function f(): int { return (fn(): int => self::C)(); } }",
            [],
        ];
        $uses_property = "\nclass B extends A { public function f(): int { return \$this->p; } }";
        yield 'added property' => ["\nclass A {}", "\nclass A { public int \$p = 0; }", $uses_property, []];
        yield 'added property of a trait used by the parent' => [
            "\ntrait T {}",
            "\ntrait T { public int \$p = 0; }",
            "\nclass A { use T; }\nclass B extends A { public function f(): int { return \$this->p; } }",
            [],
        ];
        yield 'added property of a nested trait' => [
            "\ntrait T {}",
            "\ntrait T { public int \$p = 0; }",
            "\ntrait M { use T; }\nclass B { use M; public function f(): int { return \$this->p; } }",
            [],
        ];
        $trait = "\ntrait T { public function m(): void {} }";
        yield 'trait added to the class' => [
            $trait . "\nclass A {}",
            $trait . "\nclass A { use T; }",
            "\nclass B { public function f(): void { (new A())->m(); } }",
            [],
        ];
        yield 'trait added to the parent' => [
            $trait . "\nclass A {}",
            $trait . "\nclass A { use T; }",
            "\nclass B extends A { public function f(): void { \$this->m(); } }",
            [],
        ];
        yield 'trait method alias removed' => [
            $trait . "\nclass A { use T { m as n; } }",
            $trait . "\nclass A { use T; }",
            "\nclass B { public function f(): void { (new A())->n(); } }",
            ['UndefinedMethod'],
        ];
        yield 'protected constant made public' => [
            "\nclass A { protected const C = 1; }",
            "\nclass A { public const C = 1; }",
            "\nclass B extends A {}\nclass D { public function f(): int { return B::C; } }",
            [],
        ];
    }

    /**
     * @param list<string> $expected_issue_types
     */
    #[DataProvider('providerInheritedMemberChanges')]
    public function testASaveReanalyzesTheMethodsUsingAnInheritedMemberThatChanged(
        string $parent_before,
        string $parent_after,
        string $child,
        array $expected_issue_types,
    ): void {
        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('a.php', 1, $parent_before),
                $this->didOpen('b.php', 1, $child),
            ],
            4,
            null,
            $times,
            issue_types: $issue_types,
            // after the first analysis, which would otherwise read the saved parent along with the opened files
            after_published: [$this->didSave('a.php', 2, $parent_after)],
            published_before: 2,
        );

        $this->assertSame([['a.php', 1], ['b.php', 1], ['a.php', null], ['b.php', null]], $published);
        $this->assertSame($expected_issue_types, $issue_types['b.php'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerClosedFileChanges(): iterable
    {
        $with_method = "\nclass A { public function m(): void {} }";
        yield 'removed method' => [$with_method, "\nclass A {}", ['UndefinedMethod']];
        yield 'added method' => ["\nclass A {}", $with_method, []];
    }

    /**
     * @param list<string> $expected_issue_types
     */
    #[DataProvider('providerClosedFileChanges')]
    public function testAChangeOfAClosedFileReanalyzesTheOpenFiles(
        string $buffer,
        string $disk,
        array $expected_issue_types,
    ): void {
        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('a.php', 1, $buffer),
                $this->didOpen('b.php', 1, "\nclass B extends A { public function f(): void { \$this->m(); } }"),
            ],
            5,
            null,
            $times,
            issue_types: $issue_types,
            disk: ['a.php' => $disk],
            // a file closed during its analysis gets no diagnostics
            after_published: [$this->didClose('a.php'), $this->didChangeWatchedFile('a.php', FileChangeType::CHANGED)],
            published_before: 2,
        );

        $this->assertSame([['a.php', 1], ['b.php', 1], ['a.php', null], ['a.php', null], ['b.php', null]], $published);
        $this->assertSame($expected_issue_types, $issue_types['b.php'] ?? null);
    }

    public function testADeletedFileReanalyzesTheOpenFiles(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('b.php', 1, "\nfunction f(): void { new A(); }"),
        ], 2, null, $times, issue_types: $issue_types, disk: ['a.php' => "\nclass A {}"], after_published: [
            $this->didChangeWatchedFile('a.php', FileChangeType::DELETED),
        ], published_before: 1, disk_deletes: ['a.php']);

        $this->assertSame([['b.php', 1], ['b.php', null]], $published);
        $this->assertSame(['UndefinedClass'], $issue_types['b.php'] ?? null);
    }

    public function testADuplicateClassStaysReportedAfterASaveThatChangesNothing(): void
    {
        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nclass Foo {}"), $this->didOpen('b.php', 1, "\nclass Bar {}")],
            5,
            null,
            $times,
            issue_types: $issue_types,
            after_published: [$this->didChange('b.php', 2, "\nclass Foo {}")],
            published_before: 2,
            created_before: 3,
            after_created: [$this->didSave('b.php', 2, "\nclass Foo {}")],
        );

        $this->assertSame([['a.php', 1], ['b.php', 1], ['b.php', 2], ['b.php', null], ['a.php', null]], $published);
        $this->assertSame(['DuplicateClass'], $issue_types['b.php'] ?? null);
    }

    public function testADuplicateClassRemovedFromAFileIsNoLongerReportedAfterASave(): void
    {
        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nclass Foo {}"), $this->didOpen('b.php', 1, "\nclass Foo {}")],
            5,
            null,
            $times,
            issue_types: $issue_types,
            after_published: [$this->didChange('b.php', 2, "\nclass Bar {}")],
            published_before: 2,
            created_before: 3,
            after_created: [$this->didSave('b.php', 2, "\nclass Bar {}")],
        );

        $this->assertSame([['a.php', 1], ['b.php', 1], ['b.php', 2], ['b.php', null], ['a.php', null]], $published);
        $this->assertSame([], $issue_types['b.php'] ?? null);
    }

    public function testADuplicateClassIsNoLongerReportedOnceTheOtherFileNoLongerDeclaresIt(): void
    {
        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nclass Foo {}"), $this->didOpen('b.php', 1, "\nclass Foo {}")],
            5,
            null,
            $times,
            issue_types: $issue_types,
            after_published: [$this->didChange('a.php', 2, "\nclass Bar {}")],
            published_before: 2,
            created_before: 3,
            after_created: [$this->didSave('a.php', 2, "\nclass Bar {}")],
        );

        $this->assertSame([['a.php', 1], ['b.php', 1], ['a.php', 2], ['a.php', null], ['b.php', null]], $published);
        $this->assertSame([], $issue_types['b.php'] ?? null);
    }

    public function testADuplicateClassIsNoLongerReportedOnceTheOtherFileIsDeleted(): void
    {
        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nclass Foo {}"), $this->didOpen('b.php', 1, "\nclass Foo {}")],
            4,
            null,
            $times,
            issue_types: $issue_types,
            disk: ['a.php' => "\nclass Foo {}"],
            after_published: [
                $this->didClose('a.php'),
                $this->didChangeWatchedFile('a.php', FileChangeType::DELETED),
            ],
            published_before: 2,
            disk_deletes: ['a.php'],
        );

        $this->assertSame([['a.php', 1], ['b.php', 1], ['a.php', null], ['b.php', null]], $published);
        $this->assertSame([], $issue_types['b.php'] ?? null);
    }

    public function testTheIssuesOfAFailedAnalysisAreNotReportedLater(): void
    {
        $this->codebase->config->eventDispatcher->registerClass(CrashOnIssuesHook::class);
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onOpenDebounceMs = 100;
        $clientConfiguration->onChangeDebounceMs = 1000;

        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nnew Foo();"), $this->didChange('b.php', 2, "\nclass Foo {}")],
            2,
            $clientConfiguration,
            $times,
            issue_types: $issue_types,
            after_published: [$this->didChange('a.php', 1, "\nnew Foo();")],
            published_before: 1,
        );

        $this->assertSame([['b.php', 2], ['a.php', 1]], $published);
        $this->assertSame([], $issue_types['a.php'] ?? null);
    }

    public function testAnOpenFileCreatedAgainReanalyzesTheOpenFiles(): void
    {
        $user = "\nclass B { public function f(): void { new A(); } }";
        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nclass A {}"), $this->didOpen('b.php', 1, $user)],
            6,
            null,
            $times,
            issue_types: $issue_types,
            disk: ['a.php' => "\nclass A {}", 'b.php' => $user],
            after_published: [$this->didChangeWatchedFile('a.php', FileChangeType::DELETED)],
            published_before: 2,
            disk_deletes: ['a.php'],
            disk_creates: ['a.php' => "<?php\necho 0;\nclass A {}"],
            created_before: 4,
        );

        $this->assertSame(['a.php', 'b.php', 'a.php', 'b.php', 'a.php', 'b.php'], array_column($published, 0));
        $this->assertSame([], $issue_types['b.php'] ?? null);
    }

    /**
     * @return iterable<string, array{FileChangeType::*, list<string>, list<string>}>
     * @psalm-pure
     */
    public static function providerChangesWithComposerLock(): iterable
    {
        yield 'changed parent class' => [FileChangeType::CHANGED, ['a.php', 'c.php'], ['UndefinedMethod']];
        yield 'deleted parent class' => [FileChangeType::DELETED, ['c.php'], ['MissingDependency', 'UnanalyzedCode']];
    }

    /**
     * @param FileChangeType::* $type
     * @param list<string> $analyzed_again
     * @param list<string> $expected_issue_types
     */
    #[DataProvider('providerChangesWithComposerLock')]
    public function testTheFilesChangedWithComposerLockAreReloaded(
        int $type,
        array $analyzed_again,
        array $expected_issue_types,
    ): void {
        $lock_file = $this->createComposerLock();

        $child = "\nabstract class Controller extends Base {}";
        $user = "\nfunction f(Controller \$controller): void { \$controller->show(); }";
        $this->file_provider->registerFile(self::filePath('c.php'), "<?php\necho 0;$user");

        try {
            $published = $this->publishedDiagnostics(
                [
                    $this->didOpen('a.php', 1, "\nabstract class Base { public function show(): void {} }"),
                    $this->didOpen('b.php', 1, $child),
                    $this->didOpen('c.php', 1, $user),
                ],
                3 + count($analyzed_again) + 2,
                null,
                $times,
                issue_types: $issue_types,
                disk: ['a.php' => "\nabstract class Base {}", 'b.php' => $child],
                after_published: [
                    $this->didClose('a.php'),
                    $this->didClose('b.php'),
                    [
                        'method' => 'workspace/didChangeWatchedFiles',
                        'params' => ['changes' => [
                            ['uri' => self::pathUri($lock_file), 'type' => FileChangeType::CHANGED],
                            ['uri' => self::fileUri('a.php'), 'type' => $type],
                        ]],
                    ],
                ],
                published_before: 3,
                disk_deletes: $type === FileChangeType::DELETED ? ['a.php'] : [],
            );
        } finally {
            unlink($lock_file);
            rmdir(dirname($lock_file));
        }

        $this->assertSame(
            ['a.php', 'b.php', ...$analyzed_again],
            array_column(array_slice($published, 3), 0),
        );
        $this->assertSame($expected_issue_types, $issue_types['c.php'] ?? null);
    }

    public function testAChangeOfADocumentThatIsNotAFileKeepsTheOtherChanges(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('b.php', 1, "\nfunction f(): void { new A(); }"),
        ], 2, null, $times, issue_types: $issue_types, disk: ['a.php' => "\nclass A {}"], after_published: [
            [
                'method' => 'workspace/didChangeWatchedFiles',
                'params' => ['changes' => [
                    ['uri' => 'untitled:Untitled-1', 'type' => FileChangeType::CHANGED],
                    ['uri' => self::fileUri('a.php'), 'type' => FileChangeType::DELETED],
                ]],
            ],
        ], published_before: 1, disk_deletes: ['a.php']);

        $this->assertSame([['b.php', 1], ['b.php', null]], $published);
        $this->assertSame(['UndefinedClass'], $issue_types['b.php'] ?? null);
    }

    public function testADeletedFileThatPsalmDoesNotKnowReanalyzesNothing(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('b.php', 1),
            [
                'method' => 'workspace/didChangeWatchedFiles',
                'params' => ['changes' => [
                    [
                        'uri' => str_replace('/src/', '/var/cache/', self::fileUri('container.php')),
                        'type' => FileChangeType::DELETED,
                    ],
                ]],
            ],
        ], 1);

        $this->assertSame([['b.php', 1]], $published);
    }

    /**
     * @return iterable<string, array{bool, list<FileChangeType::*>, bool, list<array{string, ?int}>, list<string>}>
     * @psalm-pure
     */
    public static function providerDeletedLibraryFiles(): iterable
    {
        $analyzed_again = [['b.php', 1], ['library.php', null], ['b.php', null]];
        yield 'deleted' => [true, [FileChangeType::DELETED], false, $analyzed_again, ['UndefinedClass']];
        yield 'back on disk' => [
            false,
            [FileChangeType::DELETED, FileChangeType::CREATED],
            false,
            [['b.php', 1], ['library.php', null]],
            [],
        ];
        yield 'back on disk, with composer.lock' => [
            false,
            [FileChangeType::DELETED, FileChangeType::CREATED],
            true,
            $analyzed_again,
            [],
        ];
    }

    /**
     * @param list<FileChangeType::*> $types
     * @param list<array{string, ?int}> $expected
     * @param list<string> $expected_issue_types
     */
    #[DataProvider('providerDeletedLibraryFiles')]
    public function testAKnownFileOutsideTheProjectIsForgottenOnlyIfItIsGone(
        bool $deleted,
        array $types,
        bool $with_composer_lock,
        array $expected,
        array $expected_issue_types,
    ): void {
        $lock_file = $this->createComposerLock();
        $path = dirname($lock_file) . DIRECTORY_SEPARATOR . 'library.php';
        $uri = self::pathUri($path);
        $this->file_provider->registerFile($path, '<?php class A {}');

        $changes = array_map(static fn(int $type): array => ['uri' => $uri, 'type' => $type], $types);
        if ($with_composer_lock) {
            $changes[] = ['uri' => self::pathUri($lock_file), 'type' => FileChangeType::CHANGED];
        }

        try {
            $published = $this->publishedDiagnostics(
                [
                    [
                        'method' => 'textDocument/didOpen',
                        'params' => ['textDocument' => [
                            'uri' => $uri,
                            'languageId' => 'php',
                            'version' => 1,
                            'text' => '<?php class A {}',
                        ]],
                    ],
                    $this->didOpen('b.php', 1, "\nfunction f(): void { new A(); }"),
                ],
                count($expected),
                null,
                $times,
                issue_types: $issue_types,
                after_published: [
                    ['method' => 'textDocument/didClose', 'params' => ['textDocument' => ['uri' => $uri]]],
                    ['method' => 'workspace/didChangeWatchedFiles', 'params' => ['changes' => $changes]],
                ],
                published_before: 1,
                disk_deletes: $deleted ? [$path] : [],
            );
        } finally {
            unlink($lock_file);
            rmdir(dirname($lock_file));
        }

        $this->assertSame($expected, $published);
        $this->assertSame($expected_issue_types, $issue_types['b.php'] ?? null);
    }

    /**
     * @return iterable<string, array{0: bool, 1?: string}>
     * @psalm-pure
     */
    public static function providerAnalysisDuringAChangeOfComposerLock(): iterable
    {
        yield 'no analysis runs' => [false];
        yield 'an analysis runs' => [true];
        yield 'the config is in a subdirectory' => [false, 'build'];
    }

    #[DataProvider('providerAnalysisDuringAChangeOfComposerLock')]
    public function testAChangeOfComposerLockAnalyzesTheMethodsAgain(
        bool $during_analysis,
        ?string $config_dir = null,
    ): void {
        $lock_file = $this->createComposerLock();
        if ($config_dir !== null) {
            file_put_contents(dirname($lock_file) . DIRECTORY_SEPARATOR . 'composer.json', '{}');
            $this->codebase->config->base_dir = dirname($lock_file) . DIRECTORY_SEPARATOR . $config_dir;
            mkdir($this->codebase->config->base_dir);
        }
        $installed = dirname($lock_file) . DIRECTORY_SEPARATOR . 'installed.php';
        $require = "require_once '" . str_replace('\\', '/', $installed) . "';";

        try {
            $this->publishedDiagnostics(
                [
                    $this->didOpen('a.php', 1),
                    $this->didOpen('b.php', 1, "\nclass B { public function f(): void { $require } }"),
                ],
                $during_analysis ? 6 : 4,
                null,
                $times,
                issue_types: $issue_types,
                after_published: [
                    ...($during_analysis ? [$this->didSave('a.php', 2, '')] : []),
                    [
                        'method' => 'workspace/didChangeWatchedFiles',
                        'params' => ['changes' => [
                            ['uri' => self::pathUri($installed), 'type' => FileChangeType::CREATED],
                            ['uri' => self::pathUri($lock_file), 'type' => FileChangeType::CHANGED],
                        ]],
                    ],
                ],
                published_before: 2,
                disk_writes: [$installed => '<?php'],
            );
        } finally {
            Config::removeCacheDirectory(dirname($lock_file));
        }

        $this->assertSame([], $issue_types['b.php'] ?? null);
    }

    /**
     * @return iterable<string, array{bool}>
     * @psalm-pure
     */
    public static function providerNewFiles(): iterable
    {
        yield 'told to be created' => [false];
        yield 'another file is saved' => [true];
    }

    #[DataProvider('providerNewFiles')]
    public function testAFileOpenedBeforeItIsOnDiskIsAnalyzedOnceItIs(bool $save_another): void
    {
        $published = $this->publishedDiagnostics(
            [
                [
                    'method' => 'textDocument/didOpen',
                    'params' => ['textDocument' => [
                        'uri' => self::fileUri('new.php'),
                        'languageId' => 'php',
                        'version' => 1,
                        'text' => "<?php\nnew A();",
                    ]],
                ],
                $this->didOpen('a.php', 1),
            ],
            4,
            null,
            $times,
            issue_types: $issue_types,
            disk_creates: ['new.php' => "<?php\nnew A();"],
            created_before: 2,
            after_created: $save_another ? [$this->didSave('a.php', 2, '')] : null,
        );

        $this->assertSame([['new.php', 1], ['a.php', 1]], array_slice($published, 0, 2));
        $this->assertSame(['UndefinedClass'], $issue_types['new.php'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerDeletedFilesOfInheritedCode(): iterable
    {
        yield 'trait of the parent class, called by a method' => [
            "\ntrait Helpers { protected function show(): void {} }",
            "\nabstract class Controller { use Helpers; }",
            "\nfinal class PostController extends Controller { public function index(): void { \$this->show(); } }",
            ['UndefinedMethod'],
        ];
        yield 'trait of the trait of the parent class' => [
            "\ntrait Outer { use Inner; }",
            "\ntrait Inner { public function show(): void {} }\nabstract class Framework { use Outer; }",
            "\nfunction f(Framework \$framework): void { \$framework->show(); }",
            ['UndefinedMethod'],
        ];
        yield 'parent class of the parent class' => [
            "\nabstract class Base { public function show(): void {} }",
            "\nabstract class Controller extends Base {}",
            "\nfunction f(Controller \$controller): void { \$controller->show(); }",
            ['MissingDependency', 'UnanalyzedCode'],
        ];
    }

    /**
     * @param list<string> $expected_issue_types
     */
    #[DataProvider('providerDeletedFilesOfInheritedCode')]
    public function testADeletedFileIsNoLongerInheritedThroughAClosedFile(
        string $deleted,
        string $closed,
        string $open,
        array $expected_issue_types,
    ): void {
        $this->file_provider->registerFile(self::filePath('c.php'), '');

        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('a.php', 1, $deleted),
                $this->didOpen('b.php', 1, $closed),
                $this->didOpen('c.php', 1, $open),
            ],
            6,
            null,
            $times,
            issue_types: $issue_types,
            disk: ['a.php' => $deleted, 'b.php' => $closed],
            after_published: [
                $this->didClose('a.php'),
                $this->didClose('b.php'),
                $this->didChangeWatchedFile('a.php', FileChangeType::DELETED),
            ],
            published_before: 3,
            disk_deletes: ['a.php'],
        );

        $this->assertSame(
            [['a.php', 1], ['b.php', 1], ['c.php', 1], ['a.php', null], ['b.php', null], ['c.php', null]],
            $published,
        );
        $this->assertSame($expected_issue_types, $issue_types['c.php'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function providerDeletedFilesCreatedAgain(): iterable
    {
        yield 'trait of the parent class' => [
            "\ntrait Helpers { protected function show(): void {} }",
            "\nabstract class Controller { use Helpers; }",
            "\nfinal class PostController extends Controller { public function index(): void { \$this->show(); } }",
        ];
        yield 'class alias of the trait of the parent class' => [
            "\ntrait Helpers { public function show(): void {} }\nclass_alias(Helpers::class, 'HelpersAlias');",
            "\nabstract class Controller { use HelpersAlias; }",
            "\nfunction f(Controller \$controller): void { \$controller->show(); }",
        ];
    }

    #[DataProvider('providerDeletedFilesCreatedAgain')]
    public function testADeletedFileCreatedAgainIsInheritedAgainThroughAClosedFile(
        string $deleted,
        string $closed,
        string $open,
    ): void {
        $this->file_provider->registerFile(self::filePath('c.php'), '');

        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('a.php', 1, $deleted),
                $this->didOpen('b.php', 1, $closed),
                $this->didOpen('c.php', 1, $open),
            ],
            8,
            null,
            $times,
            issue_types: $issue_types,
            disk: ['a.php' => $deleted, 'b.php' => $closed],
            after_published: [
                $this->didClose('a.php'),
                $this->didClose('b.php'),
                $this->didChangeWatchedFile('a.php', FileChangeType::DELETED),
            ],
            published_before: 3,
            disk_deletes: ['a.php'],
            // the contents the server last read
            disk_creates: ['a.php' => "<?php\necho 1;" . $deleted],
            created_before: 6,
        );

        $this->assertSame(
            [
                ['a.php', 1],
                ['b.php', 1],
                ['c.php', 1],
                ['a.php', null],
                ['b.php', null],
                ['c.php', null],
                ['a.php', null],
                ['c.php', null],
            ],
            $published,
        );
        $this->assertSame([], $issue_types['c.php'] ?? null);
    }

    public function testADeletedFileThatIsBackWithoutBeingReportedIsScannedAgainWithTheFileItInheritsFrom(): void
    {
        $trait = "\ntrait Helpers { protected function show(): void {} }";
        $class = "\nabstract class Controller { use Helpers; }";
        $this->file_provider->registerFile(self::filePath('c.php'), '');

        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('a.php', 1, $trait),
                $this->didOpen('b.php', 1, $class),
                $this->didOpen(
                    'c.php',
                    1,
                    "\nfinal class PostController extends Controller {"
                        . " public function index(): void { \$this->show(); } }",
                ),
            ],
            8,
            null,
            $times,
            issue_types: $issue_types,
            disk: ['a.php' => $trait, 'b.php' => $class],
            after_published: [
                $this->didClose('a.php'),
                $this->didClose('b.php'),
                $this->didChangeWatchedFile('b.php', FileChangeType::DELETED),
            ],
            published_before: 3,
            disk_deletes: ['b.php'],
            // b.php is back, and only the change of a.php is reported
            disk_creates: ['b.php' => "<?php\necho 1;" . $class, 'a.php' => "<?php\necho 2;" . $trait],
            created_before: 6,
            after_created: [$this->didChangeWatchedFile('a.php', FileChangeType::CHANGED)],
        );

        $this->assertSame(
            [
                ['a.php', 1],
                ['b.php', 1],
                ['c.php', 1],
                ['a.php', null],
                ['b.php', null],
                ['c.php', null],
                ['a.php', null],
                ['c.php', null],
            ],
            $published,
        );
        $this->assertSame([], $issue_types['c.php'] ?? null);
    }

    public function testAMethodPutBackInAnAliasedTraitIsInheritedAgainThroughAClosedFile(): void
    {
        $alias = "\nclass_alias(Helpers::class, 'HelpersAlias');";
        $trait = "\ntrait Helpers { protected function show(): void {} }" . $alias;
        $this->file_provider->registerFile(self::filePath('c.php'), '');

        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('a.php', 1, $trait),
                $this->didOpen('b.php', 1, "\nabstract class Controller { use HelpersAlias; }"),
                $this->didOpen(
                    'c.php',
                    1,
                    "\nfinal class PostController extends Controller {"
                        . " public function index(): void { \$this->show(); } }",
                ),
            ],
            9,
            null,
            $times,
            issue_types: $issue_types,
            disk: [
                'a.php' => "\ntrait Helpers { protected function other(): void {} }" . $alias,
                'b.php' => "\nabstract class Controller { use HelpersAlias; }",
            ],
            after_published: [
                $this->didClose('a.php'),
                $this->didClose('b.php'),
                $this->didChangeWatchedFile('a.php', FileChangeType::CHANGED),
            ],
            published_before: 3,
            disk_creates: ['a.php' => "<?php\necho 1;" . $trait],
            created_before: 7,
        );

        $this->assertSame(
            [
                ['a.php', 1],
                ['b.php', 1],
                ['c.php', 1],
                ['a.php', null],
                ['b.php', null],
                ['a.php', null],
                ['c.php', null],
                ['a.php', null],
                ['c.php', null],
            ],
            $published,
        );
        $this->assertSame([], $issue_types['c.php'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string, string, string, bool, list<string>}>
     * @psalm-pure
     */
    public static function providerClassAliasesOfAnotherFileThanTheAliasedClass(): iterable
    {
        $cases = [
            'a trait' => [
                "\ntrait Helpers { protected function show(): void {} }",
                "\nclass_alias(Helpers::class, 'HelpersAlias');",
                "\nabstract class Controller { use HelpersAlias; }",
                "\nfinal class PostController extends Controller { public function index(): void { \$this->show(); } }",
                ['UndefinedMethod'],
            ],
            'a parent class' => [
                "\nabstract class Base { public function show(): void {} }",
                "\nclass_alias(Base::class, 'BaseAlias');",
                "\nabstract class Controller extends BaseAlias {}",
                "\nfunction f(Controller \$controller): void { \$controller->show(); }",
                ['MissingDependency', 'UnanalyzedCode'],
            ],
        ];

        foreach ($cases as $name => [$declaration, $alias, $closed, $open, $expected_issue_types]) {
            yield "class alias of $name removed" => [$declaration, $alias, $closed, $open, false, $expected_issue_types];
            yield "file of the class alias of $name deleted" => [
                $declaration,
                $alias,
                $closed,
                $open,
                true,
                $expected_issue_types,
            ];
        }
    }

    /**
     * @param list<string> $expected_issue_types
     */
    #[DataProvider('providerClassAliasesOfAnotherFileThanTheAliasedClass')]
    public function testAClassAliasGoneFromItsOwnFileIsForgottenThroughAClosedFile(
        string $declaration,
        string $alias,
        string $closed,
        string $open,
        bool $delete,
        array $expected_issue_types,
    ): void {
        $this->file_provider->registerFile(self::filePath('c.php'), '');
        $this->file_provider->registerFile(self::filePath('d.php'), '');

        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('d.php', 1, $declaration),
                $this->didOpen('a.php', 1, $alias),
                $this->didOpen('b.php', 1, $closed),
                $this->didOpen('c.php', 1, $open),
            ],
            $delete ? 8 : 9,
            null,
            $times,
            issue_types: $issue_types,
            disk: ['b.php' => $closed],
            after_published: [
                $this->didClose('a.php'),
                $this->didClose('b.php'),
                $this->didChangeWatchedFile('a.php', $delete ? FileChangeType::DELETED : FileChangeType::CHANGED),
            ],
            published_before: 4,
            disk_deletes: $delete ? ['a.php'] : [],
        );

        $this->assertSame(
            [
                ['d.php', 1],
                ['a.php', 1],
                ['b.php', 1],
                ['c.php', 1],
                ['a.php', null],
                ['b.php', null],
                // the file that no longer declares the alias is still there
                ...($delete ? [] : [['a.php', null]]),
                ['d.php', null],
                ['c.php', null],
            ],
            $published,
        );
        $this->assertSame($expected_issue_types, $issue_types['c.php'] ?? null);
    }

    public function testAClassAliasRemovedFromOneOfTheFilesDeclaringItStays(): void
    {
        $alias = "\nclass_alias(InnerTrait::class, 'AliasTrait');";
        $this->file_provider->registerFile(self::filePath('d.php'), '');

        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('d.php', 1, "\ntrait InnerTrait { public function show(): void {} }" . $alias),
                $this->didOpen('a.php', 1, $alias),
                $this->didOpen('b.php', 1, "\nfinal class Page { use AliasTrait; }\n(new Page())->show();"),
            ],
            7,
            null,
            $times,
            issue_types: $issue_types,
            after_published: [$this->didClose('a.php'), $this->didChangeWatchedFile('a.php', FileChangeType::CHANGED)],
            published_before: 3,
        );

        $this->assertSame(
            [
                ['d.php', 1],
                ['a.php', 1],
                ['b.php', 1],
                ['a.php', null],
                ['a.php', null],
                ['d.php', null],
                ['b.php', null],
            ],
            $published,
        );
        $this->assertSame([], $issue_types['b.php'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     * @psalm-pure
     */
    public static function providerMethodsRemovedFromClassesAliasedInAnotherFile(): iterable
    {
        yield 'method removed from a trait aliased in another file' => [
            "\ntrait Helpers { protected function show(): void {} }",
            "\ntrait Helpers { protected function other(): void {} }",
            "\nclass_alias(Helpers::class, 'HelpersAlias');",
            "\nabstract class Controller { use HelpersAlias; }",
            "\nfinal class PostController extends Controller { public function index(): void { \$this->show(); } }",
        ];
        yield 'method removed from a parent class aliased in another file' => [
            "\nabstract class Base { public function show(): void {} }",
            "\nabstract class Base { public function other(): void {} }",
            "\nclass_alias(Base::class, 'BaseAlias');",
            "\nabstract class Controller extends BaseAlias {}",
            "\nfunction f(Controller \$controller): void { \$controller->show(); }",
        ];
    }

    #[DataProvider('providerMethodsRemovedFromClassesAliasedInAnotherFile')]
    public function testAMethodRemovedFromAClassAliasedInAnotherFileIsNoLongerInheritedThroughAClosedFile(
        string $declaration,
        string $changed_declaration,
        string $alias,
        string $closed,
        string $open,
    ): void {
        $this->file_provider->registerFile(self::filePath('c.php'), '');
        $this->file_provider->registerFile(self::filePath('d.php'), '');

        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('a.php', 1, $declaration),
                $this->didOpen('d.php', 1, $alias),
                $this->didOpen('b.php', 1, $closed),
                $this->didOpen('c.php', 1, $open),
            ],
            9,
            null,
            $times,
            issue_types: $issue_types,
            disk: ['a.php' => $changed_declaration, 'b.php' => $closed],
            after_published: [
                $this->didClose('a.php'),
                $this->didClose('b.php'),
                $this->didChangeWatchedFile('a.php', FileChangeType::CHANGED),
            ],
            published_before: 4,
        );

        $this->assertSame(
            [
                ['a.php', 1],
                ['d.php', 1],
                ['b.php', 1],
                ['c.php', 1],
                ['a.php', null],
                ['b.php', null],
                ['a.php', null],
                ['d.php', null],
                ['c.php', null],
            ],
            $published,
        );
        $this->assertSame(['UndefinedMethod'], $issue_types['c.php'] ?? null);
    }

    public function testAClassAliasRemovedFromAClosedFileIsForgotten(): void
    {
        $trait = "\ntrait InnerTrait { public function show(): void {} }";

        $published = $this->publishedDiagnostics(
            [
                $this->didOpen('a.php', 1, $trait . "\nclass_alias(InnerTrait::class, 'AliasTrait');"),
                $this->didOpen('b.php', 1, "\nfinal class Page { use AliasTrait; }\n(new Page())->show();"),
            ],
            5,
            null,
            $times,
            issue_types: $issue_types,
            disk: ['a.php' => $trait],
            after_published: [$this->didClose('a.php'), $this->didChangeWatchedFile('a.php', FileChangeType::CHANGED)],
            published_before: 2,
        );

        $this->assertSame([['a.php', 1], ['b.php', 1], ['a.php', null], ['a.php', null], ['b.php', null]], $published);
        $this->assertSame(['UndefinedMethod', 'UndefinedTrait'], $issue_types['b.php'] ?? null);
    }

    /**
     * @return iterable<string, array{string, array{line: int, character: int}, string}>
     * @psalm-pure
     */
    public static function providerRequestsAboutAPendingChange(): iterable
    {
        $call = ['line' => 6, 'character' => 1];
        yield 'definition' => ['textDocument/definition', $call, '"start":{"line":5,"character":9}'];
        yield 'hover' => ['textDocument/hover', $call, '"start":{"line":6,"character":0}'];
        yield 'completion' => ['textDocument/completion', ['line' => 9, 'character' => 4], '"label":"bar"'];
        $argument = ['line' => 6, 'character' => 4];
        yield 'signatureHelp' => ['textDocument/signatureHelp', $argument, '"label":"foo(int $x)"'];
    }

    /**
     * @param array{line: int, character: int} $position
     */
    #[DataProvider('providerRequestsAboutAPendingChange')]
    public function testARequestReadsTheAnalysisOfThePendingChange(
        string $method,
        array $position,
        string $expected,
    ): void {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onChangeDebounceMs = 2000;

        // the change moves the code down by three lines and adds the completion target
        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1, "\nfunction foo(int \$x): void {}\nfoo(1);"),
            $this->didChange(
                'a.php',
                2,
                "\n\n\n\nfunction foo(int \$x): void {}\nfoo(1);"
                . "\nclass A { public function bar(): void {} }\n\$a = new A;\n\$a->",
            ),
            $this->request(1, $method, 'a.php', $position),
        ], 2, $clientConfiguration, $times, $responses);

        $this->assertSame([['a.php', 1], ['a.php', 2]], $published);
        $this->assertStringContainsString($expected, json_encode($responses[1] ?? null, JSON_THROW_ON_ERROR));
    }

    public function testARequestLeavesTheDeadlinesOfTheOtherPendingFiles(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onChangeDebounceMs = 2000;

        $published = $this->publishedDiagnostics([
            $this->didChange('b.php', 5),
            $this->didChange('a.php', 2, "\nfunction foo(): void {}\nfoo();"),
            $this->request(1, 'textDocument/definition', 'a.php', ['line' => 3, 'character' => 1]),
        ], 2, $clientConfiguration, $times);

        $this->assertSame([['a.php', 2], ['b.php', 5]], $published);
        $this->assertGreaterThan(1.0, $times[1] - $times[0]);
    }

    public function testARequestAnalyzesAFileWhoseOpenIsPending(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onOpenDebounceMs = 2000;

        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1, "\nfunction foo(): void {}\nfoo();"),
            $this->request(1, 'textDocument/definition', 'a.php', ['line' => 3, 'character' => 1]),
        ], 1, $clientConfiguration, $times, $responses);

        $this->assertSame([['a.php', 1]], $published);
        $this->assertStringContainsString(
            '"start":{"line":2,"character":9}',
            json_encode($responses[1] ?? null, JSON_THROW_ON_ERROR),
        );
    }

    public function testThePositionsOfRequestsAndResponsesCountUtf16CodeUnits(): void
    {
        $this->publishedDiagnostics(
            [
                $this->didOpen(
                    'a.php',
                    1,
                    "\n/* é😀 */ function foo(int \$x): void {}\n/* é😀 */ foo(1);",
                ),
                $this->didOpen(
                    'b.php',
                    1,
                    "\nclass A { public function bar(): void {} }\n\$a = new A;\n/* é😀 */ \$a->ba",
                ),
                $this->request(1, 'textDocument/hover', 'a.php', ['line' => 3, 'character' => 10]),
                $this->request(2, 'textDocument/definition', 'a.php', ['line' => 3, 'character' => 10]),
                $this->request(3, 'textDocument/signatureHelp', 'a.php', ['line' => 3, 'character' => 14]),
                $this->request(4, 'textDocument/completion', 'b.php', ['line' => 4, 'character' => 16]),
            ],
            2,
            responses: $responses,
        );

        $this->assertStringContainsString(
            '"range":{"start":{"line":3,"character":10},"end":{"line":3,"character":13}}',
            json_encode($responses[1] ?? null, JSON_THROW_ON_ERROR),
        );
        $this->assertStringContainsString(
            '"range":{"start":{"line":2,"character":19},"end":{"line":2,"character":22}}',
            json_encode($responses[2] ?? null, JSON_THROW_ON_ERROR),
        );
        $this->assertStringContainsString('foo(int $x)', json_encode($responses[3] ?? null, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('"label":"bar"', json_encode($responses[4] ?? null, JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerDiagnosticRanges(): iterable
    {
        yield 'accent' => ["\n/* é */ foo();", '2:8-2:13'];
        yield 'surrogate pair' => ["\n/* 😀 */ foo();", '2:9-2:14'];
        yield 'inside the issue' => ["\nnew É😀();", '2:4-2:7'];
        yield 'CRLF' => ["\r\n/* é😀 */\r\n/* é😀 */ foo();\r\n", '3:10-3:15'];
        yield 'several lines' => ["\n/* é */ foo('é',\n'😀', 1);", '2:8-3:8'];
        yield 'after an accent on another line' => ["\n/* é */\nfoo();", '3:0-3:5'];
    }

    #[DataProvider('providerDiagnosticRanges')]
    public function testTheRangeOfADiagnosticCountsUtf16CodeUnits(string $code, string $expected): void
    {
        $this->publishedDiagnostics([$this->didOpen('a.php', 1, $code)], 1, ranges: $ranges);

        $this->assertSame(['a.php' => [$expected]], $ranges);
    }

    public function testTheRangesOfDocumentSymbolsCountUtf16CodeUnits(): void
    {
        $this->assertSame(
            <<<'SYMBOLS'
            5 É 1:10-3:1 1:16-1:17
              14 C 2:20-2:28 2:20-2:21
            12 f 4:10-5:10 4:19-4:20

            SYMBOLS,
            $this->documentSymbols(
                <<<'PHP'
                <?php
                /* é😀 */ class É {
                    /* é😀 */ const C = '😀';
                }
                /* é😀 */ function f(): void {
                /* é😀 */}
                PHP,
                true,
            ),
        );
    }

    private const DOCUMENT_SYMBOL_CODE = <<<'PHP'
        <?php
        namespace NS;

        interface I
        {
            public function i(): void;
        }

        /** an abstract class */
        abstract class A implements I
        {
            use T;
            public const C = 1;
            private string $p = '';

            public function __construct(public int $promoted) {}

            public function i(): void
            {
                $closure = function (): void {};
                $arrow = fn(): int => 1;
                new class {
                    public function anonymous(): void {}
                };
            }
        }

        enum E: string
        {
            case One = 'one';
            const D = self::One;
        }

        trait T
        {
            public function t(): void {}
        }

        function f(): void {}
        PHP;

    public function testDocumentSymbolsAreNested(): void
    {
        // kind, name, range, selection range
        $this->assertSame(
            <<<'SYMBOLS'
            11 NS\I 3:0-6:1 3:10-3:11
              6 i 5:4-5:30 5:20-5:21
            5 NS\A 9:0-25:1 9:15-9:16
              14 C 12:17-12:22 12:17-12:18
              7 $p 13:4-13:27 13:19-13:21
              9 __construct 15:4-15:56 15:20-15:31
              7 $promoted 15:32-15:52 15:43-15:52
              6 i 17:4-24:5 17:20-17:21
            10 NS\E 27:0-31:1 27:5-27:6
              22 One 29:4-29:21 29:4-29:21
              14 D 30:10-30:23 30:10-30:11
            5 NS\T 33:0-36:1 33:6-33:7
              6 t 35:4-35:32 35:20-35:21
            12 NS\f 38:0-38:21 38:9-38:10

            SYMBOLS,
            $this->documentSymbols(self::DOCUMENT_SYMBOL_CODE, true, range(1, 26)),
        );
    }

    public function testDocumentSymbolsAreFlatWithoutHierarchicalSupport(): void
    {
        // kind, name, range, container
        $this->assertSame(
            <<<'SYMBOLS'
            11 NS\I 3:0-6:1
            6 i 5:4-5:30 NS\I
            5 NS\A 9:0-25:1
            14 C 12:17-12:22 NS\A
            7 $p 13:4-13:27 NS\A
            9 __construct 15:4-15:56 NS\A
            7 $promoted 15:32-15:52 NS\A
            6 i 17:4-24:5 NS\A
            10 NS\E 27:0-31:1
            14 One 29:4-29:21 NS\E
            14 D 30:10-30:23 NS\E
            5 NS\T 33:0-36:1
            6 t 35:4-35:32 NS\T
            12 NS\f 38:0-38:21

            SYMBOLS,
            $this->documentSymbols(self::DOCUMENT_SYMBOL_CODE, false),
        );
    }

    public function testDocumentSymbolsLeaveOutTheInheritedConstants(): void
    {
        $this->assertSame(
            <<<'SYMBOLS'
            11 I 1:0-1:28 1:10-1:11
              14 A 1:20-1:25 1:20-1:21
            5 P 2:0-2:24 2:6-2:7
              14 X 2:16-2:21 2:16-2:17
            5 C 3:0-3:33 3:6-3:7

            SYMBOLS,
            $this->documentSymbols(<<<'PHP'
                <?php
                interface I { const A = 1; }
                class P { const X = 1; }
                class C extends P implements I {}
                PHP, true),
        );
    }

    public function testDocumentSymbolsCanBeDisabled(): void
    {
        $this->assertSame('', $this->documentSymbols("<?php\nclass A {}", true, enabled: false));
    }

    public function testTheSettingsOfAConfigurationChangeApply(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1, "\nundefined_function();"),
        ], 2, null, $times, issue_types: $issue_types, after_published: [
            $this->didChangeConfiguration(['provideDiagnostics' => false]),
        ], published_before: 1);

        $this->assertSame([['a.php', 1], ['a.php', null]], $published);
        $this->assertSame([], $issue_types['a.php'] ?? null);
    }

    public function testTurningDiagnosticsOffClearsThoseOfTheClosedFiles(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1, "\nundefined_function();"),
            [
                'id' => 1,
                'method' => 'workspace/executeCommand',
                'params' => ['command' => 'psalm.analyze.uri', 'arguments' => ['uri' => self::fileUri('b.php')]],
            ],
        ], 4, null, $times, issue_types: $issue_types, disk: ['b.php' => "\nundefined_function();"], after_published: [
            $this->didChangeConfiguration(['provideDiagnostics' => false]),
        ], published_before: 2);

        $this->assertSame([['a.php', null], ['b.php', null]], array_slice($published, 2));
        $this->assertSame(['a.php' => [], 'b.php' => []], $issue_types);
    }

    public function testASettingThatChangesTheDiagnosticsReanalyzesTheOpenFiles(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1, "\nfunction f(): void { \$unused = 1; }"),
        ], 2, null, $times, issue_types: $issue_types, after_published: [
            $this->didChangeConfiguration(['findUnusedVariables' => true]),
        ], published_before: 1);

        $this->assertSame([['a.php', 1], ['a.php', null]], $published);
        $this->assertSame(['UnusedVariable'], $issue_types['a.php'] ?? null);
    }

    public function testTurningUnusedVariablesOnReanalyzesTheUnchangedMethods(): void
    {
        $this->publishedDiagnostics([
            $this->didOpen('a.php', 1, "\nclass A { public function f(): void { \$unused = 1; } }"),
        ], 2, null, $times, issue_types: $issue_types, after_published: [
            $this->didChangeConfiguration(['findUnusedVariables' => true]),
        ], published_before: 1);

        $this->assertSame(['UnusedVariable'], $issue_types['a.php'] ?? null);
    }

    public function testTurningUnusedVariablesOffDropsThoseOfTheUnchangedMethods(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->findUnusedVariables = true;
        $this->codebase->reportUnusedVariables();

        $this->publishedDiagnostics([
            $this->didOpen('a.php', 1, "\nclass A { public function f(): void { \$unused = 1; } }"),
        ], 2, $clientConfiguration, $times, issue_types: $issue_types, after_published: [
            $this->didChangeConfiguration(['findUnusedVariables' => false]),
        ], published_before: 1);

        $this->assertSame([], $issue_types['a.php'] ?? null);
    }

    /**
     * @psalm-pure
     */
    public static function providerUnusedVariablesChangesDuringAnAnalysis(): iterable
    {
        yield 'turned on' => [null, [true], ['UnusedVariable']];
        yield 'turned off' => [true, [false], []];
        yield 'turned on and off again' => [null, [true, false], []];
    }

    /**
     * @param list<bool> $changes
     * @param list<string> $expected
     */
    #[DataProvider('providerUnusedVariablesChangesDuringAnAnalysis')]
    public function testUnusedVariablesChangedDuringAnAnalysisApplyAfterIt(
        ?bool $initial,
        array $changes,
        array $expected,
    ): void {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->findUnusedVariables = $initial;
        if ($initial) {
            $this->codebase->reportUnusedVariables();
        }

        // sent at once, so that the settings change while the opened file is analyzed
        $this->publishedDiagnostics([
            $this->didOpen('a.php', 1, "\nclass A { public function f(): void { \$unused = 1; } }"),
            ...array_map(
                fn(bool $find): array => $this->didChangeConfiguration(['findUnusedVariables' => $find]),
                $changes,
            ),
        ], 2, $clientConfiguration, $times, issue_types: $issue_types);

        $this->assertSame($expected, $issue_types['a.php'] ?? null);
    }

    public function testUnusedVariablesTurnedOnWithoutOpenFilesApplyToTheNextAnalysis(): void
    {
        $this->publishedDiagnostics([
            $this->didChangeConfiguration(['findUnusedVariables' => true]),
            $this->didOpen('a.php', 1, "\nclass A { public function f(): void { \$unused = 1; } }"),
        ], 1, null, $times, issue_types: $issue_types);

        $this->assertSame(['UnusedVariable'], $issue_types['a.php'] ?? null);
    }

    public function testABaselineFromTheSettingsAppliesToTheOpenFiles(): void
    {
        $baseline = (string) tempnam(sys_get_temp_dir(), 'psalm-baseline');
        file_put_contents($baseline, <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <files>
              <file src="src/a.php">
                <UndefinedFunction>
                  <code><![CDATA[undefined_function()]]></code>
                </UndefinedFunction>
              </file>
            </files>
            XML);

        try {
            $published = $this->publishedDiagnostics([
                $this->didOpen('a.php', 1, "\nundefined_function();"),
            ], 2, null, $times, issue_types: $issue_types, after_published: [
                $this->didChangeConfiguration(['baseline' => $baseline, 'hideWarnings' => true]),
            ], published_before: 1);
        } finally {
            unlink($baseline);
        }

        $this->assertSame([['a.php', 1], ['a.php', null]], $published);
        $this->assertSame([], $issue_types['a.php'] ?? null);
    }

    public function testAnIssueIsAnErrorAgainOnceItsBaselineIsRemoved(): void
    {
        $baseline = (string) tempnam(sys_get_temp_dir(), 'psalm-baseline');
        file_put_contents($baseline, <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <files>
              <file src="src/a.php">
                <UndefinedFunction>
                  <code><![CDATA[undefined_function()]]></code>
                </UndefinedFunction>
              </file>
            </files>
            XML);

        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->baseline = $baseline;
        $clientConfiguration->hideWarnings = false;

        try {
            $published = $this->publishedDiagnostics([
                $this->didOpen('a.php', 1, "\nclass A { public function f(): void { undefined_function(); } }"),
            ], 2, $clientConfiguration, $times, issue_types: $issue_types, after_published: [
                $this->didChangeConfiguration(['baseline' => '']),
            ], published_before: 1, severities: $severities);
        } finally {
            unlink($baseline);
        }

        $this->assertSame([['a.php', 1], ['a.php', null]], $published);
        $this->assertSame(['UndefinedFunction'], $issue_types['a.php'] ?? null);
        $this->assertSame([DiagnosticSeverity::ERROR], $severities['a.php'] ?? null);
    }

    public function testAChangeOfTheBaselineOnDiskApplies(): void
    {
        $baseline = (string) tempnam(sys_get_temp_dir(), 'psalm-baseline');
        file_put_contents($baseline, '<?xml version="1.0" encoding="UTF-8"?><files/>');

        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->baseline = $baseline;
        $clientConfiguration->hideWarnings = false;

        try {
            $published = $this->publishedDiagnostics([
                $this->didOpen('a.php', 1, "\nundefined_function();"),
            ], 2, $clientConfiguration, $times, after_published: [
                [
                    'method' => 'workspace/didChangeWatchedFiles',
                    'params' => ['changes' => [[
                        'uri' => 'file:///' . ltrim(str_replace('\\', '/', $baseline), '/'),
                        'type' => FileChangeType::CHANGED,
                    ]]],
                ],
            ], published_before: 1, severities: $severities, disk_writes: [$baseline => self::BASELINED_A]);
        } finally {
            unlink($baseline);
        }

        $this->assertSame([['a.php', 1], ['a.php', null]], $published);
        $this->assertSame([DiagnosticSeverity::WARNING], $severities['a.php'] ?? null);
    }

    public function testAChangeOfABaselineReachedThroughASymlinkApplies(): void
    {
        $baseline = (string) tempnam(sys_get_temp_dir(), 'psalm-baseline');
        file_put_contents($baseline, '<?xml version="1.0" encoding="UTF-8"?><files/>');
        $link = $baseline . '-link';
        if (!@symlink($baseline, $link)) {
            unlink($baseline);
            $this->markTestSkipped('Symlinks cannot be created');
        }

        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->baseline = $link;
        $clientConfiguration->hideWarnings = false;

        try {
            $this->publishedDiagnostics([
                $this->didOpen('a.php', 1, "\nundefined_function();"),
            ], 2, $clientConfiguration, $times, after_published: [
                [
                    'method' => 'workspace/didChangeWatchedFiles',
                    'params' => ['changes' => [[
                        'uri' => 'file:///' . ltrim(str_replace('\\', '/', $link), '/'),
                        'type' => FileChangeType::CHANGED,
                    ]]],
                ],
            ], published_before: 1, severities: $severities, disk_writes: [$baseline => self::BASELINED_A]);
        } finally {
            unlink($link);
            unlink($baseline);
        }

        $this->assertSame([DiagnosticSeverity::WARNING], $severities['a.php'] ?? null);
    }

    public function testABaselineSetAgainIsReadAgain(): void
    {
        $baseline = (string) tempnam(sys_get_temp_dir(), 'psalm-baseline');
        file_put_contents($baseline, self::BASELINED_A);

        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->baseline = $baseline;
        $clientConfiguration->hideWarnings = false;

        try {
            $published = $this->publishedDiagnostics([
                $this->didOpen('a.php', 1, "\nundefined_function();"),
            ], 3, $clientConfiguration, $times, after_published: [
                $this->didChangeConfiguration(['baseline' => '']),
                $this->didChangeConfiguration(['baseline' => $baseline]),
            ], published_before: 1, severities: $severities, disk_writes: [
                $baseline => '<?xml version="1.0" encoding="UTF-8"?><files/>',
            ]);
        } finally {
            unlink($baseline);
        }

        $this->assertCount(3, $published);
        $this->assertSame([DiagnosticSeverity::ERROR], $severities['a.php'] ?? null);
    }

    public function testTheInitializationOptionsApply(): void
    {
        $clientConfiguration = new ClientConfiguration(provideHover: true);

        $this->initializeServer(
            $this->generateInitializeRequest(['psalm' => ['provideHover' => false]]),
            $clientConfiguration,
        );

        $this->assertFalse($clientConfiguration->provideHover);
    }

    /**
     * @psalm-pure
     */
    public static function providerUnusedVariablesAndAReferenceCache(): iterable
    {
        yield 'turned on after a run without them' => [true, false, ['UnusedVariable']];
        yield 'turned off after a run with them' => [false, true, []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerUnusedVariablesAndAReferenceCache')]
    public function testTheInitializationOptionsApplyToTheCachedMethods(
        bool $find_unused_variables,
        bool $cached_unused_variable,
        array $expected,
    ): void {
        $file_path = self::filePath('a.php');
        $this->file_reference_cache->setCachedCodeUseGraph(['edges' => [], 'node_files' => [], 'mutation_info' => []]);
        $this->file_reference_cache->setCachedFileReferences([]);
        $this->file_reference_cache->setCachedMethodDependencies([]);
        $this->file_reference_cache->setAnalyzedMethodCache([$file_path => ['a::f' => 1]]);
        $this->file_reference_cache->setCachedIssues($cached_unused_variable ? [$file_path => [new IssueData(
            IssueData::SEVERITY_ERROR,
            3,
            3,
            'UnusedVariable',
            '$unused is never referenced',
            'src/a.php',
            $file_path,
            '',
            '$unused',
            // the offsets of $unused, by which a cached issue is found in its method
            52,
            59,
            14,
            73,
            39,
            46,
        )]] : []);
        $this->file_reference_cache->setCachedMethodParamUses([]);
        $this->file_reference_cache->setTypeCoverage([]);
        $this->file_reference_cache->setCachedClassLikeFiles([]);
        $this->file_reference_cache->setCachedClassLikeAliases([]);

        $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nclass A { public function f(): void { \$unused = 1; } }")],
            1,
            null,
            $times,
            issue_types: $issue_types,
            initialization_options: ['psalm' => ['findUnusedVariables' => $find_unused_variables]],
        );

        $this->assertSame($expected, $issue_types['a.php'] ?? null);
    }

    public function testInitializationOptionsOutsideThePsalmSectionAreIgnored(): void
    {
        $clientConfiguration = new ClientConfiguration(provideHover: true);

        $this->initializeServer(
            $this->generateInitializeRequest(['provideHover' => false]),
            $clientConfiguration,
        );

        $this->assertTrue($clientConfiguration->provideHover);
    }

    public function testSettingsThatAreAnEmptyListAreIgnored(): void
    {
        $clientConfiguration = new ClientConfiguration(logLevel: MessageType::ERROR);
        $clientConfiguration->onChangeDebounceMs = 100;

        $read = new MockProtocolStream();
        $write = new MockProtocolStream();
        $errors = [];
        $write->on('message', static function (Message $message) use (&$errors): void {
            if ($message->body instanceof Notification && $message->body->method === 'window/logMessage') {
                $errors[] = json_encode($message->body->params, JSON_THROW_ON_ERROR);
            }
        });
        $server = new LanguageServer(
            $read,
            $write,
            $this->project_analyzer,
            $this->codebase,
            $clientConfiguration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );
        $server->initialize(new ClientCapabilities());

        $read->write(new Message(MessageBody::parseArray(
            ['method' => 'workspace/didChangeConfiguration', 'params' => ['settings' => []]],
        )));
        self::waitForUnexpectedEvents(0.5);

        $this->assertSame([], $errors);
    }

    public function testInitializationOptionsThatAreAnEmptyListAreIgnored(): void
    {
        $this->assertStringContainsString(
            '"hoverProvider":true',
            $this->initializeServer($this->generateInitializeRequest([]), new ClientConfiguration()),
        );
    }

    public function testALineLimitOfZeroSetAtRuntimeSkipsEveryChange(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1),
            $this->didChangeConfiguration(['onchangeLineLimit' => 0]),
            // a single line, which no line limit but 0 skips
            [
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => self::fileUri('a.php'), 'version' => 2],
                    'contentChanges' => [['range' => null, 'rangeLength' => null, 'text' => '<?php echo 2;']],
                ],
            ],
        ], 1, new ClientConfiguration()); // no debounce, so that an accepted change is analyzed

        $this->assertSame([['a.php', 1]], $published);
    }

    /**
     * @psalm-pure
     */
    public static function providerAnalysesAfterASkippedChange(): iterable
    {
        yield 'on-change analysis turned on again with another setting' => [
            ['onchangeLineLimit' => 100, 'hideWarnings' => false],
        ];
        yield 'the line limit raised' => [['onchangeLineLimit' => 100]];
        yield 'a setting changed while on-change analysis is off' => [['hideWarnings' => false]];
    }

    /**
     * @param array<string, mixed> $settings changed after the skipped change
     */
    #[DataProvider('providerAnalysesAfterASkippedChange')]
    public function testASkippedChangeIsAnalyzedLater(array $settings): void
    {
        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nundefined_function();")],
            2,
            new ClientConfiguration(),
            $times,
            issue_types: $issue_types,
            after_published: [
                $this->didChangeConfiguration(['onchangeLineLimit' => 0]),
                $this->didChange('a.php', 2),
                $this->didChangeConfiguration($settings),
            ],
            published_before: 1,
        );

        $this->assertSame([['a.php', 1], ['a.php', 2]], $published);
        $this->assertSame([], $issue_types['a.php'] ?? null);
    }

    public function testAChangeStillOverTheRaisedLineLimitStaysSkipped(): void
    {
        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1),
            $this->didChangeConfiguration(['onchangeLineLimit' => 0]),
            $this->didChange('a.php', 2, "\n\n\n\n\n"),
            $this->didChangeConfiguration(['onchangeLineLimit' => 2]),
        ], 1, new ClientConfiguration());

        $this->assertSame([['a.php', 1]], $published);
    }

    public function testASettingsChangeReplacesThePendingAnalysisOfAnOlderVersionByTheSkippedOne(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onChangeDebounceMs = 2000;
        $clientConfiguration->onchangeLineLimit = 5;
        $this->project_analyzer->onchange_line_limit = 5;

        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1)],
            2,
            $clientConfiguration,
            $times,
            issue_types: $issue_types,
            after_published: [
                $this->didChange('a.php', 2, "\nundefined_function();"),
                $this->didChange('a.php', 3, "\n\n\n\n\nnew Missing();"),
                $this->didChangeConfiguration(['hideWarnings' => false]),
            ],
            published_before: 1,
        );

        $this->assertSame([['a.php', 1], ['a.php', 3]], $published);
        $this->assertSame(['UndefinedClass'], $issue_types['a.php'] ?? null);
    }

    public function testASaveAnalyzesTheSkippedChangeOfAnotherFile(): void
    {
        $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nundefined_function();"), $this->didOpen('b.php', 1)],
            4,
            new ClientConfiguration(),
            $times,
            issue_types: $issue_types,
            after_published: [
                $this->didChangeConfiguration(['onchangeLineLimit' => 0]),
                $this->didChange('a.php', 2),
                $this->didSave('b.php', 2, ''),
            ],
            published_before: 2,
        );

        $this->assertSame([], $issue_types['a.php'] ?? null);
    }

    public function testAnAnalyzeCommandReadsTheSkippedChange(): void
    {
        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1, "\nundefined_function();")],
            2,
            new ClientConfiguration(),
            $times,
            issue_types: $issue_types,
            after_published: [
                $this->didChangeConfiguration(['onchangeLineLimit' => 0]),
                $this->didChange('a.php', 2),
                [
                    'id' => 1,
                    'method' => 'workspace/executeCommand',
                    'params' => [
                        'command' => 'psalm.analyze.uri',
                        'arguments' => ['uri' => self::fileUri('a.php')],
                    ],
                ],
            ],
            published_before: 1,
        );

        $this->assertSame([['a.php', 1], ['a.php', 2]], $published);
        $this->assertSame([], $issue_types['a.php'] ?? null);
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    #[DataProvider('providerArgumentsOfTheAnalyzeCommand')]
    public function testTheAnalyzeCommandTakesAListOfArguments(array $arguments): void
    {
        $published = $this->publishedDiagnostics([
            [
                'id' => 1,
                'method' => 'workspace/executeCommand',
                'params' => ['command' => 'psalm.analyze.uri', 'arguments' => $arguments],
            ],
        ], 1, null, $times, issue_types: $issue_types, disk: ['b.php' => "\nundefined_function();"]);

        $this->assertSame([['b.php', null]], $published);
        $this->assertSame(['b.php' => ['UndefinedFunction']], $issue_types);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function providerArgumentsOfTheAnalyzeCommand(): iterable
    {
        yield 'a list, as in LSP' => [[['uri' => self::fileUri('b.php')]]];
        yield 'an object' => [['uri' => self::fileUri('b.php')]];
    }

    /**
     * @psalm-pure
     */
    public static function providerEventsThatOutdateASkippedChange(): iterable
    {
        yield 'a save' => ['save', 3];
        yield 'a close and an open' => ['reopen', 4];
        yield 'a change within the line limit' => ['change', 3];
    }

    #[DataProvider('providerEventsThatOutdateASkippedChange')]
    public function testASkippedChangeThatIsOutdatedIsDropped(string $event, int $expected): void
    {
        $newer = "\nundefined_function();";
        $events = match ($event) {
            'save' => [$this->didSave('a.php', 3, $newer)],
            'reopen' => [$this->didClose('a.php'), $this->didOpen('a.php', 3, $newer)],
            default => [$this->didChange('a.php', 3, $newer)],
        };

        $published = $this->publishedDiagnostics(
            [$this->didOpen('a.php', 1)],
            $expected,
            new ClientConfiguration(),
            $times,
            issue_types: $issue_types,
            after_published: [
                $this->didChangeConfiguration(['onchangeLineLimit' => 5]),
                $this->didChange('a.php', 2, "\n\n\n\n\n"),
                ...$events,
                $this->didChangeConfiguration(['hideWarnings' => false]),
            ],
            published_before: 1,
        );

        $this->assertSame(['a.php', null], $published[$expected - 1] ?? null);
        $this->assertSame(['UndefinedFunction'], $issue_types['a.php'] ?? null);
    }

    public function testTheCapabilitiesThatSettingsCanTurnOnAreAdvertisedWhileOff(): void
    {
        $this->project_analyzer->onchange_line_limit = 0;
        $result = $this->initializeServer(
            $this->generateInitializeRequest(),
            new ClientConfiguration(provideCompletion: false, onchangeLineLimit: 0),
        );

        $this->assertStringContainsString('"completionProvider":', $result);
        $this->assertStringContainsString('"change":1', $result);
    }

    public function testTheSettingsSetEachOption(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $server = new LanguageServer(
            new MockProtocolStream(),
            new MockProtocolStream(),
            $this->project_analyzer,
            $this->codebase,
            $clientConfiguration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );

        $server->client->applySettings((object) [
            'hideWarnings' => false,
            'provideCompletion' => false,
            'provideDefinition' => false,
            'provideHover' => false,
            'provideSignatureHelp' => false,
            'provideDocumentSymbols' => false,
            'provideCodeActions' => 'false',
            'provideDiagnostics' => false,
            'findUnusedVariables' => true,
            'onChangeDebounceMs' => 300,
            'onOpenDebounceMs' => 50,
            'onchangeLineLimit' => 2000,
            'logLevel' => MessageType::WARNING,
        ]);

        $expected = new ClientConfiguration(
            hideWarnings: false,
            provideCompletion: false,
            provideDefinition: false,
            provideHover: false,
            provideSignatureHelp: false,
            provideDocumentSymbols: false,
            provideCodeActions: false,
            provideDiagnostics: false,
            findUnusedVariables: true,
            logLevel: MessageType::WARNING,
            onchangeLineLimit: 2000,
        );
        $expected->onChangeDebounceMs = 300;
        $expected->onOpenDebounceMs = 50;
        $this->assertEquals($expected, $clientConfiguration);
        $this->assertSame(2000, $this->project_analyzer->onchange_line_limit);
    }

    public function testADocumentSymbolRequestReadsThePendingChange(): void
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->onChangeDebounceMs = 2000;

        $published = $this->publishedDiagnostics([
            $this->didOpen('a.php', 1, "\nclass A {}"),
            $this->didChange('a.php', 2, "\nclass B {}"),
            $this->request(1, 'textDocument/documentSymbol', 'a.php'),
        ], 2, $clientConfiguration, $times, $responses);

        $this->assertSame([['a.php', 1], ['a.php', 2]], $published);
        $this->assertStringContainsString('"name":"B"', json_encode($responses[1] ?? null, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"name":"A"', json_encode($responses[1] ?? null, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $settings the psalm section
     * @return array<string, mixed>
     * @psalm-pure
     */
    private function didChangeConfiguration(array $settings): array
    {
        return [
            'method' => 'workspace/didChangeConfiguration',
            'params' => ['settings' => ['psalm' => $settings]],
        ];
    }

    /**
     * Sends the initialize request and returns its result as JSON
     */
    private function initializeServer(array $request, ClientConfiguration $clientConfiguration): string
    {
        $request['id'] = 1;
        $read = new MockProtocolStream();
        $write = new MockProtocolStream();
        $read->write(new Message(MessageBody::parseArray($request)));

        /** @var DeferredFuture<string> */
        $result = new DeferredFuture;
        $write->on('message', static function (Message $message) use ($result): void {
            if ($message->body instanceof SuccessResponse && $message->body->id === 1 && !$result->isComplete()) {
                $result->complete(json_encode($message->body->result, JSON_THROW_ON_ERROR));
            }
        });

        new LanguageServer(
            $read,
            $write,
            $this->project_analyzer,
            $this->codebase,
            $clientConfiguration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );

        return $result->getFuture()->await(new TimeoutCancellation(30));
    }

    /**
     * Analyzes the code as src/a.php and renders its document symbols, one per line
     *
     * @param ?list<int> $symbol_kinds the symbol kinds the client supports
     */
    private function documentSymbols(
        string $code,
        bool $hierarchical,
        ?array $symbol_kinds = null,
        bool $enabled = true,
    ): string {
        $file_path = self::filePath('a.php');
        $this->codebase->config->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->file_provider->registerFile($file_path, $code);

        $server = new LanguageServer(
            new MockProtocolStream(),
            new MockProtocolStream(),
            $this->project_analyzer,
            $this->codebase,
            new ClientConfiguration(provideDocumentSymbols: $enabled),
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );
        $server->initialize(new ClientCapabilities(
            textDocument: new TextDocumentClientCapabilities(
                documentSymbol: new DocumentSymbolClientCapabilities(
                    symbolKind: new DocumentSymbolClientCapabilitiesSymbolKind($symbol_kinds),
                    hierarchicalDocumentSymbolSupport: $hierarchical,
                ),
            ),
        ));
        $server->doVersionedAnalysis([$file_path => self::fileUri('a.php')], 1);

        $symbols = $server->textDocument?->documentSymbol(new TextDocumentIdentifier(self::fileUri('a.php'))) ?? [];

        return self::renderSymbols($symbols, '');
    }

    /**
     * @param array<DocumentSymbol|SymbolInformation> $symbols
     * @psalm-capabilities read-props
     */
    private static function renderSymbols(array $symbols, string $indent): string
    {
        $lines = '';
        foreach ($symbols as $symbol) {
            if ($symbol instanceof DocumentSymbol) {
                $lines .= $indent . $symbol->kind . ' ' . $symbol->name . ' ' . self::renderRange($symbol->range)
                    . ' ' . self::renderRange($symbol->selectionRange) . "\n"
                    . self::renderSymbols($symbol->children, $indent . '  ');
            } else {
                $lines .= $symbol->kind . ' ' . $symbol->name . ' ' . self::renderRange($symbol->location->range)
                    . ($symbol->containerName === null ? '' : ' ' . $symbol->containerName) . "\n";
            }
        }

        return $lines;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function renderRange(Range $range): string
    {
        return $range->start->line . ':' . $range->start->character
            . '-' . $range->end->line . ':' . $range->end->character;
    }

    /**
     * Sends the notifications about src/a.php and src/b.php after the initialize request, by default with a 100 ms
     * debounce of changes and none of opens. Waits for the expected number of publishDiagnostics notifications, and
     * 0.5 s longer for unexpected ones, and returns the file and version of each, in order.
     *
     * @param list<array<string, mixed>> $notifications the notifications and requests
     * @param list<array<string, mixed>> $after_published sent when $published_before publications arrived
     * @param-out list<float> $times the hrtime() of each publication, in seconds
     * @param-out array<int, mixed> $responses the result of each request, by id
     * @param-out array<string, list<string>> $issue_types the issue types of the last publication of each file
     * @param array<string, string> $disk the code that follows `echo 0;` in each file on disk
     * @param-out array<string, list<int>> $severities the severities of the last publication of each file
     * @param-out array<string, list<string>> $ranges the ranges of the last publication of each file
     * @param array<string, mixed>|null $initialization_options those of the initialize request
     * @param array<string, string> $disk_writes the contents written to each path before $after_published is sent
     * @param list<string> $disk_deletes the files, or their paths outside src/, deleted from disk before $after_published is sent
     * @param array<string, string> $disk_creates the contents of the files written to disk, and reported as created,
     *                                            when $created_before publications arrived
     * @param list<array<string, mixed>>|null $after_created sent then, instead of reporting the files as created
     * @return list<array{string, ?int}>
     */
    private function publishedDiagnostics(
        array $notifications,
        int $expected,
        ?ClientConfiguration $clientConfiguration = null,
        ?array &$times = null,
        ?array &$responses = null,
        ?array &$issue_types = null,
        array $disk = [],
        array $after_published = [],
        int $published_before = 0,
        ?array &$severities = null,
        array $disk_writes = [],
        ?array $initialization_options = null,
        array $disk_deletes = [],
        array $disk_creates = [],
        int $created_before = 0,
        ?array $after_created = null,
        ?array &$ranges = null,
    ): array {
        $ranges = [];
        $times = [];
        $responses = [];
        $issue_types = [];
        $severities = [];
        $this->codebase->config->throw_exception = false;
        foreach (['a.php', 'b.php'] as $file_name) {
            $this->file_provider->registerFile(self::filePath($file_name), "<?php\necho 0;" . ($disk[$file_name] ?? ''));
        }

        if ($clientConfiguration === null) {
            $clientConfiguration = new ClientConfiguration();
            $clientConfiguration->onChangeDebounceMs = 100;
        }
        $clientConfiguration->provideDiagnostics = true;
        $clientConfiguration->provideDefinition = true;
        $clientConfiguration->provideHover = true;
        $clientConfiguration->provideCompletion = true;
        $clientConfiguration->provideSignatureHelp = true;
        $clientConfiguration->provideDocumentSymbols = true;
        $clientConfiguration->logLevel = MessageType::ERROR;

        $read = new MockProtocolStream();
        $write = new MockProtocolStream();

        $read->write(new Message(MessageBody::parseArray($this->generateInitializeRequest($initialization_options))));
        foreach ($notifications as $notification) {
            $read->write(new Message(MessageBody::parseArray($notification)));
        }

        new LanguageServer(
            $read,
            $write,
            $this->project_analyzer,
            $this->codebase,
            $clientConfiguration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );

        $published = [];
        $all_published = new DeferredFuture;
        $file_provider = $this->file_provider;
        $write->on(
            'message',
            static function (Message $message) use (
                $file_provider,
                &$published,
                &$times,
                &$responses,
                &$issue_types,
                &$severities,
                &$ranges,
                $expected,
                $all_published,
                $read,
                $after_published,
                $published_before,
                $disk_writes,
                $disk_deletes,
                $disk_creates,
                $created_before,
                $after_created,
            ): void {
                if ($message->body instanceof SuccessResponse && is_int($message->body->id)) {
                    /** @psalm-suppress MixedAssignment */
                    $responses[$message->body->id] = $message->body->result;
                    return;
                }
                if (!$message->body instanceof Notification
                    || $message->body->method !== 'textDocument/publishDiagnostics'
                ) {
                    return;
                }
                /** @var object{uri?: string, version?: ?int, diagnostics?: list<object{data?: object{type?: string}, severity?: int, range: Range}>} $params */
                $params = $message->body->params;
                $published[] = [basename($params->uri ?? ''), $params->version ?? null];
                $issue_types[basename($params->uri ?? '')] = array_map(
                    static fn(object $diagnostic): string => $diagnostic->data->type ?? '',
                    $params->diagnostics ?? [],
                );
                $severities[basename($params->uri ?? '')] = array_map(
                    static fn(object $diagnostic): int => $diagnostic->severity ?? 0,
                    $params->diagnostics ?? [],
                );
                $ranges[basename($params->uri ?? '')] = array_map(
                    static fn(object $diagnostic): string => self::renderRange(new Range(
                        new Position($diagnostic->range->start->line, $diagnostic->range->start->character),
                        new Position($diagnostic->range->end->line, $diagnostic->range->end->character),
                    )),
                    $params->diagnostics ?? [],
                );
                $times[] = (float) hrtime(true) / 1e9;
                if (count($published) === $published_before) {
                    foreach ($disk_writes as $path => $contents) {
                        file_put_contents($path, $contents);
                    }
                    foreach ($disk_deletes as $file_name) {
                        $file_provider->deleteFile(
                            str_contains($file_name, DIRECTORY_SEPARATOR) ? $file_name : self::filePath($file_name),
                        );
                    }
                    foreach ($after_published as $notification) {
                        $read->write(new Message(MessageBody::parseArray($notification)));
                    }
                }
                if (count($published) === $created_before) {
                    foreach ($disk_creates as $file_name => $contents) {
                        $file_provider->registerFile(self::filePath($file_name), $contents);
                        if ($after_created !== null) {
                            continue;
                        }
                        $read->write(new Message(MessageBody::parseArray([
                            'method' => 'workspace/didChangeWatchedFiles',
                            'params' => ['changes' => [
                                ['uri' => self::fileUri($file_name), 'type' => FileChangeType::CREATED],
                            ]],
                        ])));
                    }
                    foreach ($after_created ?? [] as $notification) {
                        $read->write(new Message(MessageBody::parseArray($notification)));
                    }
                }
                if (count($published) === $expected && !$all_published->isComplete()) {
                    $all_published->complete(null);
                }
            },
        );

        // a referenced timer, so that missing publications fail the test instead of ending the event loop
        $timeout = EventLoop::delay(30, static fn() => $all_published->complete(null));
        $all_published->getFuture()->await();
        EventLoop::cancel($timeout);
        if (count($published) < $expected) {
            $this->fail(
                "Expected $expected diagnostics publications, got " . count($published) . ': '
                . json_encode($published, JSON_THROW_ON_ERROR),
            );
        }
        self::waitForUnexpectedEvents(0.5);

        return $published;
    }

    /**
     * Lets the server handle what it has scheduled or waits for, for at most the time: the notifications and the
     * assertions of the handlers come in that time, and nothing can come once the loop has no timer and no stream to
     * wait for.
     */
    private static function waitForUnexpectedEvents(float $seconds): void
    {
        $end = hrtime(true) + (int) ($seconds * 1e9);
        for ($quiet = 0; $quiet < 2 && hrtime(true) < $end;) {
            delay(0.01);
            $quiet = self::hasPendingCallbacks() ? 0 : $quiet + 1;
        }
    }

    private static function hasPendingCallbacks(): bool
    {
        foreach (EventLoop::getIdentifiers() as $id) {
            if (EventLoop::isEnabled($id)
                && EventLoop::isReferenced($id)
                && EventLoop::getType($id) !== CallbackType::Signal
            ) {
                return true;
            }
        }

        return false;
    }

    private static function filePath(string $file_name): string
    {
        return (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $file_name;
    }

    private static function fileUri(string $file_name): string
    {
        return self::pathUri(self::filePath($file_name));
    }

    /**
     * @psalm-pure
     */
    private static function pathUri(string $path): string
    {
        return 'file:///' . ltrim(str_replace('\\', '/', $path), '/');
    }

    /**
     * Creates a composer.lock in a directory of its own, outside the project, and makes it that of the project
     */
    private function createComposerLock(): string
    {
        $base_dir = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . uniqid('psalm-composer-lock');
        $lock_file = $base_dir . DIRECTORY_SEPARATOR . 'composer.lock';
        mkdir($base_dir);
        file_put_contents($lock_file, '{}');
        $this->codebase->config->base_dir = $base_dir;

        return $lock_file;
    }

    /**
     * @return array<string, mixed>
     */
    private function didChange(string $file_name, int $version, string $text = ''): array
    {
        return [
            'method' => 'textDocument/didChange',
            'params' => [
                'textDocument' => [
                    'uri' => self::fileUri($file_name),
                    'version' => $version,
                ],
                'contentChanges' => [['range' => null, 'rangeLength' => null, 'text' => "<?php\necho $version;$text"]],
            ],
        ];
    }

    /**
     * @param array{line: int, character: int}|null $position
     * @return array<string, mixed>
     */
    private function request(int $id, string $method, string $file_name, ?array $position = null): array
    {
        $params = ['textDocument' => ['uri' => self::fileUri($file_name)]];
        if ($position !== null) {
            $params['position'] = $position;
        }

        return ['id' => $id, 'method' => $method, 'params' => $params];
    }

    /**
     * @return array<string, mixed>
     */
    private function didOpen(string $file_name, int $version, string $text = ''): array
    {
        return [
            'method' => 'textDocument/didOpen',
            'params' => [
                'textDocument' => [
                    'uri' => self::fileUri($file_name),
                    'languageId' => 'php',
                    'version' => $version,
                    'text' => "<?php\necho $version;$text",
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function didSave(string $file_name, int $version, string $text): array
    {
        return [
            'method' => 'textDocument/didSave',
            'params' => [
                'textDocument' => ['uri' => self::fileUri($file_name)],
                'text' => "<?php\necho $version;$text",
            ],
        ];
    }

    /**
     * @param FileChangeType::* $type
     * @return array<string, mixed>
     */
    private function didChangeWatchedFile(string $file_name, int $type): array
    {
        return [
            'method' => 'workspace/didChangeWatchedFiles',
            'params' => ['changes' => [['uri' => self::fileUri($file_name), 'type' => $type]]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function didClose(string $file_name): array
    {
        return [
            'method' => 'textDocument/didClose',
            'params' => [
                'textDocument' => ['uri' => self::fileUri($file_name)],
            ],
        ];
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

        $this->assertCount(0, $issues);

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

        $this->assertCount(0, $issues);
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

    /**
     * @param ?array<string, mixed> $initialization_options
     */
    private function generateInitializeRequest(?array $initialization_options = null): array
    {
        $request = [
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

        if ($initialization_options !== null) {
            $request['params']['initializationOptions'] = $initialization_options;
        }

        return $request;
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
