<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use PhpParser;
use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;

use function array_map;
use function dirname;

use const DIRECTORY_SEPARATOR;

/** @internal */
class ParserCacheProvider
{
    private const PARSER_CACHE_DIRECTORY = 'php-parser';

    private const LIBRARY_STUBS_CACHE_DIRECTORY = 'library-stubs';

    /**
     * Statements nesting deeper are not kept: serializing them can exhaust the 2 MiB stack of a fiber, and
     * unserializing them can exceed unserialize_max_depth (#11967)
     */
    private const MAX_CACHED_NESTING = 256;

    /**
     * The statements of a file (null if they nest too deep to be kept), and the raw message and attributes of each
     * error the parser recovered from, which are stored rather than the exceptions, as those carry their stack trace
     *
     * @var Cache<array{list<PhpParser\Node\Stmt>|null, list<array{string, array<string, mixed>}>}>
     */
    private readonly Cache $stmtCache;

    /**
     * The class-likes and functions each library stub declares, by stub directory (see Config::getLibraryStubs())
     *
     * @var Cache<array<string, array{list<string>, list<lowercase-string>}>>|null
     */
    private ?Cache $libraryStubCache = null;

    /**
     * @param bool $keep_statements_on_disk a process that compares files with their previous contents needs it. For the
     *     others it isn't worth the disk space: parsing every file takes about 2 % of the CPU time of a run.
     */
    public function __construct(
        private readonly Config $config,
        private readonly CacheMode $mode = CacheMode::Persistent,
        bool $keep_statements_on_disk = true,
    ) {
        // the statements of a file depend on its contents, the parser and the PHP version (see Config::computeHash()),
        // not on the installed packages
        $deps = [
            PHP_PARSER_VERSION,
            ...Cache::hashFiles([__DIR__ . DIRECTORY_SEPARATOR . 'StatementsProvider.php']),
        ];

        $this->stmtCache = new Cache(
            $config,
            self::PARSER_CACHE_DIRECTORY,
            $deps,
            $keep_statements_on_disk ? $mode : CacheMode::Memory,
        );
    }

    /**
     * @return array<string, array{list<string>, list<lowercase-string>}>|null
     */
    public function loadLibraryStubIndex(string $dir, string $hash): ?array
    {
        return $this->getLibraryStubCache()->getItem($dir, $hash);
    }

    /**
     * @param array<string, array{list<string>, list<lowercase-string>}> $index
     */
    public function saveLibraryStubIndex(string $dir, string $hash, array $index): void
    {
        $this->getLibraryStubCache()->saveItem($dir, $index, $hash);
    }

    /**
     * @return Cache<array<string, array{list<string>, list<lowercase-string>}>>
     */
    private function getLibraryStubCache(): Cache
    {
        return $this->libraryStubCache ??= new Cache(
            $this->config,
            self::LIBRARY_STUBS_CACHE_DIRECTORY,
            // an index another version of Config::getLibraryStubs() made is not read
            [PHP_PARSER_VERSION, ...Cache::hashFiles([dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Config.php'])],
            $this->mode,
        );
    }

    /**
     * @return array{list<PhpParser\Node\Stmt>|null, list<PhpParser\Error>}|null the statements are null if they
     *     nest too deep for the cache to keep them
     */
    public function loadStatementsFromCache(
        string $file_path,
        ?string $file_content_hash,
    ): ?array {
        $item = $this->stmtCache->getItem($file_path, $file_content_hash);

        if ($item === null) {
            return null;
        }

        return [
            $item[0],
            array_map(
                static fn(array $error): PhpParser\Error => new PhpParser\Error($error[0], $error[1]),
                $item[1],
            ),
        ];
    }

    /**
     * Drops the statements of a file from memory. A persistent cache reads them again from disk, the memory one
     * parses the file again.
     *
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function evictStatements(string $file_path): void
    {
        $this->stmtCache->evictItem($file_path);
    }

    /**
     * Does evictStatements() for every file whose statements are in memory and not packed
     *
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function evictAllStatements(): void
    {
        $this->stmtCache->evictAll();
    }

    /**
     * Keeps the statements of a file in memory only serialized until they are read again (see Cache::packItem())
     */
    public function packStatements(string $file_path): void
    {
        $this->stmtCache->packItem($file_path);
    }

    /**
     * Unserializes the packed statements of a file, for the reads of its analysis to share them
     */
    public function unpackStatements(string $file_path): void
    {
        $this->stmtCache->unpackItem($file_path);
    }

    public function getHash(string $file_path): ?string
    {
        return $this->stmtCache->getHash($file_path);
    }

    /**
     * Whether the cached statements of a file were parsed from other contents. A file that was never cached has
     * nothing to be stale. One with cached statements but no usable stored hash can no longer be trusted.
     */
    public function hasChanged(string $file_path, string $file_contents): bool
    {
        $hash = $this->getHash($file_path);
        if ($hash !== null) {
            return $hash !== $file_contents;
        }

        return $this->stmtCache->hasItem($file_path);
    }

    /**
     * @param  list<PhpParser\Node\Stmt>        $stmts
     * @param  list<PhpParser\Error>            $parse_errors
     */
    public function saveStatementsToCache(
        string $file_path,
        string $file_content_hash,
        array $stmts,
        array $parse_errors,
    ): void {
        $this->stmtCache->saveItem(
            $file_path,
            [
                StatementsProvider::isNestedDeeperThan($stmts, self::MAX_CACHED_NESTING) ? null : $stmts,
                array_map(
                    static fn(PhpParser\Error $error): array => [$error->getRawMessage(), $error->getAttributes()],
                    $parse_errors,
                ),
            ],
            $file_content_hash,
        );
    }
}
