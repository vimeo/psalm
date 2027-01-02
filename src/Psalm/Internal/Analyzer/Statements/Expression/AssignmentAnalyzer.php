<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Comment\Doc;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\PropertyFetch;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\ForeachAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\StaticPropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ReturnsThisAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\StaticPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Codebase\CanonicalPaths;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\DatabaseTaints;
use Psalm\Internal\Codebase\DynamicPropertyTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\Codebase\TaintValidations;
use Psalm\Internal\Codebase\UrlHosts;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\ReferenceConstraint;
use Psalm\Internal\Scanner\VarDocblockComment;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\SimpleAssertionReconciler;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\AssignmentToVoid;
use Psalm\Issue\ImpureByReferenceAssignment;
use Psalm\Issue\ImpureGlobalVariable;
use Psalm\Issue\ImpurePropertyAssignment;
use Psalm\Issue\InvalidArrayAccess;
use Psalm\Issue\InvalidArrayOffset;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\InvalidScope;
use Psalm\Issue\LoopInvalidation;
use Psalm\Issue\MixedArrayAccess;
use Psalm\Issue\MixedAssignment;
use Psalm\Issue\NoValue;
use Psalm\Issue\NoValueGivenDocblockType;
use Psalm\Issue\NullArgument;
use Psalm\Issue\NullReference;
use Psalm\Issue\ParseError;
use Psalm\Issue\PossiblyInvalidArrayAccess;
use Psalm\Issue\PossiblyInvalidArrayOffset;
use Psalm\Issue\PossiblyInvalidPropertyAssignmentValue;
use Psalm\Issue\PossiblyNullArrayAccess;
use Psalm\Issue\PossiblyUndefinedArrayOffset;
use Psalm\Issue\PossiblyUndefinedIntArrayOffset;
use Psalm\Issue\PossiblyUndefinedStringArrayOffset;
use Psalm\Issue\ReferenceConstraintViolation;
use Psalm\Issue\ReferenceReusedFromConfusingScope;
use Psalm\Issue\UnnecessaryVarAnnotation;
use Psalm\Issue\UnsupportedPropertyReferenceUsage;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualBitwiseAnd;
use Psalm\Node\Expr\BinaryOp\VirtualBitwiseOr;
use Psalm\Node\Expr\BinaryOp\VirtualBitwiseXor;
use Psalm\Node\Expr\BinaryOp\VirtualCoalesce;
use Psalm\Node\Expr\BinaryOp\VirtualConcat;
use Psalm\Node\Expr\BinaryOp\VirtualDiv;
use Psalm\Node\Expr\BinaryOp\VirtualMinus;
use Psalm\Node\Expr\BinaryOp\VirtualMod;
use Psalm\Node\Expr\BinaryOp\VirtualMul;
use Psalm\Node\Expr\BinaryOp\VirtualPlus;
use Psalm\Node\Expr\BinaryOp\VirtualPow;
use Psalm\Node\Expr\BinaryOp\VirtualShiftLeft;
use Psalm\Node\Expr\BinaryOp\VirtualShiftRight;
use Psalm\Node\Expr\VirtualArrayDimFetch;
use Psalm\Node\Expr\VirtualAssign;
use Psalm\Node\Scalar\VirtualInt;
use Psalm\Node\Scalar\VirtualString;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_diff_key;
use function array_filter;
use function array_map;
use function array_pop;
use function array_push;
use function array_shift;
use function array_values;
use function count;
use function end;
use function implode;
use function is_int;
use function is_string;
use function preg_match;
use function reset;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class AssignmentAnalyzer
{
    /**
     * Set on the key of a destructured foreach value when the loop may change it: the destructuring is analysed once,
     * before the loop, so the key's type then is not the key of every iteration
     */
    public const CHANGED_BY_LOOP_ATTRIBUTE = 'changedByLoop';

    /**
     * What a variable doesn't keep of the property its value was read from
     */
    private const NOT_FROM_A_PROPERTY = [
        'from_property' => false,
        'from_static_property' => false,
        'ignore_isset' => false,
    ];

    /**
     * Whether we don't know where the data assigned to a target goes: it isn't a variable, an item of one or a
     * superglobal
     *
     * @psalm-capabilities read-props
     */
    private static function isGeneralUseTarget(PhpParser\Node\Expr $assign_var): bool
    {
        while ($assign_var instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $assign_var = $assign_var->var;
        }

        return !$assign_var instanceof PhpParser\Node\Expr\Variable
            || (is_string($assign_var->name) && VariableFetchAnalyzer::isSuperGlobal('$' . $assign_var->name));
    }

    /**
     * The type of a variable a closure calls itself through (`$f = function () use (&$f) { $f(); }`): its own signature
     */
    private static function getRecursiveClosureType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Closure $closure,
        Context $context,
    ): Union {
        $closure_id = strtolower($statements_analyzer->getFilePath())
            . ':' . $closure->getLine()
            . ':' . (int) $closure->getAttribute('startFilePos')
            . ':-:closure';

        try {
            $storage = $statements_analyzer->codebase->getClosureStorage(
                $statements_analyzer->getFilePath(),
                $closure_id,
            );
        } catch (UnexpectedValueException) {
            return Type::getClosure();
        }

        $codebase = $statements_analyzer->codebase;

        // the self of the parameters, which a trait leaves open, is the class of the code that calls the closure
        $params = array_map(
            static fn(FunctionLikeParameter $param): FunctionLikeParameter => $param->type
                ? $param->setType(TypeExpander::expandUnion(
                    $codebase,
                    $param->type,
                    $context->self,
                    $context->self,
                    null,
                ))
                : $param,
            $storage->params,
        );

        return new Union([CallableTemplates::bind(
            $codebase,
            new TClosure($params, $storage->return_type, $storage->capabilities),
            $storage,
        )]);
    }

    /**
     * The capabilities writing a variable needs on top of a local write, for what the variable
     * may be shared with: a superglobal or a `global` variable, a variable captured by reference
     * from an enclosing scope, or a reference into another scope (a by-reference parameter).
     *
     * @return CapabilitySet
     * @psalm-mutation-free
     */
    public static function getExternalWriteCapabilities(Context $context, string $var_id): int
    {
        if (VariableFetchAnalyzer::isSuperGlobal($var_id) || isset($context->referenced_globals[$var_id])) {
            return Capabilities::WRITE_GLOBALS;
        }

        if (isset($context->captured_by_ref[$var_id])) {
            return Capabilities::WRITE_THIS_PROPS | $context->captured_by_ref[$var_id];
        }

        if (isset($context->vars_in_scope[$var_id]) && $context->vars_in_scope[$var_id]->by_ref) {
            return Capabilities::WRITE_REFS;
        }

        if ($context->references_to_external_scope[$var_id] ?? false) {
            // `global $x`, or a reference into another scope
            return isset($context->vars_in_scope[$var_id]) && $context->vars_in_scope[$var_id]->from_global_state
                ? Capabilities::WRITE_GLOBALS
                : Capabilities::WRITE_REFS;
        }

        return Capabilities::NONE;
    }

    /**
     * Binds $item to what $rhs_var_id holds, in the array it is an item of
     */
    private static function bindItemToReference(
        StatementsAnalyzer $statements_analyzer,
        ArrayDimFetch $item,
        string $lhs_var_id,
        string $rhs_var_id,
        Context $context,
    ): void {
        // the binding puts the item in the array, and replaces what the item was bound to before without writing it
        unset($context->vars_in_scope[$lhs_var_id]);

        $referenced_type = $context->vars_in_scope[$rhs_var_id];

        ArrayAssignmentAnalyzer::updateArrayType(
            $statements_analyzer,
            $item,
            null,
            $referenced_type,
            $context,
        );

        // an item of the same array, which the write of an item of unknown key forgets, still holds its value
        $context->vars_in_scope[$rhs_var_id] ??= $referenced_type;

        // what is written through the item can't be tracked
        self::markReferencedLocationAsUsed($statements_analyzer, $item, $context);
    }

    /**
     * What is written through a reference to the location, or to the array holding it, can't be tracked
     */
    public static function markReferencedLocationAsUsed(
        StatementsAnalyzer $statements_analyzer,
        Expr $location,
        Context $context,
    ): void {
        $root_var = $location;
        while ($root_var instanceof ArrayDimFetch) {
            $root_var = $root_var->var;
        }

        $root_var_id = ExpressionIdentifier::getExtendedVarId(
            $root_var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($root_var_id !== null
            && isset($context->vars_in_scope[$root_var_id])
            && ($variable_use_graph = $statements_analyzer->variable_use_graph)
        ) {
            foreach ($context->vars_in_scope[$root_var_id]->parent_nodes as $parent_node) {
                $variable_use_graph->addPath($parent_node, DataFlowNode::getForVariableUse(), 'variable-use');
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    private static function isPropertyOrItemOfOne(Expr $expr): bool
    {
        while ($expr instanceof ArrayDimFetch) {
            $expr = $expr->var;
        }

        return $expr instanceof PropertyFetch || $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch;
    }

    /**
     * An array or an object that can't be tracked holds a reference to the variable: what is assigned later to it, or
     * to a variable bound to it, is read there
     */
    public static function markReadThroughReference(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
    ): void {
        foreach ([$var_id, ...$context->getVarsPossiblyBoundWith($var_id)] as $bound_var_id) {
            $statements_analyzer->markCapturedByReference($bound_var_id, true);
        }
    }

    /**
     * What is written through a reference to a property, or to an item of one, has to be of the type of the property
     */
    private static function constrainReferenceToProperty(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\AssignRef $stmt,
        string $lhs_var_id,
        string $rhs_var_id,
        bool $rhs_was_set,
        bool $rhs_possibly_undefined,
        Context $context,
    ): void {
        $property_fetch = $stmt->expr;
        while ($property_fetch instanceof ArrayDimFetch) {
            $property_fetch = $property_fetch->var;
        }

        if ($property_fetch instanceof PropertyFetch
            || $property_fetch instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            $property_ids = [];
            // only a write to a variable checks its reference constraint
            $referenced_type = $stmt->var instanceof PhpParser\Node\Expr\Variable
                ? self::getReferencedPropertyType(
                    $statements_analyzer,
                    $stmt->expr,
                    $context,
                    $property_ids,
                )
                : null;

            if ($referenced_type === null) {
                IssueBuffer::maybeAdd(
                    new UnsupportedPropertyReferenceUsage(
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } else {
                $codebase = $statements_analyzer->codebase;

                if ($stmt->expr instanceof ArrayDimFetch) {
                    self::makeReferencedArrayNonNull($statements_analyzer, $stmt->expr, $context, true);
                }

                // binding the reference needs to be able to write the property
                foreach ($property_ids as $property_id) {
                    if ($codebase->properties->getStorage($property_id)->hasAsymmetricVisibility()) {
                        ClassLikeAnalyzer::checkPropertyVisibility(
                            $property_id,
                            $context,
                            $statements_analyzer,
                            new CodeLocation($statements_analyzer, $stmt->expr),
                            $statements_analyzer->getSuppressedIssues(),
                            true,
                            true,
                        );
                    }
                }

                // what is written through the reference is written to the property
                if (!$referenced_type->hasMixed()) {
                    $context->byref_constraints[$lhs_var_id] = new ReferenceConstraint(
                        $referenced_type,
                        false,
                        [$rhs_var_id],
                        $referenced_type,
                    );
                }

                // binding creates the item as null when it is not set (the reference's type only gets null above
                // for an item known to be possibly unset, or of unknown key in a condition)
                if ($stmt->expr instanceof ArrayDimFetch
                    && ($rhs_possibly_undefined
                        || (!$rhs_was_set && !self::getOffsetSetState($statements_analyzer, $stmt->expr)))
                ) {
                    if (!$referenced_type->isNullable() && !$referenced_type->hasMixed()) {
                        IssueBuffer::maybeAdd(
                            new PossiblyInvalidPropertyAssignmentValue(
                                'Binding a reference to '
                                    . NullsafeAnalyzer::getDisplayName($rhs_var_id, $statements_analyzer->getFilePath())
                                    . ' creates it as null when it is not set,'
                                    . ' but it is declared as ' . $referenced_type->getId(),
                                new CodeLocation($statements_analyzer, $stmt),
                                $property_ids[0] ?? $rhs_var_id,
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }
            }
        } elseif (isset($context->byref_constraints[$rhs_var_id])) {
            // bound to what the other variable is bound to
            $context->byref_constraints[$lhs_var_id] = $context->byref_constraints[$rhs_var_id];
        }
    }

    /**
     * What Context::$references_to_external_scope holds for a reference to $expr, null when it holds nothing
     */
    private static function isReferencedExprExternal(
        StatementsAnalyzer $statements_analyzer,
        Expr $expr,
        string $var_id,
        Context $context,
    ): ?bool {
        // TODO handle items and properties differently so they are detected as unused if what holds them is unused?
        if ($expr instanceof PropertyFetch) {
            return true;
        }

        $is_external = $context->references_to_external_scope[$var_id] ?? null;

        return $expr instanceof ArrayDimFetch
            ? $is_external === true || self::isItemExternal($statements_analyzer, $expr->var, $context)
            : $is_external;
    }

    /**
     * Whether writing an item of $container, an array or an object, writes more than local variables
     */
    public static function isItemExternal(
        StatementsAnalyzer $statements_analyzer,
        Expr $container,
        Context $context,
    ): bool {
        while (true) {
            $container_type = $statements_analyzer->node_data->getType($container);

            if ($container_type === null || $container_type->hasMixed() || $container_type->hasObjectType()) {
                return true;
            }

            if (!$container instanceof ArrayDimFetch) {
                break;
            }

            // the item may be bound to an external reference
            $container_id = ExpressionIdentifier::getExtendedVarId(
                $container,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($container_id !== null && ($context->references_to_external_scope[$container_id] ?? false)) {
                return true;
            }

            $container = $container->var;
        }

        return !$container instanceof PhpParser\Node\Expr\Variable
            || !is_string($container->name)
            || self::getExternalWriteCapabilities($context, '$' . $container->name) !== Capabilities::NONE
            // bound to a static property
            || str_contains($context->references_in_scope['$' . $container->name] ?? '', '::');
    }

    /**
     * Charges writing the variable $root_expr, or an element of the array it holds, for what it may be shared with (see
     * getExternalWriteCapabilities()). Assigning a by-reference parameter itself is charged by analyze()
     */
    public static function chargeRootWrite(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\Variable $root_expr,
        string $root_name,
        bool $is_element,
    ): void {
        $root_var_name = '$' . $root_name;
        $root_type = $context->vars_in_scope[$root_var_name] ?? null;
        // assigning a by-reference parameter is charged by analyze()
        $is_external_reference = ($context->references_to_external_scope[$root_var_name] ?? false)
            && !$root_type?->by_ref;

        if (VariableFetchAnalyzer::isSuperGlobal($root_var_name)) {
            $statements_analyzer->signalMutation(
                Capabilities::WRITE_GLOBALS,
                $context,
                'superglobal ' . $root_var_name,
                ImpureGlobalVariable::class,
                $root_expr,
            );
        } elseif (isset($context->captured_by_ref[$root_var_name])) {
            // `use (&$x)`: the closure writes state it shares with the enclosing scope, like
            // a property of its own, plus whatever the enclosing scope needs to write it
            $closure = $statements_analyzer->getSource();

            if ($closure instanceof ClosureAnalyzer) {
                $closure->captured_by_ref_writes[$root_var_name] = true;
                $closure->signalling_by_ref_capture = true;
            }

            $statements_analyzer->signalMutation(
                Capabilities::WRITE_THIS_PROPS | $context->captured_by_ref[$root_var_name],
                $context,
                'variable ' . $root_var_name . ' captured by reference',
                ImpureByReferenceAssignment::class,
                $root_expr,
            );

            if ($closure instanceof ClosureAnalyzer) {
                $closure->signalling_by_ref_capture = false;
            }
        } elseif (isset($context->referenced_globals[$root_var_name])
            || ($is_external_reference && $root_type?->from_global_state)
        ) {
            $statements_analyzer->signalMutation(
                Capabilities::WRITE_GLOBALS,
                $context,
                'global variable ' . $root_var_name,
                ImpureGlobalVariable::class,
                $root_expr,
            );
        } elseif ($is_external_reference) {
            // a reference into another scope: writing through it is what write-refs is
            $statements_analyzer->signalMutation(
                Capabilities::WRITE_REFS,
                $context,
                'variable ' . $root_var_name . ' from outer scope',
                ImpureByReferenceAssignment::class,
                $root_expr,
            );
        } elseif ($is_element && $root_type?->by_ref) {
            // an element of a by-reference parameter
            $statements_analyzer->signalMutation(
                Capabilities::WRITE_REFS,
                $context,
                'variable ' . $root_var_name . ' passed by reference',
                ImpureByReferenceAssignment::class,
                $root_expr,
            );
        }
    }

    /**
     * Writing a property of a constant (`CONFIG->debug = true`, `CONFIG->items[] = 1`, `unset(CONFIG->debug)`, passing
     * or binding it by reference) is a compile error before PHP 8.6, whatever the types are
     */
    public static function checkConstantObjectWrite(StatementsAnalyzer $statements_analyzer, Expr $assign_var): void
    {
        if (StatementsProvider::getPhpVersionIdOfFile(
            $statements_analyzer->codebase,
            $statements_analyzer->getFilePath(),
        ) >= 8_06_00) {
            return;
        }

        $root = $assign_var;
        $has_property = false;

        while ($root instanceof PropertyFetch || $root instanceof ArrayDimFetch) {
            $has_property = $has_property || $root instanceof PropertyFetch;
            $root = $root->var;
        }

        if ($has_property && ($root instanceof Expr\ConstFetch || $root instanceof Expr\ClassConstFetch)) {
            IssueBuffer::maybeAdd(
                new ParseError(
                    'Cannot use temporary expression in write context before PHP 8.6',
                    new CodeLocation($statements_analyzer, $assign_var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Since PHP 8.1 `$GLOBALS` is a read-only copy of the global variables: only its items may be written
     * (`$GLOBALS['x'] = 1`, `unset($GLOBALS['x'])`). Writing, unsetting or binding it as a whole, which reports
     * $whole_write_error, or appending to it is a compile error.
     */
    public static function checkGlobalsWrite(
        StatementsAnalyzer $statements_analyzer,
        Expr $assign_var,
        ?string $whole_write_error = '$GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax',
    ): void {
        if ($statements_analyzer->codebase->analysis_php_version_id < 8_01_00) {
            return;
        }

        $error = self::isGlobals($assign_var) ? $whole_write_error : null;

        for ($var = $assign_var; $var instanceof PropertyFetch || $var instanceof ArrayDimFetch; $var = $var->var) {
            if ($var instanceof ArrayDimFetch && $var->dim === null && self::isGlobals($var->var)) {
                $error = 'Cannot append to $GLOBALS';
            }
        }

        if ($error !== null) {
            IssueBuffer::maybeAdd(
                new ParseError($error, new CodeLocation($statements_analyzer, $assign_var)),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function isGlobals(Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\Variable
            && ($expr->name === 'GLOBALS'
                || ($expr->name instanceof PhpParser\Node\Scalar\String_ && $expr->name->value === 'GLOBALS'));
    }

    /**
     * @param  PhpParser\Node\Expr|null $assign_value  This has to be null to support list destructuring
     * @param ?array<string, true> $not_ignored_docblock_var_ids the variables whose @var can be reported as
     *                                                       unnecessary, all of them when null
     * @param ?list<VarDocblockComment> $destructuring_var_comments the @var of the destructuring $assign_var is an
     *                                                              item of
     * @param bool $destructuring_adds_null whether the item may be null whatever its @var says
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $assign_var,
        ?PhpParser\Node\Expr $assign_value,
        ?Union $assign_value_type,
        Context $context,
        ?PhpParser\Comment\Doc $doc_comment,
        ?array $not_ignored_docblock_var_ids = null,
        ?PhpParser\Node\Expr $assign_expr = null,
        ?array $destructuring_var_comments = null,
        bool $destructuring_adds_null = false,
    ): ?Union {
        self::checkConstantObjectWrite($statements_analyzer, $assign_var);
        self::checkGlobalsWrite($statements_analyzer, $assign_var);

        $was_in_assignment = $context->inside_assignment;

        // PHP evaluates these before the value, which sees the variables they write
        $keys = $assign_value !== null ? self::getKeysEvaluatedFirst($statements_analyzer, $assign_var) : [];

        if (!$keys) {
            $loop_var_id = $context->loop_scope !== null
                && $assign_var instanceof PhpParser\Node\Expr\Variable
                && is_string($assign_var->name)
                ? '$' . $assign_var->name
                : null;
            $is_unchanged_by_loop = $loop_var_id !== null
                && $assign_value !== null
                && !ArithmeticOpAnalyzer::isChangeableByLoop($assign_value, $context, false);

            $assigned_type = self::analyzeAfterTheKeys(
                $statements_analyzer,
                $assign_var,
                $assign_value,
                $assign_value_type,
                $context,
                $doc_comment,
                $not_ignored_docblock_var_ids,
                $assign_expr,
                $destructuring_var_comments,
                $destructuring_adds_null,
            );

            $context->inside_assignment = $was_in_assignment;

            if ($loop_var_id !== null && $context->loop_scope !== null) {
                if ($is_unchanged_by_loop && isset($context->vars_in_scope[$loop_var_id])) {
                    $context->loop_scope->pass_assigned_types[$loop_var_id] = $context->vars_in_scope[$loop_var_id];
                } else {
                    unset($context->loop_scope->pass_assigned_types[$loop_var_id]);
                }
            }

            return $assigned_type;
        }

        $context->inside_assignment = true;

        // the annotations of the statement hold in its keys too
        $doc_comment_analysis = self::analyzeDocComment(
            $statements_analyzer,
            $context,
            $assign_var,
            ExpressionIdentifier::getVarId($assign_var, $statements_analyzer->getFQCLN(), $statements_analyzer),
            $assign_value_type,
            $doc_comment,
            $not_ignored_docblock_var_ids,
            null,
        );

        // as ArrayAssignmentAnalyzer analyses them
        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;

        foreach ($keys as $key) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $key, $context) === false) {
                $context->inside_assignment = $was_in_assignment;
                $context->inside_general_use = $was_inside_general_use;

                return null;
            }
        }

        $context->inside_assignment = $was_in_assignment;
        $context->inside_general_use = $was_inside_general_use;

        $statements_analyzer->node_data->markEvaluated($keys);

        try {
            return self::analyzeAfterTheKeys(
                $statements_analyzer,
                $assign_var,
                $assign_value,
                $assign_value_type,
                $context,
                $doc_comment,
                $not_ignored_docblock_var_ids,
                $assign_expr,
                null,
                false,
                $doc_comment_analysis,
            );
        } finally {
            $context->inside_assignment = $was_in_assignment;
            $statements_analyzer->node_data->unmarkEvaluated($keys);
        }
    }

    /**
     * What PHP evaluates of the target of an assignment before the value, in source order: the keys, the dynamic names
     * and the call the target is reached from. The variables, items and properties holding the target are only read
     * when it is written, and a variable key too. Constant keys are left out: they write nothing.
     *
     * @return list<PhpParser\Node\Expr>
     * @psalm-capabilities read-props
     */
    private static function getKeysEvaluatedFirst(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node $target,
    ): array {
        // `$a[$i++]->b += 1` has evaluated `$a[$i++]`, keys included
        if ($target instanceof PhpParser\Node\Expr && $statements_analyzer->node_data->isEvaluated($target)) {
            return [];
        }

        if ($target instanceof PhpParser\Node\Expr\Variable) {
            $keys = [];
            $key = $target->name;
        } elseif ($target instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $keys = self::getKeysEvaluatedFirst($statements_analyzer, $target->var);
            $key = $target->dim;
        } elseif ($target instanceof PhpParser\Node\Expr\PropertyFetch) {
            $keys = self::getKeysEvaluatedFirst($statements_analyzer, $target->var);
            $key = $target->name;
        } elseif ($target instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
            $keys = self::getKeysEvaluatedFirst($statements_analyzer, $target->class);
            $key = $target->name;
        } else {
            // the items of a destructuring are evaluated after the value
            return $target instanceof PhpParser\Node\Expr && !$target instanceof PhpParser\Node\Expr\List_
                ? [$target]
                : [];
        }

        if ($key instanceof PhpParser\Node\Expr
            && !($key instanceof PhpParser\Node\Expr\Variable && is_string($key->name))
            && !$key instanceof PhpParser\Node\Scalar\String_
            && !$key instanceof PhpParser\Node\Scalar\Int_
            && !$key instanceof PhpParser\Node\Expr\ConstFetch
            && !$key instanceof PhpParser\Node\Expr\ClassConstFetch
        ) {
            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * @param ?array<string, true> $not_ignored_docblock_var_ids
     * @param ?list<VarDocblockComment> $destructuring_var_comments
     * @param array{list<VarDocblockComment>, ?Union, ?DocblockTypeLocation, int}|null $doc_comment_analysis
     *     what analyzeDocComment() found, when it was analysed before the keys
     * @psalm-suppress ComplexMethod dispatches on every kind of assignment target
     */
    private static function analyzeAfterTheKeys(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $assign_var,
        ?PhpParser\Node\Expr $assign_value,
        ?Union $assign_value_type,
        Context $context,
        ?PhpParser\Comment\Doc $doc_comment,
        ?array $not_ignored_docblock_var_ids,
        ?PhpParser\Node\Expr $assign_expr,
        ?array $destructuring_var_comments,
        bool $destructuring_adds_null,
        ?array $doc_comment_analysis = null,
    ): ?Union {
        $var_id = ExpressionIdentifier::getVarId(
            $assign_var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        // gets a variable id that *may* contain array keys
        $extended_var_id = ExpressionIdentifier::getExtendedVarId(
            $assign_var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        $was_in_assignment = $context->inside_assignment;

        $context->inside_assignment = true;

        $codebase = $statements_analyzer->codebase;

        $base_assign_value = $assign_value;
        $value_goes_to_general_use = false;
        $base_value_keys = [];

        // A foreach has already evaluated its iterable and supplied the type of the item.
        while ($base_assign_value instanceof PhpParser\Node\Expr\Assign
            && !$statements_analyzer->node_data->isEvaluated($base_assign_value)
        ) {
            $value_goes_to_general_use = $value_goes_to_general_use
                || self::isGeneralUseTarget($base_assign_value->var);
            $base_value_keys = [
                ...$base_value_keys,
                ...self::getKeysEvaluatedFirst($statements_analyzer, $base_assign_value->var),
            ];
            $base_assign_value = $base_assign_value->expr;
        }

        $evaluated_base_value = [];

        if ($base_assign_value !== null && $base_assign_value !== $assign_value) {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            foreach ($base_value_keys as $key) {
                if (ExpressionAnalyzer::analyze($statements_analyzer, $key, $context) === false) {
                    $context->inside_general_use = $was_inside_general_use;

                    return null;
                }
            }

            $context->inside_general_use = $was_inside_general_use;

            // the value reaches every target of the chain, and one we don't know the data flow of is a dead-end usage
            if ($value_goes_to_general_use || self::isGeneralUseTarget($assign_var)) {
                $context->inside_general_use = true;
            }

            ExpressionAnalyzer::analyze($statements_analyzer, $base_assign_value, $context);

            $context->inside_general_use = $was_inside_general_use;

            $assign_value_type = $statements_analyzer->node_data->getType($base_assign_value)
                ?->setProperties(self::NOT_FROM_A_PROPERTY) ?? $assign_value_type;

            // PHP evaluates them once: the assignments they are nested in don't analyse them again
            $evaluated_base_value = [...$base_value_keys, $base_assign_value];
            $statements_analyzer->node_data->markEvaluated($evaluated_base_value);
        }

        [$var_comments, $comment_type, $comment_type_location, $removed_taints] = $doc_comment_analysis
            ?? self::analyzeDocComment(
                $statements_analyzer,
                $context,
                $assign_var,
                $destructuring_var_comments === null ? $var_id : $extended_var_id,
                $assign_value_type,
                $doc_comment,
                $not_ignored_docblock_var_ids,
                $destructuring_var_comments,
            );

        if ($extended_var_id) {
            unset($context->cond_referenced_var_ids[$extended_var_id]);
            $context->assigned_var_ids[$extended_var_id] = (int) $assign_var->getAttribute('startFilePos');
            $context->possibly_assigned_var_ids[$extended_var_id] = true;
        }

        $root_expr = $assign_var;
        while ($root_expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $root_expr = $root_expr->var;
        }

        if ($root_expr instanceof PhpParser\Node\Expr\Variable
            && is_string($root_expr->name)
        ) {
            self::chargeRootWrite(
                $statements_analyzer,
                $context,
                $root_expr,
                $root_expr->name,
                $root_expr !== $assign_var,
            );
        }

        if ($assign_value) {
            if ($var_id && $assign_value instanceof PhpParser\Node\Expr\Closure) {
                $assign_value->setAttribute('assigned_var_id', $var_id);

                foreach ($assign_value->uses as $closure_use) {
                    if ($closure_use->byRef
                        && is_string($closure_use->var->name)
                        && $var_id === '$' . $closure_use->var->name
                    ) {
                        $context->vars_in_scope[$var_id] = self::getRecursiveClosureType(
                            $statements_analyzer,
                            $assign_value,
                            $context,
                        );
                        $context->vars_possibly_in_scope[$var_id] = true;
                        $assign_value->setAttribute('recursive_var_id', $var_id);
                    }
                }
            }

            $was_inside_general_use = $context->inside_general_use;

            // if we don't know where this data is going, treat as a dead-end usage
            if (self::isGeneralUseTarget($assign_var)) {
                $context->inside_general_use = true;
            }

            // a variable that is read as the value is not an assignment target, so it can't be defined by it
            // (the keys of an array item or the object of a property that is assigned are evaluated before the value)
            $context->inside_assignment = $assign_value instanceof PhpParser\Node\Expr\Variable
                && $assign_var instanceof PhpParser\Node\Expr\Variable
                ? $was_in_assignment
                : $context->inside_assignment;

            try {
                $analyzed_value = ExpressionAnalyzer::analyze($statements_analyzer, $assign_value, $context);
            } finally {
                $statements_analyzer->node_data->unmarkEvaluated($evaluated_base_value);
            }

            $context->inside_assignment = true;

            if ($analyzed_value === false) {
                $context->inside_general_use = $was_inside_general_use;

                if ($var_id) {
                    if ($extended_var_id && isset($context->vars_in_scope[$extended_var_id])) {
                        $context->removeDescendents(
                            $extended_var_id,
                            $context->vars_in_scope[$extended_var_id],
                            $assign_value_type,
                        );
                    }

                    // if we're not exiting immediately, make everything mixed
                    $context->vars_in_scope[$var_id] = $comment_type ?? Type::getMixed();
                }

                return null;
            }

            $context->inside_general_use = $was_inside_general_use;

            // the value of an assignment to a property is what the property holds, which the targets before it get
            if (self::chainStoresAConvertedValue($assign_value)
                && ($converted_value_type = $statements_analyzer->node_data->getType($assign_value)) !== null
            ) {
                $assign_value_type = $converted_value_type->setProperties(self::NOT_FROM_A_PROPERTY);
            }

            // the offsets an array union keeps are those still known once its right side has run
            /** @var string|null $union_var_id */
            $union_var_id = $assign_value->getAttribute('unionKeepsOffsetsOf');

            if ($union_var_id !== null) {
                $kept_offsets = [];

                foreach ($context->vars_in_scope as $offset_var_id => $offset_type) {
                    if (str_starts_with($offset_var_id, $union_var_id . '[')
                        || str_starts_with($offset_var_id, $union_var_id . '->')
                    ) {
                        $kept_offsets[$offset_var_id] = $offset_type;
                    }
                }

                $assign_value->setAttribute('keptOffsets', $kept_offsets);
            }
        }

        if ($comment_type && $comment_type_location) {
            $temp_assign_value_type = $assign_value_type
                ?? ($assign_value ? $statements_analyzer->node_data->getType($assign_value) : null);

            if ($codebase->reportsUselessCode()
                && $temp_assign_value_type
                && $extended_var_id
                && ($not_ignored_docblock_var_ids === null || isset($not_ignored_docblock_var_ids[$extended_var_id]))
                && $temp_assign_value_type->getId() === $comment_type->getId()
                && !$comment_type->isMixed(true)
                && !self::isTypeFromPhpstanVar($var_comments, $var_id)
            ) {
                self::reportUnnecessaryVarAnnotation(
                    $statements_analyzer,
                    $comment_type,
                    $extended_var_id,
                    $comment_type_location,
                    self::getVarAnnotationsToRemove(
                        $statements_analyzer,
                        $var_comments,
                        $destructuring_var_comments === null ? $var_id : $extended_var_id,
                        $destructuring_var_comments === null,
                    ),
                );
            }

            $parent_nodes = $temp_assign_value_type->parent_nodes ?? [];

            // whether the value is a fresh object, state of the closure or was reached from global
            // state is a property of the value, not of its declared type
            $assign_value_type = $comment_type->setParentNodes($parent_nodes)->setProperties([
                'reference_free' => $temp_assign_value_type->reference_free ?? false,
                'closure_state' => $temp_assign_value_type->closure_state ?? false,
                'from_global_state' => $temp_assign_value_type->from_global_state ?? false,
            ]);

            if ($destructuring_adds_null) {
                $assign_value_type = $assign_value_type->getBuilder()->addType(new TNull)->freeze();
            }
        } elseif (!$assign_value_type) {
            if ($assign_value) {
                $assign_value_type = $statements_analyzer->node_data->getType($assign_value);
            }

            if ($assign_value_type) {
                $assign_value_type = $assign_value_type->setProperties(self::NOT_FROM_A_PROPERTY);
            } else {
                $assign_value_type = Type::getMixed();
            }
        }

        if ($statements_analyzer->data_flow_graph
            && !$assign_value_type->parent_nodes
        ) {
            $assign_value_type = self::analyzeVariableUse(
                $statements_analyzer,
                $assign_var,
                $extended_var_id,
                $assign_value_type,
                $context,
            );
        }

        // copying a reference into a variable gives a value, not a reference: only a variable that is a
        // reference itself stays one (below)
        if ($assign_var instanceof PhpParser\Node\Expr\Variable && $assign_value_type->by_ref) {
            $assign_value_type = $assign_value_type->setByRef(false);
        }

        if ($extended_var_id !== null) {
            // `$a = gettype($a)`
            $assign_value_type = Context::getTypeIndependentOf($assign_value_type, $extended_var_id, true);

            $context->forgetMethodResultsDependingOn($extended_var_id);
            $context->forgetFunctionCallsDependingOn($extended_var_id);

            // the union of an array with another (`$a += $b`, `$a = $b + $a`) keeps the slots of its items; other
            // copies that keep them (`array_merge()`) are taken as new arrays
            if (!$assign_value instanceof PhpParser\Node\Expr\BinaryOp\Plus
                || (ExpressionIdentifier::getExtendedVarId(
                    $assign_value->left,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ) !== $extended_var_id
                    && ExpressionIdentifier::getExtendedVarId(
                        $assign_value->right,
                        $statements_analyzer->getFQCLN(),
                        $statements_analyzer,
                    ) !== $extended_var_id)
            ) {
                $context->forgetReferencesPossiblyBoundUnder($extended_var_id);
            }
        }

        if ($extended_var_id !== null
            && $context->list_key_bound_lists !== []
            && ($assign_value === null || ExpressionIdentifier::getExtendedVarId(
                $assign_value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            ) !== $extended_var_id)
        ) {
            // the keys taken from a list are no keys of what is assigned to it, unless that is the list itself
            $context->releaseKeysBoundToList($extended_var_id);
            $assign_value_type = $context->assignKeyOfList($extended_var_id, $assign_value_type);
        }

        if ($extended_var_id && isset($context->vars_in_scope[$extended_var_id])) {
            if ($context->vars_in_scope[$extended_var_id]->by_ref
                && !isset($context->captured_by_ref[$extended_var_id])
            ) {
                $statements_analyzer->signalMutation(
                    Capabilities::WRITE_REFS,
                    $context,
                    'variable ' . $extended_var_id . ' passed by reference',
                    ImpureByReferenceAssignment::class,
                    $assign_var,
                );

                $assign_value_type = $assign_value_type->setByRef(true);
            }

            // what depended on the variable, or on a variable bound to it, no longer holds
            foreach ($context->getVarsBoundTo($extended_var_id) as $bound_var_id) {
                if (isset($context->vars_in_scope[$bound_var_id])) {
                    $context->removeDescendents($bound_var_id, $context->vars_in_scope[$bound_var_id]);
                }
            }

            $context->removeDescendents(
                $extended_var_id,
                $context->vars_in_scope[$extended_var_id],
                $assign_value_type,
                $statements_analyzer,
            );
        } else {
            // a property never fetched may still be in clauses, from the assertion of a call
            if ($extended_var_id !== null) {
                $context->removeVarFromConflictingClauses(
                    $extended_var_id,
                    $assign_value_type,
                    $statements_analyzer,
                );
            }

            $root_var_id = ExpressionIdentifier::getRootVarId(
                $assign_var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($root_var_id && isset($context->vars_in_scope[$root_var_id])) {
                $context->removeVarFromConflictingClauses(
                    $root_var_id,
                    $context->vars_in_scope[$root_var_id],
                    $statements_analyzer,
                );
            }
        }

        if ($assign_value_type->hasMixed()) {
            $statements_analyzer->countMixed($context, true);

            if (!$assign_var instanceof PhpParser\Node\Expr\PropertyFetch
                && !$comment_type
                && !str_starts_with($var_id ?? '', '$_')
                && !str_contains(ExpressionIdentifier::getRootVarId(
                    $assign_var,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ) ?? '', '->')
            ) {
                $message = $var_id
                    ? 'Unable to determine the type that ' . $var_id . ' is being assigned to'
                    : 'Unable to determine the type of this assignment';

                $issue_location = new CodeLocation($statements_analyzer, $assign_var);

                IssueBuffer::maybeAdd(
                    new MixedAssignment(
                        $message,
                        $issue_location,
                        $statements_analyzer->variable_use_graph?->getOriginLocation(
                            $assign_value_type,
                            $issue_location,
                        ),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        } else {
            $statements_analyzer->countMixed($context, false);

            if ($var_id
                && isset($context->byref_constraints[$var_id])
                && ($outer_constraint_type = $context->byref_constraints[$var_id]->type)
            ) {
                $constraint_comparison_result = new TypeComparisonResult();

                if (UnionTypeComparator::isContainedBy(
                    $codebase,
                    $assign_value_type,
                    $outer_constraint_type,
                    $assign_value_type->ignore_nullable_issues,
                    $assign_value_type->ignore_falsable_issues,
                    $constraint_comparison_result,
                )
                ) {
                    $statements_analyzer->type_variable_tracker->addBounds(
                        $constraint_comparison_result->type_variable_lower_bounds,
                        $constraint_comparison_result->type_variable_upper_bounds,
                        new CodeLocation($statements_analyzer, $assign_value ?? $assign_var),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                } else {
                    $referenced_properties = $context->byref_constraints[$var_id]->referenced_properties;

                    IssueBuffer::maybeAdd(
                        new ReferenceConstraintViolation(
                            'Variable ' . $var_id . ' is limited to values of type '
                                . $outer_constraint_type->getId()
                                . ($referenced_properties !== []
                                    ? ' because it is a reference to '
                                        . ExpressionIdentifier::nameMethodsAsWritten(
                                            implode(' or ', $referenced_properties),
                                            $statements_analyzer->getFilePath(),
                                        ) . ', '
                                    : ' because it is passed by reference, ')
                                . $assign_value_type->getId() . ' type found',
                            new CodeLocation($statements_analyzer, $assign_var),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }
        }

        if ($var_id === '$this' && IssueBuffer::acceptsOrRecords(
            new InvalidScope(
                'Cannot re-assign ' . $var_id,
                new CodeLocation($statements_analyzer, $assign_var),
            ),
            $statements_analyzer->getSuppressedIssues(),
        )) {
            return null;
        }

        if ($var_id !== null && isset($context->protected_var_ids[$var_id])
            && $assign_value_type->hasLiteralInt()
        ) {
            IssueBuffer::maybeAdd(
                new LoopInvalidation(
                    'Variable ' . $var_id . ' has already been assigned in a for/foreach loop',
                    new CodeLocation($statements_analyzer, $assign_var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        // the target's old value is dropped
        DestructorAnalyzer::chargeOverwrite(
            $statements_analyzer,
            $context,
            $assign_var,
            $extended_var_id,
            $assign_value_type,
        );

        if (self::analyzeAssignment(
            $assign_var,
            $statements_analyzer,
            $codebase,
            $assign_value,
            $assign_value_type,
            $var_id,
            $context,
            $var_comments,
        ) === false
        ) {
            return null;
        }

        if ($var_id && isset($context->vars_in_scope[$var_id])) {
            $is_void = $context->vars_in_scope[$var_id]->isVoid();

            if ($is_void) {
                IssueBuffer::maybeAdd(
                    new AssignmentToVoid(
                        'Cannot assign ' . $var_id . ' to type void',
                        new CodeLocation($statements_analyzer, $assign_var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                $context->vars_in_scope[$var_id] = Type::getNull()->setParentNodes(
                    $context->vars_in_scope[$var_id]->parent_nodes,
                );
            }

            // in a pass a loop analyses again, the value stays never
            $stays_never = $context->vars_in_scope[$var_id]->isNever()
                && (IssueBuffer::acceptsOrRecords(
                    $context->vars_in_scope[$var_id]->kind_from_docblock
                        ? new NoValueGivenDocblockType(
                            'The docblock types leave no possible value for this assignment',
                            new CodeLocation($statements_analyzer, $assign_var),
                        )
                        : new NoValue(
                            'All possible types for this assignment were invalidated - This may be dead code',
                            new CodeLocation($statements_analyzer, $assign_var),
                        ),
                    $statements_analyzer->getSuppressedIssues(),
                ) || IssueBuffer::isRecordingRepeatedAnalysis());

            if (!$stays_never && $context->vars_in_scope[$var_id]->isNever()) {
                // if the error is suppressed, do not treat it as never anymore
                // (where only a docblock rules the value out, the code is reachable while it is never)
                if (!$context->vars_in_scope[$var_id]->kind_from_docblock) {
                    $new_mutable = $context->vars_in_scope[$var_id]->getBuilder()->addType(new TMixed);
                    $new_mutable->removeType('never');
                    $context->vars_in_scope[$var_id] = $new_mutable->freeze();
                }

                $context->has_returned = false;
            }

            // what is read of the variable is a use of what it is assigned, never, void or not
            self::analyzeAssignValueDataFlow(
                $statements_analyzer,
                $codebase,
                $assign_var,
                $assign_value,
                $assign_expr,
                $assign_value_type,
                $var_id,
                $context,
                $removed_taints,
            );

            if ($is_void || $stays_never) {
                return $context->vars_in_scope[$var_id];
            }
        }

        // PHP evaluates an assignment to a property to what the property holds: an int is a float there
        /** @var Union|null $stored_value_type */
        $stored_value_type = $assign_var instanceof PhpParser\Node\Expr\PropertyFetch
            || $assign_var instanceof PhpParser\Node\Expr\StaticPropertyFetch
            ? $assign_var->getAttribute(InstancePropertyAssignmentAnalyzer::STORED_VALUE_TYPE)
            : null;

        return $stored_value_type ?? $assign_value_type;
    }

    /**
     * @param list<VarDocblockComment> $var_comments
     * @param non-falsy-string|null $var_id
     * @return null|false
     */
    private static function analyzeAssignment(
        Expr $assign_var,
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        ?Expr $assign_value,
        Union $assign_value_type,
        ?string $var_id,
        Context $context,
        array $var_comments,
    ): ?bool {
        if ($assign_var instanceof PhpParser\Node\Expr\Variable) {
            self::analyzeAssignmentToVariable(
                $statements_analyzer,
                $codebase,
                $assign_var,
                $assign_value,
                $assign_value_type,
                $var_id,
                $context,
            );
        } elseif ($assign_var instanceof PhpParser\Node\Expr\List_
            || $assign_var instanceof PhpParser\Node\Expr\Array_
        ) {
            self::analyzeDestructuringAssignment(
                $statements_analyzer,
                $assign_var,
                $assign_value,
                $assign_value_type,
                $context,
                $var_comments,
            );
        } elseif ($assign_var instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            ArrayAssignmentAnalyzer::analyze(
                $statements_analyzer,
                $assign_var,
                $context,
                $assign_value,
                $assign_value_type,
            );
        } elseif ($assign_var instanceof PhpParser\Node\Expr\PropertyFetch) {
            self::analyzePropertyAssignment(
                $statements_analyzer,
                $codebase,
                $assign_var,
                $context,
                $assign_value,
                $assign_value_type,
                $var_id,
            );
        } elseif ($assign_var instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
            if (!self::analyzeStaticPropertyTarget(
                $statements_analyzer,
                $assign_var,
                $assign_value,
                $assign_value_type,
                $context,
            )) {
                return false;
            }

            if ($var_id) {
                $context->vars_possibly_in_scope[$var_id] = true;
            }
        }
        return null;
    }

    /**
     * Whether an assignment of the chain `$a = $b->p = 1` is to a property PHP converts what is assigned to
     *
     * @psalm-capabilities read-props
     */
    private static function chainStoresAConvertedValue(PhpParser\Node\Expr $assign_value): bool
    {
        while ($assign_value instanceof PhpParser\Node\Expr\Assign) {
            if (($assign_value->var instanceof PhpParser\Node\Expr\PropertyFetch
                    || $assign_value->var instanceof PhpParser\Node\Expr\StaticPropertyFetch)
                && $assign_value->var->getAttribute(InstancePropertyAssignmentAnalyzer::STORED_VALUE_TYPE) !== null
            ) {
                return true;
            }

            $assign_value = $assign_value->expr;
        }

        return false;
    }

    /**
     * Collects the ids of the variables written by a (possibly nested) destructuring target.
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    public static function getDestructuredVarIds(PhpParser\Node $target): array
    {
        $var_ids = [];

        if (!$target instanceof PhpParser\Node\Expr\List_ && !$target instanceof PhpParser\Node\Expr\Array_) {
            return $var_ids;
        }

        $stack = [$target];

        while ($list = array_pop($stack)) {
            foreach ($list->items as $item) {
                $value = $item?->value;

                if ($value instanceof PhpParser\Node\Expr\Variable && is_string($value->name)) {
                    $var_ids['$' . $value->name] = true;
                } elseif ($value instanceof PhpParser\Node\Expr\List_
                    || $value instanceof PhpParser\Node\Expr\Array_
                ) {
                    $stack[] = $value;
                }
            }
        }

        return $var_ids;
    }

    /**
     * Applies the @var of an assignment, and returns them with the type they give what is assigned, its location and
     * the taints they remove. An item of a destructuring only takes the type of a @var that names it: the
     * destructuring applied the others, and one without a name is the type of the whole value.
     *
     * @param ?array<string, true> $not_ignored_docblock_var_ids
     * @param ?list<VarDocblockComment> $destructuring_var_comments
     * @return array{list<VarDocblockComment>, ?Union, ?DocblockTypeLocation, int}
     */
    private static function analyzeDocComment(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node $assign_var,
        ?string $var_id,
        ?Union $assign_value_type,
        ?Doc $doc_comment,
        ?array $not_ignored_docblock_var_ids,
        ?array $destructuring_var_comments,
    ): array {
        $comment_type = null;
        $comment_type_location = null;
        $removed_taints = 0;

        $var_comments = $destructuring_var_comments
            ?? ($doc_comment ? CommentAnalyzer::getVarComments($doc_comment, $statements_analyzer, $assign_var) : []);

        foreach ($var_comments as $var_comment) {
            if ($var_comment->removed_taints) {
                $removed_taints = $var_comment->removed_taints;
            }

            if ($destructuring_var_comments !== null
                && ($var_comment->var_id === null || $var_comment->var_id !== $var_id)
            ) {
                continue;
            }

            self::assignTypeFromVarDocblock(
                $statements_analyzer,
                $assign_var,
                $var_comment,
                $context,
                $var_id,
                $comment_type,
                $comment_type_location,
                $not_ignored_docblock_var_ids,
                $var_id === $var_comment->var_id
                    && $assign_value_type && $comment_type && $assign_value_type->by_ref,
            );
        }

        return [$var_comments, $comment_type, $comment_type_location, $removed_taints];
    }

    /**
     * Expands the type of a @var, and returns it with its location
     *
     * @return array{Union, ?DocblockTypeLocation}
     */
    public static function getVarDocblockType(
        StatementsAnalyzer $statements_analyzer,
        VarDocblockComment $var_comment,
        Union $type,
        Context $context,
        bool $by_ref = false,
    ): array {
        $codebase = $statements_analyzer->codebase;

        $var_comment_type = TypeExpander::expandUnion(
            $codebase,
            $type,
            $context->self,
            $context->self,
            $statements_analyzer->getParentFQCLN(),
        );

        $var_comment_type = TypeParser::narrowIntersectedTemplates($var_comment_type, $codebase)->setProperties([
            'from_docblock' => true,
            'by_ref' => $by_ref,
        ]);

        $type_location = $var_comment->getTypeLocation($statements_analyzer);

        if ($type_location !== null) {
            if ($codebase->alter_code) {
                $codebase->classlikes->handleDocblockTypeInMigration(
                    $codebase,
                    $statements_analyzer,
                    $var_comment_type,
                    $type_location,
                    $context->calling_method_id,
                );
            }
        }

        return [$var_comment_type, $type_location];
    }

    /**
     * The `@var` and `@psalm-var` that type a variable: without an unnecessary one, the one it overrides would apply.
     * None if they override a `@phpstan-var` of another type, which stays.
     *
     * @param list<VarDocblockComment> $var_comments
     * @return list<DocblockTypeLocation>
     * @psalm-capabilities read-props
     */
    private static function getVarAnnotationsToRemove(
        StatementsAnalyzer $statements_analyzer,
        array $var_comments,
        ?string $var_id,
        bool $include_unnamed,
    ): array {
        $locations = [];
        $type_id = null;
        $phpstan_type_id = null;

        foreach ($var_comments as $var_comment) {
            if ($var_comment->var_id === null ? !$include_unnamed : $var_comment->var_id !== $var_id) {
                continue;
            }

            $type_id = $var_comment->type?->getId();

            if ($var_comment->from_phpstan) {
                $phpstan_type_id = $type_id;
                continue;
            }

            $location = $var_comment->getTypeLocation($statements_analyzer);

            if ($location !== null) {
                $locations[] = $location;
            }
        }

        return $phpstan_type_id === null || $phpstan_type_id === $type_id ? $locations : [];
    }

    /**
     * @param list<DocblockTypeLocation> $annotations_to_remove
     */
    private static function reportUnnecessaryVarAnnotation(
        StatementsAnalyzer $statements_analyzer,
        Union $var_comment_type,
        string $var_id,
        DocblockTypeLocation $type_location,
        array $annotations_to_remove,
    ): void {
        if ($statements_analyzer->codebase->shouldFixIssueType(
            'UnnecessaryVarAnnotation',
            $statements_analyzer->getFilePath(),
            $statements_analyzer->getSuppressedIssues(),
        )) {
            foreach ($annotations_to_remove as $annotation_location) {
                FileManipulationBuffer::addVarAnnotationToRemove($annotation_location);
            }
        } else {
            IssueBuffer::maybeAdd(
                new UnnecessaryVarAnnotation(
                    'The @var ' . (string) $var_comment_type . ' annotation for ' . $var_id . ' is unnecessary',
                    $type_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
                true,
            );
        }
    }

    /**
     * Gives the variables the types the `@var` tags above a `return` or a `yield` declare
     *
     * @return ?Union the type of the `@var` that names no variable: that of the returned or yielded value
     */
    public static function applyVarComments(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Return_|PhpParser\Node\Expr\Yield_ $stmt,
        Context $context,
        bool $can_be_unnecessary,
    ): ?Union {
        $doc_comment = $stmt->getDocComment();

        if ($doc_comment === null) {
            return null;
        }

        $value_type = null;

        foreach (CommentAnalyzer::getVarComments($doc_comment, $statements_analyzer, $stmt) as $var_comment) {
            if (!$var_comment->type) {
                continue;
            }

            [$comment_type, $type_location] = self::getVarDocblockType(
                $statements_analyzer,
                $var_comment,
                $var_comment->type,
                $context,
            );

            if ($var_comment->var_id === null) {
                $value_type = $comment_type;
                continue;
            }

            self::setVarTypeFromDocblock(
                $statements_analyzer,
                $var_comment,
                $var_comment->var_id,
                $comment_type,
                $type_location,
                $context,
                $can_be_unnecessary,
            );
        }

        return $value_type;
    }

    /**
     * Gives a variable that is not assigned by the statement the type its @var declares
     */
    public static function setVarTypeFromDocblock(
        StatementsAnalyzer $statements_analyzer,
        VarDocblockComment $var_comment,
        string $var_id,
        Union $var_comment_type,
        ?DocblockTypeLocation $type_location,
        Context $context,
        bool $can_be_unnecessary,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $existing_var_type = $context->vars_in_scope[$var_id] ?? null;

        if ($can_be_unnecessary
            && $codebase->reportsUselessCode()
            && $type_location
            && !$var_comment->from_phpstan
            && $existing_var_type !== null
            // a possibly undefined variable is defined by the annotation
            && !$existing_var_type->possibly_undefined
            && !$existing_var_type->possibly_undefined_from_try
            && $existing_var_type->getId() === $var_comment_type->getId()
            && !$var_comment_type->isMixed(true)
        ) {
            self::reportUnnecessaryVarAnnotation(
                $statements_analyzer,
                $var_comment_type,
                $var_id,
                $type_location,
                [$type_location],
            );
        }

        // what was known about the elements of the previous type doesn't hold for the declared one
        if ($existing_var_type !== null && $existing_var_type->getId() !== $var_comment_type->getId()) {
            $context->removeDescendents($var_id, $existing_var_type, $var_comment_type);
        }

        $context->vars_in_scope[$var_id] = $var_comment_type->setProperties([
            'parent_nodes' => $existing_var_type->parent_nodes ?? [],
            'from_global_state' => $existing_var_type->from_global_state ?? false,
        ]);

        if ($var_id === '$this') {
            self::scopeToDocblockThis($statements_analyzer, $var_comment_type, $context);
        }
    }

    private static function isInsideClassLike(StatementsAnalyzer $statements_analyzer): bool
    {
        $source = $statements_analyzer->getSource();

        while (!$source instanceof FileAnalyzer) {
            if ($source instanceof ClassLikeAnalyzer) {
                return true;
            }

            $source = $source->getSource();
        }

        return false;
    }

    /**
     * A @var of $this makes the code that of its class; outside a class, it scopes the code to the class as
     * `@psalm-scope-this` does: the code runs bound to an object of it, which may access its protected and private
     * members
     */
    public static function scopeToDocblockThis(
        StatementsAnalyzer $statements_analyzer,
        Union $this_type,
        Context $context,
    ): void {
        $this_type = $this_type->isSingleAtomic() ? $this_type->getSingleAtomic() : null;

        if ($this_type instanceof TNamedObject
            && $statements_analyzer->codebase->classExists($this_type->value, null, $context)
        ) {
            $statements_analyzer->setFQCLN($this_type->value);

            // inside a class, the code stays in the scope of that class
            if (!self::isInsideClassLike($statements_analyzer)) {
                $context->self = $this_type->value;
            }
        }
    }

    /**
     * @param list<VarDocblockComment> $var_comments
     * @psalm-capabilities read-props
     */
    private static function isTypeFromPhpstanVar(array $var_comments, ?string $var_id): bool
    {
        $from_phpstan = false;

        foreach ($var_comments as $var_comment) {
            if ($var_comment->var_id === null || $var_comment->var_id === $var_id) {
                $from_phpstan = $var_comment->from_phpstan;
            }
        }

        return $from_phpstan;
    }

    public static function assignTypeFromVarDocblock(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node $stmt,
        VarDocblockComment $var_comment,
        Context $context,
        ?string $var_id = null,
        ?Union &$comment_type = null,
        ?DocblockTypeLocation &$comment_type_location = null,
        ?array $not_ignored_docblock_var_ids = null,
        bool $by_ref = false,
    ): void {
        if (!$var_comment->type) {
            return;
        }

        try {
            TypeChecker::checkDeferredIntersections(
                $var_comment->type,
                $statements_analyzer,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
                $context,
            );

            [$var_comment_type, $type_location] = self::getVarDocblockType(
                $statements_analyzer,
                $var_comment,
                $var_comment->type,
                $context,
                $by_ref,
            );

            /** @psalm-suppress UnusedMethodCall This actually has the side effect of generating issues */
            $var_comment_type->check(
                $statements_analyzer,
                $type_location ?? new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
                [],
                false,
                false,
                false,
                $context,
            );

            if (!$var_comment->var_id || $var_comment->var_id === $var_id) {
                $comment_type = $var_comment_type;
                $comment_type_location = $type_location;
                return;
            }

            self::setVarTypeFromDocblock(
                $statements_analyzer,
                $var_comment,
                $var_comment->var_id,
                $var_comment_type,
                $type_location,
                $context,
                ($not_ignored_docblock_var_ids === null || isset($not_ignored_docblock_var_ids[$var_comment->var_id]))
                    // a destructuring assignment overwrites its targets, so the @var narrows the earlier type
                    && !isset(self::getDestructuredVarIds($stmt)[$var_comment->var_id]),
            );
        } catch (UnexpectedValueException $e) {
            IssueBuffer::maybeAdd(
                new InvalidDocblock(
                    $e->getMessage(),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Applies the @var of a statement that declares variables, and returns the types they give these variables. One
     * without a name is the type of each of them.
     *
     * @return array<string, Union>
     */
    public static function getDeclaredVarTypes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Global_|PhpParser\Node\Stmt\Static_ $stmt,
        Context $context,
    ): array {
        $doc_comment = $stmt->getDocComment();

        if ($doc_comment === null) {
            return [];
        }

        $var_ids = [];

        foreach ($stmt->vars as $var) {
            $var = $var instanceof PhpParser\Node\StaticVar ? $var->var : $var;

            if ($var instanceof PhpParser\Node\Expr\Variable && is_string($var->name)) {
                $var_ids['$' . $var->name] = true;
            }
        }

        $types = [];

        foreach (CommentAnalyzer::getVarComments($doc_comment, $statements_analyzer, $stmt) as $var_comment) {
            $var_id = $var_comment->var_id;
            $type = null;

            self::assignTypeFromVarDocblock(
                $statements_analyzer,
                $stmt,
                $var_comment,
                $context,
                $var_id !== null && isset($var_ids[$var_id]) ? $var_id : null,
                $type,
            );

            if ($type !== null) {
                foreach ($var_id === null ? $var_ids : [$var_id => true] as $declared_var_id => $_) {
                    $types[$declared_var_id] = $type;
                }
            }
        }

        return $types;
    }

    private static function taintAssignment(
        Union &$type,
        DataFlowGraph $flow_graph,
        string $var_id,
        CodeLocation $var_location,
        int $removed_taints,
        int $added_taints,
        int $input_taints,
    ): void {
        $parent_nodes = $type->parent_nodes;

        $new_parent_node = DataFlowNode::getForAssignment($var_id, $var_location);
        $flow_graph->addNode($new_parent_node);
        $new_parent_nodes = [$new_parent_node->id => $new_parent_node];

        // If taints get added (e.g. due to plugin) this assignment needs to
        // become a new taint source
        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0 && !$flow_graph instanceof VariableUseGraph) {
            $flow_graph->addSource($new_parent_node->setTaints($taints));
        }

        // what the assigned value cannot hold, given its type
        if (!$flow_graph instanceof VariableUseGraph) {
            $removed_taints |= $type->getTaintsToRemove($input_taints);
        }

        // the variable holds the stream writing to the response it is assigned (see OutputStreamTaintAnalyzer)
        $taint_flow_graph = $flow_graph instanceof CombinedFlowGraph ? $flow_graph->taint_flow_graph : $flow_graph;
        if ($taint_flow_graph instanceof TaintFlowGraph && $taint_flow_graph->isOutputStream($type)) {
            $taint_flow_graph->addOutputStream($new_parent_node);
        }

        if ($var_id === '$_SESSION' && $taint_flow_graph instanceof TaintFlowGraph) {
            $taint_flow_graph->addPath($new_parent_node, GlobalAnalyzer::getSessionNode($taint_flow_graph), '=');
        }

        foreach ($parent_nodes as $parent_node) {
            $flow_graph->addPath(
                $parent_node,
                $new_parent_node,
                '=',
                $added_taints,
                $removed_taints,
            );
        }

        $type = $type->setParentNodes($new_parent_nodes, false);
    }

    /**
     * Whether what is in scope tells that the expression is an array: itself, or the array it is an item of when that
     * array holds no object
     */
    private static function isKnownArray(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
    ): bool {
        $is_item = false;

        while (true) {
            $var_id = ExpressionIdentifier::getExtendedVarId(
                $expr,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
            $type = $var_id === null ? null : $context->vars_in_scope[$var_id] ?? null;

            if ($type !== null) {
                return $type->initialized
                    && $type->isArray()
                    && (!$is_item || !$type->canContainObjectType($statements_analyzer->getCodebase()));
            }

            if (!$expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                return false;
            }

            $expr = $expr->var;
            $is_item = true;
        }
    }

    public static function analyzeAssignmentOperation(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\AssignOp $stmt,
        Context $context,
    ): bool {
        $left = $stmt->var;

        // `$list[] .= $value` reads no item of an array: the operation takes null, which counts as an empty string or
        // as 0. An object would be read with offsetGet(null)
        if ($left instanceof PhpParser\Node\Expr\ArrayDimFetch
            && $left->dim === null
            && self::isKnownArray($statements_analyzer, $left->var, $context)
        ) {
            $left = $stmt instanceof PhpParser\Node\Expr\AssignOp\Concat
                ? new VirtualString('', $left->getAttributes())
                : new VirtualInt(0, [ArithmeticOpAnalyzer::NULL_AS_ZERO => true] + $left->getAttributes());
        }

        if ($stmt instanceof PhpParser\Node\Expr\AssignOp\BitwiseAnd) {
            $operation = new VirtualBitwiseAnd($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\BitwiseOr) {
            $operation = new VirtualBitwiseOr($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\BitwiseXor) {
            $operation = new VirtualBitwiseXor($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\Coalesce) {
            // the offsets `??=` reads may be missing: it creates them
            for ($var = $stmt->var; $var instanceof PhpParser\Node\Expr\ArrayDimFetch; $var = $var->var) {
                $var->setAttribute('coalesceAssignmentTarget', true);
            }

            // and writes the property only where it is null
            if ($stmt->var instanceof PhpParser\Node\Expr\PropertyFetch) {
                $stmt->var->setAttribute('coalesceAssignmentTarget', true);
            }

            $operation = new VirtualCoalesce($stmt->var, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\Concat) {
            $operation = new VirtualConcat($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\Div) {
            $operation = new VirtualDiv($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\Minus) {
            $operation = new VirtualMinus($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\Mod) {
            $operation = new VirtualMod($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\Mul) {
            $operation = new VirtualMul($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\Plus) {
            $operation = new VirtualPlus($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\Pow) {
            $operation = new VirtualPow($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\ShiftLeft) {
            $operation = new VirtualShiftLeft($left, $stmt->expr, $stmt->getAttributes());
        } elseif ($stmt instanceof PhpParser\Node\Expr\AssignOp\ShiftRight) {
            $operation = new VirtualShiftRight($left, $stmt->expr, $stmt->getAttributes());
        } else {
            throw new UnexpectedValueException('Unknown assign op');
        }

        $fake_assignment = new VirtualAssign(
            $stmt->var,
            $operation,
            $stmt->getAttributes(),
        );

        // `$a += $b` with an array `$a` keeps the offsets it had, whatever `$b` is
        $union_var_id = $stmt instanceof PhpParser\Node\Expr\AssignOp\Plus
            ? ExpressionIdentifier::getExtendedVarId(
                $stmt->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            )
            : null;
        $array_union_var_id = $union_var_id !== null
            && isset($context->vars_in_scope[$union_var_id])
            && $context->vars_in_scope[$union_var_id]->isArray()
                ? $union_var_id
                : null;

        if ($array_union_var_id !== null) {
            $operation->setAttribute('unionKeepsOffsetsOf', $array_union_var_id);
        }

        // PHP evaluates the object and a dynamic name of the property once, before the value
        $operands = $stmt->var instanceof PhpParser\Node\Expr\PropertyFetch
            || $stmt->var instanceof PhpParser\Node\Expr\StaticPropertyFetch
            ? IncDecExpressionAnalyzer::getOperands($stmt->var)
            : [];

        $was_inside_assignment = $context->inside_assignment;
        $was_inside_general_use = $context->inside_general_use;
        $context->inside_assignment = true;
        $context->inside_general_use = true;

        foreach ($operands as $operand) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $operand, $context) === false) {
                $context->inside_assignment = $was_inside_assignment;
                $context->inside_general_use = $was_inside_general_use;

                return false;
            }
        }

        $context->inside_assignment = $was_inside_assignment;
        $context->inside_general_use = $was_inside_general_use;

        $statements_analyzer->node_data->markEvaluated($operands);

        try {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $fake_assignment, $context) === false) {
                return false;
            }
        } finally {
            $statements_analyzer->node_data->unmarkEvaluated($operands);
        }

        if ($array_union_var_id !== null) {
            /** @var array<string, Union> $kept_offsets */
            $kept_offsets = $operation->getAttribute('keptOffsets', []);

            foreach ($kept_offsets as $offset_var_id => $offset_type) {
                $context->vars_in_scope[$offset_var_id] ??= $offset_type;
            }
        }

        $statements_analyzer->node_data->setType(
            $stmt,
            $statements_analyzer->node_data->getType($operation) ?? Type::getMixed(),
        );

        return true;
    }

    /**
     * `use (&$x)`: a closure writing the variable it captured by reference, or handing it out by reference, may change
     * it for the enclosing scope (see ClosureAnalyzer::analyzeExpression())
     */
    public static function markCapturedByRefWrite(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
    ): void {
        $closure = $statements_analyzer->getSource();

        if (!$closure instanceof ClosureAnalyzer) {
            return;
        }

        while ($expr instanceof ArrayDimFetch) {
            $expr = $expr->var;
        }

        if (!$expr instanceof PhpParser\Node\Expr\Variable) {
            return;
        }

        if (!is_string($expr->name)) {
            self::markAllCapturedByRefWritten($statements_analyzer, $context);
        } elseif (isset($context->captured_by_ref['$' . $expr->name])) {
            $closure->captured_by_ref_writes['$' . $expr->name] = true;
        }
    }

    /**
     * A write the closure can't tie to a variable (`$$name = ...`, `extract()`) may change each variable it captured
     * by reference
     */
    public static function markAllCapturedByRefWritten(StatementsAnalyzer $statements_analyzer, Context $context): void
    {
        $closure = $statements_analyzer->getSource();

        if (!$closure instanceof ClosureAnalyzer) {
            return;
        }

        foreach ($context->captured_by_ref as $var_id => $_) {
            $closure->captured_by_ref_writes[$var_id] = true;
        }
    }

    /**
     * Analyzes a static property that is written, by a regular assignment or by binding a reference to it.
     */
    private static function analyzeStaticPropertyTarget(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $assign_var,
        ?PhpParser\Node\Expr $assign_value,
        Union $assign_value_type,
        Context $context,
        bool $is_rebound = false,
    ): bool {
        // what a previous pass of a loop left is no longer the type of the value of the assignment
        $assign_var->setAttribute(InstancePropertyAssignmentAnalyzer::STORED_VALUE_TYPE, null);

        // the target is written, not read: StaticPropertyAssignmentAnalyzer charges the write and reports a
        // property that is not defined
        $assign_var->setAttribute(StaticPropertyFetchAnalyzer::ASSIGNMENT_TARGET_ATTRIBUTE, true);
        $capabilities = $context->capabilities;
        $context->capabilities |= Capabilities::READ_GLOBALS;
        $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $assign_var, $context);
        $context->capabilities = $capabilities;
        $assign_var->setAttribute(StaticPropertyFetchAnalyzer::ASSIGNMENT_TARGET_ATTRIBUTE, false);

        return $analyzed !== false && StaticPropertyAssignmentAnalyzer::analyze(
            $statements_analyzer,
            $assign_var,
            $assign_value,
            $assign_value_type,
            $context,
            $is_rebound,
        );
    }

    /**
     * Checks a static property that a reference is bound to like one that is written. What the reference holds
     * is not checked against the declared type.
     */
    private static function analyzeStaticPropertyReferenceTarget(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $assign_var,
        Context $context,
    ): bool {
        $var_id = ExpressionIdentifier::getExtendedVarId($assign_var, $context->self, $statements_analyzer);

        // a property bound by reference, or referenced, shares its type with another variable, which rebinding
        // leaves as it is: released first, so that the check does not write through to it
        if ($var_id !== null) {
            $context->removePossibleReference($var_id);
        }

        return self::analyzeStaticPropertyTarget(
            $statements_analyzer,
            $assign_var,
            null,
            Type::getMixed(),
            $context,
            true,
        );
    }

    /**
     * The variable $var_id is bound to something else than what it references now, which keeps its value
     */
    public static function releaseBinding(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\Variable $var,
        string $var_id,
        Union $new_type,
    ): void {
        DestructorAnalyzer::chargeOverwrite($statements_analyzer, $context, $var, $var_id, $new_type);
        self::releaseVariable($statements_analyzer, $context, $var_id, $new_type);
        // it may now be a reference to any of them
        $context->forgetReleasedReferencesOf($var_id);
    }

    /**
     * The variable $var_id becomes another one, which holds $new_type: what it was bound to keeps its value, and what
     * is known of its items and properties is gone. See releaseBinding() when what it becomes a reference to is unknown
     *
     * @param ?Union $new_type null when it may still be the same variable, whose items and properties are kept
     */
    public static function releaseVariable(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        ?Union $new_type,
    ): void {
        FunctionLikeAnalyzer::unbindByRefParam($statements_analyzer->codebase, $context, $var_id);

        $old_type = $context->vars_in_scope[$var_id] ?? null;
        $context->removePossibleReference($var_id);
        unset($context->references_possibly_from_confusing_scope[$var_id]);

        if ($old_type !== null && $new_type !== null) {
            $context->removeDescendents($var_id, $old_type, $new_type, $statements_analyzer);
        }
    }

    /**
     * What $var_id, of type $type if it is set, holds once bound by reference or by `global`, which creates it as null
     * when it is not set. A superglobal is read as set.
     *
     * @psalm-pure
     */
    public static function createAsNull(Union $type, string $var_id): Union
    {
        $type = $type->setPossiblyUndefined(false, false);

        return $type->isNullable() || $type->hasMixed() || VariableFetchAnalyzer::isReadAsSetSuperGlobal($var_id)
            ? $type
            : $type->getBuilder()->addType(new TNull())->freeze();
    }

    public static function analyzeAssignmentRef(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\AssignRef $stmt,
        Context $context,
        ?PhpParser\Node\Stmt $from_stmt,
    ): bool {
        self::checkConstantObjectWrite($statements_analyzer, $stmt->expr);
        self::checkGlobalsWrite($statements_analyzer, $stmt->var);
        self::checkGlobalsWrite($statements_analyzer, $stmt->expr, 'Cannot acquire reference to $GLOBALS');
        self::markCapturedByRefWrite($statements_analyzer, $context, $stmt->var);
        self::markCapturedByRefWrite($statements_analyzer, $context, $stmt->expr);

        // Usage through a reference held by a property or array item can't be tracked, so the referenced
        // variable counts as used, like the value of a regular assignment to one.
        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = $was_inside_general_use
            || $stmt->var instanceof PropertyFetch
            || $stmt->var instanceof PhpParser\Node\Expr\StaticPropertyFetch
            || $stmt->var instanceof ArrayDimFetch;

        // the fetch below remembers the item it reads whether it is set or not: only one known before may be set
        $pre_rhs_var_id = $stmt->expr instanceof ArrayDimFetch
            ? ExpressionIdentifier::getExtendedVarId(
                $stmt->expr,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            )
            : null;
        $rhs_was_set = $pre_rhs_var_id !== null && isset($context->vars_in_scope[$pre_rhs_var_id]);
        // the fetch takes the item as set: what was known of it before is lost
        $rhs_was_possibly_undefined = $rhs_was_set
            && ($context->vars_in_scope[$pre_rhs_var_id]->possibly_undefined
                || $context->vars_in_scope[$pre_rhs_var_id]->possibly_undefined_from_try);

        $was_inside_by_ref_offset = $context->inside_by_ref_offset;
        $context->inside_by_ref_offset = $stmt->expr instanceof ArrayDimFetch;

        if ($stmt->expr instanceof PropertyFetch) {
            $stmt->expr->setAttribute(InstancePropertyFetchAnalyzer::REFERENCE_TO_NULL_ATTRIBUTE, true);
        }

        ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context, false, null, null, true);
        $context->inside_by_ref_offset = $was_inside_by_ref_offset;
        $context->inside_general_use = $was_inside_general_use;

        PropertyWrites::record($statements_analyzer, $context, $stmt->expr);
        PropertyWrites::record($statements_analyzer, $context, $stmt->var);

        $rhs_var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->expr,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($stmt->expr instanceof ArrayDimFetch) {
            self::makeReferencedArrayNonNull($statements_analyzer, $stmt->expr, $context);

            // the binding creates the item: the array has it, whatever an assertion on a nested offset left of it
            if ($rhs_var_id !== null
                && isset($context->vars_in_scope[$rhs_var_id])
                && $context->vars_in_scope[$rhs_var_id]->possibly_missing_offset
            ) {
                $context->vars_in_scope[$rhs_var_id] = $context->vars_in_scope[$rhs_var_id]->setProperties([
                    'possibly_missing_offset' => false,
                ]);
            }
        }

        if ($stmt->var instanceof PhpParser\Node\Expr\StaticPropertyFetch
            && !self::analyzeStaticPropertyReferenceTarget($statements_analyzer, $stmt->var, $context)
        ) {
            return false;
        }

        $lhs_var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($lhs_var_id === '$this' && IssueBuffer::acceptsOrRecords(
            new InvalidScope(
                'Cannot re-assign ' . $lhs_var_id,
                new CodeLocation($statements_analyzer, $stmt->var),
            ),
            $statements_analyzer->getSuppressedIssues(),
        )) {
            return true;
        }

        $doc_comment = $stmt->getDocComment() ?? $from_stmt?->getDocComment();
        if ($doc_comment) {
            $var_comments = CommentAnalyzer::getVarComments($doc_comment, $statements_analyzer, $stmt);

            if ($var_comments !== [] && $var_comments[0]->type !== null && $var_comments[0]->var_id === null) {
                IssueBuffer::maybeAdd(
                    new InvalidDocblock(
                        "Docblock type cannot be used for reference assignment",
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        if ($lhs_var_id !== null
            && $rhs_var_id === null
            && $stmt->var instanceof PhpParser\Node\Expr\Variable
            && ($stmt->expr instanceof PhpParser\Node\Expr\FuncCall
                || $stmt->expr instanceof PhpParser\Node\Expr\MethodCall
                || $stmt->expr instanceof PhpParser\Node\Expr\StaticCall
            )
            && ($return_type = $statements_analyzer->node_data->getType($stmt->expr))
            && $return_type->by_ref
        ) {
            // The call returns a reference whose target is outside the local variable map.
            // A normal assignment still handles its type, annotations, diagnostics and data flow.
            // Detach any previous PHP-level alias before assigning the new value.
            self::releaseBinding($statements_analyzer, $context, $stmt->var, $lhs_var_id, $return_type);
            // Reuse the already analyzed return type without evaluating the call a second time.
            $assignment_type = self::analyze(
                $statements_analyzer,
                $stmt->var,
                null,
                $return_type,
                $context,
                $doc_comment,
                null,
                $from_stmt === null ? $stmt : null,
            );

            // Binding the returned reference does not write through the previous alias.
            if (isset($context->vars_in_scope[$lhs_var_id])) {
                $context->vars_in_scope[$lhs_var_id] = $context->vars_in_scope[$lhs_var_id]->setByRef(true);
            }
            $context->references_to_external_scope[$lhs_var_id] = true;

            // The assignment expression itself evaluates to the referenced value.
            if ($from_stmt === null && $assignment_type !== null) {
                $statements_analyzer->node_data->setType($stmt, $assignment_type->setByRef(false));
            }

            return true;
        }

        // `$array[] = &$variable`, or a property that may be read anywhere
        if ($rhs_var_id !== null
            && $stmt->expr instanceof PhpParser\Node\Expr\Variable
            && ($lhs_var_id === null || self::isPropertyOrItemOfOne($stmt->var))
        ) {
            self::markReadThroughReference($statements_analyzer, $context, $rhs_var_id);
        }

        if ($lhs_var_id === null || $rhs_var_id === null) {
            if ($stmt->expr instanceof ArrayDimFetch) {
                ArrayAssignmentAnalyzer::taintReferencedArrayKeys($statements_analyzer, $stmt->expr, $context);
            }

            return false;
        }

        // Sometimes the $rhs_var_id isn't set in $vars_in_scope, for example if it's an unknown array offset.
        $context->vars_in_scope[$rhs_var_id] ??= $statements_analyzer->node_data->getType($stmt->expr)
            ?? Type::getMixed();

        $rhs_offset_is_set = $stmt->expr instanceof ArrayDimFetch
            ? self::getOffsetSetState($statements_analyzer, $stmt->expr)
            : null;

        $rhs_type = $context->vars_in_scope[$rhs_var_id];
        $rhs_possibly_undefined = $rhs_type->possibly_undefined || $rhs_type->possibly_undefined_from_try
            || $rhs_was_possibly_undefined
            // an offset of unknown key is taken as set, as a read of it is, but not by a binding in a condition,
            // like `null === $x = &$cache[$k]`, which checks whether the binding created it
            || ($context->inside_conditional
                && $stmt->expr instanceof ArrayDimFetch
                && !$rhs_was_set
                && $rhs_offset_is_set !== true);

        // binding a reference to a variable or an offset that is not set creates it as null (a superglobal read
        // is taken as defined)
        if ($rhs_possibly_undefined) {
            $context->vars_in_scope[$rhs_var_id] = self::createAsNull($rhs_type, $rhs_var_id);
        } elseif ($stmt->expr instanceof ArrayDimFetch
            && !$rhs_was_set
            && !$rhs_type->isNullable()
            && !$rhs_type->hasMixed()
            && $rhs_offset_is_set !== true
            && $statements_analyzer->node_data->getType($stmt->expr->var)?->isArray() === true
        ) {
            // an offset of unknown key outside a condition is taken as set, as a read of it is, but the binding
            // creates it as null when it is not: a check against null is no contradiction
            $context->vars_in_scope[$rhs_var_id] = $rhs_type->getBuilder()->addType(new TNull())->freeze()
                ->setProperties(['ignore_nullable_issues' => true]);
        }

        if ($stmt->expr instanceof ArrayDimFetch && $rhs_offset_is_set === false) {
            self::createBoundOffsetInShape($statements_analyzer, $stmt->expr, $context, $rhs_var_id);
        }

        // the binding may have created it: what was known of it not being set holds no more
        if ($rhs_possibly_undefined
            || ($stmt->expr instanceof ArrayDimFetch && !$rhs_was_set && $rhs_offset_is_set !== true)
        ) {
            $context->removeVarFromConflictingClauses($rhs_var_id);
        }

        // bound to itself, it stays bound to what it was: the binding only creates it when it is not set
        if ($lhs_var_id === $rhs_var_id) {
            self::constrainReferenceToProperty(
                $statements_analyzer,
                $stmt,
                $lhs_var_id,
                $rhs_var_id,
                $rhs_was_set,
                $rhs_possibly_undefined,
                $context,
            );

            if ($from_stmt === null) {
                $statements_analyzer->node_data->setType($stmt, $context->vars_in_scope[$rhs_var_id]->setByRef(false));
            }

            return true;
        }

        FunctionLikeAnalyzer::unbindByRefParam($statements_analyzer->codebase, $context, $lhs_var_id);
        $context->forgetReferencesPossiblyBound($lhs_var_id);

        if ($rhs_var_id === '$GLOBALS[\'' . substr($lhs_var_id, 1) . '\']') {
            $context->bound_globals[$lhs_var_id] = VariableFetchAnalyzer::getGlobalType(
                $lhs_var_id,
                $statements_analyzer->codebase->analysis_php_version_id,
            );
        }

        // at file scope, the variable is a global of its own
        if (!$context->is_global
            && $stmt->var instanceof PhpParser\Node\Expr\Variable
            && preg_match('/^\$GLOBALS\[\'([a-zA-Z0-9_\x80-\xff]+)\'\]$/D', $rhs_var_id, $matches) === 1
            && ($taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
        ) {
            $context->by_ref_param_out_nodes[$lhs_var_id]
                = GlobalAnalyzer::getGlobalNode($taint_flow_graph, $matches[1]);
        }

        $context->detachReferencesTo($lhs_var_id);

        if (isset($context->references_in_scope[$lhs_var_id])) {
            // Decrement old referenced variable's reference count
            $context->decrementReferenceCount($lhs_var_id);

            // Remove old reference parent node so previously referenced variable usage doesn't count as reference usage
            $old_type = $context->vars_in_scope[$lhs_var_id];
            $old_parent_nodes = $old_type->parent_nodes;
            foreach ($old_parent_nodes as $old_parent_node_id => $_) {
                if (str_starts_with($old_parent_node_id, "$lhs_var_id from ")) {
                    unset($old_parent_nodes[$old_parent_node_id]);
                }
            }

            // still a reference to the variable it was bound to, which keeps the new type
            $context->vars_in_scope[$lhs_var_id] = $old_type->setParentNodes(
                $old_parent_nodes,
                $old_type->propagate_parent_nodes,
            );
        }
        // When assigning an existing reference as a reference it removes the
        // old reference, so it's no longer potentially from a confusing scope.
        unset($context->references_possibly_from_confusing_scope[$lhs_var_id]);
        $rhs_is_external = self::isReferencedExprExternal($statements_analyzer, $stmt->expr, $rhs_var_id, $context);
        unset($context->references_to_external_scope[$lhs_var_id]);
        if ($rhs_is_external !== null) {
            $context->references_to_external_scope[$lhs_var_id] = $rhs_is_external;
        }

        if ($stmt->var instanceof ArrayDimFetch) {
            self::bindItemToReference($statements_analyzer, $stmt->var, $lhs_var_id, $rhs_var_id, $context);
        }

        // the variable is another value now: what was known of it before holds no more, unlike what is known of the
        // variables it was bound to
        unset($context->references_in_scope[$lhs_var_id]);
        $context->removeVarFromConflictingClauses($lhs_var_id);

        // the variable the chain starts from, so no reference points to another reference: it may be out of scope
        $referenced_var_id = $context->references_in_scope[$rhs_var_id] ?? $rhs_var_id;

        $context->vars_in_scope[$lhs_var_id] = &$context->vars_in_scope[$rhs_var_id];
        $context->hasVariable($lhs_var_id);
        $context->references_in_scope[$lhs_var_id] = $referenced_var_id;
        $context->referenced_counts[$referenced_var_id] = ($context->referenced_counts[$referenced_var_id] ?? 0) + 1;
        $context->forgetReferencesReleasedFromBoundOnes($lhs_var_id);
        if ($statements_analyzer->isReadThroughReference($rhs_var_id)) {
            $statements_analyzer->markCapturedByReference($lhs_var_id, true);
        }
        self::constrainReferenceToProperty(
            $statements_analyzer,
            $stmt,
            $lhs_var_id,
            $rhs_var_id,
            $rhs_was_set,
            $rhs_possibly_undefined,
            $context,
        );

        unset($context->cond_referenced_var_ids[$lhs_var_id]);
        $context->assigned_var_ids[$lhs_var_id] = (int) $stmt->var->getAttribute('startFilePos');
        $context->possibly_assigned_var_ids[$lhs_var_id] = true;

        $lhs_location = new CodeLocation($statements_analyzer, $stmt->var);
        if (!$stmt->var instanceof ArrayDimFetch
            && !$stmt->var instanceof PropertyFetch
            && !$stmt->var instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            // If left-hand-side is an array offset or object property, usage is too difficult to track,
            // so it's not registered as an unused variable (this mirrors behavior for non-references).
            $context->vars_possibly_in_scope[$lhs_var_id] = true;

            if (!$statements_analyzer->hasVariable($lhs_var_id)) {
                $statements_analyzer->registerVariable($lhs_var_id, $lhs_location, $context->branch_point);
            } else {
                $statements_analyzer->registerVariableAssignment($lhs_var_id, $lhs_location);
            }
        }

        $lhs_node = DataFlowNode::getForAssignment($lhs_var_id, $lhs_location);

        // a read of the variable where it is only possibly bound is linked to its assignments, not to its type
        foreach ($context->vars_in_scope[$lhs_var_id]->parent_nodes as $parent_node) {
            $statements_analyzer->variable_use_graph?->addPath($parent_node, $lhs_node, '=');
        }

        $context->vars_in_scope[$lhs_var_id] =
            $context->vars_in_scope[$lhs_var_id]->addParentNodes([$lhs_node->id => $lhs_node]);

        // The assignment expression itself evaluates to the referenced value.
        if ($from_stmt === null && isset($context->vars_in_scope[$lhs_var_id])) {
            $statements_analyzer->node_data->setType($stmt, $context->vars_in_scope[$lhs_var_id]->setByRef(false));
        }

        return true;
    }

    /**
     * The declared type of the items of the array a property holds that $expr fetches: what a `foreach` by reference
     * over it may write. Null like for getReferencedPropertyType().
     */
    public static function getReferencedPropertyItemType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
    ): ?Union {
        $property_ids = [];

        return self::getReferencedPropertyType(
            $statements_analyzer,
            new VirtualArrayDimFetch($expr, null, $expr->getAttributes()),
            $context,
            $property_ids,
        );
    }

    /**
     * The declared type of the property, or of the item of an array a property holds, that $expr fetches: what a
     * reference to it may hold. Null when such a reference can't be analyzed (a readonly, hooked, undeclared or magic
     * property, properties of different types of the possible objects, an item of something else than an array).
     *
     * @param list<string> $property_ids
     * @param-out list<string> $property_ids
     */
    public static function getReferencedPropertyType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
        array &$property_ids,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;

        if ($expr instanceof ArrayDimFetch) {
            $array_type = self::getReferencedPropertyType($statements_analyzer, $expr->var, $context, $property_ids);

            if ($array_type === null) {
                return null;
            }

            $key_type = $expr->dim ? $statements_analyzer->node_data->getType($expr->dim) : null;
            $key = null;

            if ($key_type?->isSingleIntLiteral()) {
                $key = $key_type->getSingleIntLiteral()->value;
            } elseif ($key_type?->isSingleStringLiteral()) {
                $key = $key_type->getSingleStringLiteral()->value;
            }

            $item_types = [];

            foreach ($array_type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TMixed) {
                    return Type::getMixed();
                }

                if ($atomic_type instanceof TNull) {
                    // binding the reference turns null into an array
                    continue;
                }

                if ($atomic_type instanceof TKeyedArray) {
                    $item_types[] = $key !== null && isset($atomic_type->properties[$key])
                        ? $atomic_type->properties[$key]->setPossiblyUndefined(false)
                        : $atomic_type->getGenericValueType();
                } elseif ($atomic_type instanceof TArray) {
                    $item_types[] = $atomic_type->type_params[1];
                } else {
                    return null;
                }
            }

            return $item_types !== [] ? Type::combineUnionTypeArray($item_types, $codebase) : null;
        }

        if ($expr instanceof PropertyFetch) {
            $object_type = $statements_analyzer->node_data->getType($expr->var);

            if (!$expr->name instanceof PhpParser\Node\Identifier || $object_type === null) {
                return null;
            }

            $property_name = $expr->name->name;
            $property_type = null;

            foreach ($object_type->getAtomicTypes() as $atomic_type) {
                if (!$atomic_type instanceof TNamedObject
                    || !$codebase->classlike_storage_provider->has($atomic_type->value)
                ) {
                    return null;
                }

                $receiver = $atomic_type instanceof TGenericObject ? $atomic_type : null;
                $template_types = $codebase->classlike_storage_provider->get($atomic_type->value)->template_types;

                // an object of a templated class without its type arguments has their bounds, but `$this` has the
                // templates themselves
                if ($receiver === null
                    && $template_types !== null
                    && $template_types !== []
                    && !($expr->var instanceof PhpParser\Node\Expr\Variable && $expr->var->name === 'this')
                ) {
                    $receiver = new TGenericObject(
                        $atomic_type->value,
                        array_values(array_map(
                            static fn(array $bounds): Union => reset($bounds),
                            $template_types,
                        )),
                    );
                }

                $object_property_type = self::getReferencedDeclaredPropertyType(
                    $codebase,
                    $atomic_type->value,
                    $property_name,
                    $receiver,
                    $property_ids,
                );

                // a write must fit the property of every possible object
                if ($object_property_type === null
                    || ($property_type !== null && $object_property_type->getId() !== $property_type->getId())
                ) {
                    return null;
                }

                $property_type = $object_property_type;
            }

            return $property_type;
        }

        if ($expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
            && $expr->name instanceof PhpParser\Node\VarLikeIdentifier
        ) {
            $static_property_id = ExpressionIdentifier::getVarId(
                $expr,
                $context->self ?? $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($static_property_id === null) {
                return null;
            }

            $fq_class_name = substr($static_property_id, 0, (int) strpos($static_property_id, '::$'));

            // `static::$p` is declared for the class the code is in
            if (strtolower($fq_class_name) === 'static') {
                $fq_class_name = $context->self ?? $statements_analyzer->getFQCLN();
            }

            if ($fq_class_name === null || !$codebase->classlike_storage_provider->has($fq_class_name)) {
                return null;
            }

            return self::getReferencedDeclaredPropertyType(
                $codebase,
                $fq_class_name,
                $expr->name->name,
                null,
                $property_ids,
            );
        }

        return null;
    }

    /**
     * @param list<string> $property_ids
     * @param-out list<string> $property_ids
     */
    private static function getReferencedDeclaredPropertyType(
        Codebase $codebase,
        string $fq_class_name,
        string $property_name,
        ?TGenericObject $receiver,
        array &$property_ids,
    ): ?Union {
        $declaring_class = $codebase->properties->getDeclaringClassForProperty(
            $fq_class_name . '::$' . $property_name,
            true,
        );

        if ($declaring_class === null) {
            return null;
        }

        $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_class);
        $property_storage = $declaring_class_storage->properties[$property_name] ?? null;

        // a hook doesn't give a reference to the property
        if ($property_storage === null
            || $property_storage->readonly
            || $property_storage->hook_get !== null
            || $property_storage->hook_set !== null
        ) {
            return null;
        }

        $property_ids[] = $declaring_class . '::$' . $property_name;

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        $property_type = InstancePropertyAssignmentAnalyzer::getExpandedPropertyType(
            $codebase,
            $fq_class_name,
            $property_name,
            $class_storage,
        );

        if ($property_type === null) {
            return Type::getMixed();
        }

        return $receiver !== null
            ? AtomicPropertyFetchAnalyzer::localizePropertyType(
                $codebase,
                $property_type,
                $receiver,
                $class_storage,
                $declaring_class_storage,
                true,
            )
            : $property_type;
    }

    /**
     * The shape of a local array holds the offset a reference bound to it created (a property keeps its declared type).
     * The chain is analysed again to write it, so it must not have side effects.
     */
    private static function createBoundOffsetInShape(
        StatementsAnalyzer $statements_analyzer,
        ArrayDimFetch $expr,
        Context $context,
        string $var_id,
    ): void {
        if (!self::isLocalArrayWithPlainOffsets($expr)) {
            return;
        }

        $created_type = $context->vars_in_scope[$var_id];

        ArrayAssignmentAnalyzer::updateArrayType(
            $statements_analyzer,
            $expr,
            null,
            $created_type,
            $context,
            true,
            false,
        );

        $context->vars_in_scope[$var_id] = $created_type;
    }

    /**
     * Whether $expr fetches an offset of a variable through keys that are a literal, a constant or a variable, which
     * can be analysed again without evaluating anything twice
     *
     * @psalm-capabilities read-props
     */
    private static function isLocalArrayWithPlainOffsets(ArrayDimFetch $expr): bool
    {
        while ($expr->var instanceof ArrayDimFetch) {
            if (!self::isPlainOffset($expr->dim)) {
                return false;
            }

            $expr = $expr->var;
        }

        return $expr->var instanceof PhpParser\Node\Expr\Variable && self::isPlainOffset($expr->dim);
    }

    /**
     * @psalm-pure
     */
    private static function isPlainOffset(?Expr $dim): bool
    {
        return $dim instanceof PhpParser\Node\Scalar\String_
            || $dim instanceof PhpParser\Node\Scalar\Int_
            || $dim instanceof PhpParser\Node\Expr\ConstFetch
            || $dim instanceof PhpParser\Node\Expr\ClassConstFetch
            || $dim instanceof PhpParser\Node\Expr\Variable;
    }

    /**
     * Whether the type of the array $expr fetches an item of says the item is set: false when a shape says it may be
     * missing, null when the type doesn't tell
     *
     * @psalm-capabilities read-props
     */
    private static function getOffsetSetState(StatementsAnalyzer $statements_analyzer, ArrayDimFetch $expr): ?bool
    {
        $array_type = $statements_analyzer->node_data->getType($expr->var);
        $key_type = $expr->dim ? $statements_analyzer->node_data->getType($expr->dim) : null;

        if ($array_type === null || $key_type === null) {
            return null;
        }

        $keys = [];

        foreach ($key_type->getAtomicTypes() as $key_atomic_type) {
            if (!$key_atomic_type instanceof TLiteralInt && !$key_atomic_type instanceof TLiteralString) {
                return null;
            }

            $keys[] = $key_atomic_type->value;
        }

        $is_set = true;

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            // the binding makes a null array one that holds the offset ({@see self::makeReferencedArrayNonNull()})
            if (($atomic_type instanceof TArray && $atomic_type->isEmptyArray()) || $atomic_type instanceof TNull) {
                $is_set = false;
                continue;
            }

            if (!$atomic_type instanceof TKeyedArray) {
                return null;
            }

            foreach ($keys as $key) {
                if (!isset($atomic_type->properties[$key])) {
                    // a list or another unsealed shape holds items it doesn't name
                    if ($atomic_type->fallback_params !== null) {
                        return null;
                    }

                    $is_set = false;
                } elseif ($atomic_type->properties[$key]->possibly_undefined) {
                    // a list keeps its shape, its optional items are those of its type
                    if ($atomic_type->fallback_params !== null && $atomic_type->is_list) {
                        return null;
                    }

                    $is_set = false;
                }
            }
        }

        return $is_set;
    }

    /**
     * PHP turns the null a local variable or a property holds into an array when an offset of it is bound by
     * reference. What is written through the reference can't be followed, so the item itself is left as it is.
     *
     * @param bool $property_root whether the root is a property a reference can be bound to (not a magic, readonly or
     *                            hooked one), checked once the binding is analysed; a local variable otherwise
     */
    private static function makeReferencedArrayNonNull(
        StatementsAnalyzer $statements_analyzer,
        ArrayDimFetch $stmt,
        Context $context,
        bool $property_root = false,
    ): void {
        $root = $stmt->var;

        while ($root instanceof ArrayDimFetch) {
            $root = $root->var;
        }

        if (!$property_root && $root instanceof PhpParser\Node\Expr\Variable) {
            if (!is_string($root->name) || $root->name === 'this') {
                return;
            }

            $root_id = '$' . $root->name;
            $root_type = $context->vars_in_scope[$root_id] ?? null;

            // the binding creates the array where the variable is not defined, unless extract() may have defined it
            if ($context->check_variables
                && ($root_type?->possibly_undefined || $root_type?->possibly_undefined_from_try)
            ) {
                $root_type = $root_type->setPossiblyUndefined(false, false);

                // a null becomes an array holding the item below
                if (!$root_type->isNull() && !$root_type->hasMixed()) {
                    $root_type = Type::combineUnionTypes(
                        $root_type,
                        Type::getEmptyArray(),
                        $statements_analyzer->codebase,
                    );
                }

                $context->vars_in_scope[$root_id] = $root_type;
                $context->removeVarFromConflictingClauses($root_id, $root_type, $statements_analyzer);
            }
        } elseif ($property_root
            && ($root instanceof PropertyFetch || $root instanceof PhpParser\Node\Expr\StaticPropertyFetch)
        ) {
            $root_id = ExpressionIdentifier::getExtendedVarId(
                $root,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($root_id === null) {
                return;
            }

            $root_type = $context->vars_in_scope[$root_id] ?? $statements_analyzer->node_data->getType($root);
        } else {
            return;
        }

        // where the binding reaches the root, PHP turns the null of an item the offset is under into an array too,
        // without a warning
        for ($holder = $stmt->var; $holder instanceof ArrayDimFetch; $holder = $holder->var) {
            $holder_id = ExpressionIdentifier::getExtendedVarId(
                $holder,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
            $holder_type = $holder_id !== null ? $context->vars_in_scope[$holder_id] ?? null : null;

            if ($holder_id === null
                || $holder_type === null
                || !$holder_type->isNullable()
                || !array_all(
                    $holder_type->getAtomicTypes(),
                    static fn(Atomic $atomic): bool => $atomic instanceof TArray
                        || $atomic instanceof TKeyedArray
                        || $atomic instanceof TNull,
                )
            ) {
                continue;
            }

            $array_type = $holder_type->getBuilder();
            $array_type->removeType('null');

            if ($array_type->isUnionEmpty()) {
                $array_type = $array_type->addType(Type::getEmptyArrayAtomic())->freeze();
            } else {
                $array_type = Type::combineUnionTypes($array_type->freeze(), Type::getEmptyArray());
            }

            $context->vars_in_scope[$holder_id] = $array_type;
            $context->removeVarFromConflictingClauses($holder_id, $array_type, $statements_analyzer);
        }

        if ($root_type === null || !$root_type->isNullable()) {
            return;
        }

        foreach ($root_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TArray
                && !$atomic_type instanceof TKeyedArray
                && !$atomic_type instanceof TNull
            ) {
                return;
            }
        }

        $array_type = $root_type->getBuilder();
        $array_type->removeType('null');

        if ($array_type->isUnionEmpty()) {
            $array_type->addType(new TNonEmptyArray([Type::getArrayKey(), Type::getMixed()]));
        }

        $array_type = $array_type->freeze();

        $context->vars_in_scope[$root_id] = $array_type;
        $context->removeVarFromConflictingClauses($root_id, $array_type, $statements_analyzer);
    }

    /**
     * The array holds what a call leaves in one of its items passed by reference, as if it was assigned to it
     *
     * @param bool $keeps_item whether the call may leave in the item the value it held
     */
    public static function assignArrayItemByRef(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union $by_ref_out_type,
        Context $context,
        bool $keeps_item = false,
    ): void {
        // the array holds what the call leaves in the item, as if it was assigned to it; the argument
        // itself keeps the type it was passed with, and its keys are not evaluated again
        $node_data = $statements_analyzer->node_data;
        $arg_type = $node_data->getType($stmt);
        $operands = ArrayAssignmentAnalyzer::getOperands($stmt);
        $node_data->markEvaluated($operands);

        try {
            ArrayAssignmentAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
                null,
                $by_ref_out_type,
                true,
                $keeps_item,
            );
        } finally {
            $node_data->unmarkEvaluated($operands);
        }

        if ($arg_type !== null) {
            $statements_analyzer->node_data->setType($stmt, $arg_type);
        }

        // and the call may read the item
        self::markReferencedLocationAsUsed($statements_analyzer, $stmt, $context);
    }

    public static function assignByRefParam(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Union $by_ref_type,
        Union $by_ref_out_type,
        Context $context,
        bool $constrain_type = true,
        bool $prevent_null = false,
        bool $out_type_holds_value = false,
        bool $may_keep_reference = false,
        bool $null_is_a_type_error = true,
        ?int $argument_offset = null,
        ?string $cased_method_id = null,
    ): void {
        // a condition holding the call is then known to assign the argument (see FormulaGenerator::getAssignedVarIds())
        $statements_analyzer->node_data->markWrittenByReference($stmt);
        self::markCapturedByRefWrite($statements_analyzer, $context, $stmt);

        if ($may_keep_reference) {
            PropertyWrites::record($statements_analyzer, $context, $stmt);
        }

        $source = $statements_analyzer->getSource();

        if ($stmt instanceof PhpParser\Node\Expr\Variable
            && is_string($stmt->name)
            && $source instanceof FunctionLikeAnalyzer
        ) {
            $source->markPassedByReference($stmt->name);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Variable && !is_string($stmt->name)) {
            self::widenVariablesAVariableVariableMayWrite(
                $statements_analyzer,
                $statements_analyzer->codebase,
                $stmt->name,
                $by_ref_out_type,
                $context,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\PropertyFetch
            && ($prop_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $stmt)) !== null
        ) {
            // the object is analysed already, with the argument
            $operands = IncDecExpressionAnalyzer::getOperands($stmt);
            $statements_analyzer->node_data->markEvaluated($operands);

            try {
                InstancePropertyAssignmentAnalyzer::analyze(
                    $statements_analyzer,
                    $stmt,
                    $prop_name,
                    null,
                    $by_ref_out_type,
                    $context,
                    modifies_value: true,
                );
            } finally {
                $statements_analyzer->node_data->unmarkEvaluated($operands);
            }

            $property_var_id = ExpressionIdentifier::getExtendedVarId(
                $stmt,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($property_var_id !== null) {
                $context->releaseKeysBoundToList($property_var_id);
                $context->removeVarFromConflictingClauses(
                    $property_var_id,
                    $by_ref_out_type,
                    $statements_analyzer,
                );
                $context->forgetMethodResultsDependingOn($property_var_id);
            }

            return;
        }

        if ($stmt instanceof PhpParser\Node\Expr\PropertyFetch
            && !$stmt->name instanceof PhpParser\Node\Identifier
            && ($object_type = $statements_analyzer->node_data->getType($stmt->var)) !== null
        ) {
            PropertyWrites::record($statements_analyzer, $context, $stmt);
            InstancePropertyAssignmentAnalyzer::markPossiblyInitialized($statements_analyzer, $stmt, $context);

            DynamicPropertyTaints::taintAssignment(
                $statements_analyzer,
                $stmt,
                $stmt->name,
                $object_type,
                null,
                $by_ref_out_type,
                $context,
                is_indirect: true,
            );
        }

        $var_id = ExpressionIdentifier::getVarId(
            $stmt,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($var_id !== null) {
            $context->releaseKeysBoundToList($var_id);
            $by_ref_out_type = $context->assignKeyOfList($var_id, $by_ref_out_type);
        }

        $codebase = $statements_analyzer->codebase;

        if ($stmt instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
            PropertyWrites::record($statements_analyzer, $context, $stmt, $by_ref_out_type);
            $property_id = StaticPropertyAssignmentAnalyzer::getPropertyId($statements_analyzer, $stmt, $context);

            if ($property_id !== null
                && $codebase->propertyExists($property_id, false)
            ) {
                ClassLikeAnalyzer::checkPropertyVisibility(
                    $property_id,
                    $context,
                    $statements_analyzer,
                    new CodeLocation($statements_analyzer, $stmt),
                    $statements_analyzer->getSuppressedIssues(),
                    true,
                    true,
                );

                // the property holds what the call leaves in it
                StaticPropertyAssignmentAnalyzer::taintPropertyWrittenByRef(
                    $statements_analyzer,
                    $stmt,
                    $by_ref_out_type,
                    $context,
                );

                $property_storage = $codebase->properties->findStorage($property_id);

                if ($property_storage !== null) {
                    $by_ref_out_type = InstancePropertyAssignmentAnalyzer::getStoredType(
                        $codebase,
                        $by_ref_out_type,
                        $property_storage->signature_type,
                    );
                }
            }

            StaticPropertyAssignmentAnalyzer::addAssignedTypeToAliases(
                $statements_analyzer,
                $stmt,
                $context,
                $by_ref_out_type,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            self::assignArrayItemByRef(
                $statements_analyzer,
                $stmt,
                $by_ref_out_type,
                $context,
                keeps_item: !$out_type_holds_value,
            );
        }

        if ($var_id) {
            $var_not_in_scope = false;
            $is_certain_write = false;

            $declared_type = ($context->byref_constraints[$var_id] ?? null)?->declared_type;

            // what the variable is assigned later is written to the parameter only if the function-like keeps the
            // reference, but what the parameter is assigned is already written to what the variable references
            if (!$by_ref_type->hasMixed()
                && $constrain_type
                && ($may_keep_reference
                    || ($declared_type && !UnionTypeComparator::isContainedBy($codebase, $by_ref_type, $declared_type)))
            ) {
                $context->byref_constraints[$var_id] = new ReferenceConstraint(
                    $by_ref_type,
                    declared_type: $declared_type,
                );
            }

            if (!$context->hasVariable($var_id)) {
                $context->vars_possibly_in_scope[$var_id] = true;

                if (!$statements_analyzer->hasVariable($var_id)) {
                    $location = new CodeLocation($statements_analyzer, $stmt);

                    if ($constrain_type
                        && $prevent_null
                        && !$by_ref_type->isMixed()
                        && !$by_ref_type->isNullable()
                        && !str_contains($var_id, '->')
                        && !str_contains($var_id, '::')
                    ) {
                        IssueBuffer::maybeAdd(
                            $null_is_a_type_error
                                ? new NullReference('Not expecting null argument passed by reference', $location)
                                : new NullArgument(
                                    $argument_offset !== null && $cased_method_id !== null
                                        ? 'Argument ' . ($argument_offset + 1) . ' of ' . $cased_method_id
                                            . ' cannot be null, undefined variable passed by reference to parameter'
                                            . ' with type ' . $by_ref_type->getId()
                                        : 'Not expecting null argument passed by reference',
                                    $location,
                                    $cased_method_id,
                                ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }

                    if ($stmt instanceof PhpParser\Node\Expr\Variable) {
                        $statements_analyzer->registerVariable(
                            $var_id,
                            $location,
                            $context->branch_point,
                        );

                        if ($statements_analyzer->data_flow_graph) {
                            $byref_node = DataFlowNode::getForAssignment($var_id, $location);

                            $statements_analyzer->data_flow_graph->addPath(
                                $byref_node,
                                DataFlowNode::getForVariableUse(),
                                'variable-use',
                            );
                        }
                    }

                    $context->hasVariable($var_id);
                } else {
                    $var_not_in_scope = true;
                }
            } elseif ($var_id === '$this') {
                // don't allow changing $this
                return;
            } else {
                $existing_type = $context->vars_in_scope[$var_id];

                // removes dependent vars from $context
                $context->removeDescendents(
                    $var_id,
                    $existing_type,
                    $by_ref_type,
                    $statements_analyzer,
                );

                // unless the parent nodes of the out type are those of what the function-like left
                // in the parameter, the value passed to it may still be there
                if (!$out_type_holds_value) {
                    $by_ref_out_type = $by_ref_out_type->addParentNodes(
                        $statements_analyzer->data_flow_graph && $statements_analyzer->taint_flow_graph
                            ? $statements_analyzer->taint_flow_graph->changeParameters(
                                $statements_analyzer->data_flow_graph,
                                $existing_type->parent_nodes,
                                DataFlowNode::getForAssignment(
                                    $var_id . ' after a call',
                                    new CodeLocation($statements_analyzer, $stmt),
                                ),
                            )
                            : $existing_type->parent_nodes,
                    );
                }

                // `&&` gives its right operand only the variables its left one is recorded to assign
                $is_certain_write = !$context->inside_conditional && !$context->inside_logical_operand;
            }

            if ($is_certain_write) {
                $context->possibly_assigned_var_ids[$var_id] = true;
            } else {
                $context->assigned_var_ids[$var_id] = (int) $stmt->getAttribute('startFilePos');
            }

            $context->vars_in_scope[$var_id] = $by_ref_out_type;
            $context->writeToReferencesPossiblyBound($var_id, $by_ref_out_type, $codebase);
            if ($context->references_in_scope) {
                ArrayAssignmentAnalyzer::updateArraysHoldingBoundItem(
                    $statements_analyzer,
                    $context,
                    $var_id,
                    new CodeLocation($statements_analyzer, $stmt),
                );
            }

            $stmt_type = $statements_analyzer->node_data->getType($stmt);

            if (!$stmt_type || $stmt_type->isNever()) {
                $statements_analyzer->node_data->setType($stmt, $by_ref_type);
            }

            if ($var_not_in_scope && $stmt instanceof PhpParser\Node\Expr\Variable) {
                $statements_analyzer->registerPossiblyUndefinedVariable($var_id, $stmt);
            }
        }
    }

    /**
     * Analyses the key of a destructured item, which PHP evaluates when it assigns the item, after the items before it,
     * and gives the key or position it takes
     */
    private static function analyzeDestructuredKey(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\ArrayItem $item,
        int $offset,
        Context $context,
    ): string|int|null {
        if ($item->key) {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            ExpressionAnalyzer::analyze($statements_analyzer, $item->key, $context);

            $context->inside_general_use = $was_inside_general_use;

            if (self::isChangedByLoop($item->key)) {
                return null;
            }
        }

        return self::getDestructuredOffsetValue($statements_analyzer, $item, $offset);
    }

    /**
     * @psalm-pure
     */
    private static function isChangedByLoop(PhpParser\Node\Expr $key): bool
    {
        return $key->getAttribute(self::CHANGED_BY_LOOP_ATTRIBUTE) === true;
    }

    /**
     * The key of a destructured item when it is a single literal, or its position, null if it has another key
     *
     * @psalm-capabilities read-props
     */
    public static function getDestructuredOffsetValue(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\ArrayItem $item,
        int $offset,
    ): string|int|null {
        if (!$item->key) {
            return $offset;
        }

        if ($item->key instanceof PhpParser\Node\Scalar\Int_) {
            return $item->key->value;
        }

        if ($item->key instanceof PhpParser\Node\Scalar\String_) {
            $key_value = $item->key->value;
        } else {
            $key_type = $statements_analyzer->node_data->getType($item->key);

            if ($key_type === null) {
                return null;
            }

            if ($key_type->isSingleIntLiteral()) {
                return $key_type->getSingleIntLiteral()->value;
            }

            if (!$key_type->isSingleStringLiteral()) {
                return null;
            }

            $key_value = $key_type->getSingleStringLiteral()->value;
        }

        $string_to_int = ArrayAnalyzer::getLiteralArrayKeyInt($key_value);

        return $string_to_int !== false ? $string_to_int : $key_value;
    }

    /**
     * What a destructured item takes from the array: what its literal key or position holds, through a node of its
     * own, which keeps it apart from the other items of an array whose type has no shape. The array is what
     * $array_type holds: the value assigned, the item of the array a foreach goes over, or the item of the array an
     * outer destructuring takes it from.
     */
    private static function taintDestructuredItem(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $array,
        ?string $array_id,
        Union $array_type,
        string|int|null $offset_value,
        Union $item_type,
    ): Union {
        if (!$statements_analyzer->data_flow_graph) {
            return $item_type;
        }

        if ($offset_value === null) {
            $offset_type = Type::getArrayKey();
            $keyed_array_var_id = null;
        } else {
            $offset_type = is_int($offset_value) ? Type::getInt(false, $offset_value) : Type::getString($offset_value);
            $keyed_array_var_id = ($array_id ?? 'destructured') . '[\'' . $offset_value . '\']';
        }

        ArrayFetchAnalyzer::taintArrayFetch(
            $statements_analyzer,
            $array,
            $keyed_array_var_id,
            $item_type,
            $offset_type,
            null,
            $array_type,
        );

        return $item_type;
    }

    /**
     * The type of an item destructured from an ArrayAccess object, which offsetGet() gives: the return type of its
     * offsetGet(), else the values of its ArrayAccess parameters
     */
    private static function getArrayAccessItemType(
        StatementsAnalyzer $statements_analyzer,
        Atomic $atomic_type,
        Codebase $codebase,
    ): Union {
        if (!$atomic_type instanceof TNamedObject) {
            return Type::getMixed();
        }

        $array_access_value_type = null;

        // of the part of an intersection that has offsetGet()
        foreach ([$atomic_type, ...$atomic_type->getIntersectionTypes()] as $part) {
            if (!$part instanceof TNamedObject) {
                continue;
            }

            $array_access_value_type = ForeachAnalyzer::getArrayAccessValueType($part, $codebase)
                ?? $array_access_value_type;

            $offset_get_type = ArrayFetchAnalyzer::getDeclaredOffsetGetType(
                $codebase,
                $part,
                $statements_analyzer,
            );

            if ($offset_get_type && !$offset_get_type->isMixed()) {
                return $offset_get_type;
            }

            if ($array_access_value_type && !$array_access_value_type->isMixed()) {
                return $array_access_value_type;
            }
        }

        return $array_access_value_type ?? Type::getMixed();
    }

    /**
     * The values of the shape keys that a key of no single literal value may select, and the type of the keys of the
     * fallback it may also select, if any
     */
    private static function getSelectableShapeValueType(
        StatementsAnalyzer $statements_analyzer,
        TKeyedArray $array,
        PhpParser\Node\ArrayItem $item,
        ?Union &$fallback_key_type,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;

        $key_type = $item->key && !self::isChangedByLoop($item->key)
            ? $statements_analyzer->node_data->getType($item->key)
            : null;
        $key_type ??= Type::getArrayKey();

        $item_type = null;

        // a numeric string selects an int key too
        foreach ($array->properties as $key => $property) {
            $string_key_type = Type::getString((string) $key);
            $int_key_type = is_int($key) ? Type::getInt(false, $key) : null;

            if (UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $string_key_type, $key_type)
                || ($int_key_type
                    && UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $int_key_type, $key_type))
            ) {
                $item_type = Type::combineUnionTypes($property->setPossiblyUndefined(false), $item_type);
            }
        }

        // the array casts the keys it is read with
        $other_key_types = array_filter(
            ArrayAnalyzer::castArrayKeyType($key_type)->getAtomicTypes(),
            static fn(Atomic $atomic): bool => !($atomic instanceof TLiteralInt || $atomic instanceof TLiteralString)
                || !isset($array->properties[$atomic->value]),
        );

        $fallback_key_types = $array->fallback_params === null
            ? []
            : array_filter(
                $other_key_types,
                static fn(Atomic $atomic): bool => UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    new Union([$atomic]),
                    $array->fallback_params[0],
                )
                    // a string key of the fallback may be an int in the array
                    || ((new Union([$atomic]))->isInt(true)
                        && ArrayAnalyzer::mayHideIntKey($array->fallback_params[0])
                        && ArrayFetchAnalyzer::mayBeAnUnlistedIntKey($array, new Union([$atomic]))),
            );

        $fallback_key_type = $fallback_key_types !== [] ? new Union($fallback_key_types) : null;

        return $item_type;
    }

    /**
     * The type of what a destructured item takes from an array, null if the array can't have it
     */
    private static function getDestructuredArrayItemType(
        StatementsAnalyzer $statements_analyzer,
        TArray|TKeyedArray $array,
        PhpParser\Node\ArrayItem $item,
        string|int|null $offset_value,
        bool &$can_be_empty,
    ): ?Union {
        $location = new CodeLocation($statements_analyzer, $item->value);

        if ($array instanceof TArray) {
            $can_be_empty = !$array instanceof TNonEmptyArray;

            // an empty array has no item
            if ($array->type_params[1]->isNever()) {
                return null;
            }

            if ($offset_value !== null) {
                $codebase = $statements_analyzer->codebase;
                $expected_offset_type = $array->type_params[0]->hasMixed()
                    ? Type::getArrayKey()
                    : $array->type_params[0];
                $offset_type = is_int($offset_value)
                    ? Type::getInt(false, $offset_value)
                    : Type::getString($offset_value);

                if (UnionTypeComparator::isContainedBy($codebase, $offset_type, $expected_offset_type, true)) {
                    $config = $codebase->config;

                    if (is_string($offset_value)
                        && $config->ensure_array_string_offsets_exist
                        && (!$array instanceof TNonEmptyArray || !$array->type_params[0]->isSingleStringLiteral())
                    ) {
                        IssueBuffer::maybeAdd(
                            new PossiblyUndefinedStringArrayOffset('Possibly undefined array key', $location),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    } elseif (is_int($offset_value) && $config->ensure_array_int_offsets_exist) {
                        IssueBuffer::maybeAdd(
                            new PossiblyUndefinedIntArrayOffset('Possibly undefined array key', $location),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }
            }

            return $array->type_params[1];
        }

        if ($offset_value !== null && isset($array->properties[$offset_value])) {
            $item_type = $array->properties[$offset_value];

            if (!$item_type->possibly_undefined) {
                $can_be_empty = false;

                return $item_type;
            }

            $item_type = $item_type->setPossiblyUndefined(false);

            // like a direct read of the key, a missing one gives null unless the issue is suppressed, or the
            // array is a generic list, whose first item is read as its value type
            return IssueBuffer::accepts(
                new PossiblyUndefinedArrayOffset('Possibly undefined array key', $location),
                $statements_analyzer->getSuppressedIssues(),
            ) && !$array->isGenericList()
                ? $item_type->getBuilder()->addType(new TNull)->freeze()
                : $item_type;
        }

        $item_type = null;

        $fallback_key_type = null;

        if ($offset_value === null) {
            $item_type = self::getSelectableShapeValueType(
                $statements_analyzer,
                $array,
                $item,
                $fallback_key_type,
            );

            if ($fallback_key_type === null) {
                return $item_type;
            }
        }

        if (!$array->fallback_params || ($array->is_list && is_string($offset_value))) {
            return null;
        }

        $config = $statements_analyzer->codebase->config;

        // a key that is no single literal is a string or an int as the type of the keys that select the fallback says,
        // a template as its bound does
        $may_be_string = $fallback_key_type === null && is_string($offset_value);
        $may_be_int = $fallback_key_type === null && !is_string($offset_value);
        $fallback_keys = $fallback_key_type ? array_values($fallback_key_type->getAtomicTypes()) : [];

        while ($fallback_keys) {
            $fallback_key = array_shift($fallback_keys);

            if ($fallback_key instanceof TTemplateParam) {
                array_push($fallback_keys, ...array_values($fallback_key->as->getAtomicTypes()));

                continue;
            }

            $may_be_string = $may_be_string
                || $fallback_key instanceof TString
                || $fallback_key instanceof TArrayKey
                || $fallback_key instanceof TMixed;
            $may_be_int = $may_be_int || !$fallback_key instanceof TString;
        }

        if ($may_be_string && $config->ensure_array_string_offsets_exist) {
            IssueBuffer::maybeAdd(
                new PossiblyUndefinedStringArrayOffset('Possibly undefined array key', $location),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($may_be_int && $config->ensure_array_int_offsets_exist) {
            IssueBuffer::maybeAdd(
                new PossiblyUndefinedIntArrayOffset('Possibly undefined array key', $location),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        return Type::combineUnionTypes($array->fallback_params[1], $item_type);
    }

    /**
     * Report non-array accesses in a destructuring assignment.
     * A null atomic type is reported later, if no keyed-array item was directly assigned.
     */
    private static function checkDestructuredArrayAccess(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $var,
        Atomic $assign_value_atomic_type,
        Union $assign_value_type,
        ?string $array_id,
    ): bool {
        if ($assign_value_atomic_type instanceof TMixed) {
            IssueBuffer::maybeAdd(
                new MixedArrayAccess(
                    'Cannot access array value on mixed variable '
                        . self::getArrayName($statements_analyzer, $array_id),
                    new CodeLocation($statements_analyzer, $var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        } elseif ($assign_value_atomic_type instanceof TNull) {
            return true;
        } elseif (!$assign_value_type->isNever()
            && !$assign_value_atomic_type instanceof TArray
            && !$assign_value_atomic_type instanceof TKeyedArray
            && !$assign_value_type->hasArrayAccessInterface($statements_analyzer->codebase)
        ) {
            $is_possibly_array = $assign_value_type->hasArray() || $assign_value_type->hasMixed();

            if ($is_possibly_array
                && $assign_value_atomic_type instanceof TFalse
                && $assign_value_type->ignore_falsable_issues
            ) {
                return false;
            }

            $message = 'Cannot access array value on non-array variable '
                . self::getArrayName($statements_analyzer, $array_id)
                . ' of type ' . $assign_value_atomic_type->getId();
            $location = new CodeLocation($statements_analyzer, $var);

            IssueBuffer::maybeAdd(
                $is_possibly_array
                    ? new PossiblyInvalidArrayAccess($message, $location)
                    : new InvalidArrayAccess($message, $location),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        return false;
    }

    /**
     * What the messages call a destructured array
     */
    private static function getArrayName(StatementsAnalyzer $statements_analyzer, ?string $array_id): string
    {
        return NullsafeAnalyzer::getDisplayName($array_id, $statements_analyzer->getFilePath()) ?? '(expression)';
    }

    /**
     * The variables an assignment target assigns
     *
     * @return array<string, true>
     */
    public static function getTargetVarIds(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $var): array
    {
        $var_id = ExpressionIdentifier::getExtendedVarId($var, $statements_analyzer->getFQCLN(), $statements_analyzer);

        return $var_id !== null ? [$var_id => true] : self::getDestructuredVarIds($var);
    }

    /**
     * Assigns the item of $array_type at $offset_value to a target of a destructuring, like `$target = ...` does. A
     * value that can be anything gives the item no type to carry what it takes, so the item is fetched from the value
     * here.
     *
     * @param bool $reports_mixed whether an item of a known mixed type is reported
     * @param bool $adds_null PHP assigns null to every target of a destructured null
     * @param list<VarDocblockComment> $var_comments
     */
    private static function assignDestructuredItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\ArrayItem $item,
        ?Union $item_type,
        bool $reports_mixed,
        bool $adds_null,
        array $var_comments,
        PhpParser\Node\Expr $array,
        ?string $array_id,
        Union $array_type,
        string|int|null $offset_value,
    ): void {
        $var = $item->value;

        // an item of no known type is reported once for the whole destructuring
        $suppress_mixed_assignment = ($item_type === null || !$reports_mixed)
            && !isset($statements_analyzer->getSuppressedIssues()['MixedAssignment']);

        $item_type = GlobalStateAnalyzer::propagateToItem($item_type ?? Type::getMixed(), $array_type);

        if ($adds_null) {
            $item_type = $item_type->getBuilder()->addType(new TNull)->freeze();
        }

        if (!self::isDestructuring($var) && ($array_type->hasMixed() || $array_type->isFromTypeVariable())) {
            $item_type = $item_type->addParentNodes(self::taintDestructuredItem(
                $statements_analyzer,
                $array,
                $array_id,
                $array_type,
                $offset_value,
                Type::getMixed(),
            )->parent_nodes);
        }

        if ($item->byRef
            && $var instanceof PhpParser\Node\Expr\Variable
            && is_string($var->name)
            && $var->name !== 'this'
        ) {
            self::releaseBinding($statements_analyzer, $context, $var, '$' . $var->name, $item_type);
        }

        if ($item->byRef) {
            PropertyWrites::record($statements_analyzer, $context, $var);
        }

        if ($suppress_mixed_assignment) {
            $statements_analyzer->addSuppressedIssues(['MixedAssignment']);
        }

        try {
            self::analyze(
                $statements_analyzer,
                $var,
                null,
                $item_type,
                $context,
                null,
                destructuring_var_comments: $var_comments,
                destructuring_adds_null: $adds_null,
            );
        } finally {
            if ($suppress_mixed_assignment) {
                $statements_analyzer->removeSuppressedIssues(['MixedAssignment']);
            }
        }
    }

    /**
     * @psalm-pure
     * @psalm-assert-if-true PhpParser\Node\Expr\List_|PhpParser\Node\Expr\Array_ $target
     */
    private static function isDestructuring(PhpParser\Node\Expr $target): bool
    {
        return $target instanceof PhpParser\Node\Expr\List_ || $target instanceof PhpParser\Node\Expr\Array_;
    }

    /**
     * Reports a literal key or position the arrays the value may be surely lack: sealed shapes without it, and lists
     * for a string key
     */
    private static function checkDestructuredOffsetExists(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $var,
        Union $array_type,
        string|int $offset_value,
    ): void {
        $has_type_without_key = false;
        $has_other_type = false;

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if (($atomic_type instanceof TKeyedArray
                    && !isset($atomic_type->properties[$offset_value])
                    && ($atomic_type->fallback_params === null
                        || ($atomic_type->is_list && is_string($offset_value))))
                || ($atomic_type instanceof TArray && $atomic_type->isEmptyArray())
            ) {
                $has_type_without_key = true;
            } elseif (!$atomic_type instanceof TNull && !$atomic_type instanceof TFalse) {
                $has_other_type = true;
            }
        }

        if (!$has_type_without_key) {
            return;
        }

        $message = 'Cannot access value with offset '
            . (is_string($offset_value) ? "'" . $offset_value . "'" : (string) $offset_value);
        $location = new CodeLocation($statements_analyzer, $var);

        IssueBuffer::maybeAdd(
            $has_other_type
                ? new PossiblyInvalidArrayOffset($message, $location)
                : new InvalidArrayOffset($message, $location),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * The error PHP refuses to compile a destructuring with, if any. The empty entry of a trailing comma is left out,
     * and the first entry decides whether the entries are keyed.
     *
     * @param PhpParser\Node\Expr\List_|PhpParser\Node\Expr\Array_ $assign_var
     * @psalm-capabilities read-props
     */
    private static function getDestructuringCompileError(
        PhpParser\Node\Expr $assign_var,
        int $php_version_id,
    ): ?string {
        $items = $assign_var->items;

        foreach ($items as $item) {
            if ($item?->unpack) {
                return 'Spread operator is not supported in assignments';
            }
        }

        // PHP drops one trailing empty entry, the one of a trailing comma (php-parser already did for `[...]`)
        if ($assign_var->getAttribute('kind') === PhpParser\Node\Expr\List_::KIND_LIST
            && $items
            && end($items) === null
        ) {
            array_pop($items);
        }

        $is_keyed = null;

        foreach ($items as $item) {
            if ($item !== null) {
                $is_keyed = $item->key !== null;
                break;
            }
        }

        // `list() = $x` was valid before PHP 7.0
        if ($is_keyed === null) {
            return $php_version_id >= 7_00_00 ? 'Cannot use empty list' : null;
        }

        foreach ($items as $item) {
            if ($item === null) {
                if ($is_keyed) {
                    return 'Cannot use empty array entries in keyed array assignment';
                }
            } elseif (($item->key !== null) !== $is_keyed) {
                return 'Cannot mix keyed and unkeyed array entries in assignments';
            }
        }

        return null;
    }

    /**
     * @param PhpParser\Node\Expr\List_|PhpParser\Node\Expr\Array_ $assign_var
     */
    private static function reportDestructuringCompileError(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $assign_var,
    ): void {
        $compile_error = self::getDestructuringCompileError(
            $assign_var,
            $statements_analyzer->codebase->analysis_php_version_id,
        );

        if ($compile_error !== null) {
            IssueBuffer::maybeAdd(
                new ParseError($compile_error, new CodeLocation($statements_analyzer, $assign_var)),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        foreach ($assign_var->items as $item) {
            if ($item !== null) {
                self::checkGlobalsWrite($statements_analyzer, $item->value);
            }
        }
    }

    /**
     * The type of what a destructured item takes from one of the types of the destructured value, with the taints of
     * the array it is read from
     */
    private static function getDestructuredItemType(
        StatementsAnalyzer $statements_analyzer,
        Atomic $assign_value_atomic_type,
        PhpParser\Node\ArrayItem $assign_var_item,
        string|int|null $offset_value,
        bool &$can_be_empty,
        PhpParser\Node\Expr $array,
        ?string $array_id,
        Union $assign_value_type,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;

        if (self::isDestructuring($assign_var_item->value)) {
            $item_type = self::getNestedDestructuredItemType(
                $statements_analyzer,
                $assign_value_atomic_type,
                $assign_var_item,
                $offset_value,
                $can_be_empty,
            );
        } elseif ($assign_value_atomic_type instanceof TArray
            || $assign_value_atomic_type instanceof TKeyedArray
        ) {
            $item_type = self::getDestructuredArrayItemType(
                $statements_analyzer,
                $assign_value_atomic_type,
                $assign_var_item,
                $offset_value,
                $can_be_empty,
            );
        } elseif ($assign_value_atomic_type->hasArrayAccessInterface($codebase)) {
            $item_type = self::getArrayAccessItemType($statements_analyzer, $assign_value_atomic_type, $codebase);
        } else {
            $item_type = null;
        }

        if (!$item_type) {
            return null;
        }

        return self::taintDestructuredItem(
            $statements_analyzer,
            $array,
            $array_id,
            $assign_value_type,
            $offset_value,
            TypeVariableResolver::resolveTopLevel($item_type, $codebase),
        );
    }

    /**
     * The type of the item a nested destructuring takes from one of the types of the destructured value
     */
    private static function getNestedDestructuredItemType(
        StatementsAnalyzer $statements_analyzer,
        Atomic $atomic_type,
        PhpParser\Node\ArrayItem $item,
        string|int|null $offset_value,
        bool &$can_be_empty,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        if ($atomic_type instanceof TKeyedArray) {
            $item_type = self::getDestructuredArrayItemType(
                $statements_analyzer,
                $atomic_type,
                $item,
                $offset_value,
                $can_be_empty,
            );

            if ($item_type !== null) {
                return $item_type;
            }

            // a key the shape can't have
            $atomic_type = $atomic_type->getGenericArrayType();
        }

        if ($atomic_type instanceof TArray) {
            return $atomic_type->type_params[1];
        }

        if ($atomic_type->hasArrayAccessInterface($codebase)) {
            return self::getArrayAccessItemType($statements_analyzer, $atomic_type, $codebase);
        }

        if ($atomic_type instanceof TNull || $atomic_type instanceof Scalar) {
            // PHP gives null for any item of a value that is not an array
            return Type::getNull();
        }

        return Type::getMixed();
    }

    /**
     * @param PhpParser\Node\Expr\List_|PhpParser\Node\Expr\Array_ $assign_var
     * @param list<VarDocblockComment> $var_comments
     */
    private static function analyzeDestructuringAssignment(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $assign_var,
        ?PhpParser\Node\Expr $assign_value,
        Union $assign_value_type,
        Context $context,
        array $var_comments,
    ): void {
        $codebase = $statements_analyzer->codebase;

        self::reportDestructuringCompileError($statements_analyzer, $assign_var);

        $assign_value_type = TypeVariableResolver::resolveTopLevel($assign_value_type, $codebase);

        // a template is destructured as what bounds it
        $assign_value_type = SimpleAssertionReconciler::withTemplatesAsTheirBounds($assign_value_type);

        // an iterable is destructured as the array and the Traversable it may be, a callable as the string, the array
        // and the object
        if ($assign_value_type->hasIterable() || $assign_value_type->getCallableTypes()) {
            $assign_value_type = $assign_value_type->setTypes(
                AtomicParts::splitIterablesAndCallables($assign_value_type->getAtomicTypes(), $codebase),
            );
        }

        if ($assign_value_type->isNever()) {
            ExpressionAnalyzer::reportNoValue($statements_analyzer, $assign_value_type, $assign_var, 'destructuring');
        } elseif (!$assign_value_type->hasArray()
            && !$assign_value_type->hasMixed()
            && !$assign_value_type->hasArrayAccessInterface($codebase)
        ) {
            IssueBuffer::maybeAdd(
                new InvalidArrayOffset(
                    'Cannot destructure non-array of type ' . $assign_value_type->getId(),
                    new CodeLocation($statements_analyzer, $assign_var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $can_be_empty = true;

        // the items are fetched from what $assign_value_type holds, located at $assign_value if it is what's assigned
        $array = $assign_value ?? $assign_var;
        $array_id = $assign_value
            ? ExpressionIdentifier::getExtendedVarId(
                $assign_value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            )
            : null;

        foreach ($assign_var->items as $offset => $assign_var_item) {
            // $assign_var_item can be null e.g. list($a, ) = ['a', 'b']
            if (!$assign_var_item) {
                continue;
            }

            $offset_value = self::analyzeDestructuredKey($statements_analyzer, $assign_var_item, $offset, $context);

            $var = $assign_var_item->value;

            $item_type = null;
            $has_null = false;
            $has_shape_with_key = false;
            $may_miss_key = false;

            foreach ($assign_value_type->getAtomicTypes() as $assign_value_atomic_type) {
                if ($assign_value_atomic_type instanceof TKeyedArray
                    && $offset_value !== null
                    && ($shape_item_type = $assign_value_atomic_type->properties[$offset_value] ?? null)
                ) {
                    $may_miss_key = $may_miss_key || $shape_item_type->possibly_undefined;
                    // a null value is no issue when a shape has the position, or has the key for sure
                    $has_shape_with_key = $has_shape_with_key
                        || !$assign_var_item->key
                        || !$shape_item_type->possibly_undefined;
                }

                if (self::checkDestructuredArrayAccess(
                    $statements_analyzer,
                    $var,
                    $assign_value_atomic_type,
                    $assign_value_type,
                    $array_id,
                )) {
                    $has_null = true;
                }

                // the item may be in any of the arrays the value can be
                $atomic_item_type = self::getDestructuredItemType(
                    $statements_analyzer,
                    $assign_value_atomic_type,
                    $assign_var_item,
                    $offset_value,
                    $can_be_empty,
                    $array,
                    $array_id,
                    $assign_value_type,
                );

                if ($atomic_item_type) {
                    $item_type = Type::combineUnionTypes($atomic_item_type, $item_type, allow_mixed_union: false);
                }
            }

            if ($has_null && !$has_shape_with_key) {
                IssueBuffer::maybeAdd(
                    new PossiblyNullArrayAccess(
                        'Cannot access array value on null variable '
                            . self::getArrayName($statements_analyzer, $array_id),
                        new CodeLocation($statements_analyzer, $var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            if ($offset_value !== null) {
                self::checkDestructuredOffsetExists($statements_analyzer, $var, $assign_value_type, $offset_value);
            }

            $adds_null = $context->error_suppressing
                && (self::isDestructuring($var) ? $may_miss_key : $offset || $can_be_empty);

            // the item a nested destructuring takes from null already is null
            if ($has_null && !self::isDestructuring($var)) {
                $adds_null = true;
            }

            // a property is only reported for the mixed item a shape has at a position
            $reports_mixed = (!$var instanceof PropertyFetch
                    && !$var instanceof PhpParser\Node\Expr\StaticPropertyFetch)
                || ($has_shape_with_key && !$assign_var_item->key);

            // the item of a mixed part is unknown, which is reported once for the whole destructuring
            if ($assign_value_type->hasMixed() && $item_type !== null) {
                $reports_mixed = $reports_mixed && $item_type->hasMixed();
                $item_type = Type::combineUnionTypes($item_type, Type::getMixed());
            }

            self::assignDestructuredItem(
                $statements_analyzer,
                $context,
                $assign_var_item,
                $item_type,
                $reports_mixed,
                $adds_null,
                $var_comments,
                $array,
                $array_id,
                $assign_value_type,
                $offset_value,
            );
        }
    }

    /**
     * @param non-falsy-string|null $var_id
     */
    private static function analyzePropertyAssignment(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\PropertyFetch $assign_var,
        Context $context,
        ?PhpParser\Node\Expr $assign_value,
        Union $assign_value_type,
        ?string $var_id,
    ): void {
        // what a previous pass of a loop left is no longer the type of the value of the assignment
        $assign_var->setAttribute(InstancePropertyAssignmentAnalyzer::STORED_VALUE_TYPE, null);

        if (!$assign_var->name instanceof PhpParser\Node\Identifier) {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            // this can happen when the user actually means to type $this-><autocompleted>, but there's
            // a variable on the next line
            if (ExpressionAnalyzer::analyze($statements_analyzer, $assign_var->var, $context) === false) {
                $context->inside_general_use = $was_inside_general_use;

                return;
            }

            if (ExpressionAnalyzer::analyze($statements_analyzer, $assign_var->name, $context) === false) {
                $context->inside_general_use = $was_inside_general_use;

                return;
            }

            $context->inside_general_use = $was_inside_general_use;
        }

        $prop_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $assign_var);

        $assign_var->setAttribute(InstancePropertyAssignmentAnalyzer::WRITE_CHARGED, false);

        if ($prop_name !== null) {
            InstancePropertyAssignmentAnalyzer::analyze(
                $statements_analyzer,
                $assign_var,
                $prop_name,
                $assign_value,
                $assign_value_type,
                $context,
                object_analyzed: !$assign_var->name instanceof PhpParser\Node\Identifier,
            );
        } else {
            // a write under a name that is one of several literals (`$o->{$p}`) may change each of those properties
            $assigned_var_id = ExpressionIdentifier::getExtendedVarId(
                $assign_var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($assigned_var_id !== null) {
                $context->remove($assigned_var_id);
                $context->forgetPropertiesAliasedBy($assigned_var_id, $assign_value_type);
            }

            InstancePropertyAssignmentAnalyzer::markPossiblyInitialized($statements_analyzer, $assign_var, $context);

            $possible_prop_names = InstancePropertyAssignmentAnalyzer::getPossiblePropertyNames(
                $statements_analyzer,
                $assign_var,
            );

            if ($possible_prop_names !== []) {
                InstancePropertyAssignmentAnalyzer::analyzeUnderPossibleNames(
                    $statements_analyzer,
                    $assign_var,
                    $possible_prop_names,
                    $assign_value,
                    $assign_value_type,
                    $context,
                );
            } else {
                PropertyWrites::record($statements_analyzer, $context, $assign_var);
                InstancePropertyAssignmentAnalyzer::checkAssignmentUnderUnknownName(
                    $statements_analyzer,
                    $assign_var,
                );
            }

            if (!$assign_var->name instanceof PhpParser\Node\Identifier
                && ($assign_var_type = $statements_analyzer->node_data->getType($assign_var->var))
            ) {
                DynamicPropertyTaints::taintAssignment(
                    $statements_analyzer,
                    $assign_var,
                    $assign_var->name,
                    $assign_var_type,
                    $assign_value,
                    $assign_value_type,
                    $context,
                );
            }

            if (($assign_var_type = $statements_analyzer->node_data->getType($assign_var->var))
                && !$context->ignore_variable_property
            ) {
                foreach ($assign_var_type->getAtomicTypes() as $type) {
                    if ($type instanceof TNamedObject) {
                        $codebase->analyzer->addMixedMemberName(
                            strtolower($type->value) . '::$',
                            $context->calling_method_id ?: $statements_analyzer->getFileName(),
                        );
                    }
                }
            }
        }

        if ($var_id) {
            $context->vars_possibly_in_scope[$var_id] = true;
        }

        if ($assign_var->getAttribute(InstancePropertyAssignmentAnalyzer::WRITE_CHARGED) === true) {
            return;
        }

        $pureCompat = $statements_analyzer->node_data->isPureCompatible($assign_var->var);

        $isThis = ReturnsThisAnalyzer::isReceiverThis($assign_var->var);

        $var_type = $statements_analyzer->node_data->getType($assign_var->var);

        // an object a closure captured from the scope that created it is the closure's own state
        $mutations = $isThis || ($var_type !== null && $var_type->closure_state)
            ? Capabilities::WRITE_THIS_PROPS
            : Capabilities::WRITE_PROPS;

        // a fresh object, that nothing else holds, is not state of the function-like either
        $isFresh = !$isThis && $var_type !== null && $var_type->reference_free && $var_type->allow_mutations;

        // prevents writing to any properties in a mutation-free context
        $statements_analyzer->signalMutation(
            $pureCompat && !$isThis ? Capabilities::NONE : $mutations,
            $context,
            'property assignment',
            ImpurePropertyAssignment::class,
            $assign_var,
            $isFresh ? Capabilities::NONE : $mutations,
        );
    }

    /**
     * @param non-falsy-string|null $var_id
     */
    private static function analyzeAssignmentToVariable(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\Variable $assign_var,
        ?PhpParser\Node\Expr $assign_value,
        Union $assign_value_type,
        ?string $var_id,
        Context $context,
    ): void {
        if (is_string($assign_var->name)) {
            if ($var_id) {
                $original_type = $context->vars_in_scope[$var_id] ?? null;

                if ($original_type !== null) {
                    $context->try_scope?->addOverwrittenNodes($var_id, $original_type->parent_nodes);
                }

                $context->vars_in_scope[$var_id] = $assign_value_type;
                $context->vars_possibly_in_scope[$var_id] = true;
                $context->writeToReferencesPossiblyBound($var_id, $assign_value_type, $codebase);
                if ($context->references_in_scope) {
                    ArrayAssignmentAnalyzer::updateArraysHoldingBoundItem(
                        $statements_analyzer,
                        $context,
                        $var_id,
                        new CodeLocation($statements_analyzer, $assign_var),
                    );
                }

                if (!$statements_analyzer->hasVariable($var_id)) {
                    $statements_analyzer->registerVariable(
                        $var_id,
                        new CodeLocation($statements_analyzer, $assign_var),
                        $context->branch_point,
                    );
                } elseif (!$context->inside_isset && $statements_analyzer->tracksVariableAssignments()) {
                    $statements_analyzer->registerVariableAssignment(
                        $var_id,
                        new CodeLocation($statements_analyzer, $assign_var),
                    );
                }

                if ($codebase->store_node_types
                    && !$context->collect_initializations
                ) {
                    $location = new CodeLocation($statements_analyzer, $assign_var);
                    $codebase->analyzer->addNodeReference(
                        $statements_analyzer->getFilePath(),
                        $assign_var,
                        $location->raw_file_start
                        . '-' . $location->raw_file_end
                        . ':' . $assign_value_type->getId(),
                    );
                }

                if (($graph = $statements_analyzer->data_flow_graph)
                    && $assign_value_type->parent_nodes
                ) {
                    // a closure capturing the variable by reference, or an array holding one to it, reads what is
                    // assigned to it later
                    if ($statements_analyzer->isReadThroughReference($var_id)) {
                        $graph->addPath(
                            DataFlowNode::getForAssignment(
                                $var_id,
                                new CodeLocation($statements_analyzer, $assign_var),
                            ),
                            DataFlowNode::getForVariableUse(),
                            'variable-use',
                        );
                    }

                    if (isset($context->references_to_external_scope[$var_id])
                        || isset($context->references_in_scope[$var_id])
                        || isset($context->referenced_counts[$var_id]) && $context->referenced_counts[$var_id] > 0
                    ) {
                        $location = new CodeLocation($statements_analyzer, $assign_var);
                        $assignment_node = DataFlowNode::getForAssignment($var_id, $location);
                        $parent_nodes = $assign_value_type->parent_nodes;
                        if ($original_type !== null) {
                            $parent_nodes += $original_type->parent_nodes;
                        }
                        foreach ($parent_nodes as $parent_node) {
                            // the assigned value replaces the referenced one, as the taint graph has it
                            $graph->addPath(
                                $parent_node,
                                $assignment_node,
                                '&=', // Normal assignment to reference/referenced variable
                                0,
                                TaintKind::ALL,
                            );
                        }

                        if (isset($context->references_to_external_scope[$var_id])) {
                            // Mark reference to an external scope as used when a value is assigned to it
                            $graph->addPath(
                                $assignment_node,
                                DataFlowNode::getForVariableUse(),
                                'variable-use',
                            );
                        }
                    }
                }

                if (isset($context->references_possibly_from_confusing_scope[$var_id])) {
                    IssueBuffer::maybeAdd(
                        new ReferenceReusedFromConfusingScope(
                            "$var_id is possibly a reference defined at"
                                . " {$context->references_possibly_from_confusing_scope[$var_id]->getShortSummary()}."
                                . " Reusing this variable may cause the referenced value to change.",
                            new CodeLocation($statements_analyzer, $assign_var),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                if ($assign_value_type->isBool() && $assign_value !== null) {
                    self::addClausesOfBoolCondition(
                        $statements_analyzer,
                        $context,
                        $var_id,
                        spl_object_id($assign_var),
                        $assign_value,
                    );
                }

                if ($assign_value !== null) {
                    self::addClauseOfNullsafeChain(
                        $statements_analyzer,
                        $context,
                        $var_id,
                        spl_object_id($assign_var),
                        $assign_value,
                    );
                }
            }
        } else {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            if (ExpressionAnalyzer::analyze($statements_analyzer, $assign_var->name, $context) === false) {
                $context->inside_general_use = $was_inside_general_use;

                return;
            }

            $context->inside_general_use = $was_inside_general_use;

            if ($statements_analyzer->data_flow_graph
                && $assign_value_type->parent_nodes
            ) {
                foreach ($assign_value_type->parent_nodes as $parent_node) {
                    $statements_analyzer->data_flow_graph->addPath(
                        $parent_node,
                        DataFlowNode::getForVariableUse(),
                        'variable-use',
                    );
                }
            }

            // `$$name = ...` may write any variable
            self::markAllCapturedByRefWritten($statements_analyzer, $context);
            self::widenVariablesAVariableVariableMayWrite(
                $statements_analyzer,
                $codebase,
                $assign_var->name,
                $assign_value_type,
                $context,
            );
        }
    }

    /**
     * Each variable `$$name = ...` may write (see getVariablesAVariableVariableMayBe()) may hold the value afterwards
     */
    private static function widenVariablesAVariableVariableMayWrite(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr $name,
        Union $assign_value_type,
        Context $context,
    ): void {
        foreach (self::getVariablesAVariableVariableMayBe($statements_analyzer, $name, $context) as $var_id) {
            $existing_type = $context->vars_in_scope[$var_id];
            $new_type = Type::combineUnionTypes($existing_type, $assign_value_type, $codebase);

            $context->removeDescendents($var_id, $existing_type, $new_type, $statements_analyzer);
            $context->vars_in_scope[$var_id] = $new_type;
            $context->possibly_assigned_var_ids[$var_id] = true;
        }
    }

    /**
     * The variables in scope `$$name` may be: those the name may be, or every variable when it isn't known
     *
     * @return list<non-falsy-string>
     * @psalm-capabilities read-props
     */
    public static function getVariablesAVariableVariableMayBe(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $name,
        Context $context,
    ): array {
        $name_type = $statements_analyzer->node_data->getType($name);
        $names = null;

        if ($name_type !== null && $name_type->allStringLiterals()) {
            $names = [];

            foreach ($name_type->getLiteralStrings() as $literal) {
                $names['$' . $literal->value] = true;
            }
        }

        $var_ids = [];

        foreach ($context->vars_in_scope as $var_id => $_) {
            // `$this` can't be written
            if ($var_id !== '$this'
                && ExpressionIdentifier::isPlainVarId($var_id)
                && !VariableFetchAnalyzer::isSuperGlobal($var_id)
                && ($names === null || isset($names[$var_id]))
            ) {
                $var_ids[] = $var_id;
            }
        }

        return $var_ids;
    }

    /**
     * Ties a variable holding a nullsafe chain that is null only by short-circuiting to the receivers of the chain's
     * nullsafe links: where none of them is null, the variable is not null either
     */
    private static function addClauseOfNullsafeChain(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        int $var_object_id,
        PhpParser\Node\Expr $assign_value,
    ): void {
        if (NullsafeChainState::of($assign_value) !== NullsafeChainState::ShortCircuit) {
            return;
        }

        $null = new IsType(new TNull());
        $not_null = new IsNotType(new TNull());

        $receivers = AssertionFinder::getReceiversOfNullsafeLinks($assign_value);

        // the innermost receiver is a part of the others
        if (!$receivers
            || ExpressionIdentifier::getRootVarId(end($receivers), $context->self, $statements_analyzer) === $var_id
        ) {
            return;
        }

        $possibilities = [];

        foreach ($receivers as $receiver) {
            $receiver_id = AssertionFinder::getNullsafeChainVarId($receiver, $context->self, $statements_analyzer);

            // the variable is null only where one of the receivers is
            if ($receiver_id === null) {
                return;
            }

            $possibilities[$receiver_id] = [(string) $null => $null];
        }

        $possibilities[$var_id] = [(string) $not_null => $not_null];

        $context->clauses[] = new Clause($possibilities, $var_object_id, $var_object_id);
    }

    /**
     * Ties a variable holding the result of a condition to the condition: where it is truthy the condition holds,
     * where it is falsy it does not
     */
    public static function addClausesOfBoolCondition(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        int $var_object_id,
        PhpParser\Node\Expr $assign_value,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $assigned_condition = $assign_value instanceof PhpParser\Node\Expr\BooleanNot
            ? $assign_value->expr
            : $assign_value;

        if ($assigned_condition instanceof PhpParser\Node\Expr\BinaryOp
                || $assigned_condition instanceof PhpParser\Node\Expr\Instanceof_
                || $assigned_condition instanceof PhpParser\Node\Expr\FuncCall
                || $assigned_condition instanceof PhpParser\Node\Expr\MethodCall
                || $assigned_condition instanceof PhpParser\Node\Expr\StaticCall
                || $assigned_condition instanceof PhpParser\Node\Expr\Isset_
                || $assigned_condition instanceof PhpParser\Node\Expr\Empty_
                || $assigned_condition instanceof PhpParser\Node\Expr\Ternary
                || $assigned_condition instanceof PhpParser\Node\Expr\Match_
        ) {
            $cond_object_id = spl_object_id($assign_value);

            // whether each mixed variable may be unset
            $mixed_vars = [];

            foreach ($context->vars_in_scope as $context_var_id => $context_type) {
                if ($context_type->isMixed()) {
                    $mixed_vars[$context_var_id] = $context_type->possibly_undefined
                        || $context_type->possibly_undefined_from_try;
                }
            }

            try {
                $cond_clauses = FormulaGenerator::getFormula(
                    $cond_object_id,
                    $cond_object_id,
                    $assign_value,
                    $context->self,
                    $statements_analyzer,
                    $codebase,
                );

                // the clauses stay in the context, compared with one another at every condition
                if (count($cond_clauses) > Algebra::MAX_FORMULA_CLAUSES) {
                    Perf\Collector::cap('assignment.too_many_clauses');

                    return;
                }

                $right_clauses = Context::filterClauses(
                    $var_id,
                    self::forgetItemsOfMixedVars($cond_clauses, $mixed_vars, $cond_object_id),
                );

                $assignment_clauses = Algebra::combineOredClauses(
                    [new Clause([$var_id => ['falsy' => new Falsy()]], $var_object_id, $var_object_id)],
                    $right_clauses,
                    $cond_object_id,
                );
            } catch (ComplicatedExpressionException) {
                $cond_clauses = [];
                $assignment_clauses = [];
            }

            // the variable is the result of the condition: where it is falsy, the condition is false
            if ($cond_clauses !== []) {
                try {
                    $negated_clauses = Context::filterClauses(
                        $var_id,
                        self::forgetItemsOfMixedVars(
                            FormulaGenerator::getNegatedFormula(
                                $cond_clauses,
                                $assign_value,
                                $cond_object_id,
                                $context->self,
                                $statements_analyzer,
                                $codebase,
                            ),
                            $mixed_vars,
                            $cond_object_id,
                        ),
                    );

                    if (count($negated_clauses) > Algebra::MAX_FORMULA_CLAUSES) {
                        Perf\Collector::cap('assignment.too_many_clauses');
                    } elseif ($negated_clauses !== []) {
                        $truthy = new Truthy();

                        $assignment_clauses = [
                            ...$assignment_clauses,
                            ...Algebra::combineOredClauses(
                                [new Clause(
                                    [$var_id => [(string) $truthy => $truthy]],
                                    $var_object_id,
                                    $var_object_id,
                                )],
                                $negated_clauses,
                                $cond_object_id,
                            ),
                        ];
                    }
                } catch (ComplicatedExpressionException) {
                    // too complicated to negate: only its truthy side is known
                }
            }

            $context->clauses = [...$context->clauses, ...$assignment_clauses];
        }
    }

    /**
     * The clauses without those on an offset or a property of a mixed variable, which say nothing (see
     * Clause::forgetItemsOfMixedVars()), unless a clause is about the variable itself or the condition checks the item
     * where it is set, as in an if condition
     *
     * @param list<Clause> $clauses
     * @param array<string, bool> $mixed_vars whether each mixed variable may be unset
     * @return list<Clause>
     * @psalm-capabilities read-props
     */
    private static function forgetItemsOfMixedVars(array $clauses, array $mixed_vars, int $cond_object_id): array
    {
        foreach ($clauses as $clause) {
            $mixed_vars = array_diff_key($mixed_vars, $clause->possibilities);
        }

        $checked_set_items = FormulaGenerator::getItemsCheckedWhereSet($clauses);
        $known_clauses = [];

        foreach ($clauses as $clause) {
            $clause = $clause->forgetItemsOfMixedVars($mixed_vars, $cond_object_id, $checked_set_items);

            if (!$clause->wedge) {
                $known_clauses[] = $clause;
            }
        }

        return $known_clauses;
    }

    /**
     * @param non-falsy-string|null $extended_var_id
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function analyzeVariableUse(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $assign_var,
        ?string $extended_var_id,
        Union $assign_value_type,
        Context $context,
    ): Union {
        if ($extended_var_id) {
            $assignment_location = new CodeLocation($statements_analyzer, $assign_var);
            $assignment_node = DataFlowNode::getForAssignment($extended_var_id, $assignment_location);

            // Analysing taints, the new node hides from the taint graph the parent nodes nested in
            // the assigned value, which carry its taint: lead them to it.
            $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

            if ($taint_flow_graph
                && $taint_flow_graph->addPathsFromNestedParentNodes(
                    $assignment_node,
                    $assign_value_type,
                    $assignment_location,
                )
            ) {
                $taint_flow_graph->addNode($assignment_node);
            }
        } else {
            $assignment_node = DataFlowNode::getForUnknownOrigin();
        }

        $parent_nodes = [
            $assignment_node->id => $assignment_node,
        ];

        if ($extended_var_id !== null && isset($context->vars_in_scope[$extended_var_id])) {
            $context->try_scope?->addOverwrittenNodes(
                $extended_var_id,
                $context->vars_in_scope[$extended_var_id]->parent_nodes,
            );
        }

        return $assign_value_type->setParentNodes($parent_nodes);
    }

    private static function analyzeAssignValueDataFlow(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr $assign_var,
        ?PhpParser\Node\Expr $assign_value,
        ?PhpParser\Node\Expr $assign_expr,
        Union &$assign_value_type,
        string $var_id,
        Context $context,
        int $removed_taints,
    ): void {
        if (!$statements_analyzer->data_flow_graph
            || !$context->vars_in_scope[$var_id]->parent_nodes) {
            return;
        }

        $data_flow_graph = $statements_analyzer->data_flow_graph;
        if (!$graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
            $context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id]->setParentNodes([]);
        } else {
            $var_location = new CodeLocation($statements_analyzer, $assign_var);

            [$added_taints, $handler_removed_taints] = $statements_analyzer->getHandlerTaints($assign_var, $context);
            $removed_taints |= $handler_removed_taints;

            self::taintAssignment(
                $context->vars_in_scope[$var_id],
                $graph,
                $var_id,
                $var_location,
                $removed_taints,
                $added_taints,
                $codebase->getInputTaints(),
            );

            $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

            // what a call returned, once narrowed to an object, isn't what it returns that is none
            if ($taint_flow_graph
                && $assign_value instanceof PhpParser\Node\Expr\CallLike
                && ArgumentAnalyzer::mayBeObjectOrOther($context->vars_in_scope[$var_id])
            ) {
                foreach ($context->vars_in_scope[$var_id]->parent_nodes as $var_node) {
                    $taint_flow_graph->addObjectParameter($var_node);
                }
            }

            // the start of a string assigned, for the keys of the keyed stores it is used as
            if ($assign_value && $taint_flow_graph) {
                $assigned_type = $statements_analyzer->node_data->getType($assign_value);
                foreach ($context->vars_in_scope[$var_id]->parent_nodes as $var_node) {
                    TaintStore::recordAssignment($statements_analyzer, $taint_flow_graph, $assign_value, $var_node);
                    UrlHosts::recordAssignment($statements_analyzer, $taint_flow_graph, $assign_value, $var_node);
                    if ($assigned_type) {
                        DatabaseTaints::recordAssignment($taint_flow_graph, $assigned_type, $var_node);
                        TaintValidations::recordAssignment(
                            $statements_analyzer,
                            $taint_flow_graph,
                            $assign_value,
                            $assigned_type,
                            $var_node,
                        );
                        CanonicalPaths::recordFlow($taint_flow_graph, $assigned_type->parent_nodes, $var_node);
                    }
                }
            }
        }

        if ($assign_expr) {
            $new_parent_node = DataFlowNode::getForAssignment(
                'assignment_expr',
                new CodeLocation($statements_analyzer, $assign_expr),
            );

            $data_flow_graph->addNode($new_parent_node);

            foreach ($context->vars_in_scope[$var_id]->parent_nodes as $old_parent_node) {
                $data_flow_graph->addPath(
                    $old_parent_node,
                    $new_parent_node,
                    '=',
                );
            }

            $assign_value_type = $assign_value_type->setParentNodes(
                [$new_parent_node->id => $new_parent_node],
            );
        }
    }
}
