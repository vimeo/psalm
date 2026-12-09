<?php

declare(strict_types=1);

namespace Psalm\Tests\LanguageServer;

use LanguageServerProtocol\TextDocumentIdentifier;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\LanguageServer\ClientConfiguration;
use Psalm\Internal\LanguageServer\LanguageServer;
use Psalm\Internal\LanguageServer\PathMapper;
use Psalm\Internal\LanguageServer\Progress;
use Psalm\Internal\LanguageServer\Server\TextDocument;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\Tests\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function file_exists;
use function getcwd;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

/**
 * The language server analyses only the files open in the editor, so it keeps in memory only their statements
 */
final class ScannedStatementsTest extends TestCase
{
    private const OPEN_CONTENTS = '<?php class A { public function foo(): void {} }';

    private const CLOSED_CONTENTS = '<?php class B { public function bar(): void {} }';

    private string $cache_dir = '';

    private string $open_file = '';

    private string $closed_file = '';

    private ParserCacheProvider $parser_cache;

    #[DataProvider('provideModes')]
    public function testScanKeepsTheStatementsOfAFileThatIsNotOpenOnlyOnDisk(
        bool $language_server,
        CacheMode $mode,
        bool $kept_in_memory,
    ): void {
        try {
            $this->scan($language_server, $mode);

            $this->deleteCacheDirectory();

            $this->assertNotNull($this->parser_cache->loadStatementsFromCache($this->open_file, self::OPEN_CONTENTS));
            $this->assertSame(
                $kept_in_memory,
                $this->parser_cache->loadStatementsFromCache($this->closed_file, self::CLOSED_CONTENTS) !== null,
            );
        } finally {
            $this->deleteCacheDirectory();
        }
    }

    /**
     * @return iterable<string, array{bool, CacheMode, bool}>
     * @psalm-pure
     */
    public static function provideModes(): iterable
    {
        yield 'language server' => [true, CacheMode::Persistent, false];
        // the array is the only copy: it tells whether the file changed, and is the base of the diff with its next
        // version
        yield 'language server, in memory' => [true, CacheMode::Memory, true];
        yield 'language server, read-only cache' => [true, CacheMode::ReadOnly, true];
        // the command line analyses the file next
        yield 'command line' => [false, CacheMode::Persistent, true];
    }

    public function testClosingAFileKeepsItsStatementsOnlyOnDisk(): void
    {
        try {
            $this->scan(true, CacheMode::Persistent);

            $server = $this->getServer();
            (new TextDocument($server, $this->project_analyzer->getCodebase()))
                ->didClose(new TextDocumentIdentifier($server->pathToUri($this->open_file)));
            $this->deleteCacheDirectory();

            $this->assertNull($this->parser_cache->loadStatementsFromCache($this->open_file, self::OPEN_CONTENTS));
        } finally {
            $this->deleteCacheDirectory();
        }
    }

    public function testAChangeOfAFileThatIsNotOpenIsDiffedWithItsStatementsOnDisk(): void
    {
        try {
            $this->scan(true, CacheMode::Persistent);

            $this->assertFalse($this->parser_cache->hasChanged($this->closed_file, self::CLOSED_CONTENTS));

            $changed_contents = '<?php class B { public function bar(): int { return 1; } }';
            $this->file_provider->setContents($this->closed_file, $changed_contents);

            $this->assertTrue($this->parser_cache->hasChanged($this->closed_file, $changed_contents));

            $codebase = $this->project_analyzer->getCodebase();
            $codebase->reloadFiles($this->project_analyzer, [$this->closed_file]);

            $this->assertSame(
                ['b::bar' => true],
                $codebase->statements_provider->getChangedMembers()[$this->closed_file] ?? null,
            );
        } finally {
            $this->deleteCacheDirectory();
        }
    }

    private function scan(bool $language_server, CacheMode $mode): void
    {
        $this->cache_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-scanned-stmts-', true);
        $this->testConfig->cache_directory = $this->cache_dir;

        RuntimeCaches::clearAll();

        $this->parser_cache = new ParserCacheProvider($this->testConfig, '', $mode);
        $this->project_analyzer = new ProjectAnalyzer(
            $this->testConfig,
            new Providers($this->file_provider, $this->parser_cache),
        );
        $this->project_analyzer->setPhpVersion('7.4', 'tests');

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->language_server = $language_server;
        $codebase->diff_methods = $language_server;

        $this->open_file = self::$src_dir_path . 'a.php';
        $this->closed_file = self::$src_dir_path . 'b.php';
        $this->addFile($this->open_file, self::OPEN_CONTENTS);
        $this->addFile($this->closed_file, self::CLOSED_CONTENTS);
        $this->file_provider->openFile($this->open_file);

        $codebase->addFilesToAnalyze([
            $this->open_file => $this->open_file,
            $this->closed_file => $this->closed_file,
        ]);
        $codebase->scanFiles();
    }

    private function getServer(): LanguageServer
    {
        $clientConfiguration = new ClientConfiguration();
        $clientConfiguration->logLevel = null;

        return new LanguageServer(
            new MockProtocolStream(),
            new MockProtocolStream(),
            $this->project_analyzer,
            $this->project_analyzer->getCodebase(),
            $clientConfiguration,
            new Progress,
            new PathMapper((string) getcwd(), (string) getcwd()),
        );
    }

    private function deleteCacheDirectory(): void
    {
        if ($this->cache_dir === '' || !file_exists($this->cache_dir)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->cache_dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        // Best effort: Cache holds its lock file open, which Windows refuses to delete
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }

        @rmdir($this->cache_dir);
    }
}
