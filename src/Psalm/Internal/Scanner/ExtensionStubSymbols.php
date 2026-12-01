<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

use function array_unique;
use function array_values;
use function basename;
use function dirname;
use function file_get_contents;
use function glob;
use function in_array;
use function ksort;
use function ltrim;
use function sort;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

/**
 * The class-likes, functions and constants the stubs of the extensions (stubs/extensions) declare: those of
 * dictionaries/ExtensionStubSymbols.php, which bin/stubs/extension-symbols.php writes
 *
 * @internal
 */
final class ExtensionStubSymbols
{
    /** The only class whose name is spelled as that of its extension */
    private const CLASS_NAMED_AS_ITS_EXTENSION = 'mysqli';

    /** A longer string is no name of a symbol */
    private const MAX_NAME_LENGTH = 100;

    /** @var array<lowercase-string, non-empty-list<string>>|null */
    private static ?array $extensions = null;

    /**
     * The extensions whose stubs declare a symbol, by its lowercase name
     *
     * @return list<string>
     * @psalm-capabilities read-globals|write-globals
     */
    public static function getExtensions(string $symbol_lc): array
    {
        if (self::$extensions === null) {
            /** @var array<lowercase-string, non-empty-list<string>> */
            self::$extensions = require(dirname(__DIR__, 4) . '/dictionaries/ExtensionStubSymbols.php');
        }

        return self::$extensions[$symbol_lc] ?? [];
    }

    /**
     * The extensions whose stubs declare what a string names: a class-like or a function (`'PDO'`), or the class of a
     * method (`'PDO::query'`)
     *
     * @return list<string>
     * @psalm-capabilities read-globals|write-globals
     */
    public static function getExtensionsOfString(string $value): array
    {
        if ($value === '' || strlen($value) > self::MAX_NAME_LENGTH) {
            return [];
        }

        $end = strpos($value, '::');

        $extensions = self::getExtensions(
            strtolower(ltrim($end === false ? $value : substr($value, 0, $end), '\\')),
        );

        // `'redis'` is the name of the extension or of a driver rather than of the class `Redis`
        return in_array($value, $extensions, true) && $value !== self::CLASS_NAMED_AS_ITS_EXTENSION ? [] : $extensions;
    }

    /**
     * The extensions by the symbols their stubs declare, read from the stubs
     *
     * @return array<lowercase-string, non-empty-list<string>>
     */
    public static function readFromStubs(string $stubs_dir): array
    {
        $extensions = [];
        $stub_paths = glob($stubs_dir . '/*.phpstub');

        foreach ($stub_paths === false ? [] : $stub_paths as $stub_path) {
            foreach (self::readSymbols($stub_path) as $symbol) {
                $extensions[$symbol][] = basename($stub_path, '.phpstub');
            }
        }

        ksort($extensions);

        return $extensions;
    }

    /**
     * @return list<lowercase-string>
     */
    private static function readSymbols(string $stub_path): array
    {
        $stmts = (new NodeTraverser(new NameResolver()))->traverse(
            (new ParserFactory())->createForHostVersion()->parse((string) file_get_contents($stub_path)) ?? [],
        );

        $symbols = [];
        $finder = new NodeFinder();
        $declarations = [
            ...$finder->findInstanceOf($stmts, ClassLike::class),
            ...$finder->findInstanceOf($stmts, Function_::class),
        ];
        foreach ($finder->findInstanceOf($stmts, Const_::class) as $const_stmt) {
            $declarations = [...$declarations, ...$const_stmt->consts];
        }
        foreach ($declarations as $declaration) {
            if ($declaration->namespacedName !== null) {
                $symbols[] = strtolower($declaration->namespacedName->toString());
            }
        }
        foreach ($finder->findInstanceOf($stmts, FuncCall::class) as $call) {
            $name = $call->args[0] ?? null;
            if ($call->name instanceof Name && $call->name->toLowerString() === 'define'
                && $name instanceof Arg && $name->value instanceof String_
            ) {
                $symbols[] = strtolower($name->value->value);
            }
        }

        $symbols = array_values(array_unique($symbols));
        sort($symbols);

        return $symbols;
    }
}
