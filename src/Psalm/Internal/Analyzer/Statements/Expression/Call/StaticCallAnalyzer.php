<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\StaticMethod\AtomicStaticCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Internal\Analyzer\Statements\Expression\ThrowAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\ConditionalTaintSinks;
use Psalm\Internal\Codebase\ConditionalTaintSources;
use Psalm\Internal\Codebase\DatabaseTaints;
use Psalm\Internal\Codebase\ReceiverPropertyTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\NonStaticSelfCall;
use Psalm\Issue\ParentNotFound;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;

use function assert;
use function count;
use function in_array;
use function is_string;
use function str_contains;
use function strtolower;

/**
 * @internal
 */
final class StaticCallAnalyzer extends CallAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        ?TemplateResult $template_result = null,
    ): bool {
        NullsafeChainState::reset($stmt);
        MethodCallPurityAnalyzer::resetReturnsThis($stmt);

        if (self::analyzeParentPropertyHookCall($statements_analyzer, $stmt, $context)) {
            return true;
        }

        $method_id = null;

        $lhs_type = null;

        $codebase = $statements_analyzer->codebase;

        // unlike static::, a class it names (parent::, self::, A::) has the call run that method, and no override
        if ($stmt->class instanceof PhpParser\Node\Name
            && $stmt->class->toLowerString() !== 'static'
            && !$stmt->isFirstClassCallable()
        ) {
            foreach ($stmt->getArgs() as $arg) {
                $arg->value->setAttribute(ArgumentAnalyzer::NON_VIRTUAL_CALL_ATTRIBUTE, true);
            }
        }

        // parent::/self::, and A:: naming a class `$this` is an object of, run the method on `$this`, an object of
        // its class (see InheritedMethodTaints)
        if ($stmt->class instanceof PhpParser\Node\Name
            && $stmt->class->toLowerString() !== 'static'
            && !$stmt->isFirstClassCallable()
            && isset($context->vars_in_scope['$this'])
        ) {
            $named_class = in_array($stmt->class->toLowerString(), ['parent', 'self'], true)
                ? null
                : ClassLikeAnalyzer::getFQCLNFromNameObject($stmt->class, $statements_analyzer->getAliases());

            foreach ($context->vars_in_scope['$this']->getAtomicTypes() as $this_atomic) {
                if ($this_atomic instanceof TNamedObject
                    && ($named_class === null
                        || strtolower($named_class) === strtolower($this_atomic->value)
                        || ($codebase->classlike_storage_provider->has($this_atomic->value)
                            && $codebase->classlikes->classExtends($this_atomic->value, $named_class)))
                ) {
                    $stmt->setAttribute(InheritedMethodTaints::BODY_CLASS_ATTRIBUTE, $this_atomic->value);

                    foreach ($stmt->getArgs() as $arg) {
                        $arg->value->setAttribute(InheritedMethodTaints::BODY_CLASS_ATTRIBUTE, $this_atomic->value);
                    }
                }
            }
        }

        // collected by the atomic analyzers; a call nothing describes may do anything
        $stmt->setAttribute(NewAnalyzer::CALLEE_CAPABILITIES_ATTRIBUTE, null);

        $config = $codebase->config;

        if ($stmt->class instanceof PhpParser\Node\Name) {
            if (count($stmt->class->getParts()) === 1
                && in_array(strtolower($stmt->class->toString()), ['self', 'static', 'parent'], true)
            ) {
                if ($stmt->class->toString() === 'parent') {
                    $child_fq_class_name = $context->self;

                    $class_storage = $child_fq_class_name
                        ? $codebase->classlike_storage_provider->get($child_fq_class_name)
                        : null;

                    if (!$class_storage || !$class_storage->parent_class) {
                        return !IssueBuffer::acceptsOrRecords(
                            new ParentNotFound(
                                'Cannot call method on parent as this class does not extend another',
                                new CodeLocation($statements_analyzer, $stmt),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }

                    $fq_class_name = $class_storage->parent_class;

                    $fq_class_name = $codebase->classlikes->getUnAliasedName($fq_class_name);

                    $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

                    $fq_class_name = $class_storage->name;
                } elseif ($context->self) {
                    if ($stmt->class->toString() === 'static' && isset($context->vars_in_scope['$this'])) {
                        $lhs_type = $context->vars_in_scope['$this'];
                        $this_atomic = $lhs_type->isSingleAtomic() ? $lhs_type->getSingleAtomic() : null;
                        $fq_class_name = $this_atomic instanceof TNamedObject ? $this_atomic->value : $context->self;
                    } else {
                        $fq_class_name = $context->self;
                    }
                } else {
                    return !IssueBuffer::acceptsOrRecords(
                        new NonStaticSelfCall(
                            'Cannot use ' . $stmt->class->getFirst() . ' outside class context',
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                if ($context->isPhantomClass($fq_class_name)) {
                    self::analyzeMethodName($statements_analyzer, $stmt, $context);

                    return true;
                }
            } else {
                $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameReference(
                    $statements_analyzer,
                    $stmt->class,
                    $context,
                );

                if ($context->isPhantomClass($fq_class_name)) {
                    self::analyzeMethodName($statements_analyzer, $stmt, $context);

                    ArgumentsAnalyzer::analyze(
                        $statements_analyzer,
                        $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
                        null,
                        null,
                        $context,
                    );

                    return true;
                }

                $does_class_exist = false;

                if ($context->self) {
                    $self_storage = $codebase->classlike_storage_provider->get($context->self);

                    if (isset($self_storage->used_traits[strtolower($fq_class_name)])) {
                        ClassLikeAnalyzer::checkTraitMemberAccess($statements_analyzer, $fq_class_name, $stmt->class);

                        $fq_class_name = $context->self;
                        $does_class_exist = true;
                    }
                }

                if (!$does_class_exist
                    && ClassLikeAnalyzer::checkTraitMemberAccess($statements_analyzer, $fq_class_name, $stmt->class)
                ) {
                    $does_class_exist = true;
                }

                if (!isset($context->phantom_classes[strtolower($fq_class_name)])
                    && !$does_class_exist
                ) {
                    $does_class_exist = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                        $statements_analyzer,
                        $fq_class_name,
                        new CodeLocation($statements_analyzer, $stmt->class),
                        !$context->collect_initializations
                            ? $context
                            : null,
                        $statements_analyzer->getSuppressedIssues(),
                        new ClassLikeNameOptions(
                            false,
                            false,
                            false,
                            true,
                            context: $context,
                            required_at_runtime: true,
                        ),
                        $context->check_classes,
                    );
                }

                if (!$does_class_exist) {
                    self::analyzeMethodName($statements_analyzer, $stmt, $context);

                    // PHP resolves the class first: the arguments of a call of a class that is missing are never
                    // evaluated, but where the classes aren't checked the call may well run
                    if (!$context->check_classes) {
                        ArgumentsAnalyzer::analyze(
                            $statements_analyzer,
                            $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
                            null,
                            null,
                            $context,
                        );
                    } elseif ($statements_analyzer->data_flow_graph && !$stmt->isFirstClassCallable()) {
                        // not evaluated, but written: the variables its arguments name are used by it
                        $variables = (new NodeFinder())->findInstanceOf(
                            $stmt->getArgs(),
                            PhpParser\Node\Expr\Variable::class,
                        );

                        foreach ($variables as $variable) {
                            $variable_type = is_string($variable->name)
                                ? $context->vars_in_scope['$' . $variable->name] ?? null
                                : null;

                            foreach ($variable_type !== null ? $variable_type->parent_nodes : [] as $parent_node) {
                                $statements_analyzer->data_flow_graph->addPath(
                                    $parent_node,
                                    DataFlowNode::getForVariableUse(),
                                    'variable-use',
                                );
                            }
                        }
                    }

                    return $does_class_exist !== false;
                }
            }

            if ($codebase->store_node_types
                && $fq_class_name
                && !$context->collect_initializations
            ) {
                $codebase->analyzer->addNodeReference(
                    $statements_analyzer->getFilePath(),
                    $stmt->class,
                    $fq_class_name,
                );
            }

            if ($fq_class_name && !$lhs_type) {
                $lhs_type = new Union([new TNamedObject($fq_class_name)]);
            }
        } else {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;
            ExpressionAnalyzer::analyze($statements_analyzer, $stmt->class, $context);
            $context->inside_general_use = $was_inside_general_use;
            $lhs_type = TypeExpander::expandTemplateKeyOfAndValueOf(
                $codebase,
                $statements_analyzer->node_data->getType($stmt->class) ?? Type::getMixed(),
            );
        }

        self::analyzeMethodName($statements_analyzer, $stmt, $context);

        if (!$lhs_type) {
            if (ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                null,
                null,
                $context,
            ) === false) {
                return false;
            }

            return true;
        }

        $has_mock = false;
        $moved_call = false;
        $has_existing_method = false;
        $args_analyzed = false;
        $has_missing_class = false;

        // `$a?->b()::c()` short-circuits the whole chain: null is not a class to call, it is the result
        $class_state = $stmt->class instanceof PhpParser\Node\Expr && $lhs_type->isNullable()
            ? NullsafeChainState::of($stmt->class)
            : NullsafeChainState::None;

        self::analyzeAtomicCalls(
            $statements_analyzer,
            $stmt,
            $context,
            $lhs_type->getAtomicTypes(),
            $lhs_type->ignore_nullable_issues || $class_state->isNullOnlyByShortCircuit(),
            $moved_call,
            $has_mock,
            $has_existing_method,
            $args_analyzed,
            $template_result,
            $has_missing_class,
        );

        if ($has_missing_class) {
            // the class of an object exists when the code runs, unlike one the code names
            if (!$args_analyzed && !$stmt->class instanceof PhpParser\Node\Name && !$stmt->isFirstClassCallable()) {
                ArgumentsAnalyzer::analyze($statements_analyzer, $stmt->getArgs(), null, null, $context);
            }

            return false;
        }

        if ($class_state !== NullsafeChainState::None) {
            $stmt_type = $statements_analyzer->node_data->getType($stmt);

            $class_state->afterLink($stmt_type)->markOn($stmt);

            if ($stmt_type && !$stmt_type->isNullable()) {
                $statements_analyzer->node_data->setType(
                    $stmt,
                    Type::combineUnionTypes($stmt_type, Type::getNull()),
                );
            }
        }

        if (!$stmt->isFirstClassCallable() && !$has_existing_method) {
            return $args_analyzed || self::checkMethodArgs(
                $method_id,
                $stmt->getArgs(),
                new TemplateResult([], []),
                $context,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer,
            );
        }

        // creating a first-class callable runs nothing
        if (!$config->remember_property_assignments_after_call
            && !$context->collect_initializations
            && !$stmt->isFirstClassCallable()
        ) {
            // a method that cannot write properties or globals leaves every refinement in place
            $context->removeMutableObjectVars(
                false,
                NewAnalyzer::getCalleeCapabilities($stmt) ?? Capabilities::ALL,
            );
        }

        if (!$statements_analyzer->node_data->getType($stmt)) {
            $statements_analyzer->node_data->setType($stmt, Type::getMixed());
        }

        if ($statements_analyzer->node_data->getType($stmt)?->isNever()) {
            ThrowAnalyzer::addThrowToTries($statements_analyzer->codebase, $context, null);
            ClosureAnalyzer::addCapturedByRefTypesAtExit($statements_analyzer, $context);
        }

        return true;
    }

    /**
     * Whether an argument never returns, which the targets that skip the analysis of the arguments leave to the
     * first target
     *
     * @psalm-capabilities read-props
     */
    private static function hasNeverArgument(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
    ): bool {
        foreach ($stmt->isFirstClassCallable() ? [] : $stmt->getArgs() as $arg) {
            if ($statements_analyzer->node_data->getType($arg->value)?->isNever()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The classes of a union that bounds a template (`T of A|B`, or the `class-string<T>` of it) are the classes the
     * call is made on, as those of a plain union are
     *
     * @param array<Atomic> $lhs_type_parts
     * @param array<string, array<string, Union>>|null $template_type_map
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function expandUnionBounds(array $lhs_type_parts, ?array $template_type_map): array
    {
        $expanded = [];

        foreach ($lhs_type_parts as $lhs_type_part) {
            $bound = match (true) {
                $lhs_type_part instanceof TTemplateParam && $lhs_type_part->extra_types === []
                    => $lhs_type_part->as,
                $lhs_type_part instanceof TTemplateParamClass
                    => $template_type_map[$lhs_type_part->param_name][$lhs_type_part->defining_class] ?? null,
                default => null,
            };

            $bound_objects = [];

            foreach ($bound === null || $bound->isSingleAtomic() ? [] : $bound->getAtomicTypes() as $bound_atomic) {
                if (!$bound_atomic instanceof TNamedObject) {
                    $bound_objects = [];

                    break;
                }

                $bound_objects[] = $bound_atomic;
            }

            if ($bound_objects === []) {
                $expanded[] = $lhs_type_part;

                continue;
            }

            foreach ($bound_objects as $bound_object) {
                // what the call returns of the object stays linked to the template, as for a call of an instance
                // method
                if ($lhs_type_part instanceof TTemplateParamClass) {
                    $expanded[] = new TTemplateParamClass(
                        $lhs_type_part->param_name,
                        $bound_object->value,
                        $bound_object,
                        $lhs_type_part->defining_class,
                        $lhs_type_part->from_docblock,
                        $lhs_type_part->is_interface,
                        $lhs_type_part->is_enum,
                    );
                } elseif ($lhs_type_part instanceof TTemplateParam) {
                    $expanded[] = $bound_object->addIntersectionType($lhs_type_part);
                }
            }
        }

        return $expanded;
    }

    /**
     * Analyses the call on each class it can be made on, with each method its name can be
     *
     * @param array<Atomic> $lhs_type_parts
     */
    private static function analyzeAtomicCalls(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        array $lhs_type_parts,
        bool $ignore_nullable_issues,
        bool &$moved_call,
        bool &$has_mock,
        bool &$has_existing_method,
        bool &$args_analyzed,
        ?TemplateResult $template_result,
        bool &$has_missing_class,
    ): void {
        // `A::$name()` with `$name` one of known strings calls each of those methods
        $name = $stmt->name;
        $method_names = self::getLiteralMethodNames($statements_analyzer, $stmt) ?? [$name];

        // the return type of each class and method is combined into the type of the call: a call analysed again, as
        // in a finally block, starts without the type of the previous analysis
        $statements_analyzer->node_data->clearNodeOfTypeAndAssertions($stmt);

        // a call to one of several methods asserts only what each method it can run asserts
        $targets_if_true_assertions = [];
        $targets_if_false_assertions = [];

        $lhs_type_parts = self::expandUnionBounds($lhs_type_parts, $statements_analyzer->getTemplateTypeMap());

        $target_count = count($lhs_type_parts) * count($method_names);

        $union_receiver_assertions = UnionReceiverAssertions::startCall($stmt, $context, $target_count);
        $targets_vars = CallTargetsVars::startCall($context, $target_count, static: true);
        $had_returned = $context->has_returned;
        $all_targets_exited = true;
        $found_any_target = false;
        $arguments_exited = false;

        foreach ($lhs_type_parts as $lhs_type_part) {
            foreach ($method_names as $method_name) {
                $targets_vars?->startTarget($context);

                $union_receiver_assertions?->startReceiver();

                $stmt->name = $method_name;
                $had_existing_method = $has_existing_method;
                $had_args_analyzed = $args_analyzed;
                $has_existing_method = false;
                $class_is_missing = false;

                try {
                    AtomicStaticCallAnalyzer::analyze(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $lhs_type_part,
                        $ignore_nullable_issues,
                        $moved_call,
                        $has_mock,
                        $has_existing_method,
                        $args_analyzed,
                        $template_result,
                        $class_is_missing,
                    );
                } finally {
                    $stmt->name = $name;
                }

                $has_missing_class = $has_missing_class || $class_is_missing;

                $found_method = $has_existing_method;
                $has_existing_method = $had_existing_method || $found_method;
                // An exit in a forwarded call belongs to that target until all targets have been analysed.
                $target_exited = $context->has_returned && !$had_returned;
                $context->has_returned = $had_returned;
                if ($found_method) {
                    $found_any_target = true;
                    $all_targets_exited = $all_targets_exited && $target_exited;
                } elseif ($target_exited) {
                    // a target without the method runs only the arguments, so their exit is the exit of the call
                    $arguments_exited = true;
                } elseif (!$lhs_type_part instanceof TNull
                    && (!$had_args_analyzed || !self::hasNeverArgument($statements_analyzer, $stmt))
                ) {
                    // a target that runs __callStatic() returns, so the call isn't an exit
                    $all_targets_exited = false;
                }

                $fq_class_name = match (true) {
                    $lhs_type_part instanceof TNamedObject => $lhs_type_part->value,
                    $lhs_type_part instanceof TLiteralClassString => $lhs_type_part->value,
                    $lhs_type_part instanceof TClassString => $lhs_type_part->as_type?->value,
                    default => null,
                };

                // a method that never returns leaves what the other classes assert
                $never_returns = $target_exited || ($found_method
                    && $fq_class_name !== null
                    && $method_name instanceof PhpParser\Node\Identifier
                    && UnionReceiverAssertions::neverReturn(
                        $statements_analyzer->codebase,
                        [$fq_class_name . '::' . $method_name->toLowerString()],
                    ));

                // __callStatic() asserts nothing, and null has no method to call
                if (!$never_returns && ($found_method || !$lhs_type_part instanceof TNull)) {
                    $union_receiver_assertions?->endReceiver();
                }

                // nor does a call of a class without the method return
                $returns = $found_method && !$never_returns;

                $targets_vars?->endTarget($context, $returns);

                if ($target_count > 1) {
                    if ($returns) {
                        $targets_if_true_assertions[] = $statements_analyzer->node_data->getIfTrueAssertions($stmt)
                            ?? [];
                        $targets_if_false_assertions[] = $statements_analyzer->node_data->getIfFalseAssertions($stmt)
                            ?? [];
                    }

                    $statements_analyzer->node_data->setIfTrueAssertions($stmt, []);
                    $statements_analyzer->node_data->setIfFalseAssertions($stmt, []);
                }
            }
        }

        $targets_vars?->endCall($context, $statements_analyzer->codebase);
        $context->has_returned = $had_returned
            || $arguments_exited
            || ($found_any_target && $all_targets_exited);

        $union_receiver_assertions?->endCall($context, $statements_analyzer->codebase);

        self::setCommonAssertions(
            $statements_analyzer->node_data,
            $stmt,
            $targets_if_true_assertions,
            $targets_if_false_assertions,
        );
    }

    /**
     * `parent::$property::get()` and `parent::$property::set($value)`, in a hook of that property, run the hook
     * of the parent class, or read and write the property where it has none.
     */
    /**
     * Marks the properties of the class of a constructor that `parent::__construct()` or `Ancestor::__construct()`
     * runs as initialized, where the analysis of its body doesn't
     *
     * @internal
     */
    public static function markInitializedByAncestorConstructor(
        Codebase $codebase,
        Context $context,
        ClassLikeStorage $construct_class_storage,
    ): void {
        assert($context->self !== null);
        $self_storage = $codebase->classlike_storage_provider->get($context->self);
        $construct_fq_class_name = $construct_class_storage->name;

        foreach ($construct_class_storage->properties as $property_name => $property_storage) {
            if ($property_storage->is_promoted
                && isset($context->vars_in_scope['$this->' . $property_name])
                && self::isPropertyOf($self_storage, $property_name, $construct_class_storage)
            ) {
                $context_type = $context->vars_in_scope['$this->' . $property_name];
                $context->vars_in_scope['$this->' . $property_name] = $context_type->setProperties(
                    [
                        'initialized_class' => $construct_fq_class_name,
                        'initialized' => true,
                    ],
                );
            }
        }

        // the constructor of a stubbed class isn't analysed (a stub has no body, and the real constructor is in
        // another file): the properties of its class, and of the stubbed classes it extends, the traits they use
        // included, are taken as initialized by it. A stubbed userland constructor may also initialize properties of
        // non-stubbed ancestors.
        if (!$construct_class_storage->stubbed) {
            return;
        }

        $userland_constructor = ClassAnalyzer::hasStubbedUserlandConstructor(
            $construct_class_storage,
            $codebase->config,
        );
        $ancestor_class_storage = $construct_class_storage;
        while (true) {
            foreach (ClassAnalyzer::getWithUsedTraits($codebase, $ancestor_class_storage) as $declaring_storage) {
                foreach ($declaring_storage->properties as $property_name => $property_storage) {
                    $context_type = $context->vars_in_scope['$this->' . $property_name] ?? null;
                    if (!$property_storage->is_static
                        && (!$context_type || !$context_type->initialized)
                        && self::isPropertyOf($self_storage, $property_name, $declaring_storage)
                    ) {
                        $context->vars_in_scope['$this->' . $property_name]
                            = ($property_storage->type ?? Type::getMixed())->setProperties([
                                'initialized_class' => $construct_fq_class_name,
                                'initialized' => true,
                            ]);
                    }
                }
            }

            if ($ancestor_class_storage->parent_class === null) {
                break;
            }

            $ancestor_class_storage = $codebase->classlike_storage_provider->get(
                $ancestor_class_storage->parent_class,
            );

            if (!$userland_constructor && !$ancestor_class_storage->stubbed) {
                break;
            }
        }
    }

    /**
     * Whether `$this->$property_name` of the class is the property $ancestor_storage declares: a redeclaration of a
     * public or protected property is that same property, but one shadowing a private property is another
     *
     * @psalm-mutation-free
     */
    private static function isPropertyOf(
        ClassLikeStorage $storage,
        string $property_name,
        ClassLikeStorage $ancestor_storage,
    ): bool {
        $declaring_class = $storage->declaring_property_ids[$property_name] ?? null;

        if ($declaring_class === null) {
            return false;
        }

        return strtolower($declaring_class) === strtolower($ancestor_storage->name)
            || $ancestor_storage->properties[$property_name]->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE;
    }

    /**
     * A dynamic method name is analysed whatever the class is: a string, mixed or phantom class included.
     */
    private static function analyzeMethodName(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
    ): void {
        if (!$stmt->name instanceof PhpParser\Node\Expr) {
            return;
        }

        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;
        // the name is read even in isset mode
        $was_inside_isset = $context->inside_isset;
        $context->inside_isset = false;

        ExpressionAnalyzer::analyze($statements_analyzer, $stmt->name, $context);

        $context->inside_general_use = $was_inside_general_use;
        $context->inside_isset = $was_inside_isset;

        self::addMethodNameSink($statements_analyzer, $stmt, $stmt->name, $context);
    }

    private static function analyzeParentPropertyHookCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
    ): bool {
        $property_fetch = $stmt->class;

        if (!$property_fetch instanceof PhpParser\Node\Expr\StaticPropertyFetch
            || !$property_fetch->class instanceof PhpParser\Node\Name
            || $property_fetch->class->toLowerString() !== 'parent'
            || !$property_fetch->name instanceof PhpParser\Node\VarLikeIdentifier
            || !$stmt->name instanceof PhpParser\Node\Identifier
            || $stmt->isFirstClassCallable()
            || !isset($context->vars_in_scope['$this'])
        ) {
            return false;
        }

        $hook_name = $stmt->name->toLowerString();

        if ($hook_name !== 'get' && $hook_name !== 'set') {
            return false;
        }

        // only a hook of that property can call the parent hook, closures of its body included
        $source = $statements_analyzer->getSource();

        while ($source instanceof ClosureAnalyzer && $source->getPropertyHookId() === null) {
            $source = $source->getSource();

            if ($source instanceof StatementsAnalyzer) {
                $source = $source->getSource();
            }
        }

        if (!$source instanceof ClosureAnalyzer
            || !str_contains((string) $source->getPropertyHookId(), '::$' . $property_fetch->name->name . '::')
        ) {
            return false;
        }

        $codebase = $statements_analyzer->codebase;

        // in a hook a trait declares, the parent is the one of the class using the trait
        $parent_fq_class_name = $context->self !== null && $codebase->classlike_storage_provider->has($context->self)
            ? $codebase->classlike_storage_provider->get($context->self)->parent_class
            : $statements_analyzer->getParentFQCLN();

        if ($parent_fq_class_name === null) {
            return false;
        }

        $property_id = $parent_fq_class_name . '::$' . $property_fetch->name->name;
        $is_get = $hook_name === 'get';

        if (!$codebase->properties->propertyExists($codebase, $property_id, $is_get, $statements_analyzer, $context)) {
            return false;
        }

        foreach ($stmt->getArgs() as $arg) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $arg->value, $context) === false) {
                return false;
            }
        }

        $property_type = $is_get
            ? $codebase->properties->getPropertyType($property_id, false, $statements_analyzer, $context)
            : null;

        $statements_analyzer->node_data->setType(
            $stmt,
            $is_get
                ? ($property_type !== null
                    ? TypeExpander::expandUnion(
                        $codebase,
                        $property_type,
                        $parent_fq_class_name,
                        $context->self,
                        $parent_fq_class_name,
                    )
                    : Type::getMixed())
                : Type::getVoid(),
        );

        return true;
    }

    public static function taintReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        MethodIdentifier $method_id,
        string $cased_method_id,
        Union &$return_type_candidate,
        ?MethodStorage $method_storage,
        ?TemplateResult $template_result,
        ?Context $context = null,
    ): void {
        if (!$graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
            return;
        }

        $node_location = new CodeLocation($statements_analyzer, $stmt);

        $specialization_location = $method_storage && TaintFlowGraph::isCallSpecialized(
            $statements_analyzer->getTaintFlowGraphWithSuppressed(),
            $statements_analyzer->codebase,
            $method_storage,
            $node_location,
        ) ? $node_location : null;

        $codebase = $statements_analyzer->codebase;

        // the return of the body the call runs, keyed like the nodes of its parameters: that of the class the
        // method is analyzed as one of, not the class the call names, which may inherit it
        $get_return_node = null;

        if (!$method_storage) {
            $method_source = DataFlowNode::getForCallableReturn($cased_method_id);
        } else {
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
            $cased_body_method_id = $declaring_method_id && $codebase->methods->hasStorage($declaring_method_id)
                ? FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $method_id)
                : $cased_method_id;

            /** @var string|null $body_class set above */
            $body_class = $stmt->getAttribute(InheritedMethodTaints::BODY_CLASS_ATTRIBUTE);
            $body_suffix = is_string($body_class) && $declaring_method_id
                ? InheritedMethodTaints::getBodySuffix($statements_analyzer, $body_class, $declaring_method_id)
                : null;

            $get_return_node = static fn(?CodeLocation $location, int $taints = 0): DataFlowNode
                => InheritedMethodTaints::withMethodSuffix(
                    $declaring_method_id ?? $method_id,
                    $body_suffix,
                    static fn(): DataFlowNode => DataFlowNode::getForMethodReturn(
                        $cased_body_method_id,
                        $method_storage,
                        $location,
                        $taints,
                    ),
                );

            $method_source = $get_return_node($specialization_location);
        }

        $graph->addNode($method_source);

        $conditionally_removed_taints = $method_storage && $template_result
            ? FunctionCallReturnTypeFetcher::getConditionallyRemovedTaints(
                $codebase,
                $method_storage,
                $template_result,
                $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
            )
            : 0;

        $added_taints = 0;
        $removed_taints = 0;

        if ($context) {
            [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);
        }

        $call_added_taints = 0;
        $source_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if ($source_graph) {
            $call_event = new AddRemoveCallTaintsEvent($codebase, $cased_method_id, null, null, $node_location);
            [$call_added_taints, $call_removed_taints] = $codebase->config->eventDispatcher
                ->dispatchAddRemoveCallTaints($call_event);
            $added_taints |= $call_added_taints;
            $removed_taints |= $call_removed_taints;
        }

        if ($conditionally_removed_taints || $added_taints !== 0 || $removed_taints !== 0) {
            // a node of this call's own: what it removes depends on its arguments, and $method_source may be
            // shared with the other calls, the last call deciding for all
            $assignment_node = DataFlowNode::getForAssignment($method_id . '-escaped', $node_location);

            $graph->addNode($assignment_node);

            $graph->addPath(
                $method_source,
                $assignment_node,
                'conditionally-escaped',
                $added_taints,
                $conditionally_removed_taints | $removed_taints,
            );

            // what a handler adds to the call is there whatever the call is given
            $source_taints = $call_added_taints & ~($conditionally_removed_taints | $removed_taints);
            if ($source_taints !== 0 && $source_graph) {
                $source_graph->addSource($assignment_node->setTaints($source_taints));
            }

            $return_type_candidate = $return_type_candidate->addParentNodes([$assignment_node->id => $assignment_node]);
        } else {
            // the closure holds the object of the method it calls (see ClosureReturnTypeProvider)
            if ((string) $method_id !== 'Closure::fromcallable') {
                $return_type_candidate = $return_type_candidate->setParentNodes([]);
            }

            $return_type_candidate = $return_type_candidate->addParentNodes([$method_source->id => $method_source]);
        }

        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if (!$taint_flow_graph) {
            return;
        }

        // unlike static::, a class it names (parent::, self::, A::) has the call run that method, and no override
        if ($method_storage
            && (!$stmt->class instanceof PhpParser\Node\Name || $stmt->class->toLowerString() === 'static')
        ) {
            $dispatch_node = MethodCallReturnTypeFetcher::getReturnDispatchNode(
                $codebase,
                $taint_flow_graph,
                $method_id,
                $method_storage,
                $node_location,
            );

            if ($dispatch_node) {
                $return_type_candidate = $return_type_candidate->addParentNodes([$dispatch_node->id => $dispatch_node]);
            }
        }

        // as for the methods of objects (see MethodCallReturnTypeFetcher)
        $taint_source_types = 0;
        if ($method_storage && $get_return_node) {
            $taint_source_types = $method_storage->taint_source_types
                ?: MethodCallReturnTypeFetcher::getSourceTaintsOfOverride($codebase, $method_id, $method_storage);
        }

        if ($method_storage && $get_return_node && $taint_source_types !== 0) {
            $method_node = $get_return_node(
                null,
                $taint_source_types
                    & ~($method_storage->signature_return_type?->getTaintsToRemove($codebase->getInputTaints()) ?? 0),
            );

            $taint_flow_graph->addSource($method_node);
        }

        if ($method_storage) {
            FunctionCallReturnTypeFetcher::addReturnKeySources(
                $method_storage,
                $taint_flow_graph,
                $method_source,
                $codebase->getInputTaints(),
            );

            FunctionCallReturnTypeFetcher::taintUsingFlows(
                $method_storage,
                $taint_flow_graph,
                (string) $method_id,
                $stmt->getArgs(),
                $specialization_location,
                $method_source,
                $codebase->getInputTaints(),
                $method_storage->removed_taints | $removed_taints,
                $added_taints,
            );

            FunctionCallReturnTypeFetcher::taintUsingCallableFlows(
                $codebase,
                $method_storage,
                $taint_flow_graph,
                $cased_method_id,
                $method_id,
                $specialization_location,
                $method_source,
                $method_storage->removed_taints | $removed_taints,
                $added_taints,
            );

            $return_type_candidate = TaintStore::taintCall(
                $statements_analyzer,
                $taint_flow_graph,
                $method_storage,
                $stmt->getArgs(),
                $node_location,
                $return_type_candidate,
                $cased_method_id,
                $method_id,
                $specialization_location,
            );

            $return_type_candidate = DatabaseTaints::taintCall(
                $statements_analyzer,
                $taint_flow_graph,
                DatabaseTaints::getSpecs(
                    (string) ($codebase->methods->getDeclaringMethodId($method_id) ?? $method_id),
                    $method_storage,
                ),
                $method_storage,
                $stmt->getArgs(),
                $node_location,
                $return_type_candidate,
            );

            ConditionalTaintSinks::taintCall(
                $statements_analyzer,
                $taint_flow_graph,
                $method_storage,
                $stmt->getArgs(),
                $cased_method_id,
                $node_location,
            );

            $return_type_candidate = ConditionalTaintSources::taintCall(
                $statements_analyzer,
                $taint_flow_graph,
                $method_storage,
                $stmt->getArgs(),
                $cased_method_id,
                $node_location,
                $return_type_candidate,
                $method_id,
            );

            // a method of `$this` called through its class or a parent class (`parent::set()`): the receiver is
            // `$this`, of the class analyzed, whose properties may be kept per instance when its parent's aren't
            if ($context !== null && !$method_storage->is_static && isset($context->vars_in_scope['$this'])) {
                $return_type_candidate = ReceiverPropertyTaints::taintCall(
                    $statements_analyzer,
                    $taint_flow_graph,
                    $method_storage,
                    $stmt->getArgs(),
                    $context->self ?? $method_id->fq_class_name,
                    $context->vars_in_scope['$this']->parent_nodes,
                    '$this',
                    $context,
                    $node_location,
                    $return_type_candidate,
                );
            }
        }
    }
}
