<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Provider;

use Override;
use PhpParser\Error;
use PhpParser\Node\Stmt;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\ParserCacheProvider;

use function serialize;
use function str_ends_with;
use function unserialize;

final class FakeParserCacheProvider extends ParserCacheProvider
{
    /**
     * The contents each stub file was parsed from, which every test case parses again, by the analysed PHP version
     * they were parsed for
     *
     * @var array<string, string>
     */
    private static array $stub_contents = [];

    /**
     * The serialized statements and parse errors of each stub file, by the same keys
     *
     * @var array<string, array{string, list<Error>}>
     */
    private static array $stub_statements = [];

    public function __construct()
    {
    }

    #[Override]
    public function loadStatementsFromCache(string $file_path, ?string $file_content_hash): ?array
    {
        $key = self::getKey($file_path);
        if (!isset(self::$stub_statements[$key]) || self::$stub_contents[$key] !== $file_content_hash) {
            return null;
        }

        /** @var list<Stmt> $stmts */
        $stmts = unserialize(self::$stub_statements[$key][0]);

        return [$stmts, self::$stub_statements[$key][1]];
    }

    #[Override]
    public function saveStatementsToCache(
        string $file_path,
        string $file_content_hash,
        array $stmts,
        array $parse_errors,
    ): void {
        if (str_ends_with($file_path, '.phpstub')) {
            $key = self::getKey($file_path);
            self::$stub_contents[$key] = $file_content_hash;
            self::$stub_statements[$key] = [serialize($stmts), $parse_errors];
        }
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function loadLibraryStubIndex(string $dir, string $hash): ?array
    {
        return null;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function saveLibraryStubIndex(string $dir, string $hash, array $index): void
    {
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function evictStatements(string $file_path): void
    {
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function packStatements(string $file_path): void
    {
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function unpackStatements(string $file_path): void
    {
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function evictAllStatements(): void
    {
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getHash(string $file_path): ?string
    {
        return null;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function hasChanged(string $file_path, string $file_contents): bool
    {
        return false;
    }

    /**
     * The parser follows the analysed PHP version (StatementsProvider::parseStatements()), so the statements do too
     *
     * @psalm-capabilities read-props
     */
    private static function getKey(string $file_path): string
    {
        return ProjectAnalyzer::getInstance()->getCodebase()->analysis_php_version_id . ':' . $file_path;
    }
}
