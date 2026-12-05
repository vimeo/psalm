<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use InvalidArgumentException;
use Override;
use PhpParser;
use PhpParser\Node\Stmt\Namespace_;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\PhpVisitor\Reflector\ExpressionResolver;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Type;
use Psalm\Type\Union;
use ReflectionProperty;
use UnexpectedValueException;

use function assert;
use function count;
use function preg_replace;
use function strpos;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class NamespaceAnalyzer extends SourceAnalyzer
{
    use CanAlias;

    private readonly string $namespace_name;

    /**
     * A lookup table for public namespace constants
     *
     * @var array<string, array<string, Union>>
     */
    private static array $public_namespace_constants = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Namespace_ $namespace,
        /**
         * @var FileAnalyzer
         */
        protected SourceAnalyzer $source,
    ) {
        $this->namespace_name = $this->namespace->name ? $this->namespace->name->toString() : '';
    }

    /** whether a return of the file in the namespace is taken, so that nothing after it runs */
    public bool $ends_file = false;

    /**
     * The class-likes the file has declared up to the end of the namespace (see
     * ExpressionResolver::enterConditional())
     *
     * @var array<lowercase-string, 'class'|'interface'|'enum'>
     */
    public array $declared_classlikes = [];

    /**
     * @param bool $after_taken_file_return whether the namespace follows a return of the file that is taken (see
     *     ExpressionResolver::isTakenFileReturnGuard()): only what PHP declares when it compiles the file is there
     * @param array<lowercase-string, 'class'|'interface'|'enum'> $declared_classlikes what the file has declared
     *     before the namespace
     */
    public function collectAnalyzableInformation(
        bool $analyze_statements,
        bool $after_taken_file_return = false,
        array $declared_classlikes = [],
    ): void {
        $leftover_stmts = [];

        if (!isset(self::$public_namespace_constants[strtolower($this->namespace_name)])) {
            self::$public_namespace_constants[strtolower($this->namespace_name)] = [];
        }

        $codebase = $this->getCodebase();

        foreach ($this->namespace->stmts as $stmt) {
            if ($after_taken_file_return && !self::isDeclaredWhenCompiled($stmt)) {
                continue;
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Trait_) {
                $leftover_stmts[] = $stmt;
            } elseif ($stmt instanceof PhpParser\Node\Stmt\ClassLike) {
                $this->collectAnalyzableClassLike($stmt);
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Use_) {
                $this->visitUse($stmt);

                if ($stmt->getDocComment()) {
                    $leftover_stmts[] = new PhpParser\Node\Stmt\Nop($stmt->getAttributes());
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\GroupUse) {
                $this->visitGroupUse($stmt);

                if ($stmt->getDocComment()) {
                    $leftover_stmts[] = new PhpParser\Node\Stmt\Nop($stmt->getAttributes());
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Const_) {
                // a placeholder until the statement is analysed below; set without that analysis, it would replace the
                // type the file's own analysis found
                if ($analyze_statements) {
                    foreach ($stmt->consts as $const) {
                        self::$public_namespace_constants[strtolower($this->namespace_name)][$const->name->name]
                            = Type::getMixed();
                    }
                }

                $leftover_stmts[] = $stmt;
            } else {
                // so that FileAnalyzer::getMethodMutations() finds the methods of a class declared in an `if`, e.g. a
                // parent constructor, as for an `if` outside a namespace (see FileAnalyzer::populateCheckers())
                if ($stmt instanceof PhpParser\Node\Stmt\If_) {
                    $branches = [$stmt, ...$stmt->elseifs];

                    if ($stmt->else) {
                        $branches[] = $stmt->else;
                    }

                    foreach ($branches as $branch) {
                        foreach ($branch->stmts as $if_stmt) {
                            if (($if_stmt instanceof PhpParser\Node\Stmt\Class_
                                    || $if_stmt instanceof PhpParser\Node\Stmt\Enum_)
                                && $if_stmt->name
                                && $this->isScannedDeclaration($if_stmt)
                            ) {
                                $fq_class_name = Type::getFQCLNFromString($if_stmt->name->name, $this->getAliases());
                                $this->source->addConditionalClassAnalyzer(
                                    $fq_class_name,
                                    new ClassAnalyzer($if_stmt, $this, $fq_class_name),
                                );
                            }
                        }
                    }
                }

                $leftover_stmts[] = $stmt;
            }

            $after_taken_file_return = $after_taken_file_return
                || ExpressionResolver::isTakenFileReturnGuard(
                    $codebase,
                    $this->getFilePath(),
                    $stmt,
                    $declared_classlikes,
                );
            $declared_classlikes = self::addDeclaredClassLike($declared_classlikes, $stmt, $this->namespace_name);
        }

        $this->ends_file = $after_taken_file_return;
        $this->declared_classlikes = $declared_classlikes;

        if ($leftover_stmts && $analyze_statements) {
            $statements_analyzer = new StatementsAnalyzer($this, new NodeDataProvider(), true);
            $file_context = $this->source->context;

            if ($file_context !== null) {
                $context = $file_context;
            } else {
                $context = new Context();
                $context->is_global = true;
                $context->defineGlobals();
                $context->collect_exceptions = $codebase->config->check_for_throws_in_global_scope;
            }
            $statements_analyzer->analyze($leftover_stmts, $context);

            if ($statements_analyzer->owns_type_variable_tracker) {
                $statements_analyzer->type_variable_tracker->reconcile(
                    $codebase,
                    new CodeLocation($this, $leftover_stmts[0]),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }

    /**
     * The scanner skips the declarations in a branch of an `if` it knows is not taken, so the class-like may have no
     * storage, or the storage of a declaration in another branch
     */
    private function isScannedDeclaration(PhpParser\Node\Stmt\ClassLike $stmt): bool
    {
        if (!$stmt->name) {
            return false;
        }

        $fq_class_name_lc = strtolower(Type::getFQCLNFromString($stmt->name->name, $this->getAliases()));
        $classlike_storage_provider = $this->getCodebase()->classlike_storage_provider;

        return $classlike_storage_provider->has($fq_class_name_lc)
            && ClassLikeAnalyzer::isStorageDeclaration(
                $classlike_storage_provider->get($fq_class_name_lc),
                $stmt,
                $this->getFilePath(),
            );
    }

    public function collectAnalyzableClassLike(PhpParser\Node\Stmt\ClassLike $stmt): void
    {
        if (!$stmt->name) {
            throw new UnexpectedValueException('Did not expect anonymous class here');
        }

        $fq_class_name = Type::getFQCLNFromString($stmt->name->name, $this->getAliases());

        // not scanned: declared after a return of the file that is taken
        if (!$this->getCodebase()->classlike_storage_provider->has($fq_class_name)) {
            return;
        }

        if ($stmt instanceof PhpParser\Node\Stmt\Class_ || $stmt instanceof PhpParser\Node\Stmt\Enum_) {
            $this->source->addNamespacedClassAnalyzer(
                $fq_class_name,
                new ClassAnalyzer($stmt, $this, $fq_class_name),
            );
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Interface_) {
            $this->source->addNamespacedInterfaceAnalyzer(
                $fq_class_name,
                new InterfaceAnalyzer($stmt, $this, $fq_class_name),
            );
        }
    }

    #[Override]
    public function getNamespace(): string
    {
        return $this->namespace_name;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function setConstType(string $const_name, Union $const_type): void
    {
        self::$public_namespace_constants[strtolower($this->namespace_name)][$const_name] = $const_type;
    }

    /**
     * @return array<string, Union>
     * @psalm-external-mutation-free
     */
    public static function getConstantsForNamespace(string $namespace_name, int $visibility): array
    {
        // @todo this does not allow for loading in namespace constants not already defined in the current sweep
        // namespace names are case-insensitive
        $namespace_name = strtolower($namespace_name);

        if (!isset(self::$public_namespace_constants[$namespace_name])) {
            self::$public_namespace_constants[$namespace_name] = [];
        }

        if ($visibility === ReflectionProperty::IS_PUBLIC) {
            return self::$public_namespace_constants[$namespace_name];
        }

        throw new InvalidArgumentException('Given $visibility not supported');
    }

    /**
     * Forgets the constants of an earlier analysis in the same process
     */
    public static function clearCache(): void
    {
        self::$public_namespace_constants = [];
    }

    #[Override]
    public function getFileAnalyzer(): FileAnalyzer
    {
        return $this->source;
    }

    /**
     * Returns true if $calling_identifier is the same as, or is within with $identifier, in a
     * case-insensitive comparison. Identifiers can be namespaces, classlikes, functions, or methods.
     *
     * @psalm-pure
     * @throws InvalidArgumentException if $identifier is not a valid identifier
     */
    public static function isWithin(string $calling_identifier, string $identifier): bool
    {
        $normalized_calling_ident = self::normalizeIdentifier($calling_identifier);
        $normalized_ident = self::normalizeIdentifier($identifier);

        if ($normalized_calling_ident === $normalized_ident) {
            return true;
        }

        $normalized_calling_ident_parts = self::getIdentifierParts($normalized_calling_ident);
        $normalized_ident_parts = self::getIdentifierParts($normalized_ident);

        if (count($normalized_calling_ident_parts) < count($normalized_ident_parts)) {
            return false;
        }

        for ($i = 0; $i < count($normalized_ident_parts); ++$i) {
            if ($normalized_ident_parts[$i] !== $normalized_calling_ident_parts[$i]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns true if $calling_identifier is the same as or is within any identifier
     * in $identifiers in a case-insensitive comparison, or if $identifiers is empty.
     * Identifiers can be namespaces, classlikes, functions, or methods.
     *
     * @psalm-pure
     * @psalm-assert-if-false !empty $identifiers
     * @param list<string> $identifiers
     */
    public static function isWithinAny(string $calling_identifier, array $identifiers): bool
    {
        if (count($identifiers) === 0) {
            return true;
        }

        foreach ($identifiers as $identifier) {
            if (self::isWithin($calling_identifier, $identifier)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param non-empty-string $fullyQualifiedClassName e.g. '\Psalm\Internal\Analyzer\NamespaceAnalyzer'
     * @return non-empty-string , e.g. 'Psalm'
     * @psalm-pure
     */
    public static function getNameSpaceRoot(string $fullyQualifiedClassName): string
    {
        $root_namespace = (string) preg_replace('/^([^\\\]+).*/', '$1', $fullyQualifiedClassName, 1);
        if ($root_namespace === "") {
            throw new InvalidArgumentException("Invalid classname \"$fullyQualifiedClassName\"");
        }
        return $root_namespace;
    }

    /**
     * @return ($lowercase is true ? lowercase-string : string)
     * @psalm-pure
     */
    public static function normalizeIdentifier(string $identifier, bool $lowercase = true): string
    {
        if ($identifier === "") {
            return "";
        }

        $identifier = $identifier[0] === "\\" ? substr($identifier, 1) : $identifier;
        return $lowercase ? strtolower($identifier) : $identifier;
    }

    /**
     * Splits an identifier into parts, eg `Foo\Bar::baz` becomes ["Foo", "\\", "Bar", "::", "baz"].
     *
     * @return list<non-empty-string>
     * @psalm-pure
     */
    public static function getIdentifierParts(string $identifier): array
    {
        $parts = [];
        while (($pos = strpos($identifier, "\\")) !== false) {
            if ($pos > 0) {
                $part = substr($identifier, 0, $pos);
                assert($part !== "");
                $parts[] = $part;
            }
            $parts[] = "\\";
            $identifier = substr($identifier, $pos + 1);
        }
        if (($pos = strpos($identifier, "::")) !== false) {
            if ($pos > 0) {
                $part = substr($identifier, 0, $pos);
                assert($part !== "");
                $parts[] = $part;
            }
            $parts[] = "::";
            $identifier = substr($identifier, $pos + 2);
        }
        if ($identifier !== "") {
            $parts[] = $identifier;
        }

        return $parts;
    }

    /**
     * Whether PHP declares what the statement declares when it compiles the file, whether or not the statement runs
     *
     * @psalm-capabilities read-props
     */
    public static function isDeclaredWhenCompiled(PhpParser\Node\Stmt $stmt): bool
    {
        return $stmt instanceof PhpParser\Node\Stmt\Function_
            || $stmt instanceof PhpParser\Node\Stmt\Use_
            || $stmt instanceof PhpParser\Node\Stmt\GroupUse
            || ($stmt instanceof PhpParser\Node\Stmt\ClassLike && !ExpressionResolver::isDeclaredAtRuntime($stmt));
    }

    /**
     * @param array<lowercase-string, 'class'|'interface'|'enum'> $declared_classlikes
     * @return array<lowercase-string, 'class'|'interface'|'enum'>
     * @psalm-capabilities read-props
     */
    public static function addDeclaredClassLike(
        array $declared_classlikes,
        PhpParser\Node\Stmt $stmt,
        string $namespace_name,
    ): array {
        if (!$stmt instanceof PhpParser\Node\Stmt\ClassLike
            || $stmt instanceof PhpParser\Node\Stmt\Trait_
            || $stmt->name === null
        ) {
            return $declared_classlikes;
        }

        $name = $namespace_name === '' ? $stmt->name->name : $namespace_name . '\\' . $stmt->name->name;

        $declared_classlikes[strtolower($name)] = match (true) {
            $stmt instanceof PhpParser\Node\Stmt\Interface_ => 'interface',
            $stmt instanceof PhpParser\Node\Stmt\Enum_ => 'enum',
            default => 'class',
        };

        return $declared_classlikes;
    }
}
