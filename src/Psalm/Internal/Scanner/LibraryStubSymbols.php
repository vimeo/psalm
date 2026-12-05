<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner;

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

use function array_key_exists;
use function dirname;
use function file_get_contents;
use function is_dir;
use function scandir;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function strtr;

use const DIRECTORY_SEPARATOR;

/**
 * The class-likes and functions the library stubs declare. Those of the stubs Psalm ships (stubs/libraries) come
 * from dictionaries/LibraryStubSymbols.php, which bin/stubs/library-symbols.php writes
 *
 * @internal
 */
final class LibraryStubSymbols
{
    /** @var array<string, array<string, array{list<string>, list<lowercase-string>}>> */
    private static array $library_stubs = [];

    /**
     * The library stubs of $dir (null: those Psalm ships), `<vendor>/<package>.phpstub`, by path, with the
     * class-likes and the functions each of them declares
     *
     * @return array<string, array{list<string>, list<lowercase-string>}>
     * @psalm-capabilities read-globals|write-globals
     */
    public static function get(?string $dir): array
    {
        $bundled_dir = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'libraries';
        $dir ??= $bundled_dir;
        if (array_key_exists($dir, self::$library_stubs)) {
            return self::$library_stubs[$dir];
        }

        if ($dir === $bundled_dir) {
            /** @var array<string, array{list<string>, list<lowercase-string>}> */
            $symbols = require(dirname(__DIR__, 4) . '/dictionaries/LibraryStubSymbols.php');
        } else {
            $symbols = self::readFromStubs($dir);
        }

        $library_stubs = [];
        foreach ($symbols as $stub => $stub_symbols) {
            $library_stubs[$dir . DIRECTORY_SEPARATOR . strtr($stub, '/', DIRECTORY_SEPARATOR)] = $stub_symbols;
        }

        return self::$library_stubs[$dir] = $library_stubs;
    }

    /**
     * The class-likes and the functions the library stubs of $dir declare, by `<vendor>/<package>.phpstub`, read from
     * the stubs
     *
     * @return array<string, array{list<string>, list<lowercase-string>}>
     */
    public static function readFromStubs(string $dir): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $library_stubs = [];
        // scandir() rather than glob(), which doesn't list the files of a phar
        $vendors = is_dir($dir) ? scandir($dir) : false;
        foreach ($vendors === false ? [] : $vendors as $vendor) {
            $vendor_dir = $dir . DIRECTORY_SEPARATOR . $vendor;
            if (str_starts_with($vendor, '.') || !is_dir($vendor_dir)) {
                continue;
            }

            $files = scandir($vendor_dir);
            foreach ($files === false ? [] : $files as $file) {
                if (!str_ends_with($file, '.phpstub')) {
                    continue;
                }

                $stmts = (new NodeTraverser(new NameResolver()))->traverse(
                    // without the lock safeFileGetContents() takes, which a file of a phar can't be given
                    $parser->parse((string) file_get_contents($vendor_dir . DIRECTORY_SEPARATOR . $file)) ?? [],
                );

                $classlikes = [];
                foreach ((new NodeFinder())->findInstanceOf($stmts, ClassLike::class) as $classlike) {
                    if ($classlike->namespacedName !== null) {
                        $classlikes[] = $classlike->namespacedName->toString();
                    }
                }

                $functions = [];
                foreach ((new NodeFinder())->findInstanceOf($stmts, Function_::class) as $function) {
                    if ($function->namespacedName !== null) {
                        $functions[] = strtolower($function->namespacedName->toString());
                    }
                }

                $library_stubs[$vendor . '/' . $file] = [$classlikes, $functions];
            }
        }

        return $library_stubs;
    }
}
