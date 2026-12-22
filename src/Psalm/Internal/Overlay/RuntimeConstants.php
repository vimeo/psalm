<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Type\Union;
use ReflectionFunction;

use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_pop;
use function count;
use function defined;
use function explode;
use function file_get_contents;
use function function_exists;
use function implode;
use function is_string;
use function preg_match;
use function preg_quote;
use function realpath;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

/**
 * The constants of the project that the process has because its autoloader loaded their files, as they are on disk.
 * The analysis takes the value of one whose type the scan can't tell from the process, and a file has the values that
 * the constants of other files had when it was scanned or run.
 *
 * @psalm-type Definition = array{unit: Stmt, value: ?Expr, namespace: string}
 * @internal
 */
final class RuntimeConstants
{
    /**
     * @param array<string, string> $overlays
     * @throws OverlayFailure if an overlay can change a value that comes from the process
     */
    public static function requireSameValues(Codebase $codebase, array $overlays): void
    {
        $vendor_dir = $codebase->config->getProjectVendorDir();
        $real_vendor_dir = realpath($vendor_dir);
        $vendor_dir = ($real_vendor_dir !== false ? $real_vendor_dir : $vendor_dir) . DIRECTORY_SEPARATOR;
        $loaded = $codebase->getAutoloadedFiles();
        // Composer loads the files of the vendor directory first, and they don't call the code of the project
        $files = array_filter($loaded, static fn(string $path): bool => !str_starts_with($path, $vendor_dir));

        $changed = [];
        foreach (array_intersect_key($overlays, $files) as $path => $contents) {
            $changed[$path] = self::getChangedNames(
                self::getDefinitions($codebase, (string) file_get_contents($path)),
                self::getDefinitions($codebase, $contents),
            );
        }
        if (!$changed) {
            return;
        }

        $vendor_constants = [];
        foreach (array_diff_key($loaded, $files) as $path) {
            foreach (self::getConstants($codebase, $path) as $constant => $_) {
                $vendor_constants[$constant] = true;
            }
        }

        foreach ($files as $path) {
            $contents = $codebase->file_provider->getContents($path);

            foreach (array_diff_key($changed, [$path => true]) as $changed_path => $names) {
                $name = $names ? self::findName($names, $contents) : null;
                if ($name !== null) {
                    throw self::getFailure($path . ' uses ' . $name . ', which changes in ' . $changed_path);
                }
            }

            $definitions = null;
            foreach (self::getConstants($codebase, $path) as $constant => $type) {
                if (!$type->isMixed() || isset($vendor_constants[$constant])
                    // one of PHP keeps its value
                    || (defined($constant) && !Config::isUserConstant($constant))
                ) {
                    continue;
                }

                $definitions ??= self::getDefinitions($codebase, $contents);
                $name = self::getShortName($constant);
                if (isset($changed[$path][$name]) || self::runsProjectCode($definitions[$name] ?? [])) {
                    throw self::getFailure('only running ' . $path . ' tells the value of ' . $constant);
                }
            }
        }
    }

    /** @return iterable<string, Union> */
    private static function getConstants(Codebase $codebase, string $path): iterable
    {
        return $codebase->file_storage_provider->has($path)
            ? $codebase->getConstantsOfFile($codebase->file_storage_provider->get($path))
            : [];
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
     * Where the code defines global constants, class constants and enum cases: the function, the method or else the
     * outermost statement, as a condition around it tells the value too
     *
     * @return array<string, non-empty-list<Definition>> by the name without the namespace or class
     */
    private static function getDefinitions(Codebase $codebase, string $contents): array
    {
        $definitions = [];
        $statements = [['', StatementsProvider::parseStatements($contents, $codebase->analysis_php_version_id)]];
        while ($statements) {
            [$namespace, $units] = array_pop($statements);
            foreach ($units as $unit) {
                if ($unit instanceof Stmt\Namespace_ || $unit instanceof Stmt\ClassLike) {
                    $statements[] = [
                        $unit instanceof Stmt\Namespace_ ? (string) $unit->name?->toString() : $namespace,
                        $unit->stmts,
                    ];
                    continue;
                }

                foreach ((new NodeFinder())->find($unit, self::isDefinition(...)) as $node) {
                    if ($node instanceof Expr\FuncCall) {
                        $value = $node->getArgs()[1]->value ?? null;
                        $name = $node->getArgs()[0]->value ?? null;
                        // __NAMESPACE__ . '\NAME'
                        $name = $name instanceof Expr\BinaryOp\Concat ? $name->right : $name;
                        $name = $name instanceof String_ ? self::getShortName($name->value) : '';
                    } else {
                        /** @var Node\Const_|Stmt\EnumCase $node */
                        $name = $node->name->toString();
                        $value = $node instanceof Node\Const_ ? $node->value : $node->expr;
                    }

                    if ($name === '') {
                        continue;
                    }

                    $definitions[$name][] = ['unit' => $unit, 'value' => $value, 'namespace' => $namespace];
                }
            }
        }

        return $definitions;
    }

    /** @psalm-capabilities read-props */
    private static function isDefinition(Node $node): bool
    {
        return $node instanceof Node\Const_
            || $node instanceof Stmt\EnumCase
            || ($node instanceof Expr\FuncCall
                && $node->name instanceof Name
                && $node->name->toLowerString() === 'define'
                && !$node->isFirstClassCallable());
    }

    /**
     * @param array<string, non-empty-list<Definition>> $before
     * @param array<string, non-empty-list<Definition>> $after
     * @return array<string, string> the constants defined otherwise, and those of the file made of them
     */
    private static function getChangedNames(array $before, array $after): array
    {
        $before = array_map(self::print(...), $before);
        $after = array_map(self::print(...), $after);
        $names = [];
        foreach ($before + $after as $name => $_) {
            if (($before[$name] ?? null) !== ($after[$name] ?? null)) {
                $names[$name] = $name;
            }
        }

        $count = 0;
        while ($names && $count !== count($names)) {
            $count = count($names);
            foreach (array_diff_key($after, $names) as $name => $code) {
                if (self::findName($names, $code) !== null) {
                    $names[$name] = $name;
                }
            }
        }

        return $names;
    }

    /** @param non-empty-list<Definition> $definitions */
    private static function print(array $definitions): string
    {
        return implode("\n", array_map(
            static fn(array $definition): string => (new Standard())->prettyPrint([$definition['unit']]),
            $definitions,
        ));
    }

    /**
     * The first of the names that the code has as a word
     *
     * @param non-empty-array<string, string> $names
     * @psalm-pure
     */
    private static function findName(array $names, string $code): ?string
    {
        $names = array_map(static fn(string $name): string => preg_quote($name, '/'), $names);

        return preg_match('/\b(?:' . implode('|', $names) . ')\b/', $code, $matches) ? $matches[0] ?? null : null;
    }

    /**
     * Whether the value depends on a function, a method, a file or a variable of the project
     *
     * @param list<Definition> $definitions
     */
    private static function runsProjectCode(array $definitions): bool
    {
        foreach ($definitions as ['unit' => $unit, 'value' => $value, 'namespace' => $namespace]) {
            $code = $unit instanceof Node\FunctionLike ? $value : $unit;
            if ($code !== null && (new NodeFinder())->findFirst(
                $code,
                static fn(Node $node): bool => $node instanceof Expr\MethodCall
                    || $node instanceof Expr\NullsafeMethodCall
                    || $node instanceof Expr\StaticCall
                    || $node instanceof Expr\StaticPropertyFetch
                    || $node instanceof Expr\New_
                    || $node instanceof Expr\Include_
                    || ($node instanceof Expr\FuncCall && !self::isNativeCall($node, $namespace))
                    || ($node instanceof Expr\Variable
                        && !(is_string($node->name) && VariableFetchAnalyzer::isSuperGlobal('$' . $node->name))),
            ) !== null) {
                return true;
            }
        }

        // the scan found it where this doesn't
        return $definitions === [];
    }

    private static function isNativeCall(Expr\FuncCall $call, string $namespace): bool
    {
        if (!$call->name instanceof Name) {
            return false;
        }

        // an unqualified name in a namespace has no such attribute
        $function = $call->name->getAttribute('resolvedName') ?? $call->name->toString();

        return function_exists($function)
            && (new ReflectionFunction($function))->isInternal()
            && ($namespace === '' || $call->name->isFullyQualified()
                || !function_exists($namespace . '\\' . $function));
    }

    /** @psalm-pure */
    private static function getShortName(string $constant): string
    {
        $parts = explode('\\', $constant);

        return array_pop($parts);
    }
}
