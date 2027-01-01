<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\AttributesAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\GuardedClasses;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\AtomicMethodCallAnalysisResult;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\AtomicMethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Internal\Analyzer\Statements\Expression\ThrowAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnusedAssignmentRemover;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\DirectConstructorCall;
use Psalm\Issue\InvalidMethodCall;
use Psalm\Issue\InvalidScope;
use Psalm\Issue\NullReference;
use Psalm\Issue\PossiblyFalseReference;
use Psalm\Issue\PossiblyInvalidMethodCall;
use Psalm\Issue\PossiblyNullReference;
use Psalm\Issue\PossiblyUndefinedMethod;
use Psalm\Issue\TooManyArguments;
use Psalm\Issue\UndefinedInterfaceMethod;
use Psalm\Issue\UndefinedMagicMethod;
use Psalm\Issue\UndefinedMethod;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_keys;
use function array_map;
use function array_merge;
use function array_push;
use function array_reduce;
use function count;
use function explode;
use function implode;
use function in_array;
use function strtolower;

/**
 * @internal
 */
final class MethodCallAnalyzer extends CallAnalyzer
{
    /**
     * @param bool $receiver_analyzed the receiver was analysed already (offsetGet() for `$a[0]`): it is not
     *      evaluated again
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        bool $real_method_call = true,
        ?TemplateResult $template_result = null,
        bool $receiver_analyzed = false,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        NullsafeChainState::reset($stmt);

        if (!self::analyzeReceiverAndName(
            $statements_analyzer,
            $stmt,
            $context,
            !$real_method_call || $receiver_analyzed,
            $receiver_analyzed,
        )) {
            return false;
        }

        // `$object->$name()` with `$name` one of known strings calls each of those methods
        $literal_method_names = self::getLiteralMethodNames($statements_analyzer, $stmt);

        $called_method_names = match (true) {
            $stmt->name instanceof PhpParser\Node\Identifier => [$stmt->name->name],
            $literal_method_names !== null => array_map(
                static fn(PhpParser\Node $name): string => $name instanceof PhpParser\Node\Identifier
                    ? $name->name
                    : "''",
                $literal_method_names,
            ),
            default => null,
        };

        if ($stmt->var instanceof PhpParser\Node\Expr\Variable
            && $stmt->var->name === 'this'
            && !$statements_analyzer->getFQCLN()
            && IssueBuffer::accepts(
                new InvalidScope(
                    'Use of $this in non-class context',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            )
        ) {
            return false;
        }

        self::checkDirectConstructorCall($statements_analyzer, $stmt, $called_method_names ?? []);

        $receiver_state = NullsafeChainState::of($stmt->var);

        $lhs_var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        // looked up even where the receiver has a type: it records the variable as one the conditions refer to
        $scope_type = $lhs_var_id && $context->hasVariable($lhs_var_id)
            ? $context->vars_in_scope[$lhs_var_id]
            : null;

        $class_type = $statements_analyzer->node_data->getType($stmt->var) ?? $scope_type;

        if ($class_type === null) {
            $class_type = Type::getMixed();
            $statements_analyzer->node_data->setType($stmt, $class_type);
        }

        if ($class_type->isNull() || $class_type->isVoid()) {
            IssueBuffer::maybeAdd(
                new NullReference(
                    self::getEmptyReceiverMessage($called_method_names, 'null'),
                    new CodeLocation($statements_analyzer, $stmt->name),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return $stmt->isFirstClassCallable()
                || ArgumentsAnalyzer::analyze($statements_analyzer, $stmt->getArgs(), null, null, $context) !== false;
        }

        self::reportNullOrFalseReceiver(
            $statements_analyzer,
            $stmt,
            $context,
            TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $class_type),
            $receiver_state,
            $called_method_names,
        );

        // A bare type variable minted for a class template resolves to its
        // construction-site shape: the concrete object it stands for is what a
        // method is actually being called on. Only top-level variables resolve —
        // one nested in a generic object (e.g. `Box<`_0>`) stays live so later
        // calls can still constrain it.
        $class_type = TypeVariableResolver::resolveTopLevel($class_type, $codebase);

        $called_type = $class_type;

        // the array of `$decks[0]` or the declared type of `$this->deck` would not be widened with the receiver
        $opened_types = (($scope_type && $stmt->var instanceof PhpParser\Node\Expr\Variable)
                || $stmt->var instanceof PhpParser\Node\Expr\CallLike)
            && $called_method_names !== null
            && !$stmt->isFirstClassCallable()
            ? ReturnTypeVariables::openReceiver($statements_analyzer, $stmt, $class_type, $called_method_names)
            : null;

        if ($opened_types) {
            [$called_type, $class_type] = $opened_types;

            if ($scope_type && $lhs_var_id) {
                $context->vars_in_scope[$lhs_var_id] = $class_type;
            }
        }

        $lhs_types = self::getReceiverAtomicTypes($codebase, $called_type, $called_method_names);

        $result = new AtomicMethodCallAnalysisResult();

        $method_arguments_id = $lhs_var_id && $stmt->name instanceof PhpParser\Node\Identifier
            ? ExpressionIdentifier::getRememberedMethodCallArgumentsId($stmt, $context, $codebase)
            : null;
        $method_var_id = $method_arguments_id !== null && $stmt->name instanceof PhpParser\Node\Identifier
            ? $lhs_var_id . '->' . strtolower($stmt->name->name) . $method_arguments_id
            : null;

        if ($method_var_id !== null && $lhs_var_id !== null && $stmt->name instanceof PhpParser\Node\Identifier) {
            ExpressionIdentifier::recordMethodName(
                $lhs_var_id,
                $stmt->name->name,
                $statements_analyzer->getFilePath(),
            );
        }

        // a memoized call returns what the same call returned before, even if it may change what it returns next
        $memoized_type = $method_var_id !== null ? $context->vars_in_scope[$method_var_id] ?? null : null;

        $possible_new_class_types = self::analyzeAtomicCalls(
            $statements_analyzer,
            $stmt,
            $context,
            $class_type,
            $lhs_types,
            $lhs_var_id,
            $result,
            $template_result,
            $literal_method_names,
        );

        UnusedAssignmentRemover::markCall($statements_analyzer, $context, $stmt, $result->may_have_effect);
        NewAnalyzer::addCalleeCapabilities($stmt, $result->capabilities);

        MethodCallPurityAnalyzer::keepPropertiesNotWrittenForEveryReceiverType(
            $statements_analyzer,
            $stmt,
            $codebase,
            $context,
            $result,
        );

        $unresolved_target_capabilities = $result->unresolved_target_capabilities;

        if (($result->non_existent_class_method_ids || $result->non_existent_interface_method_ids)
            && self::canASubclassHaveTheMissingMethod($codebase, $result)
        ) {
            $unresolved_target_capabilities = Capabilities::ALL;
        }

        // without the option, a call Psalm can't resolve may write any property, as an abstract method may
        if (!$codebase->config->remember_property_assignments_after_call
            && !$context->collect_initializations
            && !$context->inside_type_only_call
            && !$stmt->isFirstClassCallable()
            && $unresolved_target_capabilities !== Capabilities::NONE
        ) {
            // the arguments are evaluated before the method runs
            if (!$result->existent_method_ids) {
                AtomicMethodCallAnalyzer::analyzeArgumentsOnce($statements_analyzer, $stmt, $context, $result);
            }

            $context->removeMutableObjectVars(false, $unresolved_target_capabilities);
        }

        AttributesAnalyzer::analyzeGetAttributesCall($statements_analyzer, $result, $stmt);

        // one missing class is enough for what the call returns to be unknown
        if ($result->has_missing_class) {
            // the call of a method that exists analysed them
            if (!$result->existent_method_ids) {
                AtomicMethodCallAnalyzer::analyzeArgumentsOnce($statements_analyzer, $stmt, $context, $result);
            }

            return false;
        }

        if ($method_var_id !== null) {
            self::memoizeReturnType($codebase, $stmt, $context, $method_var_id, $memoized_type, $result);
        }

        if (count($possible_new_class_types) > 0) {
            $class_type = array_reduce(
                $possible_new_class_types,
                static fn(?Union $type_1, Union $type_2): Union => Type::combineUnionTypes($type_1, $type_2, $codebase),
            );
        }

        // issues from the arguments precede the issues of the call itself
        if ($result->non_existent_magic_method_ids && !$result->existent_method_ids) {
            AtomicMethodCallAnalyzer::analyzeArgumentsOnce($statements_analyzer, $stmt, $context, $result);
        }

        foreach ($result->magic_call_classes as $magic_call_class) {
            $result->return_type = MagicCallTaints::taintCall(
                $statements_analyzer,
                $stmt,
                $magic_call_class,
                '__call',
                $result->return_type,
                $class_type->parent_nodes,
            );

            // the calls of other receiver types may be errors, which end the analysis
            if ($result->return_type !== null) {
                $statements_analyzer->node_data->setType($stmt, $result->return_type);
            }
        }

        if ($result->invalid_method_call_types) {
            self::reportInvalidReceiver(
                $statements_analyzer,
                $stmt,
                $result,
                $result->invalid_method_call_types[0],
                $lhs_var_id,
            );
        }

        if ($context->check_methods && !GuardedClasses::isMethodChecked($context, $stmt->name)) {
            self::reportMissingMethod($statements_analyzer, $stmt, $result);
        }

        $misses_method = $result->non_existent_class_method_ids || $result->non_existent_interface_method_ids;

        // what the call returns is unknown when no type of the receiver has the method, or when a subclass of one that
        // doesn't may have it, and return anything
        if ($misses_method
            && ((!$result->existent_method_ids && !$result->has_mixed_method_call)
                || self::canASubclassHaveTheMissingMethod($codebase, $result))
        ) {
            return true;
        }

        if ($result->too_many_arguments && $result->too_many_arguments_method_ids) {
            $error_method_id = $result->too_many_arguments_method_ids[0];

            IssueBuffer::maybeAdd(
                new TooManyArguments(
                    'Too many arguments for method ' . (string) $error_method_id . ' - saw ' . count($stmt->getArgs()),
                    new CodeLocation($statements_analyzer, $stmt->name),
                    (string) $error_method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $stmt_type = self::getTypeOfCall($codebase, $stmt, $class_type, $result, $receiver_state);

        if ($stmt_type) {
            $statements_analyzer->node_data->setType($stmt, $stmt_type);

            // a method of a receiver that is never is not known: the call is never, but nothing says it exits
            if (ScopeAnalyzer::neverReturns($stmt_type) && !$class_type->isNever()) {
                $context->has_returned = true;
                ThrowAnalyzer::addThrowToTries($codebase, $context, null);
                ClosureAnalyzer::addCapturedByRefTypesAtExit($statements_analyzer, $context);
            }
        }

        if ($codebase->store_node_types
            && !$context->collect_initializations
            && $stmt_type
        ) {
            $codebase->analyzer->addNodeType(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $stmt_type->getId(),
                $stmt,
            );
        }

        if (!$result->existent_method_ids) {
            return AtomicMethodCallAnalyzer::analyzeArgumentsOnce($statements_analyzer, $stmt, $context, $result);
        }

        if ($lhs_var_id && $real_method_call) {
            self::narrowReceiverAfterCall(
                $statements_analyzer,
                $stmt,
                $context,
                $class_type,
                $lhs_var_id,
                $result,
                $result->has_mixed_method_call || $misses_method,
            );
        }

        return true;
    }

    /**
     * `(function () { ... })->call($object)` and `->bindTo($object, $scope)` run the closure in another scope
     */
    private static function bindClosureReceiver(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
    ): void {
        if (!$stmt->name instanceof PhpParser\Node\Identifier || $stmt->isFirstClassCallable()) {
            return;
        }

        $method_name = strtolower($stmt->name->name);

        if ($method_name !== 'call' && $method_name !== 'bindto') {
            return;
        }

        $args = $stmt->getArgs();

        if (array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)) {
            return;
        }

        $args = ArgumentsAnalyzer::getCallMapArgs('closure::' . $method_name, $args);

        if ($method_name === 'call' && isset($args[0])) {
            ClosureAnalyzer::bindToCall($statements_analyzer, $context, $stmt->var, $args[0]->value, null);
        } elseif ($method_name === 'bindto' && isset($args[0], $args[1])) {
            ClosureAnalyzer::bindToCall($statements_analyzer, $context, $stmt->var, $args[0]->value, $args[1]->value);
        }
    }

    /**
     * @param bool $may_have_type whether the receiver is not evaluated again when it has a type
     * @param bool $receiver_analyzed see analyze()
     */
    private static function analyzeReceiverAndName(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        bool $may_have_type,
        bool $receiver_analyzed,
    ): bool {
        $was_inside_call = $context->inside_call;

        $context->inside_call = true;

        $existing_stmt_var_type = $may_have_type ? $statements_analyzer->node_data->getType($stmt->var) : null;

        if ($existing_stmt_var_type) {
            // the call uses its receiver, which may have been analysed only as the target of an assignment
            // (offsetSet() for `$a[] = $v`)
            if ($receiver_analyzed && $statements_analyzer->data_flow_graph) {
                foreach ($existing_stmt_var_type->parent_nodes as $parent_node) {
                    $statements_analyzer->data_flow_graph->addPath(
                        $parent_node,
                        DataFlowNode::getForVariableUse(),
                        'use-inside-call',
                    );
                }
            }
        } else {
            self::bindClosureReceiver($statements_analyzer, $stmt, $context);

            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->var, $context) === false) {
                $context->inside_call = $was_inside_call;

                return false;
            }
        }

        if (!$stmt->name instanceof PhpParser\Node\Identifier) {
            $context->inside_call = true;
            // the name is read even in isset mode
            $was_inside_isset = $context->inside_isset;
            $context->inside_isset = false;

            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->name, $context) === false) {
                $context->inside_call = $was_inside_call;
                $context->inside_isset = $was_inside_isset;

                return false;
            }

            $context->inside_isset = $was_inside_isset;

            self::addMethodNameSink($statements_analyzer, $stmt, $stmt->name, $context);
        }

        $context->inside_call = $was_inside_call;

        return true;
    }

    private static function getTypeOfCall(
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        Union $class_type,
        AtomicMethodCallAnalysisResult $result,
        NullsafeChainState $receiver_state,
    ): ?Union {
        $stmt_type = $result->return_type;

        // `$a?->b->c()` short-circuits the whole chain, so null from the nullsafe hop survives the call
        if ($receiver_state !== NullsafeChainState::None
            && TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $class_type)->isNullable()
        ) {
            $receiver_state->afterLink($stmt_type)->markOn($stmt);

            if ($stmt_type && (!$stmt_type->isNullable() || $stmt_type->ignore_nullable_issues)) {
                $stmt_type = Type::combineUnionTypes($stmt_type, Type::getNull());
            }
        }

        if ($result->returns_by_ref && !$result->returns_by_value) {
            $stmt_type = ($stmt_type ?? Type::getMixed())->setByRef(true);
        } elseif ($stmt_type?->by_ref) {
            // a method of another receiver returns a value, whatever the return type of the first one says
            $stmt_type = $stmt_type->setByRef(false);
        }

        return $stmt_type;
    }

    /**
     * The types the method is called on, with the class that has it first in an intersection
     *
     * @param list<string>|null $called_method_names
     * @return array<Atomic>
     */
    private static function getReceiverAtomicTypes(
        Codebase $codebase,
        Union $class_type,
        ?array $called_method_names,
    ): array {
        $lhs_types = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $class_type)->getAtomicTypes();

        foreach ($lhs_types as $k => $lhs_type_part) {
            if ($lhs_type_part instanceof TConditional) {
                $lhs_types = array_merge(
                    $lhs_types,
                    $lhs_type_part->if_type->getAtomicTypes(),
                    $lhs_type_part->else_type->getAtomicTypes(),
                );
                unset($lhs_types[$k]);
            } elseif ($lhs_type_part instanceof TNamedObject) {
                $lhs_types[$k] = ClassLikeAnalyzer::putExistingClassFirst(
                    $codebase,
                    $lhs_type_part,
                    static fn(ClassLikeStorage $storage): bool => $called_method_names === null
                        || array_all(
                            $called_method_names,
                            static fn(string $name): bool => ClassLikeAnalyzer::declaresMethod($storage, $name),
                        ),
                );
            }
        }

        return $lhs_types;
    }

    private static function memoizeReturnType(
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        string $method_var_id,
        ?Union $memoized_type,
        AtomicMethodCallAnalysisResult $result,
    ): void {
        $can_memoize = $result->can_memoize && !$result->has_unmemoizable_call;

        // only a call that can be memoized is remembered with its arguments
        if (($stmt->args !== [] || !$codebase->config->memoize_method_calls) && !$can_memoize) {
            return;
        }

        // the call itself may have made the context forget it
        $known_type = $context->vars_in_scope[$method_var_id] ?? $memoized_type;

        if ($known_type !== null && $result->return_type !== null) {
            if ($stmt->args !== []) {
                // the arguments may have been narrowed since: the call returns what both types allow, and its data
                // flows from the arguments as they are now
                $known_type = (Type::intersectUnionTypes($known_type, $result->return_type, $codebase) ?? $known_type)
                    ->setProperties(['has_mutations' => $known_type->has_mutations])
                    ->setParentNodes($result->return_type->parent_nodes);
            } elseif ($known_type->parent_nodes === []) {
                // an assertion on the call (`@psalm-assert-if-true T $this->first()`) gives its type, not its flows
                $known_type = $known_type->setParentNodes($result->return_type->parent_nodes);
            }
        }

        if ($known_type !== null) {
            $result->return_type = $known_type;
            $context->vars_in_scope[$method_var_id] = $known_type;
        } elseif ($result->return_type !== null) {
            // forgotten by calls that may mutate the receiver, unless the class is immutable
            $context->vars_in_scope[$method_var_id] = $result->return_type->setProperties([
                'has_mutations' => !$can_memoize || $result->memoized_result_has_mutations,
            ]);
        }

        if ($can_memoize) {
            $stmt->setAttribute('memoizable', true);
        }
    }

    /**
     * @param bool $keep_docblock_types whether the call doesn't tell that the other types are the ones the docblock
     *      gives: that of a template, or a class without the method
     */
    private static function narrowReceiverAfterCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        Union $class_type,
        string $lhs_var_id,
        AtomicMethodCallAnalysisResult $result,
        bool $keep_docblock_types,
    ): void {
        // null and false have no method, so any further calls must have worked on the other types
        if (!$class_type->isMixed()
            && !$result->invalid_method_call_types
            && ($class_type->isNullable()
                || $class_type->isFalsable()
                || ($class_type->from_docblock && !$keep_docblock_types))
            // what an argument writes into the receiver's variable (`$h->foo($h = null)`) is not the object the method
            // was called on
            && !FormulaGenerator::argumentsMayReassign(
                $stmt,
                $lhs_var_id,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
                $statements_analyzer->node_data,
            )
        ) {
            // narrowed, not written: the enclosing scopes keep their clauses about it
            $context->clauses = Context::filterClauses(
                $lhs_var_id,
                $context->clauses,
                null,
                $statements_analyzer,
                value_changed: false,
            );

            $context->vars_in_scope[$lhs_var_id] = self::getReceiverTypeAfterCall(
                $class_type,
                $statements_analyzer->codebase,
                $keep_docblock_types,
            );
        }
    }

    /**
     * @param list<string> $called_method_names
     */
    private static function checkDirectConstructorCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        array $called_method_names,
    ): void {
        if (!array_any($called_method_names, static fn(string $name): bool => strtolower($name) === '__construct')) {
            return;
        }

        $source = $statements_analyzer->getSource();

        // a lazy ghost initializer constructs the object it is given
        if ($stmt->var instanceof PhpParser\Node\Expr\Variable
            && $source instanceof ClosureAnalyzer
            && $source->getInitializedObjectParam() === $stmt->var->name
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new DirectConstructorCall(
                'Constructors should not be called directly',
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * @param list<string>|null $called_method_names
     */
    private static function reportNullOrFalseReceiver(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        Union $receiver_type,
        NullsafeChainState $receiver_state,
        ?array $called_method_names,
    ): void {
        if ($receiver_type->isNullable()
            && !$receiver_type->ignore_nullable_issues
            && !($context->inside_isset && in_array('offsetGet', $called_method_names ?? [], true))
            && !$receiver_state->isNullOnlyByShortCircuit()
        ) {
            IssueBuffer::maybeAdd(
                new PossiblyNullReference(
                    self::getEmptyReceiverMessage($called_method_names, 'possibly null'),
                    new CodeLocation($statements_analyzer, $stmt->name),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($receiver_type->isFalsable() && !$receiver_type->ignore_falsable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyFalseReference(
                    self::getEmptyReceiverMessage($called_method_names, 'possibly false'),
                    new CodeLocation($statements_analyzer, $stmt->name),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * @param list<string>|null $called_method_names null when the name is not known
     * @psalm-pure
     */
    private static function getEmptyReceiverMessage(?array $called_method_names, string $value): string
    {
        return 'Cannot call method '
            . ($called_method_names !== null ? implode('|', $called_method_names) . ' ' : '')
            . 'on ' . $value . ' value';
    }

    private static function reportInvalidReceiver(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        AtomicMethodCallAnalysisResult $result,
        string $invalid_type,
        ?string $lhs_var_id,
    ): void {
        $receiver = $invalid_type . ' variable '
            . ExpressionIdentifier::getNameForMessage(
                NullsafeAnalyzer::getDisplayName($lhs_var_id, $statements_analyzer->getFilePath()),
                $stmt->var,
            );
        $code_location = new CodeLocation($statements_analyzer, $stmt->name);

        IssueBuffer::maybeAdd(
            $result->has_valid_method_call_type || $result->has_mixed_method_call
                ? new PossiblyInvalidMethodCall('Cannot call method on possible ' . $receiver, $code_location)
                : new InvalidMethodCall('Cannot call method on ' . $receiver, $code_location),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Reports the first method that a type of the receiver doesn't have
     */
    private static function reportMissingMethod(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        AtomicMethodCallAnalysisResult $result,
    ): void {
        if ($result->non_existent_magic_method_ids) {
            $method_id = $result->non_existent_magic_method_ids[0];

            IssueBuffer::maybeAdd(
                new UndefinedMagicMethod(
                    'Magic method ' . $method_id . ' does not exist',
                    new CodeLocation($statements_analyzer, $stmt->name),
                    $method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $method_id = $result->non_existent_class_method_ids[0]
            ?? $result->non_existent_interface_method_ids[0]
            ?? null;

        if ($method_id === null) {
            return;
        }

        $message = 'Method ' . $method_id . ' does not exist';
        $code_location = new CodeLocation($statements_analyzer, $stmt->name);

        IssueBuffer::maybeAdd(
            match (true) {
                $result->existent_method_ids || $result->has_mixed_method_call
                    => new PossiblyUndefinedMethod($message, $code_location, $method_id),
                $result->non_existent_class_method_ids !== []
                    => new UndefinedMethod($message, $code_location, $method_id),
                default => new UndefinedInterfaceMethod($message, $code_location, $method_id),
            },
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Whether an object of a type of the receiver that doesn't have the method can be of a subclass that has it
     *
     * @psalm-capabilities read-props
     */
    private static function canASubclassHaveTheMissingMethod(
        Codebase $codebase,
        AtomicMethodCallAnalysisResult $result,
    ): bool {
        return $result->non_existent_interface_method_ids !== []
            || array_any(
                $result->non_existent_class_method_ids,
                static function (string $method_id) use ($codebase): bool {
                    $class_name = explode('::', $method_id)[0];

                    return !$codebase->classlike_storage_provider->has($class_name)
                        || !$codebase->classlike_storage_provider->get($class_name)->final;
                },
            );
    }

    /**
     * The types of the receiver a method can be called on
     */
    private static function getReceiverTypeAfterCall(
        Union $class_type,
        Codebase $codebase,
        bool $keep_docblock_types,
    ): Union {
        // the method call may have written a bare type variable back into
        // scope; resolve it again so the narrowed type keeps a concrete
        // object
        $class_type = self::withoutNullAndFalse(TypeVariableResolver::resolveTopLevel($class_type, $codebase));

        if ($keep_docblock_types) {
            return $class_type;
        }

        $class_type = $class_type->getBuilder()->setTypes(array_map(
            static fn(Atomic $type): Atomic => $type->setFromDocblock(false),
            $class_type->getAtomicTypes(),
        ));
        $class_type->from_docblock = false;
        $class_type->kind_from_docblock = false;

        return $class_type->freeze();
    }

    /**
     * @psalm-pure
     */
    private static function withoutNullAndFalse(Union $type): Union
    {
        $types = [];

        foreach ($type->getAtomicTypes() as $key => $atomic_type) {
            if ($atomic_type instanceof TNull || $atomic_type instanceof TFalse || $atomic_type instanceof TVoid) {
                continue;
            }

            $types[$key] = $atomic_type instanceof TTemplateParam
                ? $atomic_type->replaceAs(self::withoutNullAndFalse($atomic_type->as))
                : $atomic_type;
        }

        return $types && $types !== $type->getAtomicTypes() ? $type->setTypes($types) : $type;
    }

    /**
     * Analyses the call on each type of the receiver, with each method its name can be
     *
     * @param array<Atomic> $lhs_types
     * @param non-empty-list<PhpParser\Node\Identifier|PhpParser\Node\Expr>|null $literal_method_names
     * @param non-falsy-string|null $lhs_var_id
     * @return list<Union> the types the receiver may have after the call
     */
    private static function analyzeAtomicCalls(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        Union $class_type,
        array $lhs_types,
        ?string $lhs_var_id,
        AtomicMethodCallAnalysisResult $result,
        ?TemplateResult $template_result,
        ?array $literal_method_names,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $name = $stmt->name;
        $calls = [];
        $call_count = 0;
        $receivers = [];

        // `static` in what the call on a type of the bound returns is the whole template
        foreach ($lhs_types as $lhs_type_part) {
            foreach (AtomicMethodCallAnalyzer::splitUnionBounds($lhs_type_part) as $receiver_type) {
                $receivers[] = [$receiver_type, $lhs_type_part];
            }
        }

        foreach ($receivers as [$lhs_type_part, $static_type]) {
            // the method name matters only on an object whose methods are known
            $method_names = $literal_method_names !== null
                && ($lhs_type_part instanceof TNamedObject
                    || $lhs_type_part instanceof TTemplateParam
                    || $lhs_type_part instanceof TObjectWithProperties
                    || $lhs_type_part instanceof TCallableObject)
                ? $literal_method_names
                : [$name];

            $calls[] = [$lhs_type_part, $static_type, $method_names];
            $call_count += count($method_names);
        }

        // a call of one of several methods asserts only what each method it can run asserts
        $targets_if_true_assertions = [];
        $targets_if_false_assertions = [];

        // `$r instanceof A ? 'a' : 'b'` names a method of each receiver: a method is missing when its receiver has
        // none of the methods, or when no receiver has it
        $correlated = $literal_method_names !== null && count($literal_method_names) > 1 && count($receivers) > 1;
        $receivers_with_a_method = [];
        $names_of_a_method = [];
        $correlated_misses = [];

        $possible_new_class_types = [];

        $union_receiver_assertions = UnionReceiverAssertions::startCall($stmt, $context, $call_count);

        $targets_vars = CallTargetsVars::startCall($context, $call_count);
        $result->targets_vars = $targets_vars;

        foreach ($calls as $receiver => [$lhs_type_part, $static_type, $method_names]) {
            foreach ($method_names as $method_name) {
                $targets_vars?->startTarget($context);
                $arguments_analyzed_before = $result->arguments_analyzed;

                $aside = $result->startTarget();

                $union_receiver_assertions?->startReceiver();

                $stmt->name = $method_name;

                try {
                    AtomicMethodCallAnalyzer::analyze(
                        $statements_analyzer,
                        $stmt,
                        $codebase,
                        $context,
                        $class_type,
                        $lhs_type_part,
                        $static_type instanceof TNamedObject || $static_type instanceof TTemplateParam
                            ? $static_type
                            : null,
                        false,
                        $lhs_var_id,
                        $result,
                        $template_result,
                    );
                } finally {
                    $stmt->name = $name;
                }

                // a receiver without the method (null, false, a missing method) never returns
                $found_method = $result->existent_method_ids || $result->has_mixed_method_call;

                // nor does one whose method never returns
                $returns = $found_method
                    && ($call_count < 2
                        || $result->has_mixed_method_call
                        || !UnionReceiverAssertions::neverReturn(
                            $codebase,
                            array_keys($result->existent_method_ids),
                        ));

                if ($returns) {
                    $union_receiver_assertions?->endReceiver();
                }

                $correlated_call = $correlated && $method_name instanceof PhpParser\Node\Identifier;

                if ($correlated_call) {
                    if ($found_method) {
                        $receivers_with_a_method[$receiver] = true;
                        $names_of_a_method[$method_name->toLowerString()] = true;
                    }

                    $correlated_misses[] = [
                        $receiver,
                        $method_name->toLowerString(),
                        $result->non_existent_class_method_ids,
                        $result->non_existent_interface_method_ids,
                        $result->non_existent_magic_method_ids,
                    ];
                }

                // the object of a template may have more methods than its bound
                if (AtomicMethodCallAnalyzer::isTemplateOrIntersectsOne($lhs_type_part)) {
                    $result->has_mixed_method_call = true;
                }

                // a correlated call's missing methods are reported once every receiver is known
                $result->endTarget($aside, $correlated_call);

                $targets_vars?->endTarget(
                    $context,
                    $returns,
                    !$arguments_analyzed_before && $result->arguments_analyzed,
                );

                if ($call_count > 1) {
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

            $possible_new_class_type = $lhs_var_id !== null ? $context->vars_in_scope[$lhs_var_id] ?? null : null;

            if ($possible_new_class_type !== null && !$possible_new_class_type->equals($class_type)) {
                $possible_new_class_types[] = $possible_new_class_type;
            }
        }

        $targets_vars?->endCall($context, $codebase);
        $result->targets_vars = null;

        $union_receiver_assertions?->endCall($context, $codebase);

        self::setCommonAssertions(
            $statements_analyzer,
            $stmt,
            $targets_if_true_assertions,
            $targets_if_false_assertions,
        );

        foreach ($correlated_misses as [$receiver, $method_name_lc, $class_ids, $interface_ids, $magic_ids]) {
            if (isset($receivers_with_a_method[$receiver], $names_of_a_method[$method_name_lc])) {
                continue;
            }

            array_push($result->non_existent_class_method_ids, ...$class_ids);
            array_push($result->non_existent_interface_method_ids, ...$interface_ids);
            array_push($result->non_existent_magic_method_ids, ...$magic_ids);
        }

        return $possible_new_class_types;
    }
}
