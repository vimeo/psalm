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
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Internal\Analyzer\Statements\Expression\PropertyAccessAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ThrowAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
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
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;

use function array_any;
use function assert;
use function count;
use function in_array;
use function is_string;
use function str_ends_with;
use function strtolower;

/**
 * @psalm-import-type CapabilitySet from Capabilities
 * @internal
 */
final class StaticCallAnalyzer extends CallAnalyzer
{
    /**
     * `Closure::bind(function () { ... }, $object, $scope)` runs the closure in another scope
     */
    private static function bindClosureArgument(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
    ): void {
        if (!$stmt->class instanceof PhpParser\Node\Name
            || !$stmt->name instanceof PhpParser\Node\Identifier
            || strtolower($stmt->name->name) !== 'bind'
            || $stmt->isFirstClassCallable()
            || strtolower(ClassLikeAnalyzer::getFQCLNFromNameObject($stmt->class, $statements_analyzer->getAliases()))
                !== 'closure'
        ) {
            return;
        }

        $args = $stmt->getArgs();

        if (array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)) {
            return;
        }

        $args = ArgumentsAnalyzer::getCallMapArgs('closure::bind', $args);

        if (isset($args[0], $args[1], $args[2])) {
            ClosureAnalyzer::bindToCall(
                $statements_analyzer,
                $context,
                $args[0]->value,
                $args[1]->value,
                $args[2]->value,
            );
        }
    }

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        ?TemplateResult $template_result = null,
    ): bool {
        NullsafeChainState::reset($stmt);

        if (self::analyzeParentPropertyHookCall($statements_analyzer, $stmt, $context)) {
            return true;
        }

        self::bindClosureArgument($statements_analyzer, $stmt, $context);

        $lhs_type = null;

        $codebase = $statements_analyzer->codebase;

        // unlike static::, a class it names (parent::, self::, A::) has the call run that method, and no override
        if (!$stmt->isFirstClassCallable()) {
            $names_class = $stmt->class instanceof PhpParser\Node\Name
                && $stmt->class->toLowerString() !== 'static';

            foreach ($stmt->getArgs() as $arg) {
                $arg->value->setAttribute(ArgumentAnalyzer::NON_VIRTUAL_CALL_ATTRIBUTE, $names_class);
            }
        }

        // parent::/self::, and A:: naming a class `$this` is an object of, run the method on `$this`, an object of
        // its class (see InheritedMethodTaints)
        if ($statements_analyzer->data_flow_graph
            && $stmt->class instanceof PhpParser\Node\Name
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

        if ($stmt->class instanceof PhpParser\Node\Name) {
            $class_name_lc = $stmt->class->toLowerString();
            $is_relative_name = in_array($class_name_lc, ['self', 'static', 'parent'], true);

            if (!$is_relative_name) {
                $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameReference(
                    $statements_analyzer,
                    $stmt->class,
                    $context,
                );
            } elseif ($class_name_lc === 'parent') {
                $parent_class = $context->self !== null
                    ? $codebase->classlike_storage_provider->get($context->self)->parent_class
                    : null;

                if ($parent_class === null) {
                    return !IssueBuffer::acceptsOrRecords(
                        new ParentNotFound(
                            'Cannot call method on parent as this class does not extend another',
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $fq_class_name = $codebase->classlike_storage_provider->get(
                    $codebase->classlikes->getUnAliasedName($parent_class),
                )->name;
            } elseif ($context->self !== null) {
                $fq_class_name = $context->self;

                if ($class_name_lc === 'static' && isset($context->vars_in_scope['$this'])) {
                    $lhs_type = $context->vars_in_scope['$this'];
                    $this_atomic = $lhs_type->isSingleAtomic() ? $lhs_type->getSingleAtomic() : null;

                    if ($this_atomic instanceof TNamedObject) {
                        $fq_class_name = $this_atomic->value;
                    }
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

                ArgumentsAnalyzer::analyze(
                    $statements_analyzer,
                    $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
                    null,
                    null,
                    $context,
                );

                return true;
            }

            if (!$is_relative_name) {
                $names_trait = ClassLikeAnalyzer::checkTraitMemberAccess(
                    $statements_analyzer,
                    $fq_class_name,
                    $stmt->class,
                );

                if ($context->self !== null
                    && isset(
                        $codebase->classlike_storage_provider->get($context->self)
                            ->used_traits[strtolower($fq_class_name)],
                    )
                ) {
                    $fq_class_name = $context->self;
                } elseif (!$names_trait) {
                    $class_exists = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                        $statements_analyzer,
                        $fq_class_name,
                        new CodeLocation($statements_analyzer, $stmt->class),
                        $context,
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

                    if (!$class_exists) {
                        self::analyzeCallOfMissingClass($statements_analyzer, $stmt, $context);

                        return $class_exists !== false;
                    }
                }
            }

            if ($codebase->store_node_types && !$context->collect_initializations) {
                $codebase->analyzer->addNodeReference(
                    $statements_analyzer->getFilePath(),
                    $stmt->class,
                    $fq_class_name,
                );
            }

            $lhs_type ??= new Union([new TNamedObject($fq_class_name)]);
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

        $has_existing_method = false;
        $args_analyzed = false;
        $has_missing_class = false;
        $unresolved_lhs_type_parts = [];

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
            $has_existing_method,
            $args_analyzed,
            $template_result,
            $has_missing_class,
            $unresolved_lhs_type_parts,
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

            if ($stmt_type && (!$stmt_type->isNullable() || $stmt_type->ignore_nullable_issues)) {
                $statements_analyzer->node_data->setType(
                    $stmt,
                    Type::combineUnionTypes($stmt_type, Type::getNull()),
                );
            }
        }

        if (!$stmt->isFirstClassCallable() && !$has_existing_method) {
            $args_analyzed = $args_analyzed || ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                null,
                null,
                $context,
                new TemplateResult([], []),
            ) !== false;

            // without the option, a method Psalm can't resolve may write any property, as an abstract method may; a
            // missing method of a class the code names is not called
            if (!$codebase->config->remember_property_assignments_after_call
                && !$context->collect_initializations
                && !($stmt->name instanceof PhpParser\Node\Identifier
                    && $stmt->class instanceof PhpParser\Node\Name
                    && $stmt->class->toLowerString() !== 'static')
            ) {
                $context->removeMutableObjectVars(false, self::getUnresolvedCallCapabilities($codebase, $lhs_type));
            }

            return $args_analyzed;
        }

        // creating a first-class callable runs nothing
        if (!$codebase->config->remember_property_assignments_after_call
            && !$context->collect_initializations
            && !$stmt->isFirstClassCallable()
        ) {
            // a method that cannot write properties or globals leaves every refinement in place, but any method may run
            // on a class without it
            $context->removeMutableObjectVars(
                false,
                (NewAnalyzer::getCalleeCapabilities($stmt) ?? Capabilities::ALL)
                    | ($unresolved_lhs_type_parts !== []
                        ? self::getUnresolvedCallCapabilities($codebase, new Union($unresolved_lhs_type_parts))
                        : Capabilities::NONE),
            );
        }

        if (!$statements_analyzer->node_data->getType($stmt)) {
            $statements_analyzer->node_data->setType($stmt, Type::getMixed());
        }

        if ($statements_analyzer->node_data->getType($stmt)?->isNever()) {
            ThrowAnalyzer::addThrowToTries($codebase, $context, null);
            ClosureAnalyzer::addCapturedByRefTypesAtExit($statements_analyzer, $context);
        }

        return true;
    }

    /**
     * PHP resolves the class first: the arguments of a call of a class that is missing are never evaluated, but where
     * the classes aren't checked the call may well run
     */
    private static function analyzeCallOfMissingClass(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
    ): void {
        self::analyzeMethodName($statements_analyzer, $stmt, $context);

        $args = $stmt->isFirstClassCallable() ? [] : $stmt->getArgs();

        if (!$context->check_classes) {
            ArgumentsAnalyzer::analyze($statements_analyzer, $args, null, null, $context);

            return;
        }

        if (!$statements_analyzer->data_flow_graph) {
            return;
        }

        // not evaluated, but written: the variables its arguments name are used by it
        foreach ((new NodeFinder())->findInstanceOf($args, PhpParser\Node\Expr\Variable::class) as $variable) {
            $variable_type = is_string($variable->name)
                ? $context->vars_in_scope['$' . $variable->name] ?? null
                : null;

            foreach ($variable_type->parent_nodes ?? [] as $parent_node) {
                $statements_analyzer->data_flow_graph->addPath(
                    $parent_node,
                    DataFlowNode::getForVariableUse(),
                    'variable-use',
                );
            }
        }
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
     * The classes that bound a template (`T of A|B`, `T of class-string<A>`, or the `class-string<T>` of `T of A|B`)
     * are the classes the call is made on, as those of a plain type are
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
            if ($lhs_type_part instanceof TTemplateParamClass) {
                $bound_classes = $lhs_type_part->getBoundClasses(
                    $template_type_map[$lhs_type_part->param_name][$lhs_type_part->defining_class] ?? null,
                ) ?? ($lhs_type_part->getEffectiveUnionBound() !== null
                    ? $lhs_type_part->getBoundNamedObjects()
                    : null);

                if ($bound_classes === null) {
                    $expanded[] = $lhs_type_part;

                    continue;
                }

                // what the call returns of the object stays linked to the template, as for a call of an instance
                // method
                foreach ($bound_classes as $bound_class) {
                    $expanded[] = new TTemplateParamClass(
                        $lhs_type_part->param_name,
                        $bound_class->value,
                        $bound_class,
                        $lhs_type_part->defining_class,
                        $lhs_type_part->from_docblock,
                        $lhs_type_part->is_interface,
                        $lhs_type_part->is_enum,
                        narrowed_bounds: [$bound_class],
                    );
                }

                continue;
            }

            if (!$lhs_type_part instanceof TTemplateParam
                || $lhs_type_part->extra_types !== []
                || $lhs_type_part->as->isMixed()
                || $lhs_type_part->as->hasObject()
            ) {
                $expanded[] = $lhs_type_part;

                continue;
            }

            $bounds = self::expandUnionBounds($lhs_type_part->as->getAtomicTypes(), $template_type_map);

            if (count($bounds) === 1
                && ($bounds[0] instanceof TNamedObject || $bounds[0] instanceof TTemplateParam)
            ) {
                $expanded[] = $lhs_type_part;

                continue;
            }

            foreach ($bounds as $bound) {
                // what the call returns of the object stays linked to the template; a class-string is no object of it
                $expanded[] = $bound instanceof TNamedObject
                    ? $bound->addIntersectionType($lhs_type_part->replaceAs(new Union([$bound])))
                    : $bound;
            }
        }

        return $expanded;
    }

    /**
     * What a static call whose method Psalm can't resolve may do: any method of the class may run, which the contract
     * of the class caps
     *
     * @return CapabilitySet
     */
    private static function getUnresolvedCallCapabilities(Codebase $codebase, Union $lhs_type): int
    {
        $capabilities = Capabilities::NONE;

        foreach ($lhs_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TNull) {
                continue;
            }

            if ($atomic instanceof TLiteralClassString) {
                $atomic = new TNamedObject($atomic->value);
            } elseif ($atomic instanceof TClassString && $atomic->as_type !== null) {
                $atomic = $atomic->as_type;
            }

            $capabilities |= MethodCallPurityAnalyzer::getClassContractCapabilities($codebase, $atomic);
        }

        return $capabilities;
    }

    /**
     * Analyses the call on each class it can be made on, with each method its name can be
     *
     * @param array<Atomic> $lhs_type_parts
     * @param list<Atomic> $unresolved_lhs_type_parts the parts without the method, where another one may run
     */
    private static function analyzeAtomicCalls(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        array $lhs_type_parts,
        bool $ignore_nullable_issues,
        bool &$has_existing_method,
        bool &$args_analyzed,
        ?TemplateResult $template_result,
        bool &$has_missing_class,
        array &$unresolved_lhs_type_parts,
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
        $moved_call = false;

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

                if (!$found_method && !$lhs_type_part instanceof TNull) {
                    $unresolved_lhs_type_parts[] = $lhs_type_part;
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
            $statements_analyzer,
            $stmt,
            $targets_if_true_assertions,
            $targets_if_false_assertions,
        );
    }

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
        foreach ([$construct_class_storage->name, ...$construct_class_storage->parent_classes] as $class_name) {
            $ancestor_class_storage = $codebase->classlike_storage_provider->get($class_name);

            if (!$userland_constructor && !$ancestor_class_storage->stubbed) {
                break;
            }

            foreach (ClassAnalyzer::getWithUsedTraits($codebase, $ancestor_class_storage) as $declaring_storage) {
                foreach ($declaring_storage->properties as $property_name => $property_storage) {
                    $context_type = $context->vars_in_scope['$this->' . $property_name] ?? null;
                    if (!$property_storage->is_static
                        && (!$context_type || !$context_type->initialized)
                        && self::isPropertyOf($self_storage, $property_name, $declaring_storage)
                    ) {
                        // the type the class sees, unless the constructor narrowed it before the call
                        $property_type = $context_type?->from_property === true
                            ? $context_type
                            : $property_storage->type ?? Type::getMixed();
                        $context->vars_in_scope['$this->' . $property_name]
                            = $property_type->setProperties([
                                'initialized_class' => $construct_fq_class_name,
                                'initialized' => true,
                            ]);
                    }
                }
            }
        }
    }

    /**
     * Whether `$this->$property_name` of the class is the property $ancestor_storage declares: a redeclaration of a
     * public or protected property is that same property, but one shadowing a private property is another
     *
     * @psalm-mutation-free
     */
    public static function isPropertyOf(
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

    /**
     * `parent::$property::get()` and `parent::$property::set($value)`, in a hook of that property, run the hook
     * of the parent class, or read and write the property where it has none.
     */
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

        // PHP refuses it anywhere but in the same hook of that property, a closure in its body included
        $source = $statements_analyzer->getSource();

        if (!$source instanceof ClosureAnalyzer
            || !str_ends_with(
                (string) $source->getPropertyHookId(),
                '::$' . $property_fetch->name->name . '::' . $hook_name,
            )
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

        PropertyAccessAnalyzer::handleRename(
            $statements_analyzer,
            $property_fetch,
            $codebase->properties->getDeclaringClassForProperty($property_id, $is_get, $statements_analyzer)
                ?? $parent_fq_class_name,
            $property_fetch->name->name,
        );

        $property_type = $codebase->properties->getPropertyType(
            $property_id,
            !$is_get,
            $statements_analyzer,
            $context,
        );
        $property_type = $property_type !== null
            ? self::localizeParentPropertyType(
                $codebase,
                TypeExpander::expandUnion(
                    $codebase,
                    $property_type,
                    $parent_fq_class_name,
                    $context->self,
                    $parent_fq_class_name,
                ),
                $context->self,
                $parent_fq_class_name,
                $property_fetch->name->name,
            )
            : Type::getMixed();

        $hook_storage = new FunctionStorage();
        $hook_storage->cased_name = $property_id . '::' . $hook_name;
        $hook_storage->setParams(
            $is_get ? [] : [new FunctionLikeParameter('value', false, $property_type, is_optional: false)],
        );
        $args = $stmt->getArgs();

        if (ArgumentsAnalyzer::analyze(
            $statements_analyzer,
            $args,
            $hook_storage->params,
            $hook_storage->cased_name,
            $context,
        ) === false) {
            return false;
        }

        ArgumentsAnalyzer::checkArgumentsMatch(
            $statements_analyzer,
            $args,
            $hook_storage->cased_name,
            $hook_storage->params,
            $hook_storage,
            null,
            new TemplateResult([], []),
            new CodeLocation($statements_analyzer, $stmt),
            $context,
        );

        $statements_analyzer->node_data->setType($stmt, $is_get ? $property_type : Type::getVoid());

        return true;
    }

    /**
     * The type of a property of the parent, with what the class passes to its templates (`@extends Box<int>`)
     */
    private static function localizeParentPropertyType(
        Codebase $codebase,
        Union $property_type,
        ?string $fq_class_name,
        string $parent_fq_class_name,
        string $property_name,
    ): Union {
        if ($fq_class_name === null) {
            return $property_type;
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $declaring_class = $codebase->classlike_storage_provider->get($parent_fq_class_name)
            ->declaring_property_ids[$property_name] ?? $parent_fq_class_name;
        $this_type = ClassAnalyzer::getThisObjectType($class_storage, $class_storage->name);

        return AtomicPropertyFetchAnalyzer::localizePropertyType(
            $codebase,
            $property_type,
            // the arguments only matter for a class with templates
            $this_type instanceof TGenericObject
                ? $this_type
                : new TGenericObject($this_type->value, [Type::getMixed()]),
            $class_storage,
            $codebase->classlike_storage_provider->get($declaring_class),
            null,
        );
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

        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        $codebase = $statements_analyzer->codebase;
        $args = $stmt->getArgs();

        $node_location = new CodeLocation($statements_analyzer, $stmt);

        $specialization_location = $method_storage && TaintFlowGraph::isCallSpecialized(
            $taint_flow_graph,
            $codebase,
            $method_storage,
            $node_location,
        ) ? $node_location : null;

        // the return of the body the call runs, keyed like the nodes of its parameters: that of the class the
        // method is analyzed as one of, not the class the call names, which may inherit it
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

            $method_source = InheritedMethodTaints::withMethodSuffix(
                $declaring_method_id ?? $method_id,
                $body_suffix,
                static fn(): DataFlowNode => DataFlowNode::getForMethodReturn(
                    $cased_body_method_id,
                    $method_storage,
                    $specialization_location,
                ),
            );
        }

        $graph->addNode($method_source);

        $conditionally_removed_taints = $method_storage && $template_result
            ? FunctionCallReturnTypeFetcher::getConditionallyRemovedTaints(
                $codebase,
                $method_storage,
                $template_result,
                $args,
            )
            : 0;

        $added_taints = 0;
        $removed_taints = 0;

        if ($context) {
            [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);
        }

        $call_added_taints = 0;
        if ($taint_flow_graph) {
            [$call_added_taints, $call_removed_taints] = $codebase->config->eventDispatcher
                ->getCallTaints($codebase, $cased_method_id, null, null, $node_location);
            $added_taints |= $call_added_taints;
            $removed_taints |= $call_removed_taints;
        }

        if ($conditionally_removed_taints || $added_taints !== 0 || $removed_taints !== 0) {
            $escaped_node = FunctionCallReturnTypeFetcher::addEscapedCallNode(
                $graph,
                $taint_flow_graph,
                (string) $method_id,
                $node_location,
                $method_source,
                $added_taints,
                $conditionally_removed_taints | $removed_taints,
                $call_added_taints,
            );

            $return_type_candidate = $return_type_candidate->addParentNodes([$escaped_node->id => $escaped_node]);
        } else {
            // the closure holds the object of the method it calls (see ClosureReturnTypeProvider)
            if ((string) $method_id !== 'Closure::fromcallable') {
                $return_type_candidate = $return_type_candidate->setParentNodes([]);
            }

            $return_type_candidate = $return_type_candidate->addParentNodes([$method_source->id => $method_source]);
        }

        if (!$taint_flow_graph) {
            return;
        }

        // unlike static::, a class it names (parent::, self::, A::) has the call run that method, and no override
        if ($method_storage
            && (!$stmt->class instanceof PhpParser\Node\Name || $stmt->class->toLowerString() === 'static')
        ) {
            $dispatch_node = MethodCallReturnTypeFetcher::getReturnDispatchNode(
                $statements_analyzer,
                $taint_flow_graph,
                $method_id,
                $method_storage,
                $node_location,
                $args,
            );

            if ($dispatch_node) {
                $return_type_candidate = $return_type_candidate->addParentNodes([$dispatch_node->id => $dispatch_node]);
            }
        }

        // the paths into the node of a call that isn't specialized are those of every call: what this one adds and
        // removes is on the node of its own above
        if ($specialization_location === null) {
            $added_taints = 0;
            $removed_taints = 0;
        }

        if ($method_storage) {
            MethodCallReturnTypeFetcher::taintUsingStorage(
                $codebase,
                $method_id,
                $method_storage,
                $taint_flow_graph,
                $method_source,
            );

            FunctionCallReturnTypeFetcher::taintUsingFlows(
                $method_storage,
                $taint_flow_graph,
                (string) $method_id,
                $args,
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
                $args,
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
                $args,
                $node_location,
                $return_type_candidate,
                $context,
            );

            $return_type_candidate = FunctionCallReturnTypeFetcher::taintDeclaredEffects(
                $statements_analyzer,
                $taint_flow_graph,
                $method_storage,
                $args,
                $cased_method_id,
                $method_id,
                $node_location,
                $specialization_location,
                $return_type_candidate,
            );

            // a method of `$this` called through its class or a parent class (`parent::set()`): the receiver is
            // `$this`, of the class analyzed, whose properties may be kept per instance when its parent's aren't
            if ($context !== null && !$method_storage->is_static && isset($context->vars_in_scope['$this'])) {
                $return_type_candidate = ReceiverPropertyTaints::taintCall(
                    $statements_analyzer,
                    $taint_flow_graph,
                    $method_storage,
                    $args,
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
