<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Attribute;
use Exception;
use InvalidArgumentException;
use LogicException;
use PhpParser;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CircularReferenceException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\FunctionLike\ReturnTypeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\StaticCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ClassConstAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Codebase\CliOutput;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\FileManipulation\PropertyDocblockManipulator;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\ClassReferencesMigrator;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scanner\UnresolvedConstant\TooDeepExpression;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\GenericTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\TypeVisitor\ContainsTemplateExpressionVisitor;
use Psalm\Internal\TypeVisitor\ExceedsSizeVisitor;
use Psalm\Internal\TypeVisitor\LiteralValueGeneralizer;
use Psalm\Internal\TypeVisitor\MissingTypeArgumentsChecker;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Issue\CircularReference;
use Psalm\Issue\DeprecatedClass;
use Psalm\Issue\DeprecatedInterface;
use Psalm\Issue\DeprecatedProperty;
use Psalm\Issue\DeprecatedTrait;
use Psalm\Issue\DuplicateEnumCaseValue;
use Psalm\Issue\DuplicateProperty;
use Psalm\Issue\ExperimentalProperty;
use Psalm\Issue\ExtensionRequirementViolation;
use Psalm\Issue\ImmutableDependency;
use Psalm\Issue\ImplementationRequirementViolation;
use Psalm\Issue\InaccessibleMethod;
use Psalm\Issue\InaccessibleProperty;
use Psalm\Issue\InvalidEnumCaseValue;
use Psalm\Issue\InvalidExtendClass;
use Psalm\Issue\InvalidInterfaceImplementation;
use Psalm\Issue\InvalidOverride;
use Psalm\Issue\InvalidTraversableImplementation;
use Psalm\Issue\MethodSignatureMismatch;
use Psalm\Issue\MismatchingDocblockPropertyType;
use Psalm\Issue\MissingConstructor;
use Psalm\Issue\MissingOverrideAttribute;
use Psalm\Issue\MissingPropertyType;
use Psalm\Issue\MutableDependency;
use Psalm\Issue\NoEnumProperties;
use Psalm\Issue\NonInvariantDocblockPropertyType;
use Psalm\Issue\NonInvariantPropertyType;
use Psalm\Issue\OverriddenFinalProperty;
use Psalm\Issue\OverriddenPropertyAccess;
use Psalm\Issue\ParseError;
use Psalm\Issue\PropertyNotSetInConstructor;
use Psalm\Issue\ReservedWord;
use Psalm\Issue\UndefinedClass;
use Psalm\Issue\UndefinedInterface;
use Psalm\Issue\UndefinedMethod;
use Psalm\Issue\UndefinedTrait;
use Psalm\Issue\UnimplementedAbstractMethod;
use Psalm\Issue\UnimplementedInterfaceMethod;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualAssign;
use Psalm\Node\Expr\VirtualClosure;
use Psalm\Node\Expr\VirtualPropertyFetch;
use Psalm\Node\Expr\VirtualStaticCall;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\Stmt\VirtualClassMethod;
use Psalm\Node\Stmt\VirtualExpression;
use Psalm\Node\Stmt\VirtualReturn;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualIdentifier;
use Psalm\Node\VirtualParam;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;
use Psalm\StatementsSource;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;
use ReflectionClass;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_combine;
use function array_diff_key;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_shift;
use function array_unique;
use function array_values;
use function assert;
use function class_exists;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function preg_quote;
use function preg_replace;
use function reset;
use function sort;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function trim;
use function var_export;

/**
 * @internal
 */
final class ClassAnalyzer extends ClassLikeAnalyzer
{
    /** @var array<string, true> */
    private static array $anonymous_classes_in_analysis = [];
    /**
     * @psalm-capabilities read-props
     */
    private static function overridesAParentProperty(
        ClassLikeStorage $storage,
        string $property_name,
        Codebase $codebase,
    ): bool {
        foreach ($storage->overridden_property_ids[$property_name] ?? [] as $overridden_property_id) {
            [$guide_class_name] = explode('::$', $overridden_property_id);
            $guide_property_storage = $codebase->classlike_storage_provider->get($guide_class_name)
                ->properties[$property_name] ?? null;

            if ($guide_property_storage !== null
                && $guide_property_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
            ) {
                return true;
            }
        }

        foreach ([...$storage->parent_classes, ...$storage->class_implements] as $ancestor) {
            $inherited = $codebase->classlikes->getStorageFor($ancestor)->properties[$property_name] ?? null;

            if ($inherited !== null && $inherited->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a descendant declares the property again, itself, through a trait or through an interface
     *
     * @psalm-capabilities read-props
     */
    private static function isDeclaredByADescendant(
        ClassLikeStorage $storage,
        string $property_name,
        Codebase $codebase,
    ): bool {
        if ($storage->properties[$property_name]->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
            return false;
        }

        $declaring_class = $storage->declaring_property_ids[$property_name] ?? null;

        return array_any(
            $codebase->classlikes->getDescendants($storage->name),
            static fn(ClassLikeStorage $descendant): bool
                => ($descendant->declaring_property_ids[$property_name] ?? $declaring_class) !== $declaring_class
                    || array_any(
                        $descendant->class_implements,
                        static fn(string $interface): bool => isset($codebase->classlikes->getStorageFor($interface)
                            ->declaring_property_ids[$property_name]),
                    ),
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isDeclaredByATrait(
        ClassLikeStorage $storage,
        string $property_name,
        Codebase $codebase,
    ): bool {
        return array_any(
            $storage->used_traits,
            static fn(string $trait): bool
                => isset($codebase->classlikes->getStorageFor($trait)->declaring_property_ids[$property_name]),
        );
    }

    /** Set on the call of the constructor that stands for it when the initialization of properties is checked */
    public const FAKE_CONSTRUCTOR_CALL_ATTRIBUTE = 'fake_constructor_call';

    public const PROPERTY_HOOK_ATTRIBUTE = 'psalm-property-hook';

    /**
     * Whether the class uses a trait that can't be loaded, directly or through another trait: it may have any member
     */
    private bool $uses_missing_trait = false;

    /**
     * @var array<string, Union>
     */
    public array $inferred_property_types = [];

    /**
     * The properties without a default value that the constructor always sets, before anything reads them
     *
     * @var array<string, true>
     */
    private array $properties_set_by_constructor = [];

    /** From then on, the types inferred for some properties are used already */
    public bool $analyzes_properties = false;

    /** @var array<string, true>|null */
    private ?array $properties_only_read_under_isset = null;

    /**
     * @param PhpParser\Node\Stmt\Class_|PhpParser\Node\Stmt\Enum_ $class
     * @psalm-capabilities read-props
     */
    public function __construct(PhpParser\Node\Stmt $class, SourceAnalyzer $source, ?string $fq_class_name)
    {
        if (!$fq_class_name) {
            if (!$class instanceof PhpParser\Node\Stmt\Class_) {
                throw new UnexpectedValueException('Anonymous enums are not allowed');
            }

            $fq_class_name = self::getAnonymousClassName($class, $source->getAliases(), $source->getFilePath());
        }

        parent::__construct($class, $source, $fq_class_name);

        if ($this->class instanceof PhpParser\Node\Stmt\Class_ && $this->class->extends) {
            $this->parent_fq_class_name = self::getFQCLNFromNameObject(
                $this->class->extends,
                $this->source->getAliases(),
            );
        }
    }

    /**
     * @return non-empty-string
     * @psalm-capabilities read-props
     */
    public static function getAnonymousClassName(
        PhpParser\Node\Stmt\Class_ $class,
        Aliases $aliases,
        string $file_path,
    ): string {
        $class_name = preg_replace('/[^A-Za-z0-9]/', '_', $file_path)
            . '_' . $class->getLine()
            . '_' . (int)$class->getAttribute('startFilePos');

        $fq_class_name = Type::getFQCLNFromString(
            $class_name,
            $aliases,
        );

        if ($fq_class_name === '') {
            throw new LogicException('Invalid class name, should never happen');
        }

        return $fq_class_name;
    }

    /**
     * @param bool $declared_in_cli_only_code whether the code declaring an anonymous class only runs from the command
     *     line
     */
    public function analyze(
        ?Context $class_context = null,
        ?Context $global_context = null,
        bool $declared_in_cli_only_code = false,
    ): void {
        $class_context ??= $this->createClassLikeContext($global_context);

        // the methods of an anonymous class, imported trait methods included, run in the process of the code declaring
        // it
        if ($declared_in_cli_only_code) {
            $class_context->in_cli_only_class = true;
        }

        // an anonymous class using a trait whose method creates it again is analysed while it already is
        if (!$this->class instanceof PhpParser\Node\Stmt\Class_ || $this->class->name !== null) {
            $this->analyzeClass($class_context, $global_context);

            return;
        }

        if (isset(self::$anonymous_classes_in_analysis[$this->fq_class_name])) {
            return;
        }

        self::$anonymous_classes_in_analysis[$this->fq_class_name] = true;

        try {
            $this->analyzeClass($class_context, $global_context);
        } finally {
            unset(self::$anonymous_classes_in_analysis[$this->fq_class_name]);
        }
    }

    private function analyzeClass(
        Context $class_context,
        ?Context $global_context,
    ): void {
        $class = $this->class;

        if (!$class instanceof PhpParser\Node\Stmt\Class_ && !$class instanceof PhpParser\Node\Stmt\Enum_) {
            throw new LogicException('Something went badly wrong');
        }

        $fq_class_name = $class_context->self ?? $this->fq_class_name;

        $storage = $this->storage;
        $suppressed_issues = $storage->suppressed_issues + $this->getSuppressedIssues();

        if ($storage->has_visitor_issues
            || ($class->name && !self::isStorageDeclaration($storage, $class, $this->getFilePath()))
        ) {
            return;
        }

        if ($class->name
            && !self::checkClassLikeName(
                $this,
                $class instanceof PhpParser\Node\Stmt\Enum_ ? 'an enum' : 'a class',
                $class->name,
                $fq_class_name,
                $suppressed_issues,
            )
        ) {
            return;
        }

        $project_analyzer = $this->file_analyzer->project_analyzer;
        $codebase = $this->getCodebase();

        $moved_method = null;
        if ($codebase->alter_code && $codebase->methods_to_move) {
            $calling_method_id = $codebase->classlikes->getCodeAroundAnonymousClasses($this, null)[1];
            $moved_method = $codebase->methods_to_move[$calling_method_id ?? ''] ?? null;
        }

        self::registerDocblockSuppressions($storage, $this->getFilePath(), $codebase);

        if ($codebase->alter_code) {
            $codebase->classlikes->handleTemplatesInMigration(
                $codebase,
                $this,
                $class->getDocComment(),
                null,
            );

            if ($moved_method !== null) {
                $docblock = $class->getDocComment();
                $codebase->classlikes->handlePropertiesInMigration($codebase, $this, $docblock, null);

                if ($docblock !== null) {
                    ClassReferencesMigrator::migrateMovedClassDocblock(
                        $codebase,
                        $this,
                        $docblock,
                        explode('::', $moved_method, 2)[0],
                    );
                }
            }
        }

        $this->migrateDeclaration($codebase);

        self::reportDocblockIssues($this, $storage, $suppressed_issues, $class->getTraitUses());

        $parent_fq_class_name = $this->parent_fq_class_name;

        if ($class instanceof PhpParser\Node\Stmt\Class_ && $class->extends && $parent_fq_class_name) {
            $this->checkParentClass(
                $class,
                $class->extends,
                $fq_class_name,
                $parent_fq_class_name,
                $storage,
                $codebase,
                $class_context,
            );
        }

        $this->checkInheritors(
            'Class ' . $fq_class_name . ' is not an allowed inheritor of parent class ',
            $storage->parent_classes + $storage->direct_class_interfaces,
            $suppressed_issues,
        );

        self::checkTemplateNames($this, $storage, new CodeLocation($this, $this->class), $suppressed_issues);

        $name_location = new CodeLocation($this, $class->name ?: $class, null, true);

        self::checkMixins($this, $storage, $name_location, $suppressed_issues);

        foreach ($storage->template_extended_params ?? [] as $type_map) {
            foreach ($type_map as $extended_param) {
                /** @psalm-suppress UnusedMethodCall This call actually has the side effect of creating issues */
                $extended_param->check(
                    $this,
                    $name_location,
                    $storage->getSuppressedIssuesForTemplateExtendParams() + $this->getSuppressedIssues(),
                );
            }
        }

        if ($global_context) {
            $class_context->strict_types = $global_context->strict_types;
        }

        if ($this->checkImplementedInterfaces(
            $class_context,
            $class,
            $codebase,
            $fq_class_name,
            $storage,
        ) === false || $storage->invalid_dependencies) {
            // the code checked whether they exist: nothing is wrong with the class
            $is_checked_by_code = $storage->invalid_dependencies !== []
                && array_diff_key($storage->invalid_dependencies, $class_context->phantom_classes) === [];

            $this->skipMembers(
                $class->stmts,
                $class_context,
                $is_checked_by_code
                    ? null
                    : 'The code from here to the end of the class is not analyzed, as a class or an interface it'
                        . ' inherits from does not exist',
            );

            return;
        }

        $this->checkUnimplementedAbstractMethods($class_context);

        FunctionLikeAnalyzer::taintByRefParamsOutOfInheritedMethods($codebase, $storage);

        AttributesAnalyzer::analyze(
            $this,
            $class_context,
            $storage,
            $class->attrGroups,
            Attribute::TARGET_CLASS,
            $suppressed_issues,
        );

        self::checkPropertiesOfUsedTraits($this, $storage);

        self::addContextProperties(
            $this,
            $storage,
            $class_context,
            $this->fq_class_name,
            $this->parent_fq_class_name,
            true,
            true,
        );

        // the constructor has to be analysed again when what such a closure uses changes: only analysing the closure as
        // part of it records that
        if (!$codebase->diff_methods) {
            $class_context->analysed_closures = new AnalysedClosures();
        }

        $constructor_analyzer = null;
        $member_stmts = [];

        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod) {
                $method_analyzer = $this->analyzeClassMethod(
                    $stmt,
                    $storage,
                    $this,
                    $class_context,
                    $global_context,
                );

                if ($stmt->name->name === '__construct') {
                    $constructor_analyzer = $method_analyzer;
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\TraitUse) {
                if ($moved_method !== null) {
                    foreach ((new NodeFinder())->findInstanceOf($stmt, PhpParser\Node\Name::class) as $name) {
                        $codebase->classlikes->handleClassLikeReferenceInMigration(
                            $codebase,
                            $this,
                            $name,
                            self::getFQCLNFromNameObject($name, $this->source->getAliases()),
                            null,
                        );
                    }
                }

                $this->analyzeTraitUse(
                    $this->source->getAliases(),
                    $stmt,
                    $project_analyzer,
                    $storage,
                    $class_context,
                    $global_context,
                    $constructor_analyzer,
                );
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Property) {
                if (!$storage->is_enum
                    && array_any(
                        $stmt->props,
                        static fn(PhpParser\Node\PropertyItem $prop): bool => $prop->default !== null,
                    )
                ) {
                    $member_stmts[] = $stmt;
                }

                foreach ($stmt->props as $prop) {
                    if ($storage->is_enum) {
                        IssueBuffer::maybeAdd(
                            new NoEnumProperties(
                                'Enums cannot have properties',
                                new CodeLocation($this, $prop),
                                $fq_class_name,
                            ),
                            ($storage->properties[$prop->name->name]->suppressed_issues ?? [])
                                + $suppressed_issues,
                        );
                        continue;
                    }

                    if ($codebase->alter_code) {
                        $property_id = strtolower($this->fq_class_name) . '::$' . (string) $prop->name;

                        $property_storage = $codebase->properties->getStorage($property_id);

                        if ($property_storage->type
                            && $property_storage->type_location
                            && $property_storage->type_location !== $property_storage->signature_type_location
                        ) {
                            $replace_type = TypeExpander::expandUnion(
                                $codebase,
                                $property_storage->type,
                                $this->getFQCLN(),
                                $this->getFQCLN(),
                                $this->getParentFQCLN(),
                            );

                            $codebase->classlikes->handleDocblockTypeInMigration(
                                $codebase,
                                $this,
                                $replace_type,
                                $property_storage->type_location,
                                null,
                            );
                        }

                        $this->renameProperty($codebase, $prop);
                    }
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\ClassConst) {
                if ($codebase->alter_code) {
                    $codebase->classlikes->handleNativeTypeInMigration($codebase, $this, $stmt->type, $class_context);
                }

                $member_stmts[] = $stmt;
                AttributesAnalyzer::reportArgumentErrors($this, $stmt->attrGroups, $suppressed_issues);

                self::checkDeprecatedConstantNames(
                    $this,
                    $stmt,
                    $suppressed_issues,
                );

                foreach ($stmt->consts as $const) {
                    if ($const->name->toLowerString() === 'class') {
                        IssueBuffer::maybeAdd(
                            new ReservedWord(
                                'A class constant cannot be named \'class\'',
                                new CodeLocation($this, $this->class),
                                $this->fq_class_name,
                            ),
                            ($storage->constants[$const->name->name]->suppressed_issues ?? [])
                                + $suppressed_issues,
                        );
                    }

                    $this->renameClassConstant($codebase, $const);
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\EnumCase) {
                $case_storage = $storage->enum_cases[$stmt->name->name] ?? null;

                if ($case_storage !== null) {
                    AttributesAnalyzer::analyze(
                        $this,
                        $class_context,
                        $case_storage,
                        $stmt->attrGroups,
                        Attribute::TARGET_CLASS_CONSTANT,
                        $suppressed_issues,
                    );
                }
            }
        }

        $this->analyzeMemberStatements($member_stmts, $class_context, $global_context);

        CliOutput::checkCliOnlyInstancesClass(
            $storage,
            $suppressed_issues,
        );

        ClassConstAnalyzer::analyze($storage, $this->getCodebase());

        if ($this->uses_missing_trait) {
            // the missing trait may have the constructor or a method it calls, and assign any property
            $this->inferred_property_types = [];
        } elseif ($class instanceof PhpParser\Node\Stmt\Class_) {
            $config = Config::getInstance();

            $this->checkPropertyInitialization(
                $codebase,
                $config,
                $storage,
                $class_context,
                $global_context,
                $constructor_analyzer,
            );
        }

        if ($class instanceof PhpParser\Node\Stmt\Enum_) {
            $this->checkEnum();
        }

        $this->analyzes_properties = true;

        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Property) {
                $this->analyzeProperty($this, $stmt, $class_context);
            } elseif ($stmt instanceof PhpParser\Node\Stmt\TraitUse) {
                $this->analyzePropertiesOfUsedTraits(
                    $stmt,
                    $this->source->getAliases(),
                    $project_analyzer,
                    $class_context,
                );
            }
        }

        MethodComparator::comparePseudoMethods($codebase, $storage);

        $event = new AfterClassLikeAnalysisEvent(
            $class,
            $storage,
            $this,
            $codebase,
            [],
        );

        $codebase->config->eventDispatcher->dispatchAfterClassLikeAnalysis($event);
        FileManipulationBuffer::add($this->getFilePath(), $event->getFileReplacements());
    }

    /**
     * The properties of a trait are analysed once those of the class have the types its methods give them
     *
     * @param array<lowercase-string, true> $using_traits the traits whose `use` statements led to this one
     */
    private function analyzePropertiesOfUsedTraits(
        PhpParser\Node\Stmt\TraitUse $stmt,
        Aliases $aliases,
        ProjectAnalyzer $project_analyzer,
        Context $class_context,
        array $using_traits = [],
    ): void {
        $codebase = $this->getCodebase();
        $storage = $this->storage;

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

            try {
                $trait_file_analyzer = $project_analyzer->getFileAnalyzerForClassLike($fq_trait_name);
            } catch (Exception) {
                continue;
            }

            $trait_storage = $codebase->classlike_storage_provider->get($fq_trait_name);
            $trait_node = $codebase->classlikes->getTraitNode($fq_trait_name);
            $trait_aliases = $trait_storage->aliases;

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

            // the type arguments of a trait used by another trait are written in that one
            if ($using_traits === []) {
                $this->checkTemplateParams(
                    $trait_storage,
                    new CodeLocation($this, $trait),
                    $storage->template_type_uses_count[strtolower($trait_storage->name)] ?? 0,
                    self::getSuppressedIssuesOfTraitUse($stmt),
                );
            }

            $reset_trait_closures = false;

            foreach ($trait_node->stmts as $trait_stmt) {
                if ($trait_stmt instanceof PhpParser\Node\Stmt\TraitUse) {
                    $this->analyzePropertiesOfUsedTraits(
                        $trait_stmt,
                        $trait_aliases,
                        $project_analyzer,
                        $class_context,
                        $using_traits + [$fq_trait_name_lc => true],
                    );
                } elseif ($trait_stmt instanceof PhpParser\Node\Stmt\Property) {
                    if (!$reset_trait_closures && $trait_stmt->hooks !== []) {
                        ClosureAnalyzer::resetInferredParamTypesInRange(
                            $codebase,
                            $trait_analyzer->getFilePath(),
                            $trait_node->getStartFilePos(),
                            $trait_node->getEndFilePos(),
                        );
                        $reset_trait_closures = true;
                    }

                    InheritedMethodTaints::analyzeTraitBody(
                        $storage->name,
                        fn() => $this->analyzeProperty($trait_analyzer, $trait_stmt, $class_context),
                    );
                } elseif ($trait_stmt instanceof PhpParser\Node\Stmt\ClassConst) {
                    if ($codebase->alter_code) {
                        $codebase->classlikes->handleNativeTypeInMigration(
                            $codebase,
                            $trait_analyzer,
                            $trait_stmt->type,
                            $class_context,
                        );
                    }

                    // the attributes are those of every constant of the statement
                    $first_const = $trait_stmt->consts[0] ?? null;
                    $const_storage = $first_const !== null
                        ? $trait_storage->constants[$first_const->name->name] ?? null
                        : null;

                    if ($const_storage !== null) {
                        AttributesAnalyzer::analyze(
                            $trait_analyzer,
                            $class_context,
                            $const_storage,
                            $trait_stmt->attrGroups,
                            Attribute::TARGET_CLASS_CONSTANT,
                            self::getSuppressedIssuesOfMember($const_storage, $trait_storage, $storage, $this),
                        );
                    }
                }
            }

            $trait_file_analyzer->clearSourceBeforeDestruction();
        }
    }

    private static function checkOverrideAttributeOfProperty(
        StatementsSource $statements_source,
        ClassLikeStorage $storage,
        PropertyStorage $property_storage,
        string $property_name,
    ): void {
        $codebase = $statements_source->getCodebase();

        $attributes = $property_storage->attributes;

        // the attributes of a promoted property are written on the param of the constructor
        if ($property_storage->is_promoted) {
            foreach ($storage->methods['__construct']->params ?? [] as $param) {
                if ($param->name === $property_name) {
                    $attributes = [...$attributes, ...$param->attributes];
                }
            }
        }

        foreach ($attributes as $attribute) {
            if ($attribute->fq_class_name === 'Override') {
                return;
            }
        }

        if ($property_storage->location === null
            || !self::overridesAParentProperty($storage, $property_name, $codebase)
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new MissingOverrideAttribute(
                'Property ' . $storage->name . '::$' . $property_name . ' should have the "Override" attribute',
                $property_storage->location,
            ),
            $property_storage->suppressed_issues ?: $storage->suppressed_issues,
            true,
        );

        // a statement declaring several properties would give the attribute to all of them
        if ($property_storage->stmt_location !== null
            && substr_count($property_storage->stmt_location->getSnippet(), '$') === 1
            && $codebase->shouldFixIssueType(
                'MissingOverrideAttribute',
                $property_storage->stmt_location->file_path,
                $property_storage->suppressed_issues ?: $storage->suppressed_issues,
            )
        ) {
            $idx = $property_storage->stmt_location->getSelectionBounds()[0];
            FileManipulationBuffer::add($property_storage->stmt_location->file_path, [
                new FileManipulation($idx, $idx, "#[\\Override]\n", true),
            ]);
        }
    }

    /**
     * A declaration of a new untyped property of the class: on a line of its own after the member before its first
     * property or method (after that member's trailing comment), or after the class's `{`. Null for an enum.
     */
    public function getPropertyDeclaration(string $property_name): ?FileManipulation
    {
        if (!$this->class instanceof PhpParser\Node\Stmt\Class_) {
            return null;
        }

        $previous = null;

        foreach ($this->class->stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Property || $stmt instanceof PhpParser\Node\Stmt\ClassMethod) {
                break;
            }

            $previous = $stmt;
        }

        if (!isset($stmt) || $stmt === $previous) {
            return null;
        }

        $contents = $this->getCodebase()->file_provider->getContents($this->getFilePath());
        $member_start = $stmt->getStartFilePos();
        $comments = $stmt->getComments();
        $first_start = $comments === [] ? $member_start : $comments[0]->getStartFilePos();

        if ($previous !== null) {
            $offset = $previous->getEndFilePos() + 1;
        } else {
            $offset = strrpos($contents, '{', $first_start - strlen($contents));

            if ($offset === false) {
                return null;
            }

            $offset++;
        }

        $line_start = strrpos($contents, "\n", $member_start - strlen($contents));
        $line_start = $line_start === false ? 0 : $line_start + 1;
        $indentation = substr($contents, $line_start, $member_start - $line_start);
        $line_end = strpos($contents, "\n", $offset);
        $rest_of_line = $line_end === false ? '' : trim(substr($contents, $offset, $line_end - $offset));

        $declaration = 'public $' . $property_name . ';';

        // the class's code goes on on the same line
        if ($line_end === false
            || trim($indentation) !== ''
            || ($rest_of_line !== ''
                && !str_starts_with($rest_of_line, '//')
                && !(str_starts_with($rest_of_line, '#') && !str_starts_with($rest_of_line, '#['))
            )
        ) {
            return new FileManipulation($offset, $offset, ' ' . $declaration);
        }

        return new FileManipulation(
            $line_end,
            $line_end,
            $previous !== null
                ? "\n\n" . $indentation . $declaration
                : "\n" . $indentation . $declaration . "\n",
        );
    }

    /**
     * PHP refuses a class that declares a property one of its traits declares too, or that uses two traits declaring
     * the same property, unless the declarations are the same. Before PHP 8.5 this holds for an inherited property
     * a trait declares too; from 8.5 the trait overrides it as the class would, with a default value of its own
     */
    public static function checkPropertiesOfUsedTraits(StatementsSource $source, ClassLikeStorage $storage): void
    {
        if (!$storage->user_defined || !$storage->used_traits || !$storage->location) {
            return;
        }

        $codebase = $source->getCodebase();
        $declarations = [];

        foreach ($storage->properties as $property_name => $property_storage) {
            if (strtolower($storage->declaring_property_ids[$property_name] ?? '') === strtolower($storage->name)) {
                $declarations[$property_name][$storage->name] = $property_storage;
            }
        }

        foreach ($storage->used_traits as $trait_name) {
            $trait_storage = $codebase->classlikes->getStorageFor($trait_name);

            foreach ($trait_storage->declaring_property_ids ?? [] as $property_name => $declaring_trait_name) {
                $declaring_trait_storage = $codebase->classlikes->getStorageFor($declaring_trait_name);

                if ($declaring_trait_storage?->is_trait
                    && isset($declaring_trait_storage->properties[$property_name])
                ) {
                    $declarations[$property_name][$declaring_trait_storage->name]
                        ??= $declaring_trait_storage->properties[$property_name];
                }
            }
        }

        $parent_storage = $storage->parent_class !== null && $codebase->analysis_php_version_id < 8_05_00
            ? $codebase->classlikes->getStorageFor($storage->parent_class)
            : null;

        $self_class_names = [];
        // Psalm takes the types and default values of a builtin class from stubs, which don't match its declarations
        $builtin_declarations = [];

        // before PHP 8.5, a trait's property the class doesn't declare must also be the same as an inherited one
        foreach ($parent_storage ? $declarations : [] as $property_name => $property_declarations) {
            $declaring_class_name = $parent_storage->declaring_property_ids[$property_name] ?? null;
            $declaring_storage = $declaring_class_name !== null
                ? $codebase->classlikes->getStorageFor($declaring_class_name)
                : null;
            $inherited = $declaring_storage->properties[$property_name] ?? null;

            if ($declaring_storage !== null
                && $inherited !== null
                && $inherited->visibility !== self::VISIBILITY_PRIVATE
                && !isset($property_declarations[$storage->name])
            ) {
                $declarations[$property_name] = [$declaring_storage->name => $inherited] + $property_declarations;
                // Psalm keeps no `self` of a class, and PHP takes two `self` for the same type: either name may be one
                $self_class_names[$property_name] = $declaring_storage->name;
                $builtin_declarations[$property_name] = !$declaring_storage->user_defined;
            }
        }

        foreach ($declarations as $property_name => $property_declarations) {
            $first_name = array_key_first($property_declarations);
            $first_declaration = $property_declarations[$first_name];
            unset($property_declarations[$first_name]);
            $self_names = isset($self_class_names[$property_name])
                ? [$storage->name, $self_class_names[$property_name]]
                : [$storage->name];

            foreach ($property_declarations as $other_name => $other_declaration) {
                $difference = self::getPropertyDeclarationDifference(
                    $first_declaration,
                    $other_declaration,
                    $self_names,
                    !($builtin_declarations[$property_name] ?? false),
                );

                if ($difference === null) {
                    continue;
                }

                IssueBuffer::maybeAdd(
                    new DuplicateProperty(
                        $first_name . ' and ' . $other_name . ' define the same property ($' . $property_name
                            . ') in the composition of ' . $storage->name . ', with a different ' . $difference,
                        $first_name === $storage->name && $first_declaration->location
                            ? $first_declaration->location
                            : $storage->location,
                        $storage->name . '::$' . $property_name,
                    ),
                    $storage->suppressed_issues + $source->getSuppressedIssues(),
                );

                break;
            }
        }
    }

    /**
     * What makes two declarations of a property differ for PHP, when a class is composed of both
     *
     * @param non-empty-list<string> $self_class_names the composing class, and the class `self` may stand for in an
     *                                                 inherited declaration
     * @param bool $compare_type_and_default whether the type and the default value of the declarations are known
     * @psalm-mutation-free
     */
    private static function getPropertyDeclarationDifference(
        PropertyStorage $first,
        PropertyStorage $second,
        array $self_class_names,
        bool $compare_type_and_default,
    ): ?string {
        if ((bool) $first->is_static !== (bool) $second->is_static) {
            return 'static modifier';
        }

        if ($first->visibility !== $second->visibility) {
            return 'visibility';
        }

        if ($first->native_readonly !== $second->native_readonly) {
            return 'readonly modifier';
        }

        if (!$compare_type_and_default) {
            return null;
        }

        if (($first->signature_type === null) !== ($second->signature_type === null)) {
            return 'type';
        }

        // `self` stands for the class composed of the declarations, whichever of them names it
        if ($first->signature_type !== null
            && $second->signature_type !== null
            && self::getSignatureTypeIdsWithSelf($first->signature_type, $self_class_names)
                !== self::getSignatureTypeIdsWithSelf($second->signature_type, $self_class_names)
        ) {
            return 'type';
        }

        if ($first->signature_type !== null
            && ($first->has_default && !$first->is_promoted) !== ($second->has_default && !$second->is_promoted)
        ) {
            return 'default value';
        }

        $first_default = self::getLiteralPropertyDefault($first);
        $second_default = self::getLiteralPropertyDefault($second);

        return $first_default !== null && $second_default !== null && $first_default !== $second_default
            ? 'default value'
            : null;
    }

    /**
     * The default value of a property when it is a literal: any other expression is not evaluated
     *
     * @psalm-mutation-free
     */
    private static function getLiteralPropertyDefault(PropertyStorage $property_storage): ?string
    {
        // a promoted property has no default value of its own: the one of the param is not compared
        if ($property_storage->is_promoted || !$property_storage->has_default) {
            // declaring no default value for a property without a type is declaring null
            return $property_storage->signature_type === null ? 'null' : null;
        }

        $default = $property_storage->literal_default;

        // PHP converts an int default to float only when the type accepts float but not int
        if ($default !== null
            && str_starts_with($default, 'i:')
            && $property_storage->signature_type
            && $property_storage->signature_type->hasFloat()
            && !$property_storage->signature_type->hasInt()
            && !$property_storage->signature_type->hasMixed()
        ) {
            return 'f:' . var_export((float) substr($default, 2), true);
        }

        return $default;
    }

    /**
     * @param non-empty-list<string> $class_names
     * @return list<string>
     * @psalm-pure
     */
    private static function getSignatureTypeIdsWithSelf(Union $type, array $class_names): array
    {
        $ids = [];
        $names_pattern = implode(
            '|',
            array_map(static fn(string $name): string => preg_quote($name, '/'), $class_names),
        );

        foreach ($type->getAtomicTypes() as $atomic_type) {
            // PHP takes `iterable` for `Traversable|array`
            if ($atomic_type instanceof TIterable) {
                $ids[] = strtolower(Type::getArrayAtomic()->getId());
                $ids[] = 'traversable';
                continue;
            }

            $ids[] = strtolower((string) preg_replace(
                '/(?<![\\\\\w])(?:' . $names_pattern . ')(?![\\\\\w])/i',
                'self',
                $atomic_type->getId(),
            ));
        }

        $ids = array_unique($ids);
        sort($ids);

        return $ids;
    }

    /**
     * Whether a parent declares the property with the same type: the type of a property is invariant, so only the
     * parent can complete it
     *
     * @psalm-mutation-free
     */
    private static function hasTypeOfOverriddenProperty(
        Codebase $codebase,
        ClassLikeStorage $storage,
        string $property_name,
        Union $type,
    ): bool {
        foreach ($storage->overridden_property_ids[$property_name] ?? [] as $overridden_property_id) {
            [$overridden_class_name] = explode('::$', $overridden_property_id);
            $overridden_storage = $codebase->classlike_storage_provider->get($overridden_class_name);

            if (($overridden_storage->properties[$property_name] ?? null)?->type?->getId() === $type->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param ClassLikeStorage $declaring_storage the class or trait that declares the member
     * @param ClassLikeStorage $storage the class analyzed
     * @return array<array-key, string>
     */
    private static function getSuppressedIssuesOfMember(
        PropertyStorage|ClassConstantStorage $member_storage,
        ClassLikeStorage $declaring_storage,
        ClassLikeStorage $storage,
        StatementsSource $statements_source,
    ): array {
        return self::addSuppressedIssuesOfClass(
            $member_storage->suppressed_issues + $declaring_storage->suppressed_issues,
            $storage->suppressed_issues + $statements_source->getSuppressedIssues(),
            $declaring_storage->location?->file_path === $storage->location?->file_path,
        );
    }

    /**
     * @param array<array-key, string> $suppressed_issues
     * @param array<array-key, string> $class_suppressed_issues
     * @param bool $is_same_file whether the class is in the file of the other suppressions
     * @return array<array-key, string>
     * @psalm-pure
     */
    private static function addSuppressedIssuesOfClass(
        array $suppressed_issues,
        array $class_suppressed_issues,
        bool $is_same_file,
    ): array {
        if ($is_same_file) {
            return $suppressed_issues + $class_suppressed_issues;
        }

        // an int key is an offset in a file: one of the other file could be the offset of another suppression here
        foreach ($class_suppressed_issues as $offset => $suppressed_issue) {
            if (is_int($offset)) {
                $suppressed_issues[] = $suppressed_issue;
            } else {
                $suppressed_issues[$offset] = $suppressed_issue;
            }
        }

        return $suppressed_issues;
    }

    /**
     * @param bool $redeclared whether the class or a trait it uses declares the property
     */
    private static function checkImplementedInterfaceProperties(
        StatementsSource $statements_source,
        ClassLikeStorage $storage,
        ClassLikeStorage $property_class_storage,
        PropertyStorage $property_storage,
        string $property_name,
        bool $redeclared,
    ): void {
        $codebase = $statements_source->getCodebase();
        $parent_storage = $storage->parent_class !== null
            ? $codebase->classlikes->getStorageFor($storage->parent_class)
            : null;

        foreach ($storage->class_implements as $interface_lc => $interface) {
            // a property the class only inherits was checked in the parent class implementing the interface
            if (!$redeclared && isset($parent_storage->class_implements[$interface_lc])) {
                continue;
            }

            $interface_storage = $codebase->classlikes->getStorageFor($interface);

            if (isset($interface_storage->properties[$property_name])
                && self::checkImplementedProperty(
                    $statements_source,
                    $storage,
                    $property_class_storage,
                    $property_storage,
                    $interface_storage,
                    $property_name,
                    $redeclared ? $property_storage->location : $storage->location,
                )
            ) {
                return;
            }
        }
    }

    /**
     * Checks a property against the abstract property of a parent class or of an interface it implements, which only
     * restricts the write access when it has a set hook
     *
     * @return bool whether the property breaks the contract
     */
    private static function checkImplementedProperty(
        StatementsSource $statements_source,
        ClassLikeStorage $storage,
        ClassLikeStorage $property_class_storage,
        PropertyStorage $property_storage,
        ClassLikeStorage $guide_class_storage,
        string $property_name,
        ?CodeLocation $location,
    ): bool {
        if ($location === null) {
            return false;
        }

        $codebase = $statements_source->getCodebase();
        $guide_property_storage = $guide_class_storage->properties[$property_name];
        $property_id = $storage->name . '::$' . $property_name;
        $guide_property_id = $guide_class_storage->name . '::$' . $property_name;
        $needs_set = $guide_property_storage->hook_set !== null;

        if ($property_storage->visibility > $guide_property_storage->visibility) {
            $message = 'Property ' . $property_id . ' has different access level than ' . $guide_property_id;
        } elseif ($needs_set && $property_storage->set_visibility > $guide_property_storage->set_visibility) {
            $message = 'Property ' . $property_id . ' has a more restrictive set visibility ('
                . PropertyStorage::getVisibilityText($property_storage->set_visibility) . '(set)) than '
                . $guide_property_id . ' ('
                . PropertyStorage::getVisibilityText($guide_property_storage->set_visibility) . '(set))';
        } elseif ($needs_set
            && $property_storage->native_readonly
            && !$property_storage->readonly_public_set
            // where Populator cleared it, the property may still be public(set)
            && !$property_class_storage->isMutationFree()
            && !$property_class_storage->taint_specialize
            && $guide_property_storage->set_visibility === self::VISIBILITY_PUBLIC
        ) {
            $message = 'Property ' . $property_id . ' is readonly, so implicitly protected(set), a more restrictive'
                . ' set visibility than ' . $guide_property_id . ' (public(set))';
        } elseif ($storage->abstract) {
            return false;
        } elseif ($needs_set && !self::implementsPropertyHook($codebase, $storage, $property_name, false)) {
            $message = 'Property ' . $property_id . ' does not implement the set hook of ' . $guide_property_id;
        } elseif ($guide_property_storage->hook_get !== null
            && !self::implementsPropertyHook($codebase, $storage, $property_name, true)
        ) {
            $message = 'Property ' . $property_id . ' does not implement the get hook of ' . $guide_property_id;
        } else {
            return false;
        }

        IssueBuffer::maybeAdd(
            new OverriddenPropertyAccess($message, $location),
            self::getSuppressedIssuesOfMember(
                $property_storage,
                $property_class_storage,
                $storage,
                $statements_source,
            ),
        );

        return true;
    }

    /**
     * Whether the property can be read or written, through a hook or the value it stores, in the class or in a parent
     * class, whose hooks and value it inherits
     *
     * @psalm-capabilities read-props
     */
    private static function implementsPropertyHook(
        Codebase $codebase,
        ClassLikeStorage $storage,
        string $property_name,
        bool $is_get,
    ): bool {
        foreach ([$storage->name, ...$storage->parent_classes] as $class_name) {
            $declaring_class = $codebase->classlikes->getStorageFor($class_name)
                ->declaring_property_ids[$property_name] ?? null;
            $property_storage = $declaring_class !== null
                ? $codebase->classlikes->getStorageFor($declaring_class)->properties[$property_name] ?? null
                : null;

            if ($property_storage === null) {
                continue;
            }

            $hook = $is_get ? $property_storage->hook_get : $property_storage->hook_set;

            $is_implemented = $hook !== null
                ? !$hook->is_abstract
                : !$property_storage->is_virtual && ($is_get || !$property_storage->native_readonly);

            if ($is_implemented) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reports the issues of the declaration of a property
     *
     * @param bool $appears_in_class whether the class or a trait it uses declares the property
     */
    private static function checkPropertyDeclaration(
        StatementsSource $statements_source,
        ClassLikeStorage $storage,
        ClassLikeStorage $property_class_storage,
        PropertyStorage $property_storage,
        string $property_name,
        string $property_class_name,
        string $fq_class_name,
        bool $appears_in_class,
    ): void {
        $codebase = $statements_source->getCodebase();

        if ($property_class_storage->isPure() && $property_storage->location) {
            IssueBuffer::maybeAdd(
                new InaccessibleProperty(
                    'Property ' . $property_class_name . '::$' . $property_name
                        . ' is declared in a pure class and cannot be accessed',
                    $property_storage->location,
                ),
                self::getSuppressedIssuesOfMember(
                    $property_storage,
                    $property_class_storage,
                    $storage,
                    $statements_source,
                ),
            );
        }

        // without a docblock type either, or in a readonly class, the property is reported as missing a type
        // already
        if ($property_storage->native_readonly
            && !$property_storage->signature_type
            && $property_storage->type
            && !$property_class_storage->readonly
            && $property_storage->location
        ) {
            IssueBuffer::maybeAdd(
                new MissingPropertyType(
                    'Readonly property ' . $property_class_name . '::$' . $property_name . ' must have a type',
                    $property_storage->location,
                    $property_class_name . '::$' . $property_name,
                ),
                self::getSuppressedIssuesOfMember(
                    $property_storage,
                    $property_class_storage,
                    $storage,
                    $statements_source,
                ),
            );
        }

        // PHP 8.5: a property that overrides a property of a parent class needs #[\Override]
        if ($property_class_name === $fq_class_name
            && $codebase->analysis_php_version_id >= 8_05_00
            && $codebase->config->ensure_override_attribute
            && $property_storage->location
        ) {
            self::checkOverrideAttributeOfProperty(
                $statements_source,
                $storage,
                $property_storage,
                $property_name,
            );
        }

        // PHP 8.5: #[\Override] on a property needs a property of the same name that isn't private in a parent
        // class or an interface; a property of a trait is checked in the class using it
        if ($appears_in_class
            && $codebase->analysis_php_version_id >= 8_05_00
            && !self::overridesAParentProperty($storage, $property_name, $codebase)
        ) {
            foreach ($property_storage->attributes as $attribute) {
                if ($attribute->fq_class_name === 'Override') {
                    IssueBuffer::maybeAdd(
                        new InvalidOverride(
                            'Property $' . $property_name . ' does not match any parent property',
                            $attribute->name_location,
                        ),
                        self::getSuppressedIssuesOfMember(
                            $property_storage,
                            $property_class_storage,
                            $storage,
                            $statements_source,
                        ),
                    );
                }
            }
        }

        $access_issue_found = false;

        foreach ($storage->overridden_property_ids[$property_name] ?? [] as $overridden_property_id) {
            if (self::checkOverriddenProperty(
                $statements_source,
                $storage,
                $property_class_storage,
                $property_storage,
                $property_name,
                $property_class_name,
                $fq_class_name,
                $overridden_property_id,
                $appears_in_class,
            )) {
                $access_issue_found = true;
            }
        }

        if (!$access_issue_found) {
            self::checkImplementedInterfaceProperties(
                $statements_source,
                $storage,
                $property_class_storage,
                $property_storage,
                $property_name,
                $appears_in_class,
            );
        }
    }

    /**
     * Checks a property against one it overrides, or inherits
     *
     * @param bool $appears_in_class whether the class or a trait it uses declares the property
     * @return bool whether an issue about the access to the property was found
     */
    private static function checkOverriddenProperty(
        StatementsSource $statements_source,
        ClassLikeStorage $storage,
        ClassLikeStorage $property_class_storage,
        PropertyStorage $property_storage,
        string $property_name,
        string $property_class_name,
        string $fq_class_name,
        string $overridden_property_id,
        bool $appears_in_class,
    ): bool {
        $codebase = $statements_source->getCodebase();

        [$guide_class_name] = explode('::$', $overridden_property_id);
        $guide_class_storage = $codebase->classlike_storage_provider->get($guide_class_name);
        $guide_property_storage = $guide_class_storage->properties[$property_name];

        // the class only inherits the property: there is nothing to compare
        if ($guide_property_storage === $property_storage && !$property_storage->is_abstract) {
            return false;
        }

        $access_issue_found = false;
        $suppressed_issues = self::getSuppressedIssuesOfMember(
            $property_storage,
            $property_class_storage,
            $storage,
            $statements_source,
        );

        if ($guide_property_storage->is_abstract) {
            if ($appears_in_class) {
                $access_issue_found = self::checkImplementedProperty(
                    $statements_source,
                    $storage,
                    $property_class_storage,
                    $property_storage,
                    $guide_class_storage,
                    $property_name,
                    $property_storage->location,
                );
            }
        } elseif ($property_storage->visibility > $guide_property_storage->visibility
            && $property_storage->location
        ) {
            $access_issue_found = true;
            IssueBuffer::maybeAdd(
                new OverriddenPropertyAccess(
                    'Property ' . $fq_class_name . '::$' . $property_name
                        . ' has different access level than '
                        . $guide_class_name . '::$' . $property_name,
                    $property_storage->location,
                ),
                $suppressed_issues,
            );
        } elseif ($property_storage->set_visibility > $guide_property_storage->set_visibility
            && $property_storage->location
        ) {
            $access_issue_found = true;
            IssueBuffer::maybeAdd(
                new OverriddenPropertyAccess(
                    'Property ' . $fq_class_name . '::$' . $property_name
                        . ' has a more restrictive set visibility ('
                        . PropertyStorage::getVisibilityText($property_storage->set_visibility)
                        . '(set)) than '
                        . $guide_class_name . '::$' . $property_name . ' ('
                        . PropertyStorage::getVisibilityText($guide_property_storage->set_visibility)
                        . '(set))',
                    $property_storage->location,
                ),
                $suppressed_issues,
            );
        } elseif ($guide_property_storage->readonly_public_set
            && $property_storage->native_readonly
            && !$property_storage->readonly_public_set
            // where Populator cleared it, the redeclaration may still be public(set)
            && !$property_class_storage->isMutationFree()
            && !$property_class_storage->taint_specialize
            && $property_storage->location
        ) {
            $access_issue_found = true;
            IssueBuffer::maybeAdd(
                new OverriddenPropertyAccess(
                    'Property ' . $fq_class_name . '::$' . $property_name
                        . ' is readonly, so implicitly protected(set), a more restrictive set'
                        . ' visibility than ' . $guide_class_name
                        . '::$' . $property_name . ' (public(set))',
                    $property_storage->location,
                ),
                $suppressed_issues,
            );
        }

        // overriding the property of the parent class is a use of it, implementing an abstract one is not
        if (($guide_property_storage->deprecated || $guide_property_storage->experimental)
            && !$guide_property_storage->is_abstract
            && $appears_in_class
            && $property_storage->location
            && $storage->parent_class !== null
            && strtolower($guide_class_name) === strtolower(
                $codebase->classlike_storage_provider->get($storage->parent_class)
                    ->declaring_property_ids[$property_name] ?? '',
            )
        ) {
            if ($guide_property_storage->deprecated && !$property_storage->deprecated && !$storage->deprecated) {
                IssueBuffer::maybeAdd(
                    new DeprecatedProperty(
                        'Property ' . $fq_class_name . '::$' . $property_name
                            . ' overrides the deprecated property '
                            . $guide_class_name . '::$' . $property_name,
                        $property_storage->location,
                        $guide_class_name . '::$' . $property_name,
                    ),
                    $suppressed_issues,
                );
            }

            if ($guide_property_storage->experimental
                && !$property_storage->experimental
                && !$storage->experimental
                && $codebase->config->report_experimental_usage
            ) {
                IssueBuffer::maybeAdd(
                    new ExperimentalProperty(
                        'Property ' . $fq_class_name . '::$' . $property_name
                            . ' overrides the experimental property '
                            . $guide_class_name . '::$' . $property_name,
                        $property_storage->location,
                        $guide_class_name . '::$' . $property_name,
                    ),
                    $suppressed_issues,
                );
            }
        }

        // a readonly property may implement an abstract (get-only hooked) one
        if ($property_storage->native_readonly !== $guide_property_storage->native_readonly
            && !$guide_property_storage->is_abstract
            && $property_class_name === $fq_class_name
            && $guide_class_storage->user_defined
            && $property_storage->location
        ) {
            $access_issue_found = true;
            IssueBuffer::maybeAdd(
                new OverriddenPropertyAccess(
                    'Property ' . $fq_class_name . '::$' . $property_name . ' cannot redeclare the '
                        . ($guide_property_storage->native_readonly ? 'readonly' : 'non-readonly')
                        . ' property ' . $guide_class_name . '::$' . $property_name . ' as '
                        . ($property_storage->native_readonly ? 'readonly' : 'non-readonly'),
                    $property_storage->location,
                ),
                $suppressed_issues,
            );
        }

        if ($guide_property_storage->is_final
            && $property_class_name === $fq_class_name
            && $property_storage->location
        ) {
            IssueBuffer::maybeAdd(
                new OverriddenFinalProperty(
                    'Property ' . $fq_class_name . '::$' . $property_name
                        . ' cannot override final property '
                        . $guide_class_name . '::$' . $property_name
                        . ($guide_property_storage->set_visibility === self::VISIBILITY_PRIVATE
                            ? ' (private(set) properties are implicitly final)'
                            : ''),
                    $property_storage->location,
                    $guide_class_name . '::$' . $property_name,
                ),
                $suppressed_issues,
            );
        }

        // a native type the running PHP declares for a property of a builtin class is not known when
        // the analysed PHP version is older
        if ((($property_storage->signature_type
                    && !$guide_property_storage->signature_type
                    && !$guide_property_storage->has_unrecorded_signature_type)
                || (!$property_storage->signature_type && $guide_property_storage->signature_type)
                || ($property_storage->signature_type
                    && $guide_property_storage->signature_type
                    && !$property_storage->signature_type->equals(
                        $guide_property_storage->signature_type,
                    )))
            && $property_storage->location
        ) {
            IssueBuffer::maybeAdd(
                new NonInvariantPropertyType(
                    'Property ' . $fq_class_name . '::$' . $property_name
                        . ' has type '
                        . ($property_storage->signature_type
                            ? $property_storage->signature_type->getId()
                            : '<empty>'
                        )
                        . ", not invariant with " . $guide_class_name . '::$'
                        . $property_name . ' of type '
                        . ($guide_property_storage->signature_type
                            ? $guide_property_storage->signature_type->getId()
                            : '<empty>'
                        ),
                    $property_storage->location,
                ),
                $suppressed_issues,
            );
        }

        // without a docblock type of its own, the property has the one it overrides
        if ($property_storage->type === null
            || $property_storage->inherited_type
            || $property_storage->location === null
            || !$guide_class_storage->user_defined
        ) {
            return $access_issue_found;
        }

        $property_type = $property_storage->type;

        $guide_property_type = $guide_property_storage->type ?? Type::getMixed();

        // Set upper bounds for all templates
        $lower_bounds = [];
        foreach ($storage->template_extended_params ?? [] as $extended_class_name => $extended_params) {
            foreach ($extended_params as $template_name => $extended_param) {
                $lower_bounds[$template_name][$extended_class_name] = $extended_param;
            }
        }

        // Get actual types used for templates (to support @template-covariant)
        $template_standins = new TemplateResult($lower_bounds, []);
        TemplateStandinTypeReplacer::fillTemplateResult(
            $guide_property_type,
            $template_standins,
            $codebase,
            null,
            $property_type,
        );

        // Iterate over parent classes to find template-covariants, and replace the upper bound with the
        // standin. Since @template-covariant allows child classes, we want to use the standin type
        // instead of the template extended type.
        foreach ($storage->parent_classes as $parent_class) {
            $parent_storage = $codebase->classlike_storage_provider->get($parent_class);
            foreach ($parent_storage->template_covariants ?? [] as $pt_offset => $covariant) {
                if (!$covariant) {
                    continue;
                }

                // If template_covariants is set template_types should also be set
                assert($parent_storage->template_types !== null);
                $pt_name = array_keys($parent_storage->template_types)[$pt_offset] ?? null;

                if ($pt_name !== null && isset($template_standins->lower_bounds[$pt_name][$parent_class])) {
                    $lower_bounds[$pt_name][$parent_class]
                        = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
                            $template_standins->lower_bounds[$pt_name][$parent_class],
                            $codebase,
                        );
                }
            }
        }

        $template_result = new TemplateResult([], $lower_bounds);

        // `Foo<A>` and `Foo<A, Default>` are the same type
        $guide_property_type = TemplateDefaults::fillNested(
            TemplateInferredTypeReplacer::replace($guide_property_type, $template_result, $codebase),
            $codebase->classlike_storage_provider,
            $codebase,
        );
        $property_type = TemplateDefaults::fillNested(
            TemplateInferredTypeReplacer::replace($property_type, $template_result, $codebase),
            $codebase->classlike_storage_provider,
            $codebase,
        );

        // an imported type alias is the type it stands for
        $guide_property_type = TypeExpander::expandUnion(
            $codebase,
            $guide_property_type,
            null,
            null,
            null,
        );
        $property_type = TypeExpander::expandUnion($codebase, $property_type, null, null, null);

        if ($guide_property_storage->readonly
            && UnionTypeComparator::isContainedBy(
                $codebase,
                $property_type,
                $guide_property_type,
                false,
                false,
                null,
                false,
                false,
            )) {
            // if the original property is readonly, it cannot be written
            // therefore invariance is not a problem, if the parent type contains the child type
        } elseif (!$property_type->equals($guide_property_type, false)
            // callables differing only in the names of their templates are the same
            && !CallableTemplates::areAlphaEquivalent($codebase, $property_type, $guide_property_type)
        ) {
            IssueBuffer::maybeAdd(
                new NonInvariantDocblockPropertyType(
                    'Property ' . $fq_class_name . '::$' . $property_name
                        . ' has type ' . $property_type->getId()
                        . ", not invariant with " . $guide_class_name . '::$'
                        . $property_name . ' of type '
                        . $guide_property_type->getId(),
                    $property_storage->location,
                ),
                $suppressed_issues,
            );
        }

        return $access_issue_found;
    }

    /**
     * Checks the type a property is declared with, and its docblock type against its native one
     *
     * @param Union $property_type the type as it is written
     * @param Union $fleshed_out_type the type in the terms of the class
     * @param bool $appears_in_class whether the class or a trait it uses declares the property
     */
    private static function checkPropertyType(
        StatementsSource $statements_source,
        ClassLikeStorage $storage,
        ClassLikeStorage $property_class_storage,
        PropertyStorage $property_storage,
        string $property_name,
        string $property_class_name,
        string $fq_class_name,
        Union $property_type,
        Union $fleshed_out_type,
        bool $appears_in_class,
    ): void {
        $property_type_location = $property_storage->type_location;

        // an inherited docblock type is checked where it is written, and the native type here
        $has_docblock_over_signature = $property_storage->signature_type
            && ($property_storage->inherited_type
                || $property_storage->type?->getId() !== $property_storage->signature_type->getId());

        // a type that expands to mixed is checked too: an offset access with nothing at the offset gives mixed
        if ($property_type_location === null
            || ($property_type->isMixed() && !$has_docblock_over_signature)
        ) {
            return;
        }

        $codebase = $statements_source->getCodebase();
        $suppressed_issues = self::getSuppressedIssuesOfMember(
            $property_storage,
            $property_class_storage,
            $storage,
            $statements_source,
        );

        if (!$property_storage->inherited_type) {
            // expanding the type below replaces the class constants of an intersection, an offset access or
            // a shape key; a property of a parent class is checked there, with its own constants
            if ($property_class_storage === $storage || $property_class_storage->is_trait) {
                TypeChecker::checkDeferredIntersections(
                    $property_type,
                    $statements_source,
                    $property_type_location,
                    $suppressed_issues,
                );

                // the type of a promoted property is checked as that of the parameter
                if (!$property_storage->is_promoted
                    && !self::hasTypeOfOverriddenProperty($codebase, $storage, $property_name, $property_type)
                ) {
                    MissingTypeArgumentsChecker::check(
                        $codebase,
                        $property_type,
                        $property_class_name . '::$' . $property_name,
                        $property_type_location,
                        $suppressed_issues,
                    );
                }
            }

            (new TypeChecker(
                $statements_source,
                $property_type_location,
                $suppressed_issues,
                [],
                false,
                // a deprecated class is reported where the property appears, not in the child classes
                !$appears_in_class,
                // a property of a parent class is checked there, one of a trait in the class that uses it
                $property_class_storage === $storage || $property_class_storage->is_trait
                    ? self::getPropertyTypePosition($storage, $property_storage)
                    : null,
                null,
                true,
            ))->check($fleshed_out_type);
        }

        if (!$has_docblock_over_signature) {
            return;
        }

        if (!$property_storage->inherited_type) {
            $union_comparison_result = new TypeComparisonResult();

            $signature_type = AtomicPropertyFetchAnalyzer::expandSelfAndStatic(
                $codebase,
                $property_storage->signature_type,
                $property_class_storage,
                $fq_class_name . '::$' . $property_name,
                $fq_class_name,
                $storage->final,
            );

            if (!UnionTypeComparator::isContainedBy(
                $codebase,
                $fleshed_out_type,
                $signature_type,
                false,
                false,
                $union_comparison_result,
            ) && !$union_comparison_result->type_coerced_from_mixed
            ) {
                IssueBuffer::maybeAdd(
                    new MismatchingDocblockPropertyType(
                        'Property '
                            . $property_class_name . '::$' . $property_name
                            . ' has wrong type \'' . $fleshed_out_type->getId() .
                            '\', should be \'' . $signature_type->getId() . '\'',
                        $property_type_location,
                    ),
                    $suppressed_issues,
                );
            }
        }

        if ($property_storage->signature_type_location) {
            // only the classes: the docblock type replaces the native one everywhere else
            $signature_classes = array_filter(
                $property_storage->signature_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TNamedObject
                    && !self::isReservedClassName($atomic->value, $codebase),
            );

            if ($signature_classes !== []) {
                /** @psalm-suppress UnusedMethodCall This call has the side effect of creating issues */
                (new Union($signature_classes))->check(
                    $statements_source,
                    $property_storage->signature_type_location,
                    $suppressed_issues,
                    [],
                    false,
                );
            }
        }
    }

    /**
     * Whether the constructor that sets the promoted property is one of a parent class that the class replaces with its
     * own
     *
     * @psalm-mutation-free
     */
    private static function isPromotedByAReplacedConstructor(
        ClassLikeStorage $storage,
        PropertyStorage $property_storage,
        string $property_class_name,
        string $fq_class_name,
    ): bool {
        return $property_storage->is_promoted
            && strtolower($property_class_name) !== strtolower($fq_class_name)
            && isset($storage->declaring_method_ids['__construct'])
            && strtolower($storage->declaring_method_ids['__construct']->fq_class_name) === strtolower($fq_class_name);
    }

    /**
     * @param bool $check_declarations whether to report the issues of the declarations of the properties too: the
     *                                 analysis of the class does it once, a closure in it only takes their types
     * @param bool $with_instance_properties false for a static closure, which has no `$this`
     */
    public static function addContextProperties(
        StatementsSource $statements_source,
        ClassLikeStorage $storage,
        Context $class_context,
        string $fq_class_name,
        ?string $parent_fq_class_name,
        bool $check_declarations,
        bool $with_instance_properties,
    ): void {
        $codebase = $statements_source->getCodebase();
        $class_atomic = new TNamedObject($fq_class_name);

        foreach ($storage->appearing_property_ids as $property_name => $appearing_property_id) {
            $property_class_name = $codebase->properties->getDeclaringClassForProperty(
                $appearing_property_id,
                true,
            );

            if ($property_class_name === null) {
                continue;
            }

            $property_class_storage = $codebase->classlike_storage_provider->get($property_class_name);

            $property_storage = $property_class_storage->properties[$property_name];

            if (!$with_instance_properties && !$property_storage->is_static) {
                continue;
            }

            $appears_in_class = explode('::$', $appearing_property_id)[0] === $fq_class_name;

            if ($check_declarations) {
                self::checkPropertyDeclaration(
                    $statements_source,
                    $storage,
                    $property_class_storage,
                    $property_storage,
                    $property_name,
                    $property_class_name,
                    $fq_class_name,
                    $appears_in_class,
                );
            }

            $property_type = $property_storage->type ?? Type::getMixed();

            if (!$property_storage->has_default
                && (!$property_storage->is_promoted
                    || self::isPromotedByAReplacedConstructor(
                        $storage,
                        $property_storage,
                        $property_class_name,
                        $fq_class_name,
                    ))
                && ($property_storage->type === null
                    || (!$property_type->isMixed()
                        && !($property_storage->signature_type === null
                            && $property_type->isNullable()
                            && $property_type->from_docblock)))
            ) {
                $property_type = $property_type->setProperties([
                    'initialized' => false,
                    'from_property' => true,
                    'from_static_property' => $property_storage->is_static === true,
                ]);
            }

            $fleshed_out_type = !$property_type->isMixed()
                ? AtomicPropertyFetchAnalyzer::expandSelfAndStatic(
                    $codebase,
                    $property_type,
                    $property_class_storage,
                    $appearing_property_id,
                    // `static` has the templates of `$this`
                    $property_storage->is_static
                        ? $fq_class_name
                        : self::getThisObjectType($storage, $fq_class_name, true),
                    $storage->final,
                )
                : $property_type;

            $class_template_params = ClassTemplateParamCollector::collect(
                $codebase,
                $property_class_storage,
                $storage,
                null,
                $class_atomic,
                true,
            );

            if ($class_template_params !== null && $class_template_params !== []) {
                $this_object_type = self::getThisObjectType(
                    $storage,
                    $fq_class_name,
                );

                if (!$this_object_type instanceof TGenericObject) {
                    $type_params = [];

                    foreach ($class_template_params as $type_map) {
                        $type_params[] = array_values($type_map)[0];
                    }

                    $this_object_type = new TGenericObject($this_object_type->value, $type_params);
                }

                $fleshed_out_type = AtomicPropertyFetchAnalyzer::localizePropertyType(
                    $codebase,
                    $fleshed_out_type,
                    $this_object_type,
                    $storage,
                    $property_class_storage,
                    null,
                );
            }

            if ($check_declarations) {
                self::checkPropertyType(
                    $statements_source,
                    $storage,
                    $property_class_storage,
                    $property_storage,
                    $property_name,
                    $property_class_name,
                    $fq_class_name,
                    $property_type,
                    $fleshed_out_type,
                    $appears_in_class,
                );
            }

            // in its class, a template intersected with an array is the template, with a narrower bound, and an
            // offset access of the templates is read at their bounds
            $fleshed_out_type = AtomicPropertyFetchAnalyzer::evaluateUndecidedConditionals(
                $codebase,
                TypeParser::narrowIntersectedTemplates($fleshed_out_type, $codebase),
            );

            if ($property_storage->is_static) {
                $property_id = $fq_class_name . '::$' . $property_name;

                $class_context->vars_in_scope[$property_id] = $fleshed_out_type;
                // `static::$p` is what the property is declared as for this class too, not for the trait that
                // declares it
                $class_context->vars_in_scope['static::$' . $property_name] = $fleshed_out_type;
            } else {
                // a readonly property keeps its value after a call
                $class_context->vars_in_scope['$this->' . $property_name] = $property_storage->readonly
                    && !$property_storage->allow_private_mutation
                    ? $fleshed_out_type->setProperties(['has_mutations' => false])
                    : $fleshed_out_type;
            }
        }

        foreach ($storage->pseudo_property_get_types as $property_name => $_) {
            $property_name = substr($property_name, 1);
            $property_type = $codebase->properties->getPseudoTypeOfProperty($storage, $property_name, false);

            if ($property_type !== null && isset($class_context->vars_in_scope['$this->' . $property_name])) {
                $fleshed_out_type = !$property_type->isMixed()
                    ? TypeExpander::expandUnion(
                        $codebase,
                        $property_type,
                        $fq_class_name,
                        $fq_class_name,
                        $parent_fq_class_name,
                    )
                    : $property_type;

                $property_storage = $codebase->properties->findStorage($fq_class_name . '::$' . $property_name);

                // the tag only changes the type of a declared property, not whether it is initialized or can change
                if ($property_storage !== null) {
                    $declared_type = $class_context->vars_in_scope['$this->' . $property_name];
                    $fleshed_out_type = $fleshed_out_type->setProperties([
                        // a property without a native type is null until it is assigned
                        'initialized' => $declared_type->initialized
                            || ($property_storage->signature_type === null && $property_type->isNullable()),
                        'from_property' => $declared_type->from_property,
                        'has_mutations' => $declared_type->has_mutations,
                    ]);
                }

                $class_context->vars_in_scope['$this->' . $property_name] = $fleshed_out_type;
            }
        }
    }

    /**
     * @return array<string, true>
     */
    private function getPropertiesOnlyReadUnderIsset(): array
    {
        if ($this->properties_only_read_under_isset !== null) {
            return $this->properties_only_read_under_isset;
        }

        $codebase = $this->getCodebase();
        $stmts = $this->class->stmts;
        $traits_to_read = array_keys(
            $codebase->classlike_storage_provider->get($this->fq_class_name)->used_traits,
        );
        $read_traits = [];

        // what the methods of the traits do with the property counts too
        while ($trait_name = array_shift($traits_to_read)) {
            // a trait may be used through a class_alias() name
            $trait_name = $codebase->classlikes->getUnAliasedNameLc($trait_name);

            if (isset($read_traits[$trait_name])) {
                continue;
            }

            $read_traits[$trait_name] = true;

            try {
                $trait_node = $codebase->classlikes->getTraitNode($trait_name);
            } catch (UnexpectedValueException) {
                continue;
            }

            $stmts = [...$stmts, ...$trait_node->stmts];
            $traits_to_read = [
                ...$traits_to_read,
                ...array_keys($codebase->classlike_storage_provider->get($trait_name)->used_traits),
            ];
        }

        return $this->properties_only_read_under_isset = IssetGuardedProperties::find($stmts);
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function hasStubbedUserlandConstructor(ClassLikeStorage $storage, Config $config): bool
    {
        $constructor = $storage->methods['__construct'] ?? null;
        if (!$storage->stubbed || !$constructor?->stubbed || $constructor->location === null) {
            return false;
        }

        // Extension stubs may describe classes that are not loaded in the running PHP.
        return $config->getExtensionOfStub($constructor->location->file_path) === null
            && (!class_exists($storage->name, false) || !(new ReflectionClass($storage->name))->isInternal());
    }

    private function checkPropertyInitialization(
        Codebase $codebase,
        Config $config,
        ClassLikeStorage $storage,
        Context $class_context,
        ?Context $global_context = null,
        ?MethodAnalyzer $constructor_analyzer = null,
    ): void {
        // Psalter gives a default value to the properties that the constructor doesn't set
        $fixes_property_types = $codebase->shouldFixIssueType(
            'MissingPropertyType',
            $this->getFilePath(),
            $this->getSuppressedIssues(),
        );
        $runs_initialization_pass = $config->reportIssueInFile(
            'PropertyNotSetInConstructor',
            $this->getFilePath(),
        ) || $fixes_property_types;

        if ((!$runs_initialization_pass || !isset($storage->declaring_method_ids['__construct']))
            && !$config->reportIssueInFile('MissingConstructor', $this->getFilePath())
        ) {
            return;
        }

        // a class with a constructor runs the initialisation pass only when PropertyNotSetInConstructor is reported
        if ($constructor_analyzer && !$runs_initialization_pass) {
            return;
        }

        // abstract constructors do not have any code, therefore cannot set any properties either
        if (isset($storage->methods['__construct']) && $storage->methods['__construct']->abstract) {
            return;
        }

        $fq_class_name = $class_context->self ?: $this->fq_class_name;
        $fq_class_name_lc = strtolower($fq_class_name);

        $included_file_path = $this->getFilePath();

        $method_already_analyzed = $codebase->analyzer->isMethodAlreadyAnalyzed(
            $included_file_path,
            $fq_class_name_lc . '::__construct',
            true,
        );

        if ($method_already_analyzed && !$codebase->diff_methods && !$fixes_property_types) {
            // this can happen when re-analysing a class that has been include()d inside another
            return;
        }

        /** @var PhpParser\Node\Stmt\Class_ */
        $class = $this->class;
        $classlike_storage_provider = $codebase->classlike_storage_provider;
        $class_storage = $classlike_storage_provider->get($fq_class_name_lc);

        $constructor_appearing_fqcln = $fq_class_name_lc;

        $uninitialized_properties = [];
        $uninitialized_property_names = [];
        $uninitialized_typed_properties = [];
        $uninitialized_private_properties = false;
        $has_untyped_property = false;

        $constructor_class_storage = isset($storage->declaring_method_ids['__construct'])
            ? $classlike_storage_provider->get($storage->declaring_method_ids['__construct']->fq_class_name)
            : null;
        // the stub of a built-in class describes the real constructor, which may leave properties unset
        $initialized_by_stubbed_constructor = $constructor_class_storage !== null
            && self::hasStubbedUserlandConstructor($constructor_class_storage, $config)
            ? self::getPropertiesInitializedByStubbedConstructor($codebase, $storage, $constructor_class_storage)
            : [];

        foreach ($storage->appearing_property_ids as $property_name => $appearing_property_id) {
            if (isset($initialized_by_stubbed_constructor[$property_name])) {
                continue;
            }

            $property_class_name = $codebase->properties->getDeclaringClassForProperty(
                $appearing_property_id,
                true,
            );

            if ($property_class_name === null) {
                continue;
            }

            $property_class_storage = $classlike_storage_provider->get($property_class_name);

            $property = $property_class_storage->properties[$property_name];

            $property_is_initialized = isset($property_class_storage->initialized_properties[$property_name]);

            if ($property->is_static) {
                continue;
            }

            if ($property->type === null) {
                $has_untyped_property = true;
            }

            if (self::isPromotedByAReplacedConstructor($storage, $property, $property_class_name, $fq_class_name)) {
                $property_is_initialized = false;
            }

            if ($property->has_default || $property_is_initialized) {
                continue;
            }

            // an untyped property is null until it is assigned
            if ($property->signature_type === null
                && $property->type
                && $property->type->from_docblock
                && $property->type->isNullable()
            ) {
                continue;
            }

            if ($method_already_analyzed && $property->location) {
                [$start, $end] = $property->location->getSelectionBounds();

                $existing_issues = $codebase->analyzer->getExistingIssuesForFile(
                    $this->getFilePath(),
                    $start,
                    $end,
                    'PropertyNotSetInConstructor',
                );

                if ($existing_issues !== []) {
                    IssueBuffer::addIssues([$this->getFilePath() => $existing_issues]);
                    continue;
                }
            }

            if ($property->location) {
                $codebase->analyzer->removeExistingDataForFile(
                    $this->getFilePath(),
                    $property->location->raw_file_start,
                    $property->location->raw_file_end,
                    'PropertyNotSetInConstructor',
                );
            }

            // no reference is recorded from the constructor to the property: this check
            // runs again whenever the class is re-analysed, so the constructor's own
            // analysis needn't be invalidated when the property changes

            if ($property->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                $uninitialized_private_properties = true;
            }

            $uninitialized_properties[$property_class_name . '::$' . $property_name] = $property;
            $uninitialized_property_names[$property_name] = true;

            // Complain about all natively typed properties and all non-mixed docblock typed properties
            if ($property->type
                && !$property->hook_get
                && (!$property->type->from_docblock || !$property->type->isMixed())
            ) {
                $uninitialized_typed_properties[$property_class_name . '::$' . $property_name] = $property;
            }
        }

        if ($uninitialized_properties === []) {
            return;
        }

        // the private properties of an ancestor don't appear in the class, but the methods the initialisation pass
        // follows can read them
        foreach ($storage->parent_classes as $parent_class) {
            foreach ($classlike_storage_provider->get($parent_class)->properties as $parent_property) {
                if (!$parent_property->is_static && $parent_property->type === null) {
                    $has_untyped_property = true;
                }
            }
        }

        if (!$storage->abstract
            && !$constructor_analyzer
            && isset($storage->declaring_method_ids['__construct'])
            && isset($storage->appearing_method_ids['__construct'])
            && $class->extends
        ) {
            $constructor_declaring_fqcln = $storage->declaring_method_ids['__construct']->fq_class_name;
            $constructor_appearing_fqcln = $storage->appearing_method_ids['__construct']->fq_class_name;

            $constructor_class_storage = $classlike_storage_provider->get($constructor_declaring_fqcln);

            // ignore oldstyle constructors and classes without any declared properties
            if (isset($constructor_class_storage->methods['__construct'])
                && (($constructor_class_storage->user_defined && !$constructor_class_storage->stubbed)
                    || (self::hasStubbedUserlandConstructor($constructor_class_storage, $config)
                        // Initializer plugins (e.g. PHPUnit setUp) opt classes out of the missing
                        // constructor check. Preserve that behavior only for plugin-added entries.
                        && !in_array(
                            'MissingConstructor',
                            array_diff_key($storage->suppressed_issues, $storage->docblock_suppressed_issues),
                            true,
                        )))
            ) {
                if (!$runs_initialization_pass) {
                    return;
                }

                $constructor_storage = $constructor_class_storage->methods['__construct'];

                // analysed below, where the properties it initialises are collected
                $constructor_analyzer = new MethodAnalyzer(
                    self::getConstructorCallingParent(
                        $class->extends,
                        $constructor_appearing_fqcln,
                        $constructor_storage->params,
                    ),
                    $this,
                );
            }
        }

        // the initialisation pass also reports the issues of a body that the regular analysis skips, and
        // MissingPropertyType where the methods it follows read an untyped property
        if ($constructor_analyzer
            && !$constructor_analyzer->body_skipped
            && !$has_untyped_property
            && self::constructorInitializesFirst(
                $constructor_analyzer->getFunctionLikeNode(),
                $uninitialized_property_names,
                $storage,
                $fq_class_name,
            )
        ) {
            $this->properties_set_by_constructor = $uninitialized_property_names;

            if (!IssueBuffer::isRecording()) {
                $codebase->analyzer->setAnalyzedMethod(
                    $included_file_path,
                    $fq_class_name_lc . '::__construct',
                    true,
                );
            }

            return;
        }

        if ($constructor_analyzer) {
            $method_context = clone $class_context;
            $method_context->collect_initializations = true;
            $method_context->collect_nonprivate_initializations = !$uninitialized_private_properties;
            $method_context->self = $fq_class_name;

            // the initialisation pass has to see `$this` exactly as the normal
            // method pass does (@see FunctionLikeAnalyzer::getFunctionInformation),
            // otherwise a templated class reads its own properties through the
            // templates' bounds instead of the templates themselves
            $method_context->vars_in_scope['$this'] = new Union([
                self::getThisObjectType($storage, $fq_class_name, true),
            ]);
            $method_context->vars_possibly_in_scope['$this'] = true;
            $method_context->calling_method_id = strtolower($fq_class_name) . '::__construct';

            $method_context->constructor_exits = new ConstructorExits(
                $constructor_analyzer->getFunctionLikeStorage(),
            );

            if ($fixes_property_types) {
                $method_context->reads_of_unset_properties = new ReadsOfUnsetProperties();
            }

            $constructor_source = $constructor_analyzer->getSource();
            if ($constructor_source instanceof TraitAnalyzer) {
                $constructor_node = $constructor_analyzer->getFunctionLikeNode();
                ClosureAnalyzer::resetInferredParamTypesInRange(
                    $codebase,
                    $constructor_source->getFilePath(),
                    $constructor_node->getStartFilePos(),
                    $constructor_node->getEndFilePos(),
                );
            }

            $constructor_analyzer->analyze(
                $method_context,
                new NodeDataProvider(),
                $global_context,
                true,
            );

            // what the statements that weren't analysed assign isn't known
            if ($method_context->constructor_exits->analysis_stopped) {
                $uninitialized_properties = [];
            }

            foreach ($uninitialized_properties as $property_id => $property_storage) {
                [, $property_name] = explode('::$', $property_id);

                if (!isset($method_context->vars_in_scope['$this->' . $property_name])) {
                    $end_type = new Union([new TVoid()], ['initialized' => false]);
                } else {
                    $end_type = $method_context->vars_in_scope['$this->' . $property_name];
                }

                // the property has to be initialised wherever the constructor returns, and at its end if reachable
                $exit_types = [];

                // a private property that the class only reads where isset() holds may be left uninitialised on
                // purpose, so only the end of the constructor decides
                if ($method_context->constructor_exits->states !== []
                    && ($property_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
                        || !isset($this->getPropertiesOnlyReadUnderIsset()[$property_name]))
                ) {
                    foreach ($method_context->constructor_exits->states as $exit_state) {
                        $exit_types[] = $exit_state['$this->' . $property_name]
                            ?? new Union([new TVoid()], ['initialized' => false]);
                    }
                }

                if ($exit_types !== []) {
                    if (!$method_context->has_returned) {
                        $exit_types[] = $end_type;
                    }

                    foreach ($exit_types as $exit_type) {
                        $end_type = $exit_type;

                        if (!$exit_type->initialized) {
                            break;
                        }
                    }
                }

                $constructor_class_property_storage = $property_storage;

                $error_location = $property_storage->location;

                if ($storage->declaring_property_ids[$property_name] !== $fq_class_name) {
                    $error_location = $storage->location ?: $storage->stmt_location;
                }

                if ($fq_class_name_lc !== $constructor_appearing_fqcln
                    && $property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                ) {
                    $a_class_storage = $classlike_storage_provider->get(
                        $end_type->initialized_class ?: $constructor_appearing_fqcln,
                    );

                    if (!isset($a_class_storage->declaring_property_ids[$property_name])) {
                        $constructor_class_property_storage = null;
                    } else {
                        $declaring_property_class = $a_class_storage->declaring_property_ids[$property_name];
                        $constructor_class_property_storage = $classlike_storage_provider
                            ->get($declaring_property_class)
                            ->properties[$property_name];
                    }
                }

                if ($property_storage->location
                    && $error_location
                    && (!$end_type->initialized || $property_storage !== $constructor_class_property_storage)
                ) {
                    if ($property_storage->type) {
                        $expected_visibility = $uninitialized_private_properties
                            ? 'private or final '
                            : '';

                        IssueBuffer::maybeAdd(
                            new PropertyNotSetInConstructor(
                                'Property ' . $class_storage->name . '::$' . $property_name
                                    . ' is not defined in constructor of '
                                    . $this->fq_class_name . ' or in any ' . $expected_visibility
                                    . 'methods called in the constructor',
                                $error_location,
                                $property_id,
                                $class_storage->name . '::$' . $property_name,
                            ),
                            $storage->suppressed_issues + $this->getSuppressedIssues(),
                        );
                    } elseif (isset($this->inferred_property_types[$property_name])) {
                        $this->inferred_property_types[$property_name] =
                            $this->inferred_property_types[$property_name]
                                ->getBuilder()
                                ->addType(new TNull())
                                ->freeze();
                    }
                } elseif (!isset($method_context->reads_of_unset_properties->property_names[$property_name])) {
                    $this->properties_set_by_constructor[$property_name] = true;
                }
            }

            // recorded issues may be discarded (a loop keeps only those of its last pass): check again next time
            if (!IssueBuffer::isRecording()) {
                $codebase->analyzer->setAnalyzedMethod(
                    $included_file_path,
                    $fq_class_name_lc . '::__construct',
                    true,
                );
            }

            return;
        }

        if (!$storage->abstract && $uninitialized_typed_properties) {
            // a stub that leaves out the constructor keeps the real one, whose body isn't analysed: what it
            // initializes is unknown
            if (isset($storage->declaring_method_ids['__construct'])) {
                $constructor_class_storage = $classlike_storage_provider->get(
                    $storage->declaring_method_ids['__construct']->fq_class_name,
                );
                $constructor_storage = $constructor_class_storage->methods['__construct'] ?? null;

                if ($constructor_class_storage->stubbed
                    && $constructor_storage !== null
                    && !$constructor_storage->stubbed
                    && $constructor_storage->location !== null
                ) {
                    return;
                }
            }

            foreach ($uninitialized_typed_properties as $id => $uninitialized_property) {
                if ($uninitialized_property->location) {
                    IssueBuffer::maybeAdd(
                        new MissingConstructor(
                            $class_storage->name . ' has an uninitialized property ' . $id .
                                ', but no constructor',
                            $uninitialized_property->location,
                            $class_storage->name . '::' . $id,
                        ),
                        $storage->suppressed_issues + $this->getSuppressedIssues(),
                    );
                }
            }
        }
    }

    /**
     * The body of a stubbed constructor isn't what runs: the properties of its class-like, and of the stubbed classes
     * it extends, the traits they use included, are taken as initialized by it
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getPropertiesInitializedByStubbedConstructor(
        Codebase $codebase,
        ClassLikeStorage $storage,
        ClassLikeStorage $constructor_class_storage,
    ): array {
        $initialized = [];

        $stubbed_class_storage = $constructor_class_storage;
        while ($stubbed_class_storage->stubbed) {
            $declaring_storages = self::getWithUsedTraits($codebase, $stubbed_class_storage);
            foreach ($declaring_storages as $declaring_storage) {
                foreach ($declaring_storage->properties as $property_name => $property_storage) {
                    if (!$property_storage->is_static
                        && StaticCallAnalyzer::isPropertyOf($storage, $property_name, $declaring_storage)
                    ) {
                        $initialized[$property_name] = true;
                    }
                }
            }

            if ($stubbed_class_storage->parent_class === null) {
                break;
            }

            $stubbed_class_storage = $codebase->classlike_storage_provider->get($stubbed_class_storage->parent_class);
        }

        return $initialized;
    }

    /**
     * The class-like and the traits it uses, theirs included, which declare the properties it gets
     *
     * @return non-empty-array<lowercase-string, ClassLikeStorage>
     * @psalm-capabilities read-props
     * @internal
     */
    public static function getWithUsedTraits(Codebase $codebase, ClassLikeStorage $storage): array
    {
        $storages = [strtolower($storage->name) => $storage];
        $traits = $storage->used_traits;

        while ($traits) {
            $trait_lc = array_key_first($traits);
            unset($traits[$trait_lc]);

            if (isset($storages[$trait_lc]) || !$codebase->classlike_storage_provider->has($trait_lc)) {
                continue;
            }

            $trait_storage = $codebase->classlike_storage_provider->get($trait_lc);
            $storages[$trait_lc] = $trait_storage;
            $traits += $trait_storage->used_traits;
        }

        return $storages;
    }

    /**
     * A constructor that only calls the inherited one with its own parameters, for a class that doesn't declare any
     *
     * @param list<FunctionLikeParameter> $inherited_params
     */
    private static function getConstructorCallingParent(
        PhpParser\Node\Name $extends,
        string $constructor_appearing_fqcln,
        array $inherited_params,
    ): VirtualClassMethod {
        $params = [];
        $args = [];

        foreach ($inherited_params as $inherited_param) {
            $attributes = $inherited_param->location
                ? [
                    'startFilePos' => $inherited_param->location->raw_file_start,
                    'endFilePos' => $inherited_param->location->raw_file_end,
                    'startLine' => $inherited_param->location->raw_line_number,
                ]
                : [];

            $param = new PhpParser\Builder\Param($inherited_param->name);

            if ($inherited_param->signature_type) {
                $param->setType((string) $inherited_param->signature_type);
            }

            $param_node = $param->getNode();
            $param_node->setAttributes($attributes);
            $params[] = $param_node;

            $args[] = new VirtualArg(
                new VirtualVariable($inherited_param->name, $attributes),
                false,
                $inherited_param->is_variadic,
                $attributes,
            );
        }

        $attributes = [
            'startLine' => $extends->getLine(),
            'startFilePos' => (int) $extends->getAttribute('startFilePos'),
            'endFilePos' => (int) $extends->getAttribute('endFilePos'),
        ];
        $call_attributes = $attributes + [self::FAKE_CONSTRUCTOR_CALL_ATTRIBUTE => true];

        return new VirtualClassMethod(
            new VirtualIdentifier('__construct'),
            [
                'flags' => PhpParser\Modifiers::PUBLIC,
                'params' => $params,
                'stmts' => [
                    new VirtualExpression(
                        new VirtualStaticCall(
                            // The declaring class can be a trait, which isn't an ancestor of this class.
                            new VirtualFullyQualified($constructor_appearing_fqcln),
                            new VirtualIdentifier('__construct', $attributes),
                            $args,
                            $call_attributes,
                        ),
                        $call_attributes,
                    ),
                ],
            ],
            $attributes,
        );
    }

    /**
     * Whether the constructor starts by assigning every property it has to initialise, from expressions that neither
     * use `$this` nor call a method that gets it: nothing can read those properties before, so the pass that
     * collects initialisations is not needed
     *
     * @param array<string, true> $unassigned the names of the properties to initialise
     */
    private static function constructorInitializesFirst(
        PhpParser\Node\FunctionLike $constructor,
        array $unassigned,
        ClassLikeStorage $storage,
        string $fq_class_name,
    ): bool {
        $fq_class_name_lc = strtolower($fq_class_name);

        $stmts = $constructor->getStmts() ?? [];

        /** @psalm-capabilities read-props */
        $reaches_this = static function (PhpParser\Node $node) use ($storage, $fq_class_name_lc): bool {
            if ($node instanceof PhpParser\Node\Expr\Variable) {
                return !is_string($node->name) || $node->name === 'this';
            }

            if (!$node instanceof PhpParser\Node\Expr\StaticCall) {
                return false;
            }

            // a non-static method of the class or of an ancestor called statically gets `$this`
            $class_name = $node->class instanceof PhpParser\Node\Name
                ? $node->class->getAttribute('resolvedName')
                : null;

            if (!is_string($class_name)) {
                return true;
            }

            $class_name_lc = strtolower($class_name);

            return in_array($class_name_lc, ['self', 'static', 'parent'], true)
                || $class_name_lc === $fq_class_name_lc
                || isset($storage->parent_classes[$class_name_lc]);
        };

        $node_finder = new NodeFinder();

        foreach ($stmts as $stmt) {
            if ($unassigned === []) {
                break;
            }

            if (!$stmt instanceof PhpParser\Node\Stmt\Expression
                || !$stmt->expr instanceof PhpParser\Node\Expr\Assign
                || !$stmt->expr->var instanceof PhpParser\Node\Expr\PropertyFetch
                || !$stmt->expr->var->var instanceof PhpParser\Node\Expr\Variable
                || $stmt->expr->var->var->name !== 'this'
                || !$stmt->expr->var->name instanceof PhpParser\Node\Identifier
                || $node_finder->findFirst($stmt->expr->expr, $reaches_this) !== null
            ) {
                return false;
            }

            unset($unassigned[$stmt->expr->var->name->name]);
        }

        // unset() would make a property uninitialised again, and so could included or evaluated code
        return $unassigned === []
            && $node_finder->findFirst(
                $stmts,
                static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\Unset_
                    || $node instanceof PhpParser\Node\Expr\Include_
                    || $node instanceof PhpParser\Node\Expr\Eval_,
            ) === null;
    }

    /**
     * Reports an alias or a precedence rule of a trait use for a method none of the traits it names has, which PHP
     * refuses
     *
     * @param array<array-key, string> $suppressed_issues
     */
    private function checkTraitAdaptations(
        Aliases $aliases,
        PhpParser\Node\Stmt\TraitUse $stmt,
        ?TraitAnalyzer $previous_trait_analyzer,
        array $suppressed_issues,
    ): void {
        $codebase = $this->getCodebase();

        foreach ($stmt->adaptations as $adaptation) {
            $trait_names = $adaptation->trait ? [$adaptation->trait] : $stmt->traits;
            $method_name = strtolower($adaptation->method->name);

            $has_method = false;
            $has_missing_trait = false;

            foreach ($trait_names as $trait_name) {
                $fq_trait_name = $codebase->classlikes->getUnAliasedNameLc(
                    self::getFQCLNFromNameObject($trait_name, $aliases),
                );

                if (!$codebase->classlike_storage_provider->has($fq_trait_name)) {
                    $has_missing_trait = true;
                } elseif (isset($codebase->classlike_storage_provider->get($fq_trait_name)
                    ->declaring_method_ids[$method_name])
                ) {
                    $has_method = true;
                }
            }

            // a trait that doesn't exist is reported where it is used, and may have had the method
            if ($has_method || $has_missing_trait) {
                continue;
            }

            $method_id = ($adaptation->trait
                ? self::getFQCLNFromNameObject($adaptation->trait, $aliases) . '::'
                : '') . $adaptation->method->name;

            if ($adaptation instanceof PhpParser\Node\Stmt\TraitUseAdaptation\Precedence) {
                $message = 'A precedence rule was defined for ' . $method_id . ' but this method does not exist';
            } elseif ($adaptation instanceof PhpParser\Node\Stmt\TraitUseAdaptation\Alias && $adaptation->newName) {
                $message = 'An alias was defined for ' . $method_id . ' but this method does not exist';
            } else {
                $message = 'The modifiers of the trait method ' . $method_id . '() are changed, but this method does'
                    . ' not exist';
            }

            IssueBuffer::maybeAdd(
                new UndefinedMethod(
                    $message,
                    new CodeLocation($previous_trait_analyzer ?? $this, $adaptation->method),
                    $method_id,
                ),
                $suppressed_issues,
            );
        }
    }

    /**
     * @param array<lowercase-string, true> $using_traits the traits whose `use` statements led to this one
     */
    private function analyzeTraitUse(
        Aliases $aliases,
        PhpParser\Node\Stmt\TraitUse $stmt,
        ProjectAnalyzer $project_analyzer,
        ClassLikeStorage $storage,
        Context $class_context,
        ?Context $global_context = null,
        ?MethodAnalyzer &$constructor_analyzer = null,
        ?TraitAnalyzer $previous_trait_analyzer = null,
        array $using_traits = [],
    ): void {
        $codebase = $this->getCodebase();

        $statement_suppressed_issues = self::getSuppressedIssuesOfTraitUse($stmt);
        IssueBuffer::addUnusedDocblockSuppressions(
            $codebase,
            ($previous_trait_analyzer ?? $this)->getFilePath(),
            $statement_suppressed_issues,
        );

        $class_suppressed_issues = $storage->suppressed_issues + $this->getSuppressedIssues();
        $is_same_file = $previous_trait_analyzer === null
            || $previous_trait_analyzer->getFilePath() === $this->getFilePath();
        $suppressed_issues = self::addSuppressedIssuesOfClass(
            $statement_suppressed_issues,
            $class_suppressed_issues,
            $is_same_file,
        );

        // a trait used by a trait is reported in that trait, so its suppressions apply too
        $use_suppressed_issues = $previous_trait_analyzer !== null
            ? self::addSuppressedIssuesOfClass(
                $statement_suppressed_issues + $previous_trait_analyzer->storage->suppressed_issues,
                $class_suppressed_issues,
                $is_same_file,
            )
            : $suppressed_issues;

        $this->checkTraitAdaptations($aliases, $stmt, $previous_trait_analyzer, $suppressed_issues);

        $previous_context_include_location = $class_context->include_location;

        foreach ($stmt->traits as $trait_name) {
            $trait_location = new CodeLocation($this, $trait_name, null, true);
            $class_context->include_location = $trait_location;

            $fq_trait_name = self::getFQCLNFromNameObject(
                $trait_name,
                $aliases,
            );

            if (!$codebase->classlikes->hasFullyQualifiedTraitName(
                $fq_trait_name,
                $trait_location,
                $class_context,
            )) {
                IssueBuffer::maybeAdd(
                    new UndefinedTrait(
                        'Trait ' . $fq_trait_name . ' does not exist',
                        new CodeLocation($previous_trait_analyzer ?? $this, $trait_name),
                    ),
                    $suppressed_issues,
                );

                $this->uses_missing_trait = true;

                continue;
            }

            if (!$codebase->traitHasCorrectCasing($fq_trait_name)) {
                IssueBuffer::maybeAdd(
                    new UndefinedTrait(
                        'Trait ' . $fq_trait_name . ' has wrong casing',
                        new CodeLocation($previous_trait_analyzer ?? $this, $trait_name),
                    ),
                    $suppressed_issues,
                );
            }

            $trait_storage = $codebase->classlike_storage_provider->get(
                $codebase->classlikes->getUnAliasedName($fq_trait_name),
            );
            $fq_trait_name_resolved = $trait_storage->name;
            $fq_trait_name_lc = strtolower($fq_trait_name_resolved);

            // a trait that uses itself, which the Populator reports as a CircularReference
            if (isset($using_traits[$fq_trait_name_lc])) {
                continue;
            }

            $trait_storage->trait_used = true;
            $codebase->analyzer->used_traits[$fq_trait_name_lc] = true;

            if ($trait_storage->deprecated || $codebase->classlikes->isDeprecatedAlias($fq_trait_name)) {
                IssueBuffer::maybeAdd(
                    new DeprecatedTrait(
                        'Trait ' . $fq_trait_name . ' is deprecated'
                            . ($trait_storage->deprecated_message !== null
                                ? ', ' . $trait_storage->deprecated_message
                                : ''),
                        new CodeLocation($previous_trait_analyzer ?? $this, $trait_name),
                    ),
                    $use_suppressed_issues,
                );
            }

            // the use of the trait is what makes it part of the class
            if ($trait_storage->experimental
                && ExperimentalCodeUse::isReported(
                    $previous_trait_analyzer ?? $this,
                    $this->getFQCLN(),
                    null,
                    new CodeLocation($previous_trait_analyzer ?? $this, $trait_name),
                )
            ) {
                IssueBuffer::maybeAdd(
                    ExperimentalCodeUse::getClassIssue(
                        $trait_storage,
                        new CodeLocation($previous_trait_analyzer ?? $this, $trait_name),
                    ),
                    $use_suppressed_issues,
                );
            }

            self::checkInternalInheritance(
                $trait_storage,
                $fq_trait_name,
                ($previous_trait_analyzer ?? $this)->getFQCLN(),
                new CodeLocation($previous_trait_analyzer ?? $this, $trait_name),
                $use_suppressed_issues,
            );

            if ($trait_storage->extension_requirement !== null) {
                $extension_requirement = $codebase->classlikes->getUnAliasedName(
                    $trait_storage->extension_requirement,
                );
                $extension_requirement_lc = strtolower($extension_requirement);
                $extensionRequirementMet = ($extension_requirement_lc === strtolower($storage->name)
                        || isset($storage->parent_classes[$extension_requirement_lc]))
                    && self::requirementTypeArgumentsAreMet(
                        $codebase,
                        $storage,
                        $trait_storage,
                        $trait_storage->extension_requirement_type,
                    );

                if (!$extensionRequirementMet) {
                    IssueBuffer::maybeAdd(
                        new ExtensionRequirementViolation(
                            $fq_trait_name . ' requires using class to extend ' . $extension_requirement
                                . ', but ' . $storage->name . ' does not',
                            new CodeLocation($previous_trait_analyzer ?? $this, $trait_name),
                        ),
                        $suppressed_issues,
                    );
                }
            }

            foreach ($trait_storage->implementation_requirements as $declared_requirement) {
                $implementation_requirement = $codebase->classlikes->getUnAliasedName($declared_requirement);
                $implementationRequirementMet
                    = $codebase->classlikes->classImplements($storage->name, $implementation_requirement)
                    && self::requirementTypeArgumentsAreMet(
                        $codebase,
                        $storage,
                        $trait_storage,
                        $trait_storage->implementation_requirement_types[$declared_requirement] ?? null,
                    );

                if (!$implementationRequirementMet) {
                    IssueBuffer::maybeAdd(
                        new ImplementationRequirementViolation(
                            $fq_trait_name . ' requires using class to implement '
                                . $implementation_requirement . ', but ' . $storage->name . ' does not',
                            new CodeLocation($previous_trait_analyzer ?? $this, $trait_name),
                        ),
                        $suppressed_issues,
                    );
                }
            }

            if (!Capabilities::allowsAnyOf($storage->capabilities, $trait_storage->capabilities)) {
                IssueBuffer::maybeAdd(
                    new MutableDependency(
                        $storage->name . ' is marked ' . Capabilities::toClassAnnotation($storage->capabilities)
                            . ' but ' . $fq_trait_name . ' is not',
                        new CodeLocation($previous_trait_analyzer ?? $this, $trait_name),
                        $fq_trait_name,
                    ),
                    $suppressed_issues,
                );
            }
            $codebase->analyzer->addMutableClass($storage->name, $trait_storage->capabilities);

            $trait_file_analyzer = $project_analyzer->getFileAnalyzerForClassLike($fq_trait_name_resolved);
            $trait_node = $codebase->classlikes->getTraitNode($fq_trait_name_resolved);
            $trait_aliases = $trait_storage->aliases;
            if ($trait_aliases === null) {
                continue;
            }

            $trait_analyzer = new TraitAnalyzer(
                $trait_node,
                $trait_file_analyzer,
                $fq_trait_name_resolved,
                $trait_aliases,
                $this->parent_fq_class_name,
                $this->fq_class_name,
            );

            ClosureAnalyzer::resetInferredParamTypesInRange(
                $codebase,
                $trait_analyzer->getFilePath(),
                $trait_node->getStartFilePos(),
                $trait_node->getEndFilePos(),
            );

            if ($codebase->alter_code) {
                $codebase->classlikes->handleTemplatesInMigration(
                    $codebase,
                    $trait_analyzer,
                    $trait_node->getDocComment(),
                    null,
                );
            }

            foreach ($trait_node->stmts as $trait_stmt) {
                if ($trait_stmt instanceof PhpParser\Node\Stmt\ClassMethod) {
                    $analyze_trait_method = fn(): ?MethodAnalyzer => $this->analyzeClassMethod(
                        $trait_stmt,
                        $storage,
                        $trait_analyzer,
                        $class_context,
                        $global_context,
                    );

                    $nodes_of = null;
                    if ($codebase->taint_flow_graph !== null) {
                        $trait_method_storage = $trait_storage->methods[strtolower($trait_stmt->name->name)] ?? null;

                        if (TraitMethodClassDependence::dependsOnClass(
                            $trait_stmt,
                            $trait_node,
                            $trait_storage,
                            $storage,
                        )) {
                            $nodes_of = $storage->name;
                        } elseif ($class_context->in_cli_only_class
                            || ($trait_method_storage !== null
                                && CliOutput::isMethodOfCliOnlyClass($codebase, $trait_method_storage, $storage->name))
                        ) {
                            // what it prints is no HTML, unlike in the other classes
                            $nodes_of = InheritedMethodTaints::CLI_ONLY_CLASSES;
                        }
                    }

                    $trait_method_analyzer = $nodes_of !== null
                        ? InheritedMethodTaints::analyzeTraitBody($nodes_of, $analyze_trait_method)
                        : $analyze_trait_method();

                    if ($trait_stmt->name->name === '__construct') {
                        // the class doesn't have this one when it has another constructor, and a constructor it has
                        // under an alias is not its constructor
                        if ($trait_method_analyzer !== null && $trait_method_analyzer->name_in_class === null) {
                            $constructor_analyzer = $trait_method_analyzer;
                        }
                    }
                } elseif ($trait_stmt instanceof PhpParser\Node\Stmt\TraitUse) {
                    $this->analyzeTraitUse(
                        $trait_aliases,
                        $trait_stmt,
                        $project_analyzer,
                        $storage,
                        $class_context,
                        $global_context,
                        $constructor_analyzer,
                        $trait_analyzer,
                        $using_traits + [$fq_trait_name_lc => true],
                    );
                }
            }

            $trait_file_analyzer->clearSourceBeforeDestruction();
        }

        $class_context->include_location = $previous_context_include_location;
    }

    private function analyzeProperty(
        SourceAnalyzer $source,
        PhpParser\Node\Stmt\Property $stmt,
        Context $context,
    ): void {
        $codebase = $source->getCodebase();

        if ($codebase->alter_code) {
            $codebase->classlikes->handleNativeTypeInMigration($codebase, $source, $stmt->type, $context);
        }

        $this->analyzePropertyHooks($source, $stmt->props[0]->name->name, $stmt->hooks, $context);

        foreach ($stmt->props as $i => $prop) {
            $property_name = $prop->name->name;
            $property_id = $source->getFQCLN() . '::$' . $property_name;

            $declaring_property_class = $this->getCodebase()->properties->getDeclaringClassForProperty(
                $property_id,
                true,
            );

            if (!$declaring_property_class) {
                continue;
            }

            $class_storage = $this->getCodebase()->classlike_storage_provider->get($declaring_property_class);
            $property_storage = $class_storage->properties[$property_name];

            // the properties of a statement share its attributes
            if ($i === 0 && $stmt->attrGroups !== []) {
                AttributesAnalyzer::analyze(
                    $source,
                    $context,
                    $property_storage,
                    $stmt->attrGroups,
                    Attribute::TARGET_PROPERTY,
                    self::getSuppressedIssuesOfMember($property_storage, $class_storage, $this->storage, $this),
                );
            }

            $this->checkPropertyHasType(
                $source,
                $stmt,
                $prop,
                $property_id,
                $class_storage,
                $property_storage,
                $context,
            );
        }
    }

    private function checkPropertyHasType(
        SourceAnalyzer $source,
        PhpParser\Node\Stmt\Property $stmt,
        PhpParser\Node\PropertyItem $prop,
        string $property_id,
        ClassLikeStorage $class_storage,
        PropertyStorage $property_storage,
        Context $context,
    ): void {
        $property_name = $prop->name->name;
        $codebase = $this->getCodebase();

        // gets inherited property type
        $class_property_type = $codebase->properties->getPropertyType($property_id, false, $source, $context);
        if ($class_property_type && ($property_storage->type_location || !$codebase->alter_code)) {
            return;
        }

        $message = 'Property ' . $property_id . ' does not have a declared type';

        $suggested_type = $property_storage->suggested_type;

        if (isset($this->inferred_property_types[$property_name])) {
            $suggested_type = Type::combineUnionTypes(
                $suggested_type,
                $this->inferred_property_types[$property_name],
                $codebase,
            );
        }

        if ($suggested_type && !$property_storage->has_default && $property_storage->is_static) {
            $suggested_type = $suggested_type->getBuilder()->addType(new TNull())->freeze();
        }

        if ($suggested_type && !$suggested_type->isNull()) {
            $suggested_type = self::shortenBigArrays($suggested_type, $codebase);
            $printed_type = $suggested_type;
            (new LiteralValueGeneralizer($codebase))->traverse($printed_type);

            $message .= ' - consider ' . str_replace(
                ['<array-key, mixed>', '<never, never>'],
                '',
                $printed_type->getId(false),
            );
        }

        if ($source === $this
            && $codebase->shouldFixIssueType('MissingPropertyType', $this->getFilePath(), $this->getSuppressedIssues())
            && $suggested_type
            // a type can't be added to a single property of `public $a, $b;`
            && count($stmt->props) === 1
        ) {
            // PHP has no properties of the types `void` and `never` of a call
            if ($suggested_type->hasMixed()
                || $suggested_type->isNull()
                || $suggested_type->hasType('void')
                || $suggested_type->hasType('never')
            ) {
                return;
            }

            // without a type, the property starts as null; with one, reading it before it is set throws
            $starts_as_null = !$property_storage->has_default
                && !$property_storage->is_virtual
                && ($property_storage->is_static || !isset($this->properties_set_by_constructor[$property_name]));

            if ($starts_as_null && !$suggested_type->isNullable()) {
                $suggested_type = $suggested_type->getBuilder()->addType(new TNull())->freeze();
            }

            self::addOrUpdatePropertyType(
                ProjectAnalyzer::getInstance(),
                $stmt,
                $suggested_type,
                $this,
                $suggested_type->from_docblock,
                // PHP only accepts the type of a property along with the same one in all its declarations
                self::overridesAParentProperty($this->storage, $property_name, $codebase)
                    || self::isDeclaredByADescendant($this->storage, $property_name, $codebase)
                    || self::isDeclaredByATrait($this->storage, $property_name, $codebase)
                    // so do its hooks
                    || $stmt->hooks !== []
                    // the types that the class writes are dropped then
                    || $this->uses_missing_trait,
                $starts_as_null,
            );

            return;
        }

        IssueBuffer::maybeAdd(
            new MissingPropertyType(
                $message,
                new CodeLocation($source, $prop->name),
                $property_id,
            ),
            self::getSuppressedIssuesOfMember($property_storage, $class_storage, $this->storage, $this),
        );
    }

    /**
     * Replaces the arrays whose type is too long to suggest by a list or an array of their values, or by `array` if
     * that is too long as well
     */
    private static function shortenBigArrays(Union $type, Codebase $codebase): Union
    {
        $atomic_types = [];
        $has_big_array = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (($atomic_type instanceof TArray || $atomic_type instanceof TKeyedArray)
                && ExceedsSizeVisitor::exceeds($atomic_type, $codebase->config->max_shaped_array_size)
            ) {
                $atomic_type = self::getArrayOfItsValues($atomic_type, $codebase)
                    ?? new TArray([Type::getArrayKey(), Type::getMixed()]);
                $has_big_array = true;
            }

            $atomic_types[] = $atomic_type;
        }

        return $has_big_array
            ? TypeCombiner::combine($atomic_types, $codebase)
                ->setProperties(['from_docblock' => $type->from_docblock])
            : $type;
    }

    /**
     * Null if its type is too long to suggest
     */
    private static function getArrayOfItsValues(
        TArray|TKeyedArray $array,
        Codebase $codebase,
    ): TArray|TKeyedArray|null {
        if ($array instanceof TArray) {
            return null;
        }

        $generalizer = new LiteralValueGeneralizer($codebase);
        $value_types = array_values($array->properties);

        if ($array->fallback_params !== null) {
            $value_types[] = $array->fallback_params[1];
        }

        foreach ($value_types as &$value_type) {
            // the values may share a big type: combining them would go through it once per key
            if (ExceedsSizeVisitor::exceeds($value_type, $codebase->config->max_shaped_array_size)) {
                return null;
            }

            $generalizer->traverse($value_type);
        }
        unset($value_type);

        $value_type = Type::combineUnionTypeArray($value_types, $codebase)->setPossiblyUndefined(false);
        $key_type = $array->getGenericKeyType();
        $generalizer->traverse($key_type);

        $short_type = $array->is_list
            ? Type::getListAtomic($value_type)
            : new TArray([$key_type, $value_type]);

        return ExceedsSizeVisitor::exceeds($short_type, $codebase->config->max_shaped_array_size) ? null : $short_type;
    }

    private function analyzePromotedPropertyHooks(
        SourceAnalyzer $source,
        PhpParser\Node\Stmt\ClassMethod $stmt,
        Context $class_context,
    ): void {
        if ($stmt->name->toLowerString() !== '__construct') {
            return;
        }

        foreach ($stmt->params as $param) {
            if ($param->var instanceof PhpParser\Node\Expr\Variable && is_string($param->var->name)) {
                $this->analyzePropertyHooks($source, $param->var->name, $param->hooks, $class_context);
            }
        }
    }

    /**
     * A hook body is analysed as a closure bound to the object: `get` returns a value of the type of the
     * property, `set` takes `$value`.
     *
     * @param array<PhpParser\Node\PropertyHook> $hooks
     */
    private function analyzePropertyHooks(
        SourceAnalyzer $source,
        string $property_name,
        array $hooks,
        Context $class_context,
    ): void {
        if ($hooks === []) {
            return;
        }

        $declaring_storage = $this->getCodebase()->classlike_storage_provider->get((string) $source->getFQCLN());
        $property_storage = $declaring_storage->properties[$property_name] ?? null;
        $added_suppressions = $property_storage === null ? [] : array_diff_key(
            self::getSuppressedIssuesOfMember($property_storage, $declaring_storage, $this->storage, $this),
            $source->getSuppressedIssues(),
        );
        $source->addSuppressedIssues($added_suppressions);

        foreach ($hooks as $hook) {
            $hook_name = $hook->name->toLowerString();

            if ($hook->body === null || ($hook_name !== 'get' && $hook_name !== 'set')) {
                continue;
            }

            $params = $hook->params;

            if ($hook_name === 'set' && !$params) {
                $params = [new VirtualParam(new VirtualVariable('value', $hook->name->getAttributes()))];
            }

            if ($hook->body instanceof PhpParser\Node\Expr) {
                $body_attributes = $hook->body->getAttributes();

                $stmts = $hook_name === 'get'
                    ? [new VirtualReturn($hook->body, $body_attributes)]
                    : [
                        new VirtualExpression(
                            new VirtualAssign(
                                new VirtualPropertyFetch(
                                    new VirtualVariable('this', $body_attributes),
                                    new VirtualIdentifier($property_name, $body_attributes),
                                    $body_attributes,
                                ),
                                $hook->body,
                                $body_attributes,
                            ),
                            $body_attributes,
                        ),
                    ];
            } else {
                $stmts = $hook->body;
            }

            $closure = new VirtualClosure(
                [
                    'byRef' => $hook->byRef,
                    'params' => $params,
                    'stmts' => $stmts,
                    'attrGroups' => $hook->attrGroups,
                ],
                $hook->getAttributes(),
            );

            $closure->setAttribute(
                self::PROPERTY_HOOK_ATTRIBUTE,
                $class_context->self . '::$' . $property_name . '::' . $hook_name,
            );

            $statements_analyzer = new StatementsAnalyzer($source, new NodeDataProvider(), true);

            ClosureAnalyzer::analyzeExpression($statements_analyzer, $closure, clone $class_context);
        }

        $source->removeSuppressedIssues($added_suppressions);
    }

    private static function addOrUpdatePropertyType(
        ProjectAnalyzer $project_analyzer,
        PhpParser\Node\Stmt\Property $property,
        Union $inferred_type,
        StatementsSource $source,
        bool $docblock_only,
        bool $drops_native_type,
        bool $starts_as_null,
    ): void {
        $codebase = $project_analyzer->getCodebase();
        $inferred_type = TemplateInferredTypeReplacer::getWritableType($inferred_type, $codebase);

        if ($inferred_type === null) {
            return;
        }

        // a flag that could only hold its default is hardly what the author wants
        if ($inferred_type->hasType('true') || $inferred_type->hasType('false')) {
            $builder = $inferred_type->getBuilder();
            $builder->removeType('true');
            $builder->removeType('false');
            $inferred_type = $builder->addType(new TBool())->freeze();
        }

        $manipulator = PropertyDocblockManipulator::getForProperty(
            $project_analyzer,
            $source->getFilePath(),
            (string) $source->getFQCLN(),
            $property,
        );

        $print = static fn(Union $type, bool $use_phpdoc_format): string => $type->toNamespacedString(
            $source->getNamespace(),
            $source->getAliasedClassesFlipped(),
            $source->getFQCLN(),
            $use_phpdoc_format,
        );

        $allow_native_type = !$docblock_only
            && $codebase->analysis_php_version_id >= 7_04_00
            && $codebase->allow_backwards_incompatible_changes
            // PHP does not support callable properties, but does allow Closure properties
            // hasCallableType() treats Closure as a callable, but getCallableTypes() does not
            && $inferred_type->getCallableTypes() === []
            // nor static ones
            && !$inferred_type->hasStaticObject();

        $php_type = $allow_native_type
            ? (string) $inferred_type->toPhpString(
                $source->getNamespace(),
                $source->getAliasedClassesFlipped(),
                $source->getFQCLN(),
                $codebase->analysis_php_version_id,
            ) : '';
        $general_type = self::getGeneralType($inferred_type, $codebase);

        if ($php_type !== ''
            && ($drops_native_type || ReturnTypeAnalyzer::namesMissingClass(
                $codebase,
                ReturnTypeAnalyzer::getNativeType($codebase, $inferred_type, $source->getFQCLN()),
            ))
        ) {
            $php_type = '';
            $inferred_type = $general_type;
        }

        $manipulator->setType(
            $php_type,
            $print($inferred_type, false),
            $print($inferred_type, true),
            $inferred_type->canBeFullyExpressedInPhp($codebase->analysis_php_version_id),
            [$print($general_type, false), $print($general_type, true)],
            $starts_as_null,
        );
    }

    /**
     * The type with `int` for `1` and `int<1, max>`, `string` for `'a'` and `non-empty-string` and so on, except in
     * arrays: other code may write another value of that type
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getGeneralType(Union $type, Codebase $codebase): Union
    {
        return TypeCombiner::combine(array_map(static fn(Atomic $atomic_type): Atomic => match (true) {
            $atomic_type instanceof TInt => new TInt(),
            $atomic_type instanceof TString && !$atomic_type instanceof TClassString => new TString(),
            $atomic_type instanceof TArray && $atomic_type->isEmptyArray()
                => new TArray([Type::getArrayKey(), Type::getMixed()]),
            default => $atomic_type,
        }, array_values($type->getAtomicTypes())), $codebase);
    }

    private function analyzeClassMethod(
        PhpParser\Node\Stmt\ClassMethod $stmt,
        ClassLikeStorage $class_storage,
        SourceAnalyzer $source,
        Context $class_context,
        ?Context $global_context = null,
    ): ?MethodAnalyzer {
        $config = Config::getInstance();

        $this->analyzePromotedPropertyHooks($source, $stmt, $class_context);

        if ($stmt->stmts === null && !$stmt->isAbstract()) {
            IssueBuffer::maybeAdd(
                new ParseError(
                    'Non-abstract class method must have statements',
                    new CodeLocation($this, $stmt),
                ),
            );

            return null;
        }

        try {
            $method_analyzer = new MethodAnalyzer($stmt, $source);
        } catch (UnexpectedValueException $e) {
            IssueBuffer::maybeAdd(
                new ParseError(
                    'Problem loading method: ' . $e->getMessage(),
                    new CodeLocation($this, $stmt),
                ),
            );

            return null;
        }

        $actual_method_id = $method_analyzer->getMethodId();

        $codebase = $source->getCodebase();

        $analyzed_method_id = $actual_method_id;

        $included_file_path = $source->getFilePath();

        if ($class_context->self && strtolower($class_context->self) !== strtolower((string) $source->getFQCLN())) {
            $analyzed_method_id = $method_analyzer->getMethodId($class_context->self);

            $declaring_method_id = $codebase->methods->getDeclaringMethodId($analyzed_method_id);

            $alias = (string) $actual_method_id !== (string) $declaring_method_id
                ? FunctionLikeAnalyzer::getAliasOfTraitMethod($class_storage, $actual_method_id)
                : null;

            if ($alias !== null) {
                // the class has the method only under an alias: analyse it as that method of the class
                $method_analyzer->name_in_class = $alias;
                $analyzed_method_id = $method_analyzer->getMethodId($class_context->self);
            } elseif ((string) $actual_method_id !== (string) $declaring_method_id) {
                // the method is an abstract trait method

                $declaring_method_storage = $method_analyzer->getFunctionLikeStorage();

                if (!$declaring_method_storage instanceof MethodStorage) {
                    throw new LogicException('This should never happen');
                }

                // the method is not analysed here, so what its docblock got wrong is reported now, unless another
                // trait supplies the method (`insteadof`) and this one is not used
                if ($declaring_method_id
                    && strtolower($declaring_method_id->fq_class_name) === strtolower($class_context->self)
                ) {
                    foreach ($declaring_method_storage->docblock_issues as $docblock_issue) {
                        IssueBuffer::maybeAdd(
                            $docblock_issue,
                            $declaring_method_storage->suppressed_issues
                                + $class_storage->suppressed_issues
                                + $this->getSuppressedIssues(),
                        );
                    }
                }

                if ($declaring_method_id && $declaring_method_storage->abstract) {
                    $implementer_method_storage = $codebase->methods->getStorage($declaring_method_id);
                    $declaring_storage = $codebase->classlike_storage_provider->get(
                        $actual_method_id->fq_class_name,
                    );

                    MethodComparator::compare(
                        $codebase,
                        null,
                        $class_storage,
                        $declaring_storage,
                        $implementer_method_storage,
                        $declaring_method_storage,
                        $this->fq_class_name,
                        $implementer_method_storage->visibility,
                        $implementer_method_storage->stmt_location ?? new CodeLocation($source, $stmt),
                        $implementer_method_storage->suppressed_issues,
                        false,
                    );
                }

                return null;
            }
        }

        // the body of a stubbed trait method is not what runs
        $method_storage = $method_analyzer->getFunctionLikeStorage();
        if ($method_storage instanceof MethodStorage && $method_storage->stubbed) {
            return $method_analyzer;
        }

        $trait_safe_method_id = strtolower((string) $analyzed_method_id);

        $actual_method_id_str = strtolower((string) $actual_method_id);

        if ($actual_method_id_str !== $trait_safe_method_id) {
            $trait_safe_method_id .= '&' . $actual_method_id_str;
        }

        $method_already_analyzed = $codebase->analyzer->isMethodAlreadyAnalyzed(
            $included_file_path,
            $trait_safe_method_id,
        );

        $start = (int)$stmt->getAttribute('startFilePos');
        $end = (int)$stmt->getAttribute('endFilePos');

        $comments = $stmt->getComments();

        if ($comments !== []) {
            $start = $comments[0]->getStartFilePos();
        }

        if ($codebase->diff_methods
            && $method_already_analyzed
            && !$class_context->collect_initializations
        ) {
            $project_analyzer = $source->getProjectAnalyzer();

            $project_analyzer->progress->debug(
                'Skipping analysis of pre-analyzed method ' . (string) $analyzed_method_id . "\n",
            );

            $existing_issues = $codebase->analyzer->getExistingIssuesForFile(
                $source->getFilePath(),
                $start,
                $end,
            );

            IssueBuffer::addIssues([$source->getFilePath() => $existing_issues]);

            return $method_analyzer;
        }

        $codebase->analyzer->removeExistingDataForFile(
            $source->getFilePath(),
            $start,
            $end,
        );

        $method_context = clone $class_context;

        $method_name_lc = strtolower($stmt->name->name);

        // unserialize() creates the object without calling its constructor, and so does the Serializable method
        $starts_uninitialized = in_array(
            $method_name_lc,
            ['__construct', '__unserialize', '__wakeup'],
            true,
        ) || (
            $method_name_lc === 'unserialize'
            && isset($class_storage->class_implements['serializable'])
        );

        if (!$starts_uninitialized) {
            foreach ($method_context->vars_in_scope as $context_var_id => $context_type) {
                if ($context_type->from_property) {
                    $method_context->vars_in_scope[$context_var_id]
                        = $context_type->setProperties(['initialized' => true]);
                }
            }
        }

        $method_context->collect_exceptions = $config->check_for_throws_docblock;

        $type_provider = new NodeDataProvider();

        $global_context = $global_context ? clone $global_context : null;

        $analyze = static function () use (
            $stmt,
            $method_analyzer,
            $source,
            $type_provider,
            $codebase,
            $class_storage,
            $class_context,
            $global_context,
            $analyzed_method_id,
            $actual_method_id,
            $method_context,
        ): void {
            $method_analyzer->analyze($method_context, $type_provider, $global_context);

            if ($stmt->name->name !== '__construct' && $class_context->self) {
                self::analyzeClassMethodReturnType(
                    $stmt,
                    $method_analyzer,
                    $source,
                    $type_provider,
                    $codebase,
                    $class_storage,
                    $class_context->self,
                    $analyzed_method_id,
                    $actual_method_id,
                    $method_context,
                );
            }
        };

        IncludedBodies::analyze(
            $included_file_path . "\0" . $trait_safe_method_id . "\0" . $start,
            $source,
            $method_context,
            $global_context,
            $analyze,
        );

        // a diff run never skips the own methods of an anonymous class: it is only reached when the code around it is
        // analysed again, which deletes its issues
        $is_method_of_anonymous_class = $this->class->name === null && $actual_method_id_str === $trait_safe_method_id;

        // recorded issues may be discarded, as for the constructor
        if (!$method_already_analyzed
            && !$is_method_of_anonymous_class
            && !$class_context->collect_initializations
            && !IssueBuffer::isRecording()
        ) {
            $codebase->analyzer->setAnalyzedMethod($included_file_path, $trait_safe_method_id);
        }

        return $method_analyzer;
    }

    /**
     * The position of the type of a property of a class with contravariant templates: one that only the class
     * writes hands its value out (an output position), one that can only be written (a virtual property with
     * only a set hook) takes values (an input position), any other one does both (an invariant one). A
     * private property is in neither, as a constructor's parameters.
     *
     * @psalm-mutation-free
     */
    private static function getPropertyTypePosition(
        ClassLikeStorage $class_storage,
        PropertyStorage $property_storage,
    ): ?TemplateVariance {
        if ($class_storage->template_contravariants === null
            || $property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
        ) {
            return null;
        }

        // a set hook is all there is to such a property: it can only be written
        if ($property_storage->is_virtual
            && $property_storage->hook_set !== null
            && $property_storage->hook_get === null
        ) {
            return TemplateVariance::Contravariant;
        }

        return $property_storage->readonly
            || $property_storage->set_visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                ? TemplateVariance::Covariant
                : TemplateVariance::Invariant;
    }

    /**
     * @psalm-mutation-free
     */
    public static function getThisObjectType(
        ClassLikeStorage $class_storage,
        string $original_fq_classlike_name,
        bool $is_static = false,
    ): TNamedObject {
        if ($class_storage->template_types !== null && $class_storage->template_types !== []) {
            $template_params = [];

            foreach ($class_storage->template_types as $param_name => $template_map) {
                $key = array_keys($template_map)[0];

                $template_params[] = new Union([
                    new TTemplateParam(
                        $param_name,
                        reset($template_map),
                        $key,
                    ),
                ]);
            }

            return new TGenericObject(
                $original_fq_classlike_name,
                $template_params,
                false,
                $is_static,
            );
        }

        return new TNamedObject($original_fq_classlike_name, $is_static);
    }

    /**
     * Whether the type arguments of an object are the templates of its class, as those of `$this`
     *
     * @psalm-mutation-free
     */
    public static function hasOwnTemplates(ClassLikeStorage $class_storage, TGenericObject $type): bool
    {
        $template_names = array_keys($class_storage->template_types ?? []);

        return array_all(
            $type->type_params,
            static fn(Union $param, int $offset): bool => $param->isSingleAtomic()
                && $param->getSingleAtomic() instanceof TTemplateParam
                && $param->getSingleAtomic()->defining_class === $type->value
                && $param->getSingleAtomic()->param_name === ($template_names[$offset] ?? null),
        );
    }

    /**
     * Replaces the templates of the class-like that declares a method (or a closure within it) with what
     * the analyzed class gives them
     *
     * @param lowercase-string|null $method_name null for a property hook
     */
    public static function localizeReturnType(
        Codebase $codebase,
        Union $return_type,
        ClassLikeStorage $declaring_class_storage,
        string $original_fq_classlike_name,
        ?string $method_name,
    ): Union {
        // the replacer below leaves the types computed from templates, as the branches of a conditional, as they are
        if ((new ContainsTemplateExpressionVisitor())->isIn($return_type)) {
            $return_type = Methods::localizeType(
                $codebase,
                $return_type,
                $original_fq_classlike_name,
                $declaring_class_storage->name,
            );
        }

        $this_object_type = self::getThisObjectType(
            $declaring_class_storage,
            $original_fq_classlike_name,
        );

        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $declaring_class_storage,
            $codebase->classlike_storage_provider->get($original_fq_classlike_name),
            $method_name,
            $this_object_type,
        ) ?? [];

        return TemplateStandinTypeReplacer::replace(
            $return_type,
            new TemplateResult($class_template_params, []),
            $codebase,
            null,
            null,
            null,
            $original_fq_classlike_name,
        );
    }

    /**
     * A closure's return type names the templates of the class-like that declares the method or the property hook
     * around it: the declared type, and what the analysed class gives those templates
     */
    public static function localizeClosureReturnType(
        Codebase $codebase,
        ?Union $return_type,
        Context $context,
        StatementsSource $source,
    ): ?Union {
        if ($return_type === null
            || $context->self === null
            || ($codebase->classlike_storage_provider->get($context->self)->template_extended_params ?? []) === []
        ) {
            return $return_type;
        }

        if ($context->calling_method_id === null) {
            // the hook of a property of a trait
            $declaring_class = $source->getFQCLN();
            $method_name = null;
        } elseif (str_contains($context->calling_method_id, '::')) {
            $enclosing_method_id = $codebase->methods->getDeclaringMethodId(
                MethodIdentifier::wrap($context->calling_method_id),
            );
            $declaring_class = $enclosing_method_id?->fq_class_name;
            $method_name = $enclosing_method_id?->method_name;
        } else {
            return $return_type;
        }

        if ($declaring_class === null || !$codebase->classlike_storage_provider->has($declaring_class)) {
            return $return_type;
        }

        $localized_return_type = self::localizeReturnType(
            $codebase,
            $return_type,
            $codebase->classlike_storage_provider->get($declaring_class),
            $context->self,
            $method_name,
        );

        // what the closure returns can be in either terms: `$this->get()` in those of the analysed class, a captured
        // `@param T` value in those of the declaring class-like
        return $localized_return_type->getId() === $return_type->getId()
            ? $return_type
            : Type::combineUnionTypes($return_type, $localized_return_type, $codebase);
    }

    public static function analyzeClassMethodReturnType(
        PhpParser\Node\Stmt\ClassMethod $stmt,
        MethodAnalyzer $method_analyzer,
        SourceAnalyzer $source,
        NodeDataProvider $type_provider,
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $fq_classlike_name,
        MethodIdentifier $analyzed_method_id,
        MethodIdentifier $actual_method_id,
        ?Context $context,
    ): void {
        $did_explicitly_return = (bool) $context?->has_returned;

        $actual_method_storage = $codebase->methods->getStorage($actual_method_id);

        $return_type_location = $codebase->methods->getMethodReturnTypeLocation($actual_method_id);

        $original_fq_classlike_name = $fq_classlike_name;
        $localized_return_type = null;

        $return_type = $codebase->methods->getMethodReturnType(
            $codebase,
            $analyzed_method_id,
            $fq_classlike_name,
            $method_analyzer,
        );

        if ($return_type
            && $class_storage->template_extended_params !== null
            && $class_storage->template_extended_params !== []
        ) {
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($analyzed_method_id);

            if ($declaring_method_id) {
                $declaring_class_name = $declaring_method_id->fq_class_name;

                $class_storage = $codebase->classlike_storage_provider->get($declaring_class_name);
            }

            $localized_return_type = self::localizeReturnType(
                $codebase,
                $return_type,
                $class_storage,
                $original_fq_classlike_name,
                $analyzed_method_id->method_name,
            );

            // the body of a method of a trait is shared by the classes using the trait, so it returns in either
            // terms, as a closure does (see localizeClosureReturnType()): a `@param T` value in those of the trait,
            // `$this->make()` in those of the class
            $return_type = $class_storage->is_trait && $localized_return_type->getId() !== $return_type->getId()
                ? Type::combineUnionTypes($return_type, $localized_return_type, $codebase)
                : $localized_return_type;
        }

        $overridden_method_ids = $class_storage->overridden_method_ids[$analyzed_method_id->method_name] ?? [];

        if (!$return_type
            && !$class_storage->is_interface
            && $overridden_method_ids
        ) {
            foreach ($overridden_method_ids as $interface_method_id) {
                $interface_class = $interface_method_id->fq_class_name;

                if (!$codebase->classlikes->interfaceExists($interface_class, null, $context)) {
                    continue;
                }

                $interface_return_type = $codebase->getMethodReturnType(
                    $interface_method_id,
                    $interface_class,
                );

                $interface_return_type_location = $codebase->methods->getMethodReturnTypeLocation(
                    $interface_method_id,
                );

                ReturnTypeAnalyzer::verifyReturnType(
                    $stmt,
                    $stmt->getStmts() ?: [],
                    $source,
                    $type_provider,
                    $method_analyzer,
                    $interface_return_type,
                    $interface_class,
                    $original_fq_classlike_name,
                    $interface_return_type_location,
                    [$analyzed_method_id->__toString()],
                    $did_explicitly_return,
                );
            }
        }

        $overridden_method_ids = array_map(
            static fn($method_id): string => $method_id->__toString(),
            $overridden_method_ids,
        );

        if ($actual_method_storage->overridden_downstream) {
            $overridden_method_ids['overridden::downstream'] = 'overridden::downstream';
        }


        ReturnTypeAnalyzer::verifyReturnType(
            $stmt,
            $stmt->getStmts() ?: [],
            $source,
            $type_provider,
            $method_analyzer,
            $return_type,
            $fq_classlike_name,
            $original_fq_classlike_name,
            $return_type_location,
            $overridden_method_ids,
            $did_explicitly_return,
            localized_return_type: $localized_return_type,
        );
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    private function skipMembers(array $stmts, Context $class_context, ?string $message): void
    {
        (new StatementsAnalyzer($this, new NodeDataProvider(), true))->skipAll(
            $stmts,
            $class_context,
            $message,
            $this->storage->suppressed_issues + $this->getSuppressedIssues(),
        );
        StatementsAnalyzer::markSuppressionsAsUsed(
            $this->storage->location->file_path ?? $this->getFilePath(),
            $this->storage->docblock_suppressed_issues + $this->getSuppressedIssues(),
        );

        // the next run would replay the issues of these methods instead of analysing them
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod) {
                $this->getCodebase()->analyzer->removeAnalyzedMethod(
                    $this->getFilePath(),
                    strtolower($this->fq_class_name . '::' . $stmt->name->name),
                );
            }
        }
    }

    private function checkUnimplementedAbstractMethods(Context $class_context): void
    {
        $storage = $this->storage;

        if ($storage->abstract) {
            return;
        }

        $codebase = $this->getCodebase();
        $class = $this->class;

        foreach ($storage->declaring_method_ids as $declaring_method_id) {
            $method_storage = $codebase->methods->getStorage($declaring_method_id);

            $declaring_class_name = $declaring_method_id->fq_class_name;
            $method_name_lc = $declaring_method_id->method_name;

            // a class only gets a method declared by an interface from a stubbed class leaving it out, which
            // implements it
            if ($method_storage->abstract
                && !$codebase->classlike_storage_provider->get($declaring_class_name)->is_interface
                && IssueBuffer::accepts(
                    new UnimplementedAbstractMethod(
                        'Method ' . $method_name_lc . ' is not defined on class ' .
                        $this->fq_class_name . ', defined abstract in ' . $declaring_class_name,
                        new CodeLocation(
                            $this,
                            $class->name ?? $class,
                            $class_context->include_location,
                            true,
                        ),
                    ),
                    $storage->suppressed_issues + $this->getSuppressedIssues(),
                )
            ) {
                return;
            }
        }

        foreach ($storage->declaring_property_ids as $property_name => $declaring_class_name) {
            $property_storage = $codebase->properties->findStorage($storage->name . '::$' . $property_name);

            if (!$property_storage?->is_abstract) {
                continue;
            }

            $hook_ids = self::getHookIds($declaring_class_name, $property_name, $property_storage);

            if ($hook_ids !== []
                && IssueBuffer::accepts(
                    new UnimplementedAbstractMethod(
                        self::describeHookIds($hook_ids) . ' not defined on class ' .
                        $this->fq_class_name . ', defined abstract in ' . $declaring_class_name,
                        new CodeLocation(
                            $this,
                            $class->name ?? $class,
                            $class_context->include_location,
                            true,
                        ),
                    ),
                    $storage->suppressed_issues + $this->getSuppressedIssues(),
                )
            ) {
                return;
            }
        }
    }

    /**
     * @param PhpParser\Node\Stmt\Class_|PhpParser\Node\Stmt\Enum_ $class
     */
    private function checkImplementedInterfaces(
        Context $class_context,
        PhpParser\Node\Stmt $class,
        Codebase $codebase,
        string $fq_class_name,
        ClassLikeStorage $storage,
    ): bool {
        $classlike_storage_provider = $codebase->classlike_storage_provider;
        $suppressed_issues = $storage->suppressed_issues + $this->getSuppressedIssues();

        foreach ($class->implements as $interface_name) {
            $fq_interface_name = self::getFQCLNFromNameObject(
                $interface_name,
                $this->source->getAliases(),
            );

            if ($codebase->store_node_types) {
                $codebase->analyzer->addNodeReference(
                    $this->getFilePath(),
                    $interface_name,
                    $codebase->classlikes->interfaceExists($fq_interface_name, null, $class_context)
                        ? $fq_interface_name
                        : '*'
                            . ($interface_name instanceof PhpParser\Node\Name\FullyQualified
                                ? '\\'
                                : $this->getNamespace() . '-')
                            . $interface_name->toString(),
                );
            }

            $interface_location = new CodeLocation($this, $interface_name);

            if (self::checkFullyQualifiedClassLikeName(
                $this,
                $fq_interface_name,
                $interface_location,
                $class_context,
                $suppressed_issues,
                new ClassLikeNameOptions(required_at_runtime: true),
            ) === false) {
                return false;
            }

            if ($codebase->store_node_types && $fq_class_name) {
                $bounds = $interface_location->getSelectionBounds();

                $codebase->analyzer->addOffsetReference(
                    $this->getFilePath(),
                    $bounds[0],
                    $bounds[1],
                    $fq_interface_name,
                );
            }

            $codebase->classlikes->handleClassLikeReferenceInMigration(
                $codebase,
                $this,
                $interface_name,
                $fq_interface_name,
                null,
            );

            try {
                $interface_storage = $classlike_storage_provider->get(
                    $codebase->classlikes->getUnAliasedName($fq_interface_name),
                );
            } catch (InvalidArgumentException) {
                return false;
            }

            $code_location = new CodeLocation(
                $this,
                $interface_name,
                $class_context->include_location,
                true,
            );

            if (!$interface_storage->is_interface) {
                IssueBuffer::maybeAdd(
                    new UndefinedInterface(
                        $fq_interface_name . ' is not an interface',
                        $code_location,
                        $fq_interface_name,
                    ),
                    $suppressed_issues,
                );
            }

            self::checkInternalInheritance(
                $interface_storage,
                $fq_interface_name,
                $fq_class_name,
                $code_location,
                $suppressed_issues,
            );

            $this->checkTemplateParams(
                $interface_storage,
                $code_location,
                $storage->template_type_implements_count[strtolower($interface_storage->name)] ?? 0,
            );
        }

        $code_location = new CodeLocation(
            $this,
            $class->name ?? $class,
            $class_context->include_location,
            true,
        );

        foreach ($storage->class_implements as $fq_interface_name_lc => $fq_interface_name) {
            try {
                $interface_storage = $classlike_storage_provider->get(
                    $codebase->classlikes->getUnAliasedName($fq_interface_name_lc),
                );
            } catch (InvalidArgumentException) {
                return false;
            }

            if ($fq_interface_name_lc === 'traversable'
                && !$storage->abstract
                && !isset($storage->class_implements['iteratoraggregate'])
                && !isset($storage->class_implements['iterator'])
                && !isset($storage->parent_classes['pdostatement'])
                && !isset($storage->parent_classes['ds\collection'])
                && !isset($storage->parent_classes['domnodelist'])
                && !isset($storage->parent_classes['dateperiod'])
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidTraversableImplementation(
                        'Traversable should be implemented by implementing IteratorAggregate or Iterator',
                        $code_location,
                        $fq_class_name,
                    ),
                    $suppressed_issues,
                );
            }

            if ($fq_interface_name_lc === 'throwable'
                && $codebase->analysis_php_version_id >= 7_00_00
                && !$storage->abstract
                && !isset($storage->parent_classes['exception'])
                && !isset($storage->parent_classes['error'])
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidInterfaceImplementation(
                        'Classes implementing Throwable should extend Exception or Error',
                        $code_location,
                        $fq_class_name,
                    ),
                    $suppressed_issues,
                );
            }

            // reported where the interface is implemented, not again for each child of that class
            if ($interface_storage->extension_requirement !== null
                && ($storage->parent_class === null
                    || !$codebase->classImplements($storage->parent_class, $fq_interface_name))
            ) {
                $required_class = $codebase->classlikes->getUnAliasedName($interface_storage->extension_requirement);

                if (strtolower($required_class) !== strtolower($fq_class_name)
                    && !isset($storage->parent_classes[strtolower($required_class)])
                ) {
                    IssueBuffer::maybeAdd(
                        new ExtensionRequirementViolation(
                            $interface_storage->name . ' requires implementing class to extend ' . $required_class
                                . ', but ' . $storage->name . ' does not',
                            $code_location,
                        ),
                        $suppressed_issues,
                    );
                }
            }

            if (($fq_interface_name_lc === 'unitenum'
                    || $fq_interface_name_lc === 'backedenum')
                && !$storage->is_enum
                && $codebase->analysis_php_version_id >= 8_01_00
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidInterfaceImplementation(
                        $fq_interface_name . ' cannot be implemented by classes',
                        $code_location,
                        $fq_class_name,
                    ),
                    $suppressed_issues,
                );
            }

            if ($interface_storage->deprecated || $codebase->classlikes->isDeprecatedAlias($fq_interface_name)) {
                IssueBuffer::maybeAdd(
                    new DeprecatedInterface(
                        $fq_interface_name . ' is marked deprecated',
                        $code_location,
                        $fq_interface_name,
                    ),
                    $suppressed_issues,
                );
            }

            ExperimentalCodeUse::checkClass(
                $this,
                $fq_class_name,
                $interface_storage,
                $code_location,
                $suppressed_issues,
            );

            if ($fq_interface_name_lc === 'serializable'
                && (!$codebase->methodExists($fq_class_name . '::__serialize')
                    || !$codebase->methodExists($fq_class_name . '::__unserialize'))
            ) {
                IssueBuffer::maybeAdd(
                    new DeprecatedInterface(
                        PhpDeprecations::getDeprecatedSinceMessage(
                            'Implementing Serializable without __serialize() and __unserialize()',
                            8_01_00,
                            null,
                        ) . ', add them',
                        $code_location,
                        $fq_interface_name,
                    ),
                    $suppressed_issues,
                );
            }

            // a marker interface is pure without saying so, which caps none of its implementers' methods
            if (!$interface_storage->is_marker_interface
                && !Capabilities::allowsAnyOf($interface_storage->capabilities, $storage->capabilities)
            ) {
                IssueBuffer::maybeAdd(
                    new ImmutableDependency(
                        $fq_interface_name . ' is marked with @'
                            . Capabilities::toClassAnnotation($interface_storage->capabilities) . ', but '
                        . $fq_class_name . ' is not',
                        $code_location,
                        $fq_interface_name,
                    ),
                    $suppressed_issues,
                );
            }

            $codebase->analyzer->addMutableClass(
                $storage->name,
                $interface_storage->capabilities,
            );

            foreach ($interface_storage->methods as $interface_method_name_lc => $interface_method_storage) {
                if ($interface_method_storage->visibility !== self::VISIBILITY_PUBLIC
                    // PHP gives an enum these methods
                    || ($storage->is_enum
                        && ($interface_method_name_lc === 'cases'
                            || ($storage->enum_type
                                && in_array($interface_method_name_lc, ['from', 'tryfrom'], true))))
                ) {
                    continue;
                }

                $method_id = new MethodIdentifier($this->fq_class_name, $interface_method_name_lc);
                $implementer_declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

                if (!$implementer_declaring_method_id) {
                    IssueBuffer::maybeAdd(
                        new UnimplementedInterfaceMethod(
                            'Method ' . $interface_method_name_lc . ' is not defined on class ' .
                            $storage->name,
                            $code_location,
                        ),
                        $suppressed_issues,
                    );

                    return true;
                }

                $implementer_method_storage = $codebase->methods->getStorage($implementer_declaring_method_id);
                $implementer_appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

                $implementer_visibility = $implementer_method_storage->visibility;

                if ($implementer_appearing_method_id
                    && $implementer_appearing_method_id !== $implementer_declaring_method_id
                ) {
                    $appearing_fq_class_name = $implementer_appearing_method_id->fq_class_name;
                    $appearing_method_name = $implementer_appearing_method_id->method_name;

                    $appearing_class_storage = $classlike_storage_provider->get(
                        $appearing_fq_class_name,
                    );

                    if (isset($appearing_class_storage->trait_visibility_map[$appearing_method_name])) {
                        $implementer_visibility
                            = $appearing_class_storage->trait_visibility_map[$appearing_method_name];
                    }
                }

                if ($implementer_visibility !== self::VISIBILITY_PUBLIC) {
                    IssueBuffer::maybeAdd(
                        new InaccessibleMethod(
                            'Interface-defined method ' . $implementer_method_storage->cased_name
                            . ' must be public in ' . $storage->name,
                            $code_location,
                        ),
                        $suppressed_issues,
                    );

                    return true;
                }

                if ($interface_method_storage->is_static && !$implementer_method_storage->is_static) {
                    IssueBuffer::maybeAdd(
                        new MethodSignatureMismatch(
                            'Method ' . $implementer_method_storage->cased_name
                            . ' should be static like '
                            . $storage->name . '::' . $interface_method_storage->cased_name,
                            $code_location,
                        ),
                        $implementer_method_storage->suppressed_issues,
                    );

                    return true;
                }

                if ($storage->abstract && $implementer_method_storage === $interface_method_storage) {
                    continue;
                }

                MethodComparator::compare(
                    $codebase,
                    null,
                    $classlike_storage_provider->get($implementer_declaring_method_id->fq_class_name),
                    $interface_storage,
                    $implementer_method_storage,
                    $interface_method_storage,
                    $this->fq_class_name,
                    $implementer_visibility,
                    $code_location,
                    $implementer_method_storage->suppressed_issues,
                    false,
                );
            }

            // the hooks of a property of the interface are abstract methods that a concrete class must implement
            if (!$storage->abstract && !$storage->is_enum) {
                foreach ($interface_storage->properties as $property_name => $interface_property_storage) {
                    if (isset($storage->declaring_property_ids[$property_name])) {
                        continue;
                    }

                    $hook_ids = self::getHookIds($interface_storage->name, $property_name, $interface_property_storage);

                    if ($hook_ids !== []) {
                        IssueBuffer::maybeAdd(
                            new UnimplementedInterfaceMethod(
                                self::describeHookIds($hook_ids) . ' not defined on class ' . $storage->name,
                                $code_location,
                            ),
                            $suppressed_issues,
                        );

                        return true;
                    }
                }
            }
        }

        return true;
    }

    /**
     * The methods PHP names the abstract hooks of the property: `A::$name::get`
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    private static function getHookIds(string $class_name, string $property_name, PropertyStorage $storage): array
    {
        $hook_ids = [];

        if ($storage->hook_get?->is_abstract) {
            $hook_ids[] = $class_name . '::$' . $property_name . '::get';
        }

        if ($storage->hook_set?->is_abstract) {
            $hook_ids[] = $class_name . '::$' . $property_name . '::set';
        }

        return $hook_ids;
    }

    /**
     * @param non-empty-list<string> $hook_ids
     * @psalm-pure
     */
    private static function describeHookIds(array $hook_ids): string
    {
        return count($hook_ids) === 1
            ? 'Method ' . $hook_ids[0] . ' is'
            : 'Methods ' . implode(', ', $hook_ids) . ' are';
    }

    private function checkParentClass(
        Class_ $class,
        PhpParser\Node\Name $extended_class,
        string $fq_class_name,
        string $parent_fq_class_name,
        ClassLikeStorage $storage,
        Codebase $codebase,
        Context $class_context,
    ): void {
        $suppressed_issues = $storage->suppressed_issues + $this->getSuppressedIssues();
        $parent_reference_location = new CodeLocation($this, $extended_class);

        if (self::checkFullyQualifiedClassLikeName(
            $this->getSource(),
            $parent_fq_class_name,
            $parent_reference_location,
            $class_context,
            $suppressed_issues,
            new ClassLikeNameOptions(required_at_runtime: true),
        ) === false) {
            return;
        }

        if ($codebase->alter_code) {
            $codebase->classlikes->handleClassLikeReferenceInMigration(
                $codebase,
                $this,
                $extended_class,
                $parent_fq_class_name,
                null,
            );
        }

        try {
            $parent_class_storage = $codebase->classlike_storage_provider->get(
                $codebase->classlikes->getUnAliasedName($parent_fq_class_name),
            );

            $code_location = new CodeLocation(
                $this,
                $extended_class,
                $class_context->include_location,
                true,
            );

            if ($parent_class_storage->is_trait || $parent_class_storage->is_interface) {
                IssueBuffer::maybeAdd(
                    new UndefinedClass(
                        $parent_fq_class_name . ' is not a class',
                        $code_location,
                        $parent_fq_class_name . ' as class',
                    ),
                    $suppressed_issues,
                );
            }

            if ($parent_class_storage->final) {
                IssueBuffer::maybeAdd(
                    new InvalidExtendClass(
                        'Class ' . $fq_class_name . ' may not inherit from final class ' . $parent_fq_class_name,
                        $code_location,
                        $fq_class_name,
                    ),
                    $suppressed_issues,
                );
            }

            if ($parent_class_storage->readonly && !$storage->readonly) {
                IssueBuffer::maybeAdd(
                    new InvalidExtendClass(
                        'Non-readonly class ' . $fq_class_name . ' may not inherit from '
                        . 'readonly class ' . $parent_fq_class_name,
                        $code_location,
                        $fq_class_name,
                    ),
                    $suppressed_issues,
                );
            }

            if ($parent_class_storage->deprecated
                || $codebase->classlikes->isDeprecatedAlias($parent_fq_class_name)
            ) {
                IssueBuffer::maybeAdd(
                    new DeprecatedClass(
                        'Class ' . $parent_fq_class_name . ' is marked as deprecated',
                        $code_location,
                        $parent_fq_class_name,
                    ),
                    $suppressed_issues,
                );
            }

            ExperimentalCodeUse::checkClass(
                $this,
                $fq_class_name,
                $parent_class_storage,
                $code_location,
                $suppressed_issues,
            );

            self::checkInternalInheritance(
                $parent_class_storage,
                $parent_fq_class_name,
                $fq_class_name,
                $code_location,
                $suppressed_issues,
            );

            if (!Capabilities::allowsAnyOf($parent_class_storage->capabilities, $storage->capabilities)) {
                IssueBuffer::maybeAdd(
                    new ImmutableDependency(
                        $parent_fq_class_name . ' is marked with @'
                            . Capabilities::toClassAnnotation($parent_class_storage->capabilities) . ', but '
                        . $fq_class_name . ' is not',
                        $code_location,
                        $parent_fq_class_name,
                    ),
                    $suppressed_issues,
                );
            } elseif (!Capabilities::allowsAnyOf($storage->capabilities, $parent_class_storage->capabilities)) {
                IssueBuffer::maybeAdd(
                    new MutableDependency(
                        $fq_class_name . ' is marked with @'
                            . Capabilities::toClassAnnotation($storage->capabilities) . ', but parent class '
                        . $parent_fq_class_name . ' is not',
                        $code_location,
                        $parent_fq_class_name,
                    ),
                    $suppressed_issues,
                );
            }

            // the class is held to it all the same (see Populator), but should say so
            if ($storage->inherits_taint_specialize && $parent_class_storage->taint_specialize) {
                IssueBuffer::maybeAdd(
                    new ImmutableDependency(
                        $parent_fq_class_name . ' is marked with @psalm-taint-specialize, but '
                            . $fq_class_name . ' is not',
                        $code_location,
                        $parent_fq_class_name,
                    ),
                    $suppressed_issues,
                );
            }

            if ($codebase->store_node_types) {
                $codebase->analyzer->addNodeReference(
                    $this->getFilePath(),
                    $extended_class,
                    $codebase->classlikes->classExists($parent_fq_class_name, null, $class_context)
                        ? $parent_fq_class_name
                        : '*'
                            . ($extended_class instanceof PhpParser\Node\Name\FullyQualified
                                ? '\\'
                                : $this->getNamespace() . '-')
                            . $extended_class->toString(),
                );
            }

            $code_location = new CodeLocation(
                $this,
                $class->name ?: $class,
                $class_context->include_location,
                true,
            );

            $this->checkTemplateParams(
                $parent_class_storage,
                $code_location,
                $storage->template_type_extends_count[strtolower($parent_class_storage->name)] ?? 0,
            );
        } catch (InvalidArgumentException) {
            // do nothing
        }
    }

    private function checkEnum(): void
    {
        $storage = $this->storage;
        $suppressed_issues = $storage->suppressed_issues + $this->getSuppressedIssues();

        $seen_values = [];
        foreach ($storage->enum_cases as $case_name => $case_storage) {
            try {
                $case_value = $case_storage->resolveValueType($this->getCodebase()->classlikes);
            } catch (CircularReferenceException) {
                IssueBuffer::maybeAdd(
                    new CircularReference(
                        'Enum case ' . $storage->name . '::' . $case_name . ' contains a circular reference',
                        $case_storage->stmt_location,
                    ),
                    $suppressed_issues,
                );

                continue;
            }

            $value_type = match (true) {
                $case_value instanceof TInt => 'int',
                $case_value instanceof TString => 'string',
                default => null,
            };

            $message = null;

            if ($storage->enum_type === null) {
                if ($value_type !== null) {
                    $message = 'Case of a non-backed enum should not have a value';
                }
            } elseif ($value_type !== null) {
                if ($value_type !== $storage->enum_type) {
                    $message = 'Enum case value type should be ' . $storage->enum_type;
                }
            } elseif (!$case_storage->value instanceof TooDeepExpression) {
                $message = $case_storage->value instanceof UnresolvedConstantComponent
                    ? 'Case of a backed enum should have either string or int value'
                    : 'Case of a backed enum should have a value';
            }

            if ($message !== null) {
                IssueBuffer::maybeAdd(
                    new InvalidEnumCaseValue($message, $case_storage->stmt_location, $storage->name),
                    $suppressed_issues,
                );
            }

            if ($case_value instanceof TLiteralInt || $case_value instanceof TLiteralString) {
                if (in_array($case_value->value, $seen_values, true)) {
                    IssueBuffer::maybeAdd(
                        new DuplicateEnumCaseValue(
                            'Enum case values should be unique',
                            $case_storage->stmt_location,
                            $storage->name,
                        ),
                        $suppressed_issues,
                    );
                } else {
                    $seen_values[] = $case_value->value;
                }
            }
        }
    }

    /**
     * The type arguments a trait gives the class its `@psalm-require-extends` or `@psalm-require-implements` names must
     * be the ones the class gives it, once the templates of the trait are bound by the `@use` of the class
     */
    private static function requirementTypeArgumentsAreMet(
        Codebase $codebase,
        ClassLikeStorage $storage,
        ClassLikeStorage $trait_storage,
        ?TGenericObject $required,
    ): bool {
        if ($required === null) {
            return true;
        }

        $required_name = $codebase->classlikes->getUnAliasedName($required->value);
        $required_storage = $codebase->classlike_storage_provider->get($required_name);

        if ($required_storage->template_types === null) {
            return true;
        }

        $given_params = $required_storage->name === $storage->name
            ? array_combine(
                array_keys($required_storage->template_types),
                TemplateStandinTypeReplacer::getOwnTemplateParams($required_storage->template_types),
            )
            : $storage->template_extended_params[$required_storage->name] ?? null;

        if ($given_params === null) {
            return true;
        }

        $lower_bounds = [];

        foreach ($storage->template_extended_params[$trait_storage->name] ?? [] as $template_name => $bound) {
            $lower_bounds[$template_name][$trait_storage->name] = $bound;
        }

        $template_result = new TemplateResult([], $lower_bounds);

        $expected_params = [];
        $actual_params = [];

        foreach (array_keys($required_storage->template_types) as $offset => $template_name) {
            if (!isset($required->type_params[$offset], $given_params[$template_name])) {
                return true;
            }

            $expected_params[] = TemplateInferredTypeReplacer::replace(
                $required->type_params[$offset],
                $template_result,
                $codebase,
            );
            $actual_params[] = $given_params[$template_name];
        }

        if ($expected_params === [] || $actual_params === []) {
            return true;
        }

        // as the arguments of a type are compared: by the variance the required class declares for each
        return GenericTypeComparator::isContainedBy(
            $codebase,
            new TGenericObject($required_storage->name, $actual_params),
            new TGenericObject($required_storage->name, $expected_params),
        );
    }
}
