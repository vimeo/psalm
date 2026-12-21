<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use InvalidArgumentException;
use Override;
use PhpParser;
use PhpParser\Node\Stmt\Namespace_;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Type;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_pop;
use function assert;
use function count;
use function explode;
use function implode;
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
        $this->file_path = $source->getFilePath();
        $this->file_name = $source->getFileName();
        $this->namespace_name = $this->namespace->name ? $this->namespace->name->toString() : '';
        $this->refreshAliases();
    }

    public function collectAnalyzableInformation(bool $analyze_statements): void
    {
        $leftover_stmts = [];

        self::$public_namespace_constants[strtolower($this->namespace_name)] ??= [];

        foreach ($this->namespace->stmts as $stmt) {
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
                foreach (FileAnalyzer::getClassLikesDeclaredInBlocks($stmt) as $conditional_stmt) {
                    if (($conditional_stmt instanceof PhpParser\Node\Stmt\Class_
                            || $conditional_stmt instanceof PhpParser\Node\Stmt\Enum_)
                        && $conditional_stmt->name
                        && $this->isScannedDeclaration($conditional_stmt)
                    ) {
                        $fq_class_name = Type::getFQCLNFromString(
                            $conditional_stmt->name->name,
                            $this->getAliases(),
                        );
                        $this->source->addConditionalClassAnalyzer(
                            $fq_class_name,
                            new ClassAnalyzer($conditional_stmt, $this, $fq_class_name),
                        );
                    }
                }

                $leftover_stmts[] = $stmt;
            }
        }

        if ($leftover_stmts && $analyze_statements) {
            $codebase = $this->getCodebase();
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
    public static function getConstantsForNamespace(string $namespace_name): array
    {
        // @todo this does not allow for loading in namespace constants not already defined in the current sweep
        // namespace names are case-insensitive
        $namespace_name = strtolower($namespace_name);

        if (!isset(self::$public_namespace_constants[$namespace_name])) {
            self::$public_namespace_constants[$namespace_name] = [];
        }

        return self::$public_namespace_constants[$namespace_name];
    }

    /**
     * @param list<string> $const_names with their namespaces in lowercase
     * @psalm-external-mutation-free
     */
    public static function forgetConstants(array $const_names): void
    {
        foreach ($const_names as $const_name) {
            // the name is an int if the array it comes from had it as a numeric key: define('1', true)
            $const_name_parts = explode('\\', "$const_name");
            $short_const_name = array_pop($const_name_parts);
            unset(self::$public_namespace_constants[implode('\\', $const_name_parts)][$short_const_name]);
        }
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
     * @return lowercase-string
     * @psalm-pure
     */
    public static function normalizeIdentifier(string $identifier): string
    {
        if ($identifier === "") {
            return "";
        }

        $identifier = $identifier[0] === "\\" ? substr($identifier, 1) : $identifier;
        return strtolower($identifier);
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
}
