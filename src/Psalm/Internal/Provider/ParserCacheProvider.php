<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use PhpParser;
use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;

use function array_map;
use function filemtime;
use function hash;

use const DIRECTORY_SEPARATOR;

/** @internal */
final class ParserCacheProvider
{
    private const PARSER_CACHE_DIRECTORY = 'php-parser';

    /** Changing what an entry holds requires changing this */
    private const FORMAT_VERSION = '2';

    /**
     * The statements of a file, the raw message and attributes of each error the parser recovered from, which
     * are stored rather than the exceptions, as those carry their stack trace, and the contents they were parsed
     * from, which only the diff of the next version of the file reads. The hash of an entry is the xxh128 of
     * those contents.
     *
     * @var Cache<array{list<PhpParser\Node\Stmt>, list<array{string, array<string, mixed>}>, string}>
     */
    private readonly Cache $stmtCache;

    public function __construct(Config $config, string $composerLock, CacheMode $mode = CacheMode::Persistent)
    {
        $deps = [
            $composerLock,
            PHP_PARSER_VERSION,
            (string) filemtime(__DIR__.DIRECTORY_SEPARATOR.'StatementsProvider.php'),
            self::FORMAT_VERSION,
        ];

        $this->stmtCache = new Cache($config, self::PARSER_CACHE_DIRECTORY, $deps, $mode);
    }

    public function consolidate(): void
    {
        $this->stmtCache->consolidate();
    }

    /**
     * @param string|null $file_contents the contents the statements must have been parsed from, or null for any
     * @return array{list<PhpParser\Node\Stmt>, list<PhpParser\Error>}|null
     */
    public function loadStatementsFromCache(
        string $file_path,
        ?string $file_contents,
    ): ?array {
        $item = $this->stmtCache->getItem(
            $file_path,
            $file_contents === null ? null : self::hashContents($file_contents),
        );

        if ($item === null) {
            return null;
        }

        return [$item[0], self::toErrors($item[1])];
    }

    /**
     * The cached statements of a file whatever contents they were parsed from, with those contents
     *
     * @return array{list<PhpParser\Node\Stmt>, list<PhpParser\Error>, string}|null
     */
    public function loadPreviousStatements(string $file_path): ?array
    {
        $hash = $this->getHash($file_path);
        $item = $hash === null ? null : $this->stmtCache->getItem($file_path, $hash);

        if ($item === null) {
            return null;
        }

        return [$item[0], self::toErrors($item[1]), $item[2]];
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

    /** The xxh128 of the contents the cached statements of the file were parsed from */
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
            return $hash !== self::hashContents($file_contents);
        }

        return $this->stmtCache->hasItem($file_path);
    }

    /**
     * @param  list<PhpParser\Node\Stmt>        $stmts
     * @param  list<PhpParser\Error>            $parse_errors
     */
    public function saveStatementsToCache(
        string $file_path,
        string $file_contents,
        array $stmts,
        array $parse_errors,
    ): void {
        $this->stmtCache->saveItem(
            $file_path,
            [
                $stmts,
                array_map(
                    static fn(PhpParser\Error $error): array => [$error->getRawMessage(), $error->getAttributes()],
                    $parse_errors,
                ),
                $file_contents,
            ],
            self::hashContents($file_contents),
        );
    }

    /** @psalm-pure */
    private static function hashContents(string $file_contents): string
    {
        return hash('xxh128', $file_contents);
    }

    /**
     * @param list<array{string, array<string, mixed>}> $errors
     * @return list<PhpParser\Error>
     */
    private static function toErrors(array $errors): array
    {
        return array_map(
            static fn(array $error): PhpParser\Error => new PhpParser\Error($error[0], $error[1]),
            $errors,
        );
    }
}
