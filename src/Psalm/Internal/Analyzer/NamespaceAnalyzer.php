<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use InvalidArgumentException;
use Override;
use PhpParser;
use PhpParser\Node\Stmt\Namespace_;
use Psalm\Internal\PhpVisitor\ClassReferencesMigrator;
use Psalm\Type;
use Psalm\Type\Union;

use function array_any;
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
     * What the analysis of every file found, also of the files before the current one: the type of each constant by
     * namespace, and the file declaring it
     *
     * @var array<string, array<string, array{Union, string}>>
     */
    private static array $constants_of_all_files = [];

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
                $this->source->addClassLikeAnalyzer($stmt, $this);
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Use_ || $stmt instanceof PhpParser\Node\Stmt\GroupUse) {
                $this->visitUse($stmt, $this->namespace->stmts);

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
                    $this->source->addClassLikeAnalyzer($conditional_stmt, $this, true);
                }

                $leftover_stmts[] = $stmt;
            }
        }

        if ($analyze_statements && $this->getCodebase()->class_transforms) {
            ClassReferencesMigrator::migrate($this->getCodebase(), $this, $this->namespace->stmts);
        }

        if ($leftover_stmts && $analyze_statements) {
            $this->source->analyzeTopLevelStatements($this, $leftover_stmts);
        }
    }

    #[Override]
    public function getNamespace(): string
    {
        return $this->namespace_name;
    }

    /**
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public function setConstType(string $const_name, Union $const_type): void
    {
        self::$public_namespace_constants[strtolower($this->namespace_name)][$const_name] = $const_type;
        self::$constants_of_all_files[strtolower($this->namespace_name)][$const_name] = [$const_type, $this->file_path];
    }

    /**
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-props|read-globals|write-globals
     */
    public static function getConstantsForNamespace(string $namespace_name): array
    {
        // those of the files analysed since the one including this code
        IncludedBodies::noteRead();

        // @todo this does not allow for loading in namespace constants not already defined in the current sweep
        // namespace names are case-insensitive
        $namespace_name = strtolower($namespace_name);

        if (!isset(self::$public_namespace_constants[$namespace_name])) {
            self::$public_namespace_constants[$namespace_name] = [];
        }

        return self::$public_namespace_constants[$namespace_name];
    }

    /**
     * Forgets the constants of an earlier analysis in the same process
     */
    public static function clearCache(): void
    {
        self::$public_namespace_constants = [];
        self::$constants_of_all_files = [];
    }

    /**
     * Starts the analysis of a file and those it includes, which know the constants of the others from the scan
     *
     * @psalm-capabilities write-globals
     */
    public static function startFile(): void
    {
        self::$public_namespace_constants = [];
    }

    /**
     * Forgets what the analysis found in a file that changed or is gone
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function forgetFile(string $file_path): void
    {
        foreach (self::$constants_of_all_files as $namespace_name => $constants) {
            foreach ($constants as $const_name => [, $declaring_file_path]) {
                if ($declaring_file_path === $file_path) {
                    unset(self::$constants_of_all_files[$namespace_name][$const_name]);
                }
            }
        }
    }

    /**
     * @psalm-capabilities read-props|write-props|read-globals|write-globals
     */
    public static function getConstantOfAnyFile(string $namespace_name, string $const_name): ?Union
    {
        IncludedBodies::noteRead();

        return self::$constants_of_all_files[strtolower($namespace_name)][$const_name][0] ?? null;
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

        return array_any(
            $identifiers,
            static fn(string $identifier): bool => self::isWithin($calling_identifier, $identifier),
        );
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
