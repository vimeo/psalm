<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Closure;
use InvalidArgumentException;
use Override;
use PhpParser;
use PhpParser\NodeFinder;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\DocComment;
use Psalm\FileManipulation;
use Psalm\Internal\Codebase\CliOutput;
use Psalm\Internal\Codebase\MixinLookup;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Type\Comparator\LowerBoundProof;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\PurityArguments;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateLowerBoundDeclaration;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ContainsClassLikeVisitor;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Issue\DeprecatedClass;
use Psalm\Issue\DeprecatedInterface;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\InaccessibleProperty;
use Psalm\Issue\InheritorViolation;
use Psalm\Issue\InternalClass;
use Psalm\Issue\InvalidClass;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\InvalidTemplateParam;
use Psalm\Issue\MissingDependency;
use Psalm\Issue\MissingTemplateParam;
use Psalm\Issue\ReservedWord;
use Psalm\Issue\TooManyTemplateParams;
use Psalm\Issue\UndefinedAttributeClass;
use Psalm\Issue\UndefinedClass;
use Psalm\Issue\UndefinedDocblockClass;
use Psalm\Issue\UnsafeStaticAccess;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeExistenceCheckEvent;
use Psalm\StatementsSource;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_diff_key;
use function array_fill_keys;
use function array_keys;
use function array_pop;
use function array_search;
use function array_slice;
use function count;
use function end;
use function explode;
use function gettype;
use function implode;
use function in_array;
use function preg_match;
use function reset;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * @internal
 */
abstract class ClassLikeAnalyzer extends SourceAnalyzer
{
    public const VISIBILITY_PUBLIC = 1;
    public const VISIBILITY_PROTECTED = 2;
    public const VISIBILITY_PRIVATE = 3;

    /**
     * The names PHP reserves, which no class, interface, trait or enum can take, with the PHP version that reserves
     * them (see `reserved_class_names` in zend_compile.c)
     */
    public const RESERVED_CLASS_NAMES = [
        'bool' => 7_00_00,
        'false' => 7_00_00,
        'float' => 7_00_00,
        'int' => 7_00_00,
        'null' => 7_00_00,
        'parent' => 7_00_00,
        'self' => 7_00_00,
        'static' => 7_00_00,
        'string' => 7_00_00,
        'true' => 7_00_00,
        'iterable' => 7_01_00,
        'void' => 7_01_00,
        'object' => 7_02_00,
        'mixed' => 8_00_00,
        'never' => 8_01_00,
        'array' => 8_05_00,
        'callable' => 8_05_00,
    ];

    public const GETTYPE_TYPES = [
        'boolean' => true,
        'integer' => true,
        'double' => true,
        'string' => true,
        'array' => true,
        'object' => true,
        'resource' => true,
        'resource (closed)' => true,
        'NULL' => true,
        'unknown type' => true,
    ];

    public FileAnalyzer $file_analyzer;

    /**
     * The parent class
     */
    protected ?string $parent_fq_class_name = null;

    protected ClassLikeStorage $storage;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        protected PhpParser\Node\Stmt\ClassLike $class,
        SourceAnalyzer $source,
        protected string $fq_class_name,
    ) {
        $this->source = $source;
        $this->file_path = $source->getFilePath();
        $this->file_name = $source->getFileName();
        $this->file_analyzer = $source->getFileAnalyzer();
        $codebase = $source->getCodebase();
        $this->storage = $codebase->classlike_storage_provider->get($fq_class_name);
    }

    /**
     * Registers a class-like's own docblock `@psalm-suppress` annotations for the
     * unused-suppression check, so redundant ones are reported (UnusedPsalmSuppress)
     * like member-level suppressions already are. The taint issues among them are suppressed
     * where reported in the class-like (see TaintFlowGraph::addSuppressions()).
     *
     * Uses the docblock suppressions recorded during scanning, keyed by the char offset of
     * the issue name. Suppressions added programmatically by plugins land only in
     * $storage->suppressed_issues and, having no source location, must not be reported.
     */
    public static function registerDocblockSuppressions(
        ClassLikeStorage $storage,
        string $file_path,
        Codebase $codebase,
    ): void {
        $suppressed_issues = $storage->docblock_suppressed_issues;

        if ($storage->stmt_location !== null) {
            $codebase->taint_flow_graph?->addSuppressions(
                $suppressed_issues,
                $storage->stmt_location->file_path,
                $storage->stmt_location->raw_file_start,
                $storage->stmt_location->raw_file_end,
            );
        }

        IssueBuffer::addUnusedDocblockSuppressions(
            $codebase,
            $storage->location !== null ? $storage->location->file_path : $file_path,
            $suppressed_issues,
        );
    }

    /**
     * Analyzes method $method_name of this class run on an object of a class inheriting it, `$this` in $context (see
     * InheritedMethodTaints)
     */
    public function analyzeMethodForInheritingClass(string $method_name, Context $context): void
    {
        // the method runs under the strict_types of its own file, the code of the caller under its own
        $strict_types = $context->strict_types;

        $this->getFunctionLikeAnalyzer($method_name)?->analyze($context, new NodeDataProvider(), null, true);

        $context->strict_types = $strict_types;
    }

    /**
     * @param string $method_name the name the method is called by, which can be the alias of a trait method
     */
    public function getMethodMutations(
        string $method_name,
        Context $context,
    ): void {
        $project_analyzer = $this->getFileAnalyzer()->project_analyzer;
        $codebase = $project_analyzer->getCodebase();

        // only the method PHP calls is analyzed: not the one of the class when an alias of a trait method is
        // called, nor the one of a trait when the class overrides it
        $called_method_id = $codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($context->self ?: $this->fq_class_name, strtolower($method_name)),
        );
        $actual_method_name = $called_method_id !== null ? $called_method_id->method_name : $method_name;

        // the method runs under the strict_types of its own file, the code of the caller under its own
        $strict_types = $context->strict_types;

        // what the caller established about its own variables says nothing about the method's
        $context->clauses = [];

        $is_own_method = $called_method_id !== null
            && strtolower($called_method_id->fq_class_name) === strtolower($this->fq_class_name);

        if ($called_method_id === null || $is_own_method) {
            $method_analyzer = $this->getFunctionLikeAnalyzer($actual_method_name);

            // nothing is reported in an ignored file: only what the method initialises matters
            if ($method_analyzer !== null
                && !($codebase->config->mustBeIgnored($this->getFilePath())
                    && self::returnsWithoutReachingThis($method_analyzer->getFunctionLikeNode()))
            ) {
                self::analyzeCalledMethod($method_analyzer, $context);
            }
        }

        if (!$is_own_method) {
            foreach ($this->class->stmts as $stmt) {
                if ($stmt instanceof PhpParser\Node\Stmt\TraitUse) {
                    $this->getTraitUseMethodMutations(
                        $stmt,
                        $this->source->getAliases(),
                        $actual_method_name,
                        $called_method_id,
                        $context,
                    );
                }
            }
        }

        $context->strict_types = $strict_types;
    }

    /**
     * Whether the method initialises no property of the object it is called on and the code calling it goes on
     */
    private static function returnsWithoutReachingThis(PhpParser\Node\FunctionLike $method): bool
    {
        $stmts = $method->getStmts() ?? [];

        // the constructor may end at the call of a method that only throws
        return ScopeAnalyzer::getControlActions($stmts, null, [], false) !== [ScopeAnalyzer::ACTION_END]
            && (new NodeFinder())->findFirst(
                $stmts,
                // a method called statically gets `$this` if it is not static
                static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\StaticCall
                    || $node instanceof PhpParser\Node\Expr\Include_
                    || ($node instanceof PhpParser\Node\Expr\Variable && $node->name === 'this'),
            ) === null;
    }

    /**
     * Analyses the body of a method in the context of the code calling it, which goes on after a `return` of the method
     */
    private static function analyzeCalledMethod(MethodAnalyzer $method_analyzer, Context $context): void
    {
        // the code calling the method may use its result, which says nothing of the calls the method makes
        $inside_use = [
            $context->inside_assignment,
            $context->inside_return,
            $context->inside_call,
            $context->inside_general_use,
            $context->inside_conditional,
            $context->inside_throw,
            $context->inside_isset,
        ];

        $context->inside_assignment = false;
        $context->inside_return = false;
        $context->inside_call = false;
        $context->inside_general_use = false;
        $context->inside_conditional = false;
        $context->inside_throw = false;
        $context->inside_isset = false;

        // the offset of a branch of the calling code means nothing in the method
        $caller_branch_point = $context->branch_point;
        $context->branch_point = null;

        $method_analyzer->analyze($context, new NodeDataProvider(), null, true);

        $context->branch_point = $caller_branch_point;

        [
            $context->inside_assignment,
            $context->inside_return,
            $context->inside_call,
            $context->inside_general_use,
            $context->inside_conditional,
            $context->inside_throw,
            $context->inside_isset,
        ] = $inside_use;

        if ($method_analyzer->mayReturn()) {
            $context->has_returned = false;
        }
    }

    /**
     * The declaration of a trait in the file of its method at $method_location, with the names the `use` statements
     * before it give
     *
     * @return array{PhpParser\Node\Stmt\Trait_, FileAnalyzer, Aliases}|null
     */
    private static function getRealTraitDeclaration(
        ProjectAnalyzer $project_analyzer,
        string $fq_trait_name,
        CodeLocation $method_location,
    ): ?array {
        $file_path = $method_location->file_path;
        $file_analyzer = new FileAnalyzer(
            $project_analyzer,
            $file_path,
            $project_analyzer->getConfig()->shortenFileName($file_path),
        );
        $stmts = $project_analyzer->getCodebase()->getStatementsForFile($file_path);
        $position = $method_location->raw_file_start;

        $trait_node = (new NodeFinder())->findFirst(
            $stmts,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\Trait_
                && strtolower((string) $node->getAttribute('resolvedName')) === strtolower($fq_trait_name)
                && (int) $node->getAttribute('startFilePos') <= $position
                && (int) $node->getAttribute('endFilePos') >= $position,
        );

        if (!$trait_node instanceof PhpParser\Node\Stmt\Trait_) {
            return null;
        }

        $alias_source = $file_analyzer;
        $scope_stmts = $stmts;

        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Namespace_
                && (int) $stmt->getAttribute('startFilePos') <= $position
                && (int) $stmt->getAttribute('endFilePos') >= $position
            ) {
                $alias_source = new NamespaceAnalyzer($stmt, $file_analyzer);
                $scope_stmts = $stmt->stmts;
            }
        }

        foreach ($scope_stmts as $stmt) {
            if ((int) $stmt->getAttribute('startFilePos') > $position) {
                break;
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Use_ || $stmt instanceof PhpParser\Node\Stmt\GroupUse) {
                $alias_source->visitUse($stmt, $scope_stmts);
            }
        }

        return [$trait_node, $file_analyzer, $alias_source->getAliases()];
    }

    /**
     * Collects the mutations of a method defined by a trait used in the class, or by a trait that trait uses
     *
     * @param array<lowercase-string, true> $using_traits the traits whose `use` statements led to this one
     */
    private function getTraitUseMethodMutations(
        PhpParser\Node\Stmt\TraitUse $stmt,
        Aliases $aliases,
        string $method_name,
        ?MethodIdentifier $called_method_id,
        Context $context,
        array $using_traits = [],
    ): void {
        $project_analyzer = $this->getFileAnalyzer()->project_analyzer;
        $codebase = $project_analyzer->getCodebase();

        foreach ($stmt->traits as $trait) {
            $fq_trait_name = $codebase->classlikes->getUnAliasedName(
                self::getFQCLNFromNameObject($trait, $aliases),
            );

            $fq_trait_name_lc = strtolower($fq_trait_name);

            // a trait that uses itself, which the Populator reports as a CircularReference
            if (isset($using_traits[$fq_trait_name_lc])
                || !$codebase->classlikes->hasFullyQualifiedTraitName($fq_trait_name)
            ) {
                continue;
            }

            $trait_storage = $codebase->classlike_storage_provider->get($fq_trait_name);
            $method_location = $trait_storage->methods[strtolower($method_name)]->location ?? null;

            // a stub that leaves out the method keeps the one of the trait it describes, declared in another file
            if ($method_location !== null
                && ClassAnalyzer::keepsTheRealMethod($trait_storage, strtolower($method_name))
            ) {
                $real_declaration = self::getRealTraitDeclaration($project_analyzer, $fq_trait_name, $method_location);

                if ($real_declaration === null) {
                    continue;
                }

                [$trait_node, $trait_file_analyzer, $trait_aliases] = $real_declaration;
            } else {
                $trait_file_analyzer = $project_analyzer->getFileAnalyzerForClassLike($fq_trait_name);
                $trait_node = $codebase->classlikes->getTraitNode($fq_trait_name);
                $trait_aliases = $trait_storage->aliases;
            }

            if ($trait_aliases === null) {
                continue;
            }

            $trait_analyzer = new TraitAnalyzer(
                $trait_node,
                $trait_file_analyzer,
                $trait_storage->name,
                $trait_aliases,
                $this->parent_fq_class_name,
                $this->fq_class_name,
            );

            foreach ($trait_node->stmts as $trait_stmt) {
                if ($trait_stmt instanceof PhpParser\Node\Stmt\TraitUse) {
                    $this->getTraitUseMethodMutations(
                        $trait_stmt,
                        $trait_aliases,
                        $method_name,
                        $called_method_id,
                        $context,
                        $using_traits + [$fq_trait_name_lc => true],
                    );
                } elseif ($trait_stmt instanceof PhpParser\Node\Stmt\ClassMethod &&
                    strtolower($trait_stmt->name->name) === strtolower($method_name)
                ) {
                    $method_analyzer = new MethodAnalyzer($trait_stmt, $trait_analyzer);

                    // only the method PHP calls is analyzed: a class that overrides the method of a trait
                    // doesn't run the one of the trait
                    if ($called_method_id !== null
                        && (string) $method_analyzer->getMethodId() !== (string) $called_method_id
                    ) {
                        continue;
                    }

                    ClosureAnalyzer::resetInferredParamTypesInRange(
                        $codebase,
                        $trait_analyzer->getFilePath(),
                        $trait_stmt->getStartFilePos(),
                        $trait_stmt->getEndFilePos(),
                    );

                    self::analyzeCalledMethod($method_analyzer, $context);
                }
            }

            $trait_file_analyzer->clearSourceBeforeDestruction();
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function getFunctionLikeAnalyzer(string $method_name): ?MethodAnalyzer
    {
        foreach ($this->class->stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod &&
                strtolower($stmt->name->name) === strtolower($method_name)
            ) {
                return new MethodAnalyzer($stmt, $this);
            }
        }

        return null;
    }

    /**
     * Whether the name is one of the type names that can't be a class name. A name that only a later PHP version
     * reserves is not, if the analysed code has a class of that name.
     *
     * @psalm-mutation-free
     */
    public static function isReservedClassName(string $fq_class_name, ?Codebase $codebase): bool
    {
        $name_parts = explode('\\', strtolower($fq_class_name));
        $reserved_since = self::RESERVED_CLASS_NAMES[end($name_parts)] ?? null;

        if ($reserved_since === null) {
            return $name_parts === ['resource'];
        }

        return $codebase === null
            || $codebase->analysis_php_version_id >= $reserved_since
            || $codebase->classlikes->getStorageFor($fq_class_name) === null;
    }

    /**
     * Reports a reference to a class deprecated or internal to other code, from outside that class
     *
     * @param PhpParser\Node $class_node how the code names the class, maybe by an alias deprecated on its own
     * @param bool $uses_class false when the reference only names the class (`Foo::class`), which, like a type,
     *                         does not use code internal to another namespace
     * @return bool whether the class is deprecated and referenced from outside it
     */
    public static function checkClassReferenceProhibitions(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ClassLikeStorage $storage,
        string $fq_class_name,
        PhpParser\Node $class_node,
        CodeLocation $code_location,
        bool $uses_class = true,
    ): bool {
        if (strtolower($fq_class_name) === strtolower($context->self ?? '')) {
            return false;
        }

        $deprecated = $storage->deprecated;

        if (!$deprecated && $class_node instanceof PhpParser\Node\Name) {
            $written_name = self::getFQCLNFromNameObject($class_node, $statements_analyzer->getAliases());

            if ($statements_analyzer->codebase->classlikes->isDeprecatedAlias($written_name)) {
                $deprecated = true;
                $fq_class_name = $written_name;
            }
        }

        if ($deprecated) {
            IssueBuffer::maybeAdd(
                $storage->is_interface
                    ? new DeprecatedInterface(
                        'Interface ' . $fq_class_name . ' is marked as deprecated',
                        $code_location,
                        $fq_class_name,
                    )
                    : new DeprecatedClass(
                        'Class ' . $fq_class_name . ' is marked as deprecated',
                        $code_location,
                        $fq_class_name,
                    ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        // the initializations pass analyzes the code again
        if ($uses_class && !$context->collect_initializations && $storage->internal !== []) {
            $caller_identifier = $statements_analyzer->getFullyQualifiedFunctionMethodOrNamespaceName() ?? '';

            if (!NamespaceAnalyzer::isWithinAny($caller_identifier, $storage->internal)) {
                IssueBuffer::maybeAdd(
                    new InternalClass(
                        $fq_class_name . ' is internal to ' . InternalClass::listToPhrase($storage->internal)
                            . ' but called from ' . ($caller_identifier ?: 'root namespace'),
                        $code_location,
                        $fq_class_name,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        return $deprecated;
    }

    /**
     * Reports a class, interface or trait internal to other code that $user_name extends, implements or uses
     *
     * @param array<string> $suppressed_issues
     */
    protected static function checkInternalInheritance(
        ClassLikeStorage $inherited_storage,
        string $inherited_name,
        string $user_name,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        if (NamespaceAnalyzer::isWithinAny($user_name, $inherited_storage->internal)) {
            return;
        }

        IssueBuffer::maybeAdd(
            new InternalClass(
                $inherited_name . ' is internal to ' . InternalClass::listToPhrase($inherited_storage->internal)
                    . ' but called from ' . $user_name,
                $code_location,
                $inherited_name,
            ),
            $suppressed_issues,
        );
    }

    /**
     * Reports a static member of the trait $fq_class_name accessed on the trait, and returns whether it is one
     */
    public static function checkTraitMemberAccess(
        StatementsAnalyzer $statements_analyzer,
        string $fq_class_name,
        PhpParser\Node $class_node,
    ): bool {
        if (!$statements_analyzer->codebase->classlikes->traitExists($fq_class_name)) {
            return false;
        }

        IssueBuffer::maybeAdd(
            new DeprecatedSyntax(
                PhpDeprecations::getDeprecatedSinceMessage(
                    'Accessing a static member directly on the trait ' . $fq_class_name,
                    8_01_00,
                    null,
                ) . ', access it on a class using the trait',
                new CodeLocation($statements_analyzer, $class_node),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        return true;
    }

    /**
     * Whether the storage was built from this declaration. The scanner skips a declaration under a guard it knows
     * to be false (`if (interface_exists(...))` for a missing interface) and takes the class from another one, e.g.
     * in the `else`.
     *
     * @psalm-capabilities read-props
     */
    public static function isStorageDeclaration(
        ClassLikeStorage $storage,
        PhpParser\Node\Stmt\ClassLike $stmt,
        string $file_path,
    ): bool {
        $stmt_location = $storage->stmt_location;

        if ($stmt_location === null
            || ($stmt_location->file_path === $file_path
                && $stmt_location->raw_file_start === (int) $stmt->getAttribute('startFilePos'))
        ) {
            return true;
        }

        // a stub keeps the methods it leaves out from the declaration of the class it describes
        if ($storage->stubbed) {
            foreach ($storage->methods as $method_storage) {
                $location = $method_storage->location;
                if (!$method_storage->stubbed
                    && $location !== null
                    && $location->file_path === $file_path
                    && $location->raw_file_start >= (int) $stmt->getAttribute('startFilePos')
                    && $location->raw_file_end <= (int) $stmt->getAttribute('endFilePos')
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A new context of the class-like. It inherits the classes an existence check of the file vouches
     * for, but only those the codebase doesn't have: a check of one it has (`class_exists(Foo::class);` to preload
     * it) must not make calls on it mixed
     *
     * @psalm-capabilities read-props
     */
    protected function createClassLikeContext(?Context $global_context): Context
    {
        $class_context = new Context($this->fq_class_name);
        $class_context->parent = $this->parent_fq_class_name;
        // the imported trait methods have this context too, wherever the trait is declared
        $class_context->in_cli_only_class = CliOutput::isCliOnlyLoaded($this->getCodebase(), $this->fq_class_name);

        if (!$global_context) {
            return $class_context;
        }

        $classlike_storage_provider = $this->getCodebase()->classlike_storage_provider;

        foreach ($global_context->phantom_classes as $class_name => $_) {
            if (!$classlike_storage_provider->has($class_name)) {
                $class_context->phantom_classes[$class_name] = true;

                if (isset($global_context->negated_phantom_classes[$class_name])) {
                    $class_context->negated_phantom_classes[$class_name] = true;
                }
            }
        }

        return $class_context;
    }

    /**
     * Reports a class-like named after a type or a keyword, and returns false if it can't be analysed
     *
     * @param array<array-key, string> $suppressed_issues
     */
    protected static function checkClassLikeName(
        StatementsSource $source,
        string $kind,
        PhpParser\Node\Identifier $name,
        string $fq_class_name,
        array $suppressed_issues,
    ): bool {
        // PHP allows the name `resource`, only reported for a class or an enum
        $is_allowed = $name->toLowerString() === 'resource' && in_array($kind, ['an interface', 'a trait'], true);

        if (!$is_allowed && self::isReservedClassName($fq_class_name, $source->getCodebase())) {
            IssueBuffer::maybeAdd(
                new ReservedWord(
                    $name->name . ' is a reserved word',
                    new CodeLocation($source, $name, null, true),
                    $name->name,
                ),
                $suppressed_issues,
            );

            return false;
        }

        $message = PhpDeprecations::getClassLikeNameMessage($kind, $name->name, true);

        if ($message !== null) {
            IssueBuffer::maybeAdd(
                new ReservedWord($message, new CodeLocation($source, $name), $name->name),
                $suppressed_issues,
            );
        }

        return true;
    }

    /**
     * Reports the class constants PHP deprecates the names of
     *
     * @param array<array-key, string> $suppressed_issues
     */
    public static function checkDeprecatedConstantNames(
        StatementsSource $source,
        PhpParser\Node\Stmt\ClassConst $stmt,
        array $suppressed_issues,
    ): void {
        foreach ($stmt->consts as $const) {
            if ($const->name->toLowerString() === 'namespace') {
                IssueBuffer::maybeAdd(
                    new DeprecatedSyntax(
                        PhpDeprecations::getDeprecatedSinceMessage('A class constant named namespace', 8_06_00, null)
                            . ', rename it',
                        new CodeLocation($source, $const),
                    ),
                    $suppressed_issues,
                );
            }
        }
    }

    /**
     * `Missing&A` as `A&Missing`: what `A` declares is known, whatever the order of the intersection
     *
     * @param (Closure(ClassLikeStorage): bool)|null $has_member whether a class has the member used: the missing class
     *     may have one the others don't
     */
    public static function putExistingClassFirst(
        Codebase $codebase,
        TNamedObject $type,
        ?Closure $has_member = null,
    ): TNamedObject {
        $intersection_types = $type->getIntersectionTypes();

        if ($intersection_types === []
            || $type->value === 'static'
            || $codebase->classOrInterfaceOrEnumExists($type->value)
        ) {
            return $type;
        }

        foreach ($intersection_types as $key => $intersection_type) {
            if ($intersection_type instanceof TNamedObject
                && $codebase->classOrInterfaceOrEnumExists($intersection_type->value)
                && ($has_member === null
                    || $has_member($codebase->classlike_storage_provider->get(
                        $codebase->classlikes->getUnAliasedName($intersection_type->value),
                    )))
            ) {
                $missing_type = $type->setIntersectionTypes([]);
                unset($intersection_types[$key]);

                return $intersection_type->setIntersectionTypes([
                    ...$intersection_type->getIntersectionTypes(),
                    $missing_type->getKey() => $missing_type,
                    ...$intersection_types,
                ]);
            }
        }

        return $type;
    }

    /**
     * Whether a class has a method or a `@method`
     *
     * @psalm-mutation-free
     */
    public static function declaresMethod(ClassLikeStorage $storage, string $method_name): bool
    {
        $method_name_lc = strtolower($method_name);

        return isset($storage->declaring_method_ids[$method_name_lc])
            || isset($storage->pseudo_methods[$method_name_lc])
            || isset($storage->pseudo_static_methods[$method_name_lc]);
    }

    /**
     * Whether the class of an object is missing, which is reported
     */
    public static function isOfAMissingClass(
        StatementsSource $statements_source,
        Context $context,
        CodeLocation $location,
        TNamedObject $type,
    ): bool {
        return self::checkFullyQualifiedClassLikeName(
            $statements_source,
            $type->value,
            $location,
            $context,
            $statements_source->getSuppressedIssues(),
            new ClassLikeNameOptions(true, from_docblock: $type->from_docblock, of_a_value: true),
        ) === false;
    }

    /**
     * @param  array<string>    $suppressed_issues
     */
    public static function checkFullyQualifiedClassLikeName(
        StatementsSource $statements_source,
        string $fq_class_name,
        CodeLocation $code_location,
        ?Context $context,
        array $suppressed_issues,
        ?ClassLikeNameOptions $options = null,
        bool $check_classes = true,
    ): ?bool {
        $options ??= new ClassLikeNameOptions();

        $codebase = $statements_source->getCodebase();
        if ($fq_class_name === '') {
            if (IssueBuffer::accepts(
                new UndefinedClass(
                    'Class or interface <empty string> does not exist',
                    $code_location,
                    'empty string',
                ),
                $suppressed_issues,
            )) {
                return false;
            }

            return null;
        }

        if (str_starts_with($fq_class_name, '\\')) {
            $fq_class_name = substr($fq_class_name, 1);
        }

        if (in_array($fq_class_name, ['callable', 'iterable', 'self', 'static', 'parent'], true)) {
            return true;
        }

        if (self::isReservedClassName($fq_class_name, $codebase)) {
            $class_name_parts = explode('\\', $fq_class_name);
            $class_name = array_pop($class_name_parts);

            IssueBuffer::maybeAdd(
                new ReservedWord(
                    $class_name . ' is a reserved word',
                    $code_location,
                    $class_name,
                ),
                $suppressed_issues,
            );

            return null;
        }

        $reference_location = $options->inferred ? null : $code_location;

        $class_exists = $codebase->classlikes->classExists($fq_class_name, $reference_location, $context);
        $interface_exists = !$class_exists
            && $codebase->classlikes->interfaceExists($fq_class_name, $reference_location, $context);
        $enum_exists = !$class_exists
            && !$interface_exists
            && $codebase->classlikes->enumExists($fq_class_name, $reference_location, $context);

        if (!$class_exists
            && !($interface_exists && $options->allow_interface)
            && !($enum_exists && $options->allow_enum)
        ) {
            // a class an existence check of the context vouches for
            if (!$check_classes || $context?->isPhantomClass($fq_class_name)) {
                return null;
            }

            if ($options->allow_trait
                && $codebase->classlikes->traitExists($fq_class_name, $reference_location, $context)
            ) {
                return null;
            }

            $kind = match (true) {
                $options->from_docblock => 'Docblock-defined class, interface or enum named ',
                $options->from_attribute => 'Attribute class ',
                default => 'Class, interface or enum named ',
            };

            return IssueBuffer::acceptsOrRecords(
                self::getUndefinedClassIssue(
                    $options,
                    $kind . $fq_class_name . ' does not exist',
                    $code_location,
                    $fq_class_name,
                ),
                $suppressed_issues,
            ) ? false : null;
        }

        $aliased_name = $codebase->classlikes->getUnAliasedName(
            $fq_class_name,
        );

        // Built-in classlikes only referenced via strings were never queued for scanning
        $codebase->scanner->registerReflectedClassLikeStorage($aliased_name);

        try {
            $class_storage = $codebase->classlike_storage_provider->get($aliased_name);
        } catch (InvalidArgumentException $e) {
            if (!$options->inferred) {
                throw $e;
            }

            return null;
        }

        $branch_context = $options->context ?? $context;

        // The class is known to Psalm (its stubbed definition is always loaded so analysis is
        // unaffected), but a native symbol introduced in a later PHP version is undefined when
        // analysing an older version without a polyfill. The issue is reported without halting
        // resolution, so the rest of the analysis still sees the symbol's real shape.
        //
        // Attributes are a PHP 8.0 feature: below 8.0 an `#[...]` is an inert comment that
        // references no class, so attribute-class availability is not reported there.
        if ($check_classes
            && !$options->of_a_value
            && !$class_storage->user_defined
            && $class_storage->since_php_version_id !== null
            && ($codebase->getGuardedPhpVersionId($branch_context) ?? $codebase->analysis_php_version_id)
                < $class_storage->since_php_version_id
            && !($options->from_attribute && $codebase->analysis_php_version_id < 8_00_00)
            && !$codebase->isClassLikePolyfilled($class_storage->name)
        ) {
            IssueBuffer::maybeAdd(
                self::getUndefinedClassIssue(
                    $options,
                    $class_storage->name . ' '
                        . $codebase->getUnavailableSymbolMessageSuffix($class_storage->since_php_version_id),
                    $code_location,
                    $class_storage->name,
                ),
                $suppressed_issues,
            );
        }

        if ($check_classes && $options->required_at_runtime && !$class_storage->user_defined) {
            ExtensionRequirementAnalyzer::check(
                $codebase,
                $class_storage->name,
                true,
                $code_location,
                $branch_context,
                $suppressed_issues,
            );
        }

        foreach ($class_storage->invalid_dependencies as $dependency_class_name => $_) {
            // if the implemented/extended class is stubbed, it may not yet have
            // been hydrated
            if ($codebase->classlike_storage_provider->has($dependency_class_name)) {
                continue;
            }

            // what the class has from the missing class-like is unknown: the analysis stops here, also in a loop
            if (IssueBuffer::acceptsOrRecords(
                new MissingDependency(
                    $fq_class_name . ' depends on class or interface '
                        . $dependency_class_name . ' that does not exist',
                    $code_location,
                    $dependency_class_name,
                ),
                $suppressed_issues,
            )) {
                return false;
            }
        }

        // a name with the casing of a `use` statement of the file is reported there
        if (!$options->inferred
            && (($class_exists && !$codebase->classHasCorrectCasing($fq_class_name))
                || ($interface_exists && !$codebase->interfaceHasCorrectCasing($fq_class_name))
                || ($enum_exists && !$codebase->classlikes->enumHasCorrectCasing($fq_class_name)))
            && !in_array($fq_class_name, $statements_source->getAliases()->uses, true)
        ) {
            IssueBuffer::maybeAdd(
                new InvalidClass(
                    'Class, interface or enum ' . $fq_class_name . ' has wrong casing',
                    $code_location,
                    $fq_class_name,
                ),
                $suppressed_issues,
            );
        }

        if (!$options->inferred && $codebase->config->eventDispatcher->after_classlike_exists_checks !== []) {
            $event = new AfterClassLikeExistenceCheckEvent(
                $fq_class_name,
                $code_location,
                $statements_source,
                $codebase,
                [],
            );

            $codebase->config->eventDispatcher->dispatchAfterClassLikeExistenceCheck($event);
            FileManipulationBuffer::add($code_location->file_path, $event->getFileReplacements());
        }

        return true;
    }

    /**
     * The issue for a missing class, by where the code names it
     *
     * @psalm-pure
     */
    private static function getUndefinedClassIssue(
        ClassLikeNameOptions $options,
        string $message,
        CodeLocation $code_location,
        string $fq_class_name,
    ): UndefinedDocblockClass|UndefinedAttributeClass|UndefinedClass {
        return match (true) {
            $options->from_docblock => new UndefinedDocblockClass($message, $code_location, $fq_class_name),
            $options->from_attribute => new UndefinedAttributeClass($message, $code_location, $fq_class_name),
            default => new UndefinedClass($message, $code_location, $fq_class_name),
        };
    }

    /**
     * Gets the fully-qualified class name from a Name object of the analysed code, and records that the code
     * depends on the `use` import the name may go through
     */
    public static function getFQCLNFromNameReference(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Name $class_name,
        Context $context,
    ): string {
        $fq_class_name = self::getFQCLNFromNameObject($class_name, $statements_analyzer->getAliases());

        if ($context->calling_method_id !== null && !$class_name instanceof PhpParser\Node\Name\FullyQualified) {
            $statements_analyzer->codebase->addReferenceToUseAlias(
                $class_name->getFirst(),
                $statements_analyzer->getFilePath(),
                $context,
            );
        }

        return $fq_class_name;
    }

    /**
     * Gets the fully-qualified class name from a Name object
     *
     * @psalm-capabilities read-props
     */
    public static function getFQCLNFromNameObject(
        PhpParser\Node\Name $class_name,
        Aliases $aliases,
    ): string {
        $resolved_name = $class_name->getAttribute('resolvedName');

        if ($resolved_name) {
            return $resolved_name;
        }

        if ($class_name instanceof PhpParser\Node\Name\FullyQualified) {
            return $class_name->toString();
        }

        if (in_array($class_name->toString(), ['self', 'static', 'parent'], true)) {
            return $class_name->getFirst();
        }

        return Type::getFQCLNFromString(
            $class_name->toCodeString(),
            $aliases,
        );
    }

    /**
     * @psalm-mutation-free
     * @return array<lowercase-string, string>
     */
    #[Override]
    public function getAliasedClassesFlipped(): array
    {
        if ($this->source instanceof NamespaceAnalyzer || $this->source instanceof FileAnalyzer) {
            return $this->source->getAliasedClassesFlipped();
        }

        return [];
    }

    /**
     * @psalm-mutation-free
     * @return array<string, string>
     */
    #[Override]
    public function getAliasedClassesFlippedReplaceable(): array
    {
        if ($this->source instanceof NamespaceAnalyzer || $this->source instanceof FileAnalyzer) {
            return $this->source->getAliasedClassesFlippedReplaceable();
        }

        return [];
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFQCLN(): string
    {
        return $this->fq_class_name;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getClassName(): ?string
    {
        return $this->class->name->name ?? null;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, array<string, Union>>|null
     */
    #[Override]
    public function getTemplateTypeMap(): ?array
    {
        return $this->storage->template_types;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getParentFQCLN(): ?string
    {
        return $this->parent_fq_class_name;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function isStatic(): bool
    {
        return false;
    }

    /**
     * Gets the Psalm type from a particular value
     */
    public static function getTypeFromValue(mixed $value): Union
    {
        switch (gettype($value)) {
            case 'boolean':
                if ($value) {
                    return Type::getTrue();
                }

                return Type::getFalse();

            case 'integer':
                return Type::getInt(false, $value);

            case 'double':
                return Type::getFloat($value);

            case 'string':
                return Type::getString($value);

            case 'array':
                return Type::getArray();

            case 'NULL':
                return Type::getNull();

            default:
                return Type::getMixed();
        }
    }

    /**
     * `static::` may be a subclass, which has no private member of the class, or one of its own
     *
     * @param string $member the member of the class, as written after `self::`
     */
    public static function checkPrivateMemberThroughStatic(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node $class,
        string $kind,
        string $member,
    ): void {
        if (!$class instanceof PhpParser\Node\Name
            || $class->toLowerString() !== 'static'
            || $context->self === null
        ) {
            return;
        }

        $class_storage = $statements_analyzer->codebase->classlike_storage_provider->get($context->self);

        // `@final` classes and enums are final too
        if ($class_storage->final || $class_storage->anonymous) {
            return;
        }

        IssueBuffer::maybeAdd(
            new UnsafeStaticAccess(
                'Private ' . $kind . ' ' . $class_storage->name . '::' . $member
                    . ' is used through static::, which may be a subclass: use self::' . $member,
                new CodeLocation($statements_analyzer, $class),
                $class_storage->name,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * @param  string[]         $suppressed_issues
     */
    public static function checkPropertyVisibility(
        string $property_id,
        Context $context,
        SourceAnalyzer $source,
        CodeLocation $code_location,
        array $suppressed_issues,
        bool $emit_issues = true,
        bool $is_write = false,
    ): ?bool {
        [$fq_class_name, $property_name] = explode('::$', $property_id);

        $codebase = $source->getCodebase();

        $has_visibility_provider = $codebase->properties->property_visibility_provider->has($fq_class_name);

        if ($has_visibility_provider) {
            $property_visible = $codebase->properties->property_visibility_provider->isPropertyVisible(
                $source,
                $fq_class_name,
                $property_name,
                !$is_write,
                $context,
                $code_location,
            );

            if ($property_visible !== null) {
                return $property_visible;
            }
        }

        $declaring_property_class = $codebase->properties->getDeclaringClassForProperty(
            $property_id,
            true,
        );
        $appearing_property_class = $codebase->properties->getAppearingClassForProperty($property_id);

        // a property only the plugin knows, which didn't say whether it is visible
        if ($has_visibility_provider
            && ($declaring_property_class === null
                || !isset($codebase->classlike_storage_provider->get($declaring_property_class)
                    ->properties[$property_name]))
        ) {
            return true;
        }

        if (!$declaring_property_class || !$appearing_property_class) {
            throw new UnexpectedValueException(
                'Appearing/Declaring classes are not defined for ' . $property_id,
            );
        }

        // if the calling class is the same, we know the property exists, so it must be visible
        if ($appearing_property_class === $context->self) {
            return true;
        }

        $storage = $codebase->classlike_storage_provider->get($declaring_property_class)->properties[$property_name]
            ?? throw new UnexpectedValueException('$storage should not be null for ' . $property_id);

        // the set visibility is always at least as restrictive as the get visibility,
        // so checking it alone is enough for writes
        $visibility = $is_write ? $storage->set_visibility : $storage->visibility;

        if ($visibility === self::VISIBILITY_PUBLIC
            || ($visibility === self::VISIBILITY_PROTECTED
                && $context->self !== null
                && self::isProtectedPropertyVisible(
                    $codebase,
                    $appearing_property_class,
                    $property_name,
                    $context->self,
                ))
        ) {
            return true;
        }

        if ($emit_issues) {
            $is_set_visibility = $is_write && $storage->hasAsymmetricVisibility();

            IssueBuffer::maybeAdd(
                new InaccessibleProperty(
                    'Cannot ' . ($is_set_visibility ? 'modify ' : 'access ')
                        . PropertyStorage::getVisibilityText($visibility) . ($is_set_visibility ? '(set)' : '')
                        . ' property ' . $property_id
                        . ($context->self !== null ? ' from context ' . $context->self : ''),
                    $code_location,
                ),
                $suppressed_issues,
            );
        }

        return null;
    }

    /**
     * Whether the code of the class $self sees a protected property that appears in another class
     *
     * @psalm-mutation-free
     */
    public static function isProtectedPropertyVisible(
        Codebase $codebase,
        string $appearing_class,
        string $property_name,
        string $self,
    ): bool {
        if ($codebase->classExtends($appearing_class, $self) || $codebase->classExtends($self, $appearing_class)) {
            return true;
        }

        // a property redeclared by a subclass or its trait is the one of the class that had it first, from a trait or
        // not
        foreach ($codebase->classlike_storage_provider->get($appearing_class)->parent_classes as $parent_class) {
            // a parent that does not exist is reported where the class extends it
            if (!$codebase->classlike_storage_provider->has($parent_class)) {
                continue;
            }

            $parent_property = $codebase->properties->findStorage($parent_class . '::$' . $property_name);

            if ($parent_property !== null
                && $parent_property->visibility !== self::VISIBILITY_PRIVATE
                && (strtolower($self) === strtolower($parent_class) || $codebase->classExtends($self, $parent_class))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reports the docblock issues found when the class-like was scanned, and the template defaults and lower bounds
     * naming undefined classes or outside their bounds, which can only be checked once the codebase is populated.
     *
     * @param array<string> $suppressed_issues
     * @param array<PhpParser\Node\Stmt\TraitUse> $trait_uses
     */
    protected static function reportDocblockIssues(
        StatementsSource $source,
        ClassLikeStorage $storage,
        array $suppressed_issues,
        array $trait_uses = [],
    ): void {
        $trait_use_suppressed_issues = [];

        foreach ($trait_uses as $trait_use) {
            $trait_use_suppressed_issues[$trait_use->getStartFilePos()]
                = self::getSuppressedIssuesOfTraitUse($trait_use);
        }

        foreach ($storage->docblock_issues as $docblock_issue) {
            IssueBuffer::maybeAdd(
                $docblock_issue,
                ($trait_use_suppressed_issues[$docblock_issue->code_location->raw_file_start] ?? [])
                    + $suppressed_issues,
            );
        }

        $location = $storage->location;

        foreach ($storage->type_aliases as $alias_name => $type_alias) {
            // reported on the import
            if ($type_alias->import !== null) {
                continue;
            }

            $error = TypeExpander::getRecursiveAliasError($source->getCodebase(), $storage->name, $alias_name);

            if ($error !== null && $location !== null) {
                IssueBuffer::maybeAdd(
                    new InvalidDocblock('Invalid type alias ' . $alias_name . ' provided: ' . $error, $location),
                    $suppressed_issues,
                );
            }
        }

        if ($location !== null) {
            foreach ($storage->template_types ?? [] as $bounds) {
                TypeChecker::checkIntMasks(reset($bounds), $source, $location, $suppressed_issues);
            }
        }

        TemplateDefaults::checkBounds(
            $source,
            $storage->template_types ?? [],
            $storage->template_defaults,
            $storage->template_default_locations,
            $storage->name,
            $storage->parent_class,
            $storage->name,
            $suppressed_issues,
        );

        TemplateLowerBoundDeclaration::check(
            $source,
            $storage,
            $storage->name,
            $storage->parent_class,
            $storage->name,
            $suppressed_issues,
        );
    }

    /**
     * Reports the templates of the class-like named like an existing class, which they hide in its docblocks
     *
     * @param array<string> $suppressed_issues
     */
    protected static function checkTemplateNames(
        StatementsSource $source,
        ClassLikeStorage $storage,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        $codebase = $source->getCodebase();

        foreach ($storage->template_types ?? [] as $param_name => $_) {
            $fq_classlike_name = Type::getFQCLNFromString($param_name, $source->getAliases());

            if ($codebase->classOrInterfaceExists($fq_classlike_name)) {
                IssueBuffer::maybeAdd(
                    new ReservedWord(
                        'Cannot use ' . $param_name . ' as template name since the class already exists',
                        $code_location,
                        'resource',
                    ),
                    $suppressed_issues,
                );
            }
        }
    }

    /**
     * Reports the `@mixin`s of the class-like naming undefined classes or with invalid type arguments. A trait's
     * mixins referring to `self` or `static` are checked for each class using the trait, where they mean that class.
     *
     * @param array<string> $suppressed_issues
     */
    protected static function checkMixins(
        StatementsSource $source,
        ClassLikeStorage $storage,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        $codebase = $source->getCodebase();
        $mixins = [];

        foreach ($storage->getMixins() as $mixin) {
            if (!$storage->is_trait || !self::refersToTheClassUsingTheTrait($mixin, $storage)) {
                $mixins[] = $mixin;
            }
        }

        if (!$storage->is_trait && !$storage->is_interface) {
            $scopes = MixinLookup::getScopes($codebase->classlikes, $storage);

            foreach ($scopes as $scope) {
                if ($scope === $storage) {
                    continue;
                }

                // the traits of the class come first, then its parent class
                if (!$scope->is_trait) {
                    break;
                }

                foreach ($scope->getMixins() as $mixin) {
                    if (self::refersToTheClassUsingTheTrait($mixin, $scope)) {
                        $mixins[] = $mixin->replaceClassLike($scope->name, $storage->name);
                    }
                }
            }
        }

        if ($mixins === []) {
            return;
        }

        $union = TypeExpander::expandUnion(
            $codebase,
            new Union($mixins),
            $storage->name,
            new TNamedObject($storage->name, true),
            $storage->parent_class,
        );

        /** @psalm-suppress UnusedMethodCall This call actually has the side effect of creating issues */
        $union->check($source, $code_location, $suppressed_issues);
    }

    /**
     * A trait's `self` is resolved to the trait itself when its docblock is scanned.
     *
     * @psalm-capabilities read-props
     */
    private static function refersToTheClassUsingTheTrait(
        TNamedObject|TTemplateParam $mixin,
        ClassLikeStorage $trait_storage,
    ): bool {
        if ((new ContainsStaticVisitor())->isIn($mixin)) {
            return true;
        }

        return (new ContainsClassLikeVisitor(strtolower($trait_storage->name)))->isIn($mixin);
    }

    /**
     * Reports the class-likes it extends or implements whose `@psalm-inheritors` leaves this one out
     *
     * @param string $message what the name of such a class-like is added to
     * @param array<string, string> $parents
     * @param array<string> $suppressed_issues
     */
    protected function checkInheritors(string $message, array $parents, array $suppressed_issues): void
    {
        $codebase = $this->getCodebase();
        $type = new Union([new TNamedObject($this->fq_class_name)]);

        foreach ($parents as $parent) {
            $inheritors = $codebase->classlikes->getStorageFor($parent)?->inheritors;

            if ($inheritors && !UnionTypeComparator::isContainedBy($codebase, $type, $inheritors)) {
                IssueBuffer::maybeAdd(
                    new InheritorViolation($message . $parent, new CodeLocation($this, $this->class)),
                    $suppressed_issues,
                );
            }
        }
    }

    /**
     * Analyses the values of the constants and the properties
     *
     * @param array<PhpParser\Node\Stmt> $member_stmts
     */
    protected function analyzeMemberStatements(
        array $member_stmts,
        Context $context,
        ?Context $global_context,
    ): void {
        $statements_analyzer = new StatementsAnalyzer($this, new NodeDataProvider(), true);
        $added_suppressions = array_diff_key(
            $this->storage->suppressed_issues,
            $statements_analyzer->getSuppressedIssues(),
        );
        $statements_analyzer->addSuppressedIssues($added_suppressions);

        // no member depends on the value of another one
        while ($statements_analyzer->analyze($member_stmts, $context, $global_context) === false) {
            $member_stmts = array_slice($statements_analyzer->unanalyzed_statements, 1);
        }

        $statements_analyzer->removeSuppressedIssues($added_suppressions);
    }

    protected function renameClassConstant(Codebase $codebase, PhpParser\Node\Const_ $const): void
    {
        $const_id = strtolower($this->fq_class_name) . '::' . $const->name->name;
        $new_const_name = $codebase->class_constants_to_rename[$const_id] ?? null;

        if ($new_const_name !== null) {
            FileManipulationBuffer::add(
                $this->getFilePath(),
                [
                    new FileManipulation(
                        (int) $const->name->getAttribute('startFilePos'),
                        (int) $const->name->getAttribute('endFilePos') + 1,
                        $new_const_name,
                    ),
                ],
            );
        }
    }

    /**
     * Renames the class-like where it is declared, and its namespace
     */
    protected function migrateDeclaration(Codebase $codebase): void
    {
        if (!$codebase->alter_code || $this->class->name === null || !$codebase->classes_to_move) {
            return;
        }

        $destination_class = $codebase->classes_to_move[strtolower($this->fq_class_name)] ?? null;

        if ($destination_class !== null) {
            $source_ns = implode('\\', explode('\\', $this->fq_class_name, -1));
            $destination_ns = implode('\\', explode('\\', $destination_class, -1));

            if (strtolower($source_ns) !== strtolower($destination_ns)) {
                if ($this->storage->namespace_name_location) {
                    $bounds = $this->storage->namespace_name_location->getSelectionBounds();

                    FileManipulationBuffer::add(
                        $this->getFilePath(),
                        [$this->getNamespaceMoveManipulation($bounds, $destination_ns)],
                    );
                } elseif (!$source_ns) {
                    $first_statement_pos = $this->getFileAnalyzer()->getFirstStatementOffset();

                    if ($first_statement_pos === -1) {
                        $first_statement_pos = (int) $this->class->getAttribute('startFilePos');
                    }

                    FileManipulationBuffer::add($this->getFilePath(), [
                        new FileManipulation(
                            $first_statement_pos,
                            $first_statement_pos,
                            'namespace ' . $destination_ns . ';' . "\n\n",
                            true,
                        ),
                    ]);
                }
            }
        }

        $codebase->classlikes->handleClassLikeReferenceInMigration(
            $codebase,
            $this,
            $this->class->name,
            $this->fq_class_name,
            null,
        );
    }

    /**
     * @param array{0: int, 1: int} $bounds
     */
    private function getNamespaceMoveManipulation(array $bounds, string $destination_ns): FileManipulation
    {
        if ($destination_ns === '') {
            $file_path = $this->getFilePath();
            $codebase = $this->getCodebase();

            foreach ($codebase->getStatementsForFile($file_path) as $stmt) {
                if (!$stmt instanceof PhpParser\Node\Stmt\Namespace_
                    || !$stmt->name
                    || $stmt->name->getStartFilePos() !== $bounds[0]
                ) {
                    continue;
                }

                // the global namespace has no "namespace X;" statement
                if ($stmt->getAttribute('kind') === PhpParser\Node\Stmt\Namespace_::KIND_SEMICOLON
                    && preg_match(
                        '/\G(?:\s|\/\*.*?\*\/|(?:\/\/|#)[^\n]*\n)*;/s',
                        $codebase->getFileContents($file_path),
                        $semicolon,
                        0,
                        $bounds[1],
                    ) === 1
                    && isset($semicolon[0])
                ) {
                    return new FileManipulation(
                        $stmt->getStartFilePos(),
                        $bounds[1] + strlen($semicolon[0]),
                        '',
                    );
                }
            }
        }

        return new FileManipulation($bounds[0], $bounds[1], $destination_ns);
    }

    protected function renameProperty(Codebase $codebase, PhpParser\Node\PropertyItem $prop): void
    {
        $property_id = strtolower($this->fq_class_name) . '::$' . $prop->name->name;
        $new_property_name = $codebase->properties_to_rename[$property_id] ?? null;

        if ($new_property_name !== null) {
            FileManipulationBuffer::add($this->getFilePath(), [
                new FileManipulation(
                    (int) $prop->name->getAttribute('startFilePos'),
                    (int) $prop->name->getAttribute('endFilePos') + 1,
                    '$' . $new_property_name,
                ),
            ]);
        }
    }

    /**
     * The issues the docblock of the `use` statement of a trait suppresses, by offset
     *
     * @return array<int, string>
     */
    protected static function getSuppressedIssuesOfTraitUse(PhpParser\Node\Stmt\TraitUse $stmt): array
    {
        $docblock = $stmt->getDocComment();

        return $docblock !== null
            ? DocblockParser::getSuppressedIssues(
                DocComment::parsePreservingLength($docblock, true)->tags['psalm-suppress'] ?? [],
            )
            : [];
    }

    /**
     * @param array<int, string> $statement_suppressed_issues those of the statement naming the parent
     */
    protected function checkTemplateParams(
        ClassLikeStorage $parent_storage,
        CodeLocation $code_location,
        int $given_param_count,
        array $statement_suppressed_issues = [],
    ): void {
        $codebase = $this->getCodebase();
        $storage = $this->storage;
        $suppressed_issues = $statement_suppressed_issues + $storage->suppressed_issues + $this->getSuppressedIssues();

        $written_type_args = $storage->template_extended_offsets[strtolower($parent_storage->name)] ?? null;
        [$type_args, $purity_args] = PurityArguments::split($written_type_args ?? []);

        self::checkTemplateParamCount(
            $storage,
            $parent_storage,
            $code_location,
            $given_param_count,
            count($type_args),
            count($purity_args),
            $suppressed_issues,
        );

        $extended_params = $storage->template_extended_params[$parent_storage->name] ?? [];

        if ($parent_storage->template_types === null || $extended_params === []) {
            return;
        }

        // the written arguments, but for the purity arguments, which come last
        $written_type_arg_count = $given_param_count - count($purity_args);

        // a bound may name the template itself (`T of Comparable<T>`) or one after it
        $extended_types = [];

        foreach ($parent_storage->template_types as $template_name => $type_map) {
            if (isset($extended_params[$template_name])) {
                $extended_types[$template_name]
                    = array_fill_keys(array_keys($type_map), $extended_params[$template_name]);
            }
        }

        $i = -1;

        foreach ($parent_storage->template_types as $template_name => $type_map) {
            $i++;

            if (!isset($extended_params[$template_name])) {
                continue;
            }

            $template_type = end($type_map);

            // Resolve `self`/`static` against the implementing class so the bound check
            // below treats `Holder<self>` and `Holder<ConcreteSelf>` as equivalent.
            $extended_type = TypeExpander::expandUnion(
                $codebase,
                $extended_params[$template_name],
                $storage->name,
                $storage->name,
                $storage->parent_class,
                final: $storage->final,
            );

            if (isset($parent_storage->template_covariants[$i])) {
                self::checkTemplateVariance(
                    $storage,
                    $parent_storage->getTemplateVariance($i),
                    $template_name,
                    $extended_type,
                    $code_location,
                    $suppressed_issues,
                );
            }

            if ($parent_storage->enforce_template_inheritance) {
                self::checkEnforcedTemplate(
                    $storage,
                    $template_name,
                    $template_type,
                    $extended_type,
                    $code_location,
                    $suppressed_issues,
                );
            }

            // a parent template left to its default is checked where the default is declared: any of them
            // when no arguments are written, else a type template past the written type arguments (type
            // templates come first, so $i is its position among them)
            if ((!$template_type->isMixed() || isset($parent_storage->type_template_lower_bounds[$template_name]))
                && !TemplateDefaults::isLeftToBound($extended_type, $template_type)
                && !(isset($parent_storage->template_defaults[$template_name])
                    && ($given_param_count === 0
                        || ($i >= $written_type_arg_count
                            && !isset($parent_storage->purity_templates[$template_name]))))
            ) {
                self::checkTemplateBound(
                    $codebase,
                    $storage,
                    $parent_storage,
                    $template_name,
                    $template_type,
                    $extended_type,
                    $extended_types,
                    $code_location,
                    $suppressed_issues,
                );
            }
        }
    }

    /**
     * Reports missing or extra template params of a class extending another one
     *
     * @param array<string> $suppressed_issues
     */
    private static function checkTemplateParamCount(
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
        CodeLocation $code_location,
        int $given_param_count,
        int $type_arg_count,
        int $purity_arg_count,
        array $suppressed_issues,
    ): void {
        $expected_param_count = count($parent_storage->template_types ?? []);
        $type_template_count = PurityArguments::countTypeTemplates($parent_storage);
        $purity_template_count = $expected_param_count - $type_template_count;

        if ($parent_storage->getRequiredTemplateParamCount() > $given_param_count) {
            IssueBuffer::maybeAdd(
                new MissingTemplateParam(
                    $storage->name . ' has missing template params when extending ' . $parent_storage->name
                        . ', expecting ' . TemplateDefaults::getExpectedParamCount($parent_storage),
                    $code_location,
                ),
                $suppressed_issues,
            );
        } elseif ($type_arg_count > $type_template_count) {
            IssueBuffer::maybeAdd(
                new TooManyTemplateParams(
                    $storage->name . ' has too many template params when extending ' . $parent_storage->name
                        . ', expecting ' . $type_template_count,
                    $code_location,
                ),
                $suppressed_issues,
            );
        } elseif ($purity_arg_count > $purity_template_count) {
            IssueBuffer::maybeAdd(
                new TooManyTemplateParams(
                    $storage->name . ' has too many purity params when extending ' . $parent_storage->name
                        . ', expecting ' . $purity_template_count,
                    $code_location,
                ),
                $suppressed_issues,
            );
        }

        $storage_param_count = count($storage->template_types ?? []);

        if ($parent_storage->enforce_template_inheritance && $expected_param_count !== $storage_param_count) {
            $message = $storage->name . ' requires the same number of template params as ' . $parent_storage->name
                . ' but saw ' . $storage_param_count;

            IssueBuffer::maybeAdd(
                $expected_param_count > $storage_param_count
                    ? new MissingTemplateParam($message, $code_location)
                    : new TooManyTemplateParams($message, $code_location),
                $suppressed_issues,
            );
        }
    }

    /**
     * Reports a covariant or contravariant template of the class given for a parent template of another variance
     *
     * @param array<string> $suppressed_issues
     */
    private static function checkTemplateVariance(
        ClassLikeStorage $storage,
        TemplateVariance $parent_variance,
        string $template_name,
        Union $extended_type,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        // an invariant param is invariant at any depth of its type: `list<T>` too, but not in the
        // bound of a template, which an argument for that template doesn't change
        if ($parent_variance === TemplateVariance::Invariant) {
            $template_collector = new TemplateTypeCollector(with_bounds: false);
            $template_collector->traverseArray($extended_type->getAtomicTypes());
            $extended_templates = [];

            foreach ($template_collector->getTemplateTypes() as $template) {
                $extended_templates[$template->param_name . ':' . $template->defining_class] = $template;
            }
        } else {
            $extended_templates = $extended_type->getAtomicTypes();
        }

        $own_template_names = array_keys($storage->template_types ?? []);

        foreach ($extended_templates as $t) {
            $local_offset = $t instanceof TTemplateParam
                ? array_search($t->param_name, $own_template_names, true)
                : false;

            if ($local_offset === false) {
                continue;
            }

            $variance = $storage->getTemplateVariance($local_offset);

            if ($variance !== TemplateVariance::Invariant && $variance !== $parent_variance) {
                IssueBuffer::maybeAdd(
                    new InvalidTemplateParam(
                        'Cannot extend '
                            . match ($parent_variance) {
                                TemplateVariance::Invariant => 'an invariant',
                                TemplateVariance::Covariant => 'a covariant',
                                TemplateVariance::Contravariant => 'a contravariant',
                            }
                            . ' template param ' . $template_name . ' into a '
                            . ($variance === TemplateVariance::Covariant ? 'covariant' : 'contravariant')
                            . ' context',
                        $code_location,
                    ),
                    $suppressed_issues,
                );
            }
        }
    }

    /**
     * Reports a type given for a template of a parent with `@psalm-consistent-templates`, unless it is a template of
     * the class with the same bound
     *
     * @param array<string> $suppressed_issues
     */
    private static function checkEnforcedTemplate(
        ClassLikeStorage $storage,
        string $template_name,
        Union $template_type,
        Union $extended_type,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        foreach ($extended_type->getAtomicTypes() as $t) {
            if (!$t instanceof TTemplateParam || !isset($storage->template_types[$t->param_name])) {
                $problem = ' with a non-template type';
            } else {
                $own_template_id = $storage->template_types[$t->param_name][$storage->name]->getId();

                if ($own_template_id === $template_type->getId()) {
                    continue;
                }

                $problem = ' with constraint ' . $template_type->getId()
                    . ' with a child template param ' . $t->param_name
                    . ' with different constraint ' . $own_template_id;
            }

            IssueBuffer::maybeAdd(
                new InvalidTemplateParam(
                    'Cannot extend a strictly-enforced parent template param ' . $template_name . $problem,
                    $code_location,
                ),
                $suppressed_issues,
            );
        }
    }

    /**
     * Reports a type given for a parent template outside the bounds of that template
     *
     * @param array<string, non-empty-array<string, Union>> $extended_types the types given for all of its templates
     * @param array<string> $suppressed_issues
     */
    private static function checkTemplateBound(
        Codebase $codebase,
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
        string $template_name,
        Union $template_type,
        Union $extended_type,
        array $extended_types,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        // `static` in the bound is the class extending it: exactly that class, when it is final
        $bound = TypeExpander::expandUnion(
            $codebase,
            TemplateInferredTypeReplacer::replace($template_type, new TemplateResult([], $extended_types), $codebase),
            $parent_storage->name,
            $storage->name,
            $parent_storage->parent_class,
            true,
            false,
            $storage->final,
        );

        $problem = self::getTemplateBoundProblem(
            $codebase,
            $parent_storage,
            $template_name,
            $parent_storage->name,
            $storage,
            $bound,
            $extended_type,
        );

        if ($problem === null) {
            return;
        }

        IssueBuffer::maybeAdd(
            new InvalidTemplateParam(
                'Extended template param ' . $template_name . $problem . $extended_type->getId() . ' given',
                $code_location,
            ),
            $suppressed_issues,
        );
    }

    /**
     * What a type argument of a template lacks to be within the bounds of the template, for the message of an issue:
     * `expects type Animal, type int`
     *
     * @param ClassLikeStorage $class_storage the class whose template it is
     * @param ClassLikeStorage $seen_from the class `static` in the lower bound is
     */
    public static function getTemplateBoundProblem(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $template_name,
        string $defining_class,
        ClassLikeStorage $seen_from,
        Union $bound,
        Union $type_argument,
    ): ?string {
        if (!UnionTypeComparator::isContainedBy($codebase, $type_argument, $bound)) {
            return ' expects type ' . $bound->getId() . ', type ';
        }

        $required_capabilities = $class_storage->template_lower_bounds[$template_name] ?? null;

        // a purity template with a lower bound: the value must require at least that
        if ($required_capabilities !== null
            && Capabilities::isPurityType($type_argument)
            && !Capabilities::allowsAnyOf(Capabilities::fromType($type_argument), $required_capabilities)
        ) {
            return ' must include at least ' . Capabilities::toString($required_capabilities) . ', ';
        }

        $lower_bound = $codebase->type_template_lower_bounds->getForClass(
            $defining_class,
            $template_name,
            $seen_from,
        );

        return $lower_bound !== null && !LowerBoundProof::isContainedBy($codebase, $lower_bound, $type_argument)
            ? ' expects a supertype of ' . $lower_bound->getId() . ', type '
            : null;
    }

    /**
     * @return array<string, string>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function getClassesForFile(Codebase $codebase, string $file_path): array
    {
        try {
            return $codebase->file_storage_provider->get($file_path)->classlikes_in_file;
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    #[Override]
    public function getFileAnalyzer(): FileAnalyzer
    {
        return $this->file_analyzer;
    }
}
