<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Override;
use PhpParser;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\PhpVersion;
use Psalm\CodeLocation\ParseErrorLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Diff\FileDiffer;
use Psalm\Internal\Diff\FileStatementsDiffer;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\Fork\IgbinarySerializer;
use Psalm\Internal\Perf;
use Psalm\Internal\PhpVisitor\CloningVisitor;
use Psalm\Internal\PhpVisitor\PartialApplicationVisitor;
use Psalm\Internal\PhpVisitor\PartialParserVisitor;
use Psalm\Internal\PhpVisitor\SimpleNameResolver;
use Psalm\Issue\ParseError;
use Psalm\IssueBuffer;
use Psalm\Progress\Progress;
use Psalm\Progress\VoidProgress;
use Throwable;

use function abs;
use function array_fill_keys;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function hash;
use function ini_set;
use function max;
use function serialize;
use function str_starts_with;
use function strlen;
use function unserialize;

/**
 * @internal
 */
final class StatementsProvider
{
    /**
     * @var array<string, array<string, bool>>
     */
    private array $unchanged_signature_members = [];

    /**
     * @var array<string, array<string, bool>>
     */
    private array $changed_members = [];

    /**
     * @var array<string, bool>
     */
    private array $errors = [];

    /**
     * @var array<string, array<int, array{int, int, int, int}>>
     */
    private array $diff_map = [];

    /**
     * @var array<string, array<int, array{int, int}>>
     */
    private array $deletion_ranges = [];

    /**
     * The statements of vendor files, which the parser cache doesn't keep, by path: the PHP version and the hash of
     * the contents they were parsed from, and from the second request on the serialized statements
     *
     * @var array<string, array{array{int, string}, ?string}>
     */
    private array $vendor_statements = [];

    /**
     * Statements nesting deeper are not kept, as (un)serializing them could exhaust a small stack; vendor code
     * hardly ever nests more than 32 levels
     */
    private const MAX_KEPT_NESTING = 128;

    /**
     * May be ahead of the newest version php-parser supports: Psalm reads some of the newer syntax itself
     */
    private const NEWEST_PHP_VERSION_ID = 8_06_00;

    /** @var array<int, Parser> */
    private static array $parsers = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly FileProvider $file_provider,
        public ?ParserCacheProvider $parser_cache_provider = null,
    ) {
    }

    /**
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function evictStatements(string $file_path): void
    {
        $this->parser_cache_provider?->evictStatements($file_path);
    }

    /**
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function evictAllStatements(): void
    {
        $this->parser_cache_provider?->evictAllStatements();
    }

    public function packStatements(string $file_path): void
    {
        $this->parser_cache_provider?->packStatements($file_path);
    }

    public function unpackStatements(string $file_path): void
    {
        $this->parser_cache_provider?->unpackStatements($file_path);
    }

    /**
     * @return list<Stmt>
     */
    public function getStatementsForFile(
        string $file_path,
        int $analysis_php_version_id,
        bool $do_diff,
        ?Progress $progress = null,
        bool $is_stub_file = false,
        bool $is_library_file = false,
        bool $is_user_stub = false,
    ): array {
        unset($this->errors[$file_path]);

        $analysed_php_version_id = $analysis_php_version_id;

        $is_read_in_newest_version = $is_stub_file || $is_library_file;

        if ($is_read_in_newest_version) {
            $analysis_php_version_id = self::getPhpVersionIdOfStubs($analysis_php_version_id);
        }

        if ($progress === null) {
            $progress = new VoidProgress();
        }

        $file_contents = $this->file_provider->getContents($file_path);

        $config = Config::getInstance();

        // stubs are parsed again on every run, so they go to the parser cache even from a vendor directory
        if (!$this->parser_cache_provider
            || (!$is_stub_file
                && $config->isLibraryFile($file_path))
        ) {
            // ProjectAnalyzer::getMethodMutations() asks for the same vendor parent classes over and over. Without a
            // parser cache provider every project file comes this way too, and keeping all of them is what made the
            // former StatementsVolatileCache use 8GB+ (#9899).
            $parsed_from = $this->parser_cache_provider
                ? [$analysis_php_version_id, hash('xxh128', $file_contents)]
                : null;
            [$kept_parsed_from, $kept_statements] = $this->vendor_statements[$file_path] ?? [null, null];

            if ($kept_statements !== null && $kept_parsed_from === $parsed_from) {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::parserCacheHit();
                }

                return self::unserializeStatements($kept_statements);
            }

            $progress->debug('Parsing ' . $file_path . " because we cannot use cache\n");

            $parse_errors = [];

            $stmts = self::parseFile(
                $file_contents,
                $analysed_php_version_id,
                $is_read_in_newest_version,
                $parse_errors,
            );

            if (Perf\Collector::$enabled) {
                Perf\Collector::parsed();
            }

            self::reportParseErrors($parse_errors, $file_contents, $file_path, $is_user_stub);

            // most vendor files are only requested by the scanner, so they are kept from their second request on
            if ($parsed_from !== null && $parse_errors === []) {
                $this->vendor_statements[$file_path] = [
                    $parsed_from,
                    $kept_parsed_from === $parsed_from && !self::isNestedDeeperThan($stmts, self::MAX_KEPT_NESTING)
                        ? self::serializeStatements($stmts)
                        : null,
                ];
            }

            return $stmts;
        }

        $cached = $this->loadCachedStatements($file_path, $file_contents, $analysis_php_version_id);

        if ($cached !== null) {
            return $this->useCachedStatements(
                $file_path,
                $file_contents,
                $cached[0],
                $cached[1],
                $is_user_stub,
            );
        }

        $progress->debug("Parsing $file_path because the cache is absent or outdated\n");

        $existing_statements = null;
        $existing_file_contents = null;
        $existing_statements_copy = null;
        $existing_errors = [];
        $file_changes = null;
        if ($do_diff) {
            $existing_file_contents = $this->parser_cache_provider->getHash($file_path);

            $existing = $this->loadCachedStatements(
                $file_path,
                $existing_file_contents,
                $analysis_php_version_id,
            );

            [$existing_statements, $existing_errors] = $existing ?? [null, []];

            // Race condition, another thread wrote the same data we already have
            if ($existing_file_contents === $file_contents && $existing !== null) {
                return $this->useCachedStatements(
                    $file_path,
                    $file_contents,
                    $existing[0],
                    $existing[1],
                    $is_user_stub,
                );
            }

            if ($existing_statements !== null && $existing_file_contents !== null) {
                if (abs(strlen($existing_file_contents) - strlen($file_contents)) >= 5_000) {
                    Perf\Collector::cap('parser.partial_reparse_size');
                } else {
                    $file_changes = FileDiffer::getDiff($existing_file_contents, $file_contents);

                    if ($file_changes !== null && count($file_changes) < 10) {
                        $traverser = new PhpParser\NodeTraverser;
                        $traverser->addVisitor(new CloningVisitor);
                        // performs a deep clone
                        /** @var list<PhpParser\Node\Stmt> */
                        $existing_statements_copy = $traverser->traverse($existing_statements);
                    } else {
                        Perf\Collector::cap('parser.partial_reparse_changes');
                        $file_changes = null;
                    }
                }
            }
        }

        $parse_errors = [];

        $stmts = self::parseStatements(
            $file_contents,
            $analysis_php_version_id,
            $parse_errors,
            $existing_statements_copy,
            $file_changes,
            $existing_errors,
        );

        if ($is_read_in_newest_version) {
            $stmts = self::parseStubInAnalysedVersion(
                $file_contents,
                $analysed_php_version_id,
                $analysis_php_version_id,
                $stmts,
                $parse_errors,
            );
        }

        if (Perf\Collector::$enabled) {
            Perf\Collector::parsed();
        }

        self::reportParseErrors($parse_errors, $file_contents, $file_path, $is_user_stub);

        if ($existing_file_contents !== null && $existing_statements !== null && ($parse_errors === [] || $stmts)) {
            [, $unchanged_signature_members, $changed_members, $diff_map, $deletion_ranges]
                = FileStatementsDiffer::diff(
                    $existing_statements,
                    $stmts,
                    $existing_file_contents,
                    $file_contents,
                );

            $unchanged_signature_members = array_fill_keys($unchanged_signature_members, true);

            $file_path_hash = hash('xxh3', $file_path);

            $changed_members = array_map(
                static function (string $key) use ($file_path_hash): string {
                    if (str_starts_with($key, 'use:')) {
                        return $key . ':' . $file_path_hash;
                    }

                    return $key;
                },
                $changed_members,
            );

            $changed_members = array_fill_keys($changed_members, true);

            // the file can be parsed again before the analysis, which has to analyse what each diff found
            $this->unchanged_signature_members[$file_path] = array_merge(
                $this->unchanged_signature_members[$file_path] ?? [],
                $unchanged_signature_members,
            );

            $this->changed_members[$file_path] = array_merge(
                $this->changed_members[$file_path] ?? [],
                $changed_members,
            );

            $this->diff_map[$file_path] = $diff_map;
            $this->deletion_ranges[$file_path] = $deletion_ranges;
        } elseif ($parse_errors !== [] && !$stmts) {
            $this->errors[$file_path] = true;
        }

        $this->parser_cache_provider->saveStatementsToCache($file_path, $file_contents, $stmts, $parse_errors);

        return $stmts;
    }

    /**
     * @return array<string, array<string, bool>>
     */
    public function getChangedMembers(): array
    {
        return $this->changed_members;
    }

    /**
     * @param array<string, array<string, bool>> $more_changed_members
     * @psalm-external-mutation-free
     */
    public function addChangedMembers(array $more_changed_members): void
    {
        $this->changed_members = [...$more_changed_members, ...$this->changed_members];
    }

    /**
     * @return array<string, array<string, bool>>
     */
    public function getUnchangedSignatureMembers(): array
    {
        return $this->unchanged_signature_members;
    }

    /**
     * @param array<string, array<string, bool>> $more_unchanged_members
     * @psalm-external-mutation-free
     */
    public function addUnchangedSignatureMembers(array $more_unchanged_members): void
    {
        $this->unchanged_signature_members = [...$more_unchanged_members, ...$this->unchanged_signature_members];
    }

    /**
     * @return array<string, bool>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * @param array<string, bool> $errors
     * @psalm-external-mutation-free
     */
    public function addErrors(array $errors): void
    {
        $this->errors += $errors;
    }

    /**
     * Keeps the diff of a file that was parsed since the last analysis, as its statements can be read several times
     *
     * @psalm-external-mutation-free
     */
    public function setUnchangedFile(string $file_path): void
    {
        $this->diff_map[$file_path] ??= [];
        $this->deletion_ranges[$file_path] ??= [];
    }

    /**
     * @return array<string, array<int, array{int, int, int, int}>>
     */
    public function getDiffMap(): array
    {
        return $this->diff_map;
    }

    /**
     * @return array<string, array<int, array{int, int}>>
     */
    public function getDeletionRanges(): array
    {
        return $this->deletion_ranges;
    }

    /**
     * @param array<string, array<int, array{int, int, int, int}>> $diff_map
     * @psalm-external-mutation-free
     */
    public function addDiffMap(array $diff_map): void
    {
        $this->diff_map = [...$diff_map, ...$this->diff_map];
    }

    /**
     * @param array<string, array<int, array{int, int}>> $deletion_ranges
     * @psalm-external-mutation-free
     */
    public function addDeletionRanges(array $deletion_ranges): void
    {
        $this->deletion_ranges = [...$deletion_ranges, ...$this->deletion_ranges];
    }

    /**
     * @psalm-external-mutation-free
     */
    public function resetDiffs(): void
    {
        $this->changed_members = [];
        $this->unchanged_signature_members = [];
        $this->diff_map = [];
        $this->deletion_ranges = [];
    }

    /**
     * @param  list<PhpParser\Error>|null $parse_errors the errors the parser recovered from,
     *     and the compile errors found while resolving names (e.g. a duplicate import)
     * @param-out list<PhpParser\Error> $parse_errors
     * @param  list<Stmt> $existing_statements
     * @param  list<array{int, int, int, int, int}> $file_changes
     * @param  list<PhpParser\Error> $existing_errors the parse errors of the existing contents
     * @return list<Stmt>
     */
    public static function parseStatements(
        string  $file_contents,
        int     $analysis_php_version_id,
        ?array  &$parse_errors = null,
        ?array  $existing_statements = null,
        ?array  $file_changes = null,
        array   $existing_errors = [],
    ): array {
        if (!isset(self::$parsers[$analysis_php_version_id])) {
            $major_version = Codebase::transformPhpVersionId($analysis_php_version_id, 10_000);
            $minor_version = Codebase::transformPhpVersionId($analysis_php_version_id % 10_000, 100);
            $php_version = PhpVersion::fromComponents($major_version, $minor_version);
            self::$parsers[$analysis_php_version_id] = (new PhpParser\ParserFactory())->createForVersion($php_version);
        }

        $parser = self::$parsers[$analysis_php_version_id];

        $stmts = null;

        $error_handler = new Collecting();

        if ($existing_statements !== null
            && $existing_statements !== []
            && $file_changes !== null
            && $file_changes !== []
        ) {
            $clashing_traverser = new PhpParser\NodeTraverser;
            $offset_analyzer = new PartialParserVisitor(
                $parser,
                $error_handler,
                $file_changes,
                $file_contents,
            );
            $clashing_traverser->addVisitor($offset_analyzer);
            $clashing_traverser->traverse($existing_statements);

            if ($offset_analyzer->mustRescan()) {
                // those of the methods parsed again until then, which the parser finds again
                $error_handler->clearErrors();
            } else {
                $stmts = $existing_statements;
            }
        }

        $used_cached_statements = $stmts !== null;

        if ($stmts === null) {
            try {
                $stmts = $parser->parse($file_contents, $error_handler) ?: [];
            } catch (Throwable) {
                $stmts = [];

                // hope this got caught below
            }
        }

        $resolving_traverser = new PhpParser\NodeTraverser;
        $name_resolver = new SimpleNameResolver(
            $error_handler,
            $used_cached_statements ? $file_changes : [],
        );
        $resolving_traverser->addVisitor($name_resolver);
        $resolving_traverser->addVisitor(new PartialApplicationVisitor());
        $resolving_traverser->traverse($stmts);

        $parse_errors = array_values($error_handler->getErrors());

        // the partial reparse can't tell which errors of the existing contents are still there
        if ($used_cached_statements && $existing_errors !== []) {
            self::parseStatements($file_contents, $analysis_php_version_id, $parse_errors);
        }

        return $stmts;
    }

    /**
     * @return array{list<Stmt>, list<PhpParser\Error>}|null
     */
    private function loadCachedStatements(
        string $file_path,
        ?string $file_contents,
        int $analysis_php_version_id,
    ): ?array {
        $cached = $this->parser_cache_provider?->loadStatementsFromCache($file_path, $file_contents);

        if ($cached === null) {
            return null;
        }

        [$stmts, $parse_errors] = $cached;

        if ($stmts === null) {
            if ($file_contents === null) {
                return null;
            }

            // the cache doesn't keep statements that nest too deep
            $parse_errors = [];
            $stmts = self::parseStatements($file_contents, $analysis_php_version_id, $parse_errors);
        }

        return [$stmts, $parse_errors];
    }

    /**
     * @param list<Stmt> $stmts
     * @param list<PhpParser\Error> $parse_errors
     * @return list<Stmt>
     */
    private function useCachedStatements(
        string $file_path,
        string $file_contents,
        array $stmts,
        array $parse_errors,
        bool $is_user_stub,
    ): array {
        if (Perf\Collector::$enabled) {
            Perf\Collector::parserCacheHit();
        }

        self::reportParseErrors($parse_errors, $file_contents, $file_path, $is_user_stub);

        if ($parse_errors !== [] && !$stmts) {
            $this->errors[$file_path] = true;
        }

        $this->setUnchangedFile($file_path);

        return $stmts;
    }

    /**
     * The parse errors of a file are reported on every run, as the issue cache never stores ParseError
     *
     * @param list<PhpParser\Error> $parse_errors
     */
    private static function reportParseErrors(
        array $parse_errors,
        string $file_contents,
        string $file_path,
        bool $is_user_stub,
    ): void {
        if ($parse_errors === []) {
            return;
        }

        FileManipulationBuffer::addFileWithParseError($file_path);

        $config = Config::getInstance();

        foreach ($parse_errors as $error) {
            if ($error->hasColumnInfo()) {
                $issue = new ParseError(
                    $error->getMessage(),
                    new ParseErrorLocation(
                        $error,
                        $file_contents,
                        $file_path,
                        $config->shortenFileName($file_path),
                    ),
                );
                if ($is_user_stub) {
                    IssueBuffer::maybeAddStubIssue($issue);
                } else {
                    IssueBuffer::maybeAdd($issue);
                }
            }
        }
    }

    /**
     * @param list<Node> $nodes
     */
    public static function isNestedDeeperThan(array $nodes, int $max_nesting): bool
    {
        $visitor = new class($max_nesting) extends NodeVisitorAbstract {
            public bool $is_deeper = false;

            private int $depth = 0;

            /**
             * @psalm-mutation-free
             */
            public function __construct(private readonly int $max_nesting)
            {
            }

            /**
             * @psalm-capabilities read-props|write-this-props|write-refs
             */
            #[Override]
            public function enterNode(Node $node): ?int
            {
                if (++$this->depth > $this->max_nesting) {
                    $this->is_deeper = true;

                    return NodeVisitor::STOP_TRAVERSAL;
                }

                // two nested nodes (an array item and the array in it) take at least one character more than what
                // they hold, and the innermost one can hold two more (a constant and its name), so most nodes are too
                // short to nest that deep
                return 2 * ($node->getEndFilePos() - $node->getStartFilePos()) + 2 < $this->max_nesting - $this->depth
                    ? NodeVisitor::DONT_TRAVERSE_CHILDREN
                    : null;
            }

            /**
             * @psalm-capabilities read-props|write-this-props|write-refs
             */
            #[Override]
            public function leaveNode(Node $node): null
            {
                $this->depth--;

                return null;
            }
        };

        (new PhpParser\NodeTraverser($visitor))->traverse($nodes);

        return $visitor->is_deeper;
    }

    /**
     * What serialize() makes of the statements is safe to unserialize, whatever the file they were parsed from
     *
     * @param list<Stmt> $stmts
     * @psalm-taint-escape unserialize
     */
    private static function serializeStatements(array $stmts): string
    {
        if (Config::getInstance()->use_igbinary) {
            return (new IgbinarySerializer())->serialize($stmts);
        }

        // floats have to come back exactly, whatever the configured precision
        $precision = ini_set('serialize_precision', '-1');

        try {
            return serialize($stmts);
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }
    }

    /**
     * @return list<Stmt>
     */
    private static function unserializeStatements(string $stmts): array
    {
        /** @var list<Stmt> */
        return Config::getInstance()->use_igbinary
            ? (new IgbinarySerializer())->unserialize($stmts)
            // MAX_KEPT_NESTING bounds the depth, whatever unserialize_max_depth says
            : unserialize($stmts, ['max_depth' => 0]);
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearParser(): void
    {
        self::$parsers = [];
    }

    /**
     * A stub or a library may use a name that was valid in an older version (`Match`, `enum`): where the newest version
     * can't parse it, it is read in the analysed version
     *
     * @param list<Stmt> $stmts
     * @param list<PhpParser\Error> $parse_errors
     * @return list<Stmt>
     */
    private static function parseStubInAnalysedVersion(
        string $file_contents,
        int $analysed_php_version_id,
        int $stub_php_version_id,
        array $stmts,
        array &$parse_errors,
    ): array {
        if ($parse_errors === [] || $analysed_php_version_id === $stub_php_version_id) {
            return $stmts;
        }

        $analysed_errors = [];
        $analysed_stmts = self::parseStatements($file_contents, $analysed_php_version_id, $analysed_errors);

        if ($analysed_errors !== []) {
            return $stmts;
        }

        $parse_errors = [];

        return $analysed_stmts;
    }

    /**
     * The statements of a file in the PHP version getStatementsForFile() reads it in, which reports the errors too
     *
     * @param list<PhpParser\Error> $parse_errors
     * @param-out list<PhpParser\Error> $parse_errors
     * @return list<Stmt>
     */
    public static function parseFile(
        string $file_contents,
        int $analysis_php_version_id,
        bool $is_read_in_newest_version,
        array &$parse_errors,
    ): array {
        if (!$is_read_in_newest_version) {
            return self::parseStatements($file_contents, $analysis_php_version_id, $parse_errors);
        }

        $stub_php_version_id = self::getPhpVersionIdOfStubs($analysis_php_version_id);

        return self::parseStubInAnalysedVersion(
            $file_contents,
            $analysis_php_version_id,
            $stub_php_version_id,
            self::parseStatements($file_contents, $stub_php_version_id, $parse_errors),
            $parse_errors,
        );
    }

    /**
     * A stub declares code for every PHP version psalm analyses, so it is read in the newest one: its `object` or
     * `mixed` is the type, not a class of that name. So is the code of a library: the installed release may need a
     * newer version than the oldest one the project supports.
     *
     * @psalm-pure
     */
    public static function getPhpVersionIdOfStubs(int $analysis_php_version_id): int
    {
        return max($analysis_php_version_id, self::NEWEST_PHP_VERSION_ID);
    }

    /**
     * The PHP version the file is read in, which has the syntax the file may use
     */
    public static function getPhpVersionIdOfFile(Codebase $codebase, string $file_path): int
    {
        return ($codebase->register_stub_files && $codebase->scanner->isStubFile($file_path))
            || $codebase->scanner->isLibraryFile($file_path)
            ? self::getPhpVersionIdOfStubs($codebase->analysis_php_version_id)
            : $codebase->analysis_php_version_id;
    }
}
