<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner;

use Override;
use PhpParser;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\FileSource;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\PhpVisitor\ReflectorVisitor;
use Psalm\Progress\Progress;
use Psalm\Progress\VoidProgress;
use Psalm\Storage\FileStorage;

use function count;
use function is_string;
use function ltrim;
use function stripos;
use function strtolower;

/**
 * @internal
 * @psalm-consistent-constructor
 */
class FileScanner implements FileSource
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(public string $file_path, public string $file_name, public bool $will_analyze)
    {
    }

    public function scan(
        Codebase $codebase,
        FileStorage $file_storage,
        bool $storage_from_cache = false,
        ?Progress $progress = null,
    ): void {
        if ($progress === null) {
            $progress = new VoidProgress();
        }

        if ((!$this->will_analyze || $file_storage->deep_scan)
            && $storage_from_cache
            && !$codebase->register_stub_files
        ) {
            return;
        }

        $stmts = $codebase->getStatementsForFile(
            $file_storage->file_path,
            $progress,
        );

        foreach ($stmts as $stmt) {
            if (!$stmt instanceof PhpParser\Node\Stmt\ClassLike
                && !$stmt instanceof PhpParser\Node\Stmt\Function_
                && !($stmt instanceof PhpParser\Node\Stmt\Expression
                    && $stmt->expr instanceof PhpParser\Node\Expr\Include_)
            ) {
                $file_storage->has_extra_statements = true;
                break;
            }
        }

        if ($this->will_analyze) {
            $progress->debug('Deep scanning ' . $file_storage->file_path . "\n");
        } else {
            $progress->debug('Scanning ' . $file_storage->file_path . "\n");
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(
            new ReflectorVisitor($codebase, $this, $file_storage),
        );

        $traverser->traverse($stmts);

        // the scan skips the bodies of the function-likes of the files it doesn't analyze, and the code of the
        // conditions it decides are false
        $contents = $codebase->file_provider->getContents($file_storage->file_path);
        if (stripos($contents, 'const') !== false) {
            self::scanConstStatements($file_storage, $stmts);
        }

        self::scanDeclarations(
            $file_storage,
            $stmts,
            stripos($contents, 'class_alias') !== false,
            stripos($contents, 'define') !== false,
            stripos($contents, 'global') !== false,
            !$codebase->register_stub_files && InternalCallMapHandler::mentionsOpaqueExtensionClass($contents),
        );

        $file_storage->deep_scan = $this->will_analyze;

        if (!$codebase->diff_methods && !$codebase->language_server && !$codebase->server_mode) {
            if ($codebase->scanner->isStubFile($file_storage->file_path)) {
                // stubs are never analyzed, so nothing else evicts their statements; the few later reads load them
                // from disk
                $codebase->statements_provider->evictStatements($file_storage->file_path);
            } else {
                // a single process scans every file before it analyzes the first one: kept as they are, the statements
                // of all of them would stay in memory until then
                $codebase->statements_provider->packStatements($file_storage->file_path);
            }
        }
    }

    /**
     * Records declarations even in bodies that the normal scan skips: class_alias(), define(), global variables,
     * and declarations that may provide one of the opaque built-in class names.
     *
     * @param list<PhpParser\Node\Stmt> $stmts
     */
    private static function scanDeclarations(
        FileStorage $file_storage,
        array $stmts,
        bool $class_aliases,
        bool $defines,
        bool $globals,
        bool $opaque_classes,
    ): void {
        if (!$class_aliases && !$defines && !$globals && !$opaque_classes) {
            return;
        }

        $class_alias_nodes = [];
        $define_nodes = [];
        $global_stmts = [];
        $globals_count = 0;
        $global_fetches = [];
        $in_global_namespace = true;
        (new NodeFinder())->find(
            $stmts,
            static function (PhpParser\Node $node) use (
                $class_aliases,
                $defines,
                $globals,
                $opaque_classes,
                $file_storage,
                &$in_global_namespace,
                &$class_alias_nodes,
                &$define_nodes,
                &$global_stmts,
                &$globals_count,
                &$global_fetches,
            ): bool {
                if ($opaque_classes) {
                    if ($node instanceof PhpParser\Node\Stmt\Namespace_) {
                        $in_global_namespace = $node->name === null;
                    } elseif ($in_global_namespace && $node instanceof PhpParser\Node\Stmt\ClassLike
                        && $node->name !== null
                    ) {
                        $name_lc = strtolower($node->name->name);
                        if (InternalCallMapHandler::isOpaqueExtensionClass($name_lc)) {
                            $file_storage->possible_opaque_class_declarations[$name_lc] = true;
                        }
                    }
                }

                // a call may name both functions: `use function define as class_alias;`
                if ($class_aliases && self::isFunction($node, 'class_alias')) {
                    $class_alias_nodes[] = $node;
                }

                if ($defines && self::isFunction($node, 'define')) {
                    $define_nodes[] = $node;
                }

                if ($globals) {
                    if ($node instanceof PhpParser\Node\Stmt\Global_) {
                        $global_stmts[] = $node;
                    } elseif ($node instanceof PhpParser\Node\Expr\Variable) {
                        if ($node->name === 'GLOBALS') {
                            $globals_count++;
                        }
                    } elseif ($node instanceof PhpParser\Node\Expr\ArrayDimFetch
                        && $node->var instanceof PhpParser\Node\Expr\Variable
                        && $node->var->name === 'GLOBALS'
                    ) {
                        $global_fetches[] = $node;
                    }
                }

                return false;
            },
        );

        self::scanClassAliases($file_storage, $class_alias_nodes);
        self::scanDefines($file_storage, $define_nodes);
        self::scanGlobalVariables($file_storage, $global_stmts, $globals_count, $global_fetches);
    }

    /**
     * A string naming the function, or a call to it
     *
     * @param lowercase-string $function
     */
    private static function isFunction(PhpParser\Node $node, string $function): bool
    {
        return ($node instanceof PhpParser\Node\Scalar\String_
                && strtolower(ltrim($node->value, '\\')) === $function)
            || ($node instanceof PhpParser\Node\Expr\FuncCall
                && $node->name instanceof PhpParser\Node\Name
                && (strtolower($node->name->getLast()) === $function
                    || strtolower((string) $node->name->getAttribute('resolvedName')) === $function));
    }

    /**
     * Records the names the class_alias() calls of the file may give a class (see ConstantFlags)
     *
     * @param list<PhpParser\Node> $nodes the calls of class_alias() and the strings naming it
     */
    private static function scanClassAliases(FileStorage $file_storage, array $nodes): void
    {
        foreach ($nodes as $node) {
            // a callable string, or a first-class callable: called with any name
            if (!$node instanceof PhpParser\Node\Expr\FuncCall || $node->isFirstClassCallable()) {
                $file_storage->has_dynamic_class_alias = true;

                continue;
            }

            $alias = null;

            foreach ($node->getArgs() as $offset => $arg) {
                if ($arg->unpack) {
                    $file_storage->has_dynamic_class_alias = true;

                    continue 2;
                }

                if ($arg->name === null ? $offset === 1 : strtolower($arg->name->name) === 'alias') {
                    $alias = $arg->value;
                }
            }

            if ($alias === null) {
                continue;
            }

            $alias_name = self::getStaticAliasName($alias);
            if ($alias_name !== null && $alias_name !== '') {
                $file_storage->possible_class_aliases[strtolower(ltrim($alias_name, '\\'))] = true;
            } else {
                $file_storage->has_dynamic_class_alias = true;
            }
        }
    }

    private static function getStaticAliasName(PhpParser\Node\Expr $expr): ?string
    {
        if ($expr instanceof PhpParser\Node\Scalar\String_) {
            return $expr->value;
        }

        if ($expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $expr->class instanceof PhpParser\Node\Name
            && !$expr->class->isSpecialClassName()
            && $expr->name instanceof PhpParser\Node\Identifier
            && strtolower($expr->name->name) === 'class'
        ) {
            $resolved_name = (string) $expr->class->getAttribute('resolvedName');

            return $resolved_name === '' ? null : $resolved_name;
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $left = self::getStaticAliasName($expr->left);
            $right = self::getStaticAliasName($expr->right);

            return $left !== null && $right !== null ? $left . $right : null;
        }

        return null;
    }

    /**
     * Records the global constants the `const` statements of the file declare (see ConstantFlags)
     *
     * @param list<PhpParser\Node\Stmt> $stmts
     */
    private static function scanConstStatements(FileStorage $file_storage, array $stmts): void
    {
        foreach ($stmts as $stmt) {
            $namespace = $stmt instanceof PhpParser\Node\Stmt\Namespace_ && $stmt->name !== null
                ? $stmt->name->toString() . '\\'
                : '';

            foreach ($stmt instanceof PhpParser\Node\Stmt\Namespace_ ? $stmt->stmts : [$stmt] as $namespace_stmt) {
                foreach ($namespace_stmt instanceof PhpParser\Node\Stmt\Declare_
                    ? $namespace_stmt->stmts ?? []
                    : [$namespace_stmt] as $declaration
                ) {
                    if ($declaration instanceof PhpParser\Node\Stmt\Const_) {
                        foreach ($declaration->consts as $const) {
                            self::addDeclaredConstant($file_storage, $namespace . $const->name->name);
                        }
                    }
                }
            }
        }
    }

    /**
     * Records the global constants the define() calls of the file may declare (see ConstantFlags)
     *
     * @param list<PhpParser\Node> $nodes the calls of define() and the strings naming it
     */
    private static function scanDefines(FileStorage $file_storage, array $nodes): void
    {
        foreach ($nodes as $node) {
            // a callable string, or a first-class callable: called with any name
            if (!$node instanceof PhpParser\Node\Expr\FuncCall || $node->isFirstClassCallable()) {
                $file_storage->has_dynamic_define = true;

                continue;
            }

            $constant_name = null;

            foreach ($node->getArgs() as $offset => $arg) {
                if ($arg->unpack) {
                    $file_storage->has_dynamic_define = true;

                    continue 2;
                }

                if ($arg->name === null ? $offset === 0 : strtolower($arg->name->name) === 'constant_name') {
                    $constant_name = $arg->value;
                }
            }

            if ($constant_name instanceof PhpParser\Node\Scalar\String_) {
                self::addDeclaredConstant($file_storage, ltrim($constant_name->value, '\\'));
            } elseif ($constant_name !== null) {
                $file_storage->has_dynamic_define = true;
            }
        }
    }

    /**
     * Records the variables of the global scope the code of the file may write from elsewhere: those it declares
     * `global` and those it reads in `$GLOBALS` (see ConstantFlags)
     *
     * @param list<PhpParser\Node\Stmt\Global_> $global_stmts
     * @param int $globals_count how many times the file uses `$GLOBALS`
     * @param list<PhpParser\Node\Expr\ArrayDimFetch> $fetches the items of `$GLOBALS` the file uses
     */
    private static function scanGlobalVariables(
        FileStorage $file_storage,
        array $global_stmts,
        int $globals_count,
        array $fetches,
    ): void {
        foreach ($global_stmts as $global) {
            foreach ($global->vars as $var) {
                if ($var instanceof PhpParser\Node\Expr\Variable && is_string($var->name)) {
                    $file_storage->global_variables[$var->name] = true;
                } else {
                    $file_storage->has_dynamic_global = true;
                }
            }
        }

        // `$GLOBALS` other than one of its items: `foreach ($GLOBALS as &$value)`, `extract($GLOBALS)`...
        if (count($fetches) < $globals_count) {
            $file_storage->has_dynamic_global = true;
        }

        foreach ($fetches as $fetch) {
            $dim = $fetch->dim;

            if ($dim instanceof PhpParser\Node\Scalar\String_) {
                $file_storage->global_variables[$dim->value] = true;
            } else {
                $file_storage->has_dynamic_global = true;
            }
        }
    }

    private static function addDeclaredConstant(FileStorage $file_storage, string $name): void
    {
        // the namespace of a constant is case-insensitive
        $name = strtolower($name);
        $file_storage->declared_constants[$name] = ($file_storage->declared_constants[$name] ?? 0) + 1;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFilePath(): string
    {
        return $this->file_path;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFileName(): string
    {
        return $this->file_name;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRootFilePath(): string
    {
        return $this->file_path;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRootFileName(): string
    {
        return $this->file_name;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getAliases(): Aliases
    {
        return new Aliases();
    }
}
