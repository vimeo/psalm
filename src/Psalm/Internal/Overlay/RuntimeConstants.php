<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Const_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\UseItem;
use PhpParser\NodeFinder;
use PhpToken;
use Psalm\Codebase;
use Psalm\Internal\Provider\StatementsProvider;

use function array_change_key_case;
use function array_count_values;
use function array_diff_key;
use function array_fill_keys;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function count;
use function implode;
use function in_array;
use function is_numeric;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_repeat;
use function strlen;
use function strtolower;
use function substr;
use function substr_replace;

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

    private const EXISTENCE_CHECKS = [
        'defined',
        'function_exists',
        'class_exists',
        'interface_exists',
        'trait_exists',
        'enum_exists',
    ];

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

        $words = array_map(self::getLowercaseWords(...), $contents);
        if (!self::changesLoading($codebase, $before, $after, $contents, $words)) {
            return;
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
        $is_define = static fn(Node $node): bool => self::isCallOf($node, ['define']);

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
     * How often each file has a word in code that is not in a function, without the comments
     *
     * @param array<string, string> $contents
     * @return array<string, array<string, int>>
     */
    private static function getLoadedWords(Codebase $codebase, array $contents): array
    {
        $words = [];
        foreach ($contents as $path => $code) {
            $stmts = $codebase->getStatementsForFile($path);
            $functions = (new NodeFinder())->findInstanceOf($stmts, FunctionLike::class);
            $words[$path] = array_count_values(self::getWords(implode(' ', self::getTokens($code, $functions))));
        }

        return $words;
    }

    /**
     * Whether loading the files can give something else than before: the code that runs then is another one, or it may
     * call what the overlays change
     *
     * @param array<string, Declarations> $before
     * @param array<string, Declarations> $after
     * @param array<string, string> $contents
     * @param array<string, array<string, true>> $words of the contents
     */
    private static function changesLoading(
        Codebase $codebase,
        array $before,
        array $after,
        array $contents,
        array $words,
    ): bool {
        $names = [];
        $added_or_removed = [];
        foreach ($before as $path => $declarations) {
            $old_contents = $codebase->file_provider->getContents($path, true);
            $old_stmts = StatementsProvider::parseStatements($old_contents, $codebase->analysis_php_version_id);
            $stmts = $codebase->getStatementsForFile($path);
            if (self::getTokens($old_contents, self::getFunctions($old_stmts))
                !== self::getTokens($contents[$path], self::getFunctions($stmts))
            ) {
                return true;
            }

            // the constants are the same then
            $old_names = self::getNames(['constants' => []] + $declarations);
            $new_names = self::getNames(['constants' => []] + $after[$path]);
            $names += $old_names;
            $added_or_removed += array_diff_key($old_names, $new_names) + array_diff_key($new_names, $old_names);
        }
        do {
            $count = count($names);
            foreach ($words as $path => $file_words) {
                if (array_intersect_key($file_words, $names)) {
                    $names += self::getNames(['constants' => []] + $after[$path]);
                }
            }
        } while ($count !== count($names));

        foreach ($contents as $path => $code) {
            $stmts = $codebase->getStatementsForFile($path);
            $tokens = self::getTokens($code, self::getNodesWithoutCalls($stmts, $code, $added_or_removed));
            if (array_intersect_key(self::getLowercaseWords(implode(' ', $tokens)), $names)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What calls no function while the file is loaded, whatever the names in it
     *
     * @param list<Stmt> $stmts
     * @param array<string, true> $added_or_removed the names of functions and class-likes
     * @return list<Node>
     */
    private static function getNodesWithoutCalls(array $stmts, string $code, array $added_or_removed): array
    {
        $nodes = [];
        foreach ((new NodeFinder())->find($stmts, static fn(Node $_): bool => true) as $node) {
            if ($node instanceof Function_
                || $node instanceof ConstFetch
                || ($node instanceof ClassLike && $node->name !== null)
                || ($node instanceof UseItem && $node->alias === null)
                // function_exists('f') before the declaration of f()
                || (self::isCallOf($node, self::EXISTENCE_CHECKS)
                    && !array_intersect_key(self::getLowercaseWords(self::getCode($code, $node)), $added_or_removed))
            ) {
                $nodes[] = $node;
            } elseif (($node instanceof Const_ || $node instanceof Namespace_) && $node->name !== null) {
                $nodes[] = $node->name;
            } elseif (self::isCallOf($node, ['define'])) {
                $name = $node->args[0] ?? null;
                if ($name instanceof Arg && $name->value instanceof String_) {
                    $nodes[] = $name;
                }
            }
        }

        return $nodes;
    }

    /**
     * The functions and methods that only run when code calls them by name: not the closures, not those of an anonymous
     * class
     *
     * @param list<Stmt> $stmts
     * @return array<Node>
     */
    private static function getFunctions(array $stmts): array
    {
        $functions = (new NodeFinder())->findInstanceOf($stmts, Function_::class);
        foreach ((new NodeFinder())->findInstanceOf($stmts, ClassLike::class) as $class) {
            if ($class->name !== null) {
                $functions = [...$functions, ...$class->getMethods()];
            }
        }

        return $functions;
    }

    /**
     * @param array<Node> $left_out
     * @return list<string> without the comments and these nodes
     */
    private static function getTokens(string $code, array $left_out): array
    {
        foreach ($left_out as $node) {
            $length = strlen(self::getCode($code, $node));
            $code = substr_replace($code, str_repeat(' ', $length), $node->getStartFilePos(), $length);
        }

        $tokens = [];
        foreach (PhpToken::tokenize($code) as $token) {
            if (!$token->isIgnorable()) {
                $tokens[] = $token->text;
            }
        }

        return $tokens;
    }

    private static function getCode(string $code, Node $node): string
    {
        $start = $node->getStartFilePos();

        return substr($code, $start, $node->getEndFilePos() + 1 - $start);
    }

    /**
     * @param list<string> $functions
     * @psalm-assert-if-true FuncCall $node
     * @psalm-mutation-free
     */
    private static function isCallOf(Node $node, array $functions): bool
    {
        return $node instanceof FuncCall
            && $node->name instanceof Name
            && in_array($node->name->toLowerString(), $functions, true);
    }

    /**
     * @param Declarations $declarations
     * @return array<string, true> the lowercase words of the names
     * @psalm-pure
     */
    private static function getNames(array $declarations): array
    {
        $names = array_keys($declarations['functions'] + $declarations['classlikes'] + $declarations['constants']);

        return self::getLowercaseWords(implode(' ', array_map(self::getShortName(...), $names)));
    }

    /** @psalm-pure */
    private static function getShortName(string $name): string
    {
        return (string) preg_replace('/^.*\\\\/', '', $name);
    }

    /**
     * @return array<string, true>
     * @psalm-pure
     */
    private static function getLowercaseWords(string $code): array
    {
        return array_fill_keys(self::getWords(strtolower($code)), true);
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
