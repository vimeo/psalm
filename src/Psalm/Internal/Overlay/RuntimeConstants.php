<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use PhpToken;
use Psalm\Codebase;

use function array_change_key_case;
use function array_count_values;
use function array_diff_key;
use function array_fill_keys;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function count;
use function implode;
use function is_numeric;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_repeat;
use function strtolower;
use function substr_replace;

use const T_COMMENT;
use const T_DOC_COMMENT;

/**
 * The constants the process has because its autoloader loaded files of the project, as they are on disk. An overlay can
 * change one that nothing else is made of. What else its change does only running the files tells, not their scan.
 *
 * @psalm-import-type Declarations from RuntimeDeclarations
 * @internal
 */
final class RuntimeConstants
{
    /** Where a storage fingerprint has the global constants, class constants and enum cases */
    private const CONSTANT_LEAF = '#^/(?:file/registered_|classlikes/[^/]+/)(?:constants|enum_cases)/([^/]+)(/?)#';

    /**
     * @param array<string, Declarations> $before what the overlaid files declared, see RuntimeDeclarations
     * @param array<string, Declarations> $after what all files the process loaded declare
     * @param array<string, array{mixed, mixed}> $signatures of the overlaid files, see Pass::applyOverlays()
     * @throws OverlayFailure if only running the files tells what the constants are
     */
    public static function requireKnownValues(
        Codebase $codebase,
        array $before,
        array $after,
        array $signatures,
    ): void {
        $before = array_intersect_key($before, $codebase->getAutoloadedFiles());
        if (!$before) {
            return;
        }

        $contents = [];
        foreach (array_intersect_key($codebase->getAutoloadedFiles(), $after) as $path) {
            if (isset($before[$path]) || !$codebase->config->isInProjectVendorDir($path)) {
                $contents[$path] = $codebase->file_provider->getContents($path);
            }
        }

        $names = [];
        $loaded_words = null;
        foreach ($before as $path => $declarations) {
            $names += self::getNames($declarations) + self::getNames($after[$path]);
            $constants = $after[$path]['constants'];

            foreach (array_intersect_key($declarations['constants'], $constants) as $constant => $type) {
                // an int-mask of it is not valid then
                if (is_numeric($type) && !is_numeric($constants[$constant])) {
                    throw self::getFailure($constant . ' is no int any more in ' . $path);
                }
            }

            foreach (array_diff_key($after, [$path => true]) as $other_path => $other) {
                foreach (array_keys(array_intersect_key($constants, $other['constants'])) as $constant) {
                    throw self::getFailure($path . ' and ' . $other_path . ' define ' . $constant);
                }
            }

            foreach (StorageFingerprint::getDifferences(...$signatures[$path]) as [$leaf, $kind]) {
                if (!preg_match(self::CONSTANT_LEAF, $leaf, $matches)) {
                    continue;
                }

                $loaded_words ??= self::getLoadedWords($codebase, $contents);
                foreach (self::getWords(self::getShortName($matches[1])) as $name) {
                    foreach ($loaded_words as $other_path => $counts) {
                        $is_definition = $other_path === $path && ($kind !== 'removed' || $matches[2] !== '');
                        if (($counts[$name] ?? 0) > ($is_definition ? 1 : 0)) {
                            throw self::getFailure($other_path . ' uses ' . $name . ', which changes in ' . $path);
                        }
                    }
                }
            }
        }

        // the files whose code may use what the overlaid files declare, directly or through other files
        $words = array_map(
            static fn(string $code): array => array_fill_keys(self::getWords(strtolower($code)), true),
            $contents,
        );
        $reached = $before;
        do {
            $count = count($reached);
            foreach (array_diff_key($words, $reached) as $path => $file_words) {
                $included_files = $codebase->file_storage_provider->get($path)->required_file_paths;
                if (array_intersect_key($file_words, $names)
                    || array_intersect_key($included_files, array_change_key_case($reached))
                ) {
                    $reached[$path] = true;
                    $names += self::getNames($after[$path]);
                }
            }
        } while ($count !== count($reached));

        foreach (array_keys($reached) as $path) {
            foreach ($codebase->file_storage_provider->get($path)->registered_constants as $constant => $type) {
                if ($type->isMixed() || ($type->hasInt() && !$type->isSingleIntLiteral())) {
                    throw self::getFailure('only running ' . $path . ' tells the value of ' . $constant);
                }
            }

            if (self::hasConditionalDefinition($codebase->getStatementsForFile($path))) {
                throw self::getFailure('only running ' . $path . ' tells which define() in it counts');
            }
        }
    }

    /** @psalm-pure */
    private static function getFailure(string $reason): OverlayFailure
    {
        return new OverlayFailure(
            OverlayFailure::UNSUPPORTED,
            'Psalm has the constants of the files the autoloader loads as they are on disk: ' . $reason,
        );
    }

    /**
     * Whether a define() is anything but a statement of the file itself: PHP may not run it
     *
     * @param list<Stmt> $stmts
     */
    private static function hasConditionalDefinition(array $stmts): bool
    {
        $is_define = static fn(Node $node): bool => $node instanceof FuncCall
            && $node->name instanceof Name
            && $node->name->toLowerString() === 'define';

        $count = count((new NodeFinder())->find($stmts, $is_define));
        foreach ($stmts as $stmt) {
            foreach ($stmt instanceof Namespace_ ? $stmt->stmts : [$stmt] as $statement) {
                if ($statement instanceof Expression && $is_define($statement->expr)) {
                    $count--;
                }
            }
        }

        return $count > 0;
    }

    /**
     * How often each file has a word in code that is not in the body of a function, without the comments
     *
     * @param array<string, string> $contents
     * @return array<string, array<string, int>>
     */
    private static function getLoadedWords(Codebase $codebase, array $contents): array
    {
        $words = [];
        foreach ($contents as $path => $code) {
            $stmts = $codebase->getStatementsForFile($path);
            foreach ((new NodeFinder())->findInstanceOf($stmts, FunctionLike::class) as $function) {
                foreach ($function->getStmts() ?? [] as $stmt) {
                    $start = $stmt->getStartFilePos();
                    // the statement of an arrow function is not in the file
                    if ($start >= 0) {
                        $length = $stmt->getEndFilePos() + 1 - $start;
                        $code = substr_replace($code, str_repeat(' ', $length), $start, $length);
                    }
                }
            }

            $tokens = array_map(
                static fn(PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text,
                PhpToken::tokenize($code),
            );
            $words[$path] = array_count_values(self::getWords(implode('', $tokens)));
        }

        return $words;
    }

    /**
     * @param Declarations $declarations
     * @return array<string, true> the lowercase words of the names
     * @psalm-pure
     */
    private static function getNames(array $declarations): array
    {
        $names = array_keys($declarations['functions'] + $declarations['classlikes'] + $declarations['constants']);

        return array_fill_keys(
            self::getWords(strtolower(implode(' ', array_map(self::getShortName(...), $names)))),
            true,
        );
    }

    /** @psalm-pure */
    private static function getShortName(string $name): string
    {
        return (string) preg_replace('/^.*\\\\/', '', $name);
    }

    /**
     * @return list<string>
     * @psalm-pure
     */
    private static function getWords(string $code): array
    {
        preg_match_all('/[\w\x80-\xff]+/', $code, $matches);

        return $matches[0] ?? [];
    }
}
