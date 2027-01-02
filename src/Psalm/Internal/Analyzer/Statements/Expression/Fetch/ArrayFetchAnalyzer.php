<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Fetch;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\CoalesceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnsetAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\PropertyBagTaints;
use Psalm\Internal\Codebase\ServerVariableTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateKeyOrValueOf;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\EmptyArrayAccess;
use Psalm\Issue\InvalidArrayAccess;
use Psalm\Issue\InvalidArrayAssignment;
use Psalm\Issue\InvalidArrayOffset;
use Psalm\Issue\LiteralKeyUnshapedArray;
use Psalm\Issue\MixedArrayAccess;
use Psalm\Issue\MixedArrayAssignment;
use Psalm\Issue\MixedArrayOffset;
use Psalm\Issue\MixedArrayTypeCoercion;
use Psalm\Issue\MixedStringOffsetAssignment;
use Psalm\Issue\NullArrayAccess;
use Psalm\Issue\NullArrayOffset;
use Psalm\Issue\PossiblyInvalidArrayAccess;
use Psalm\Issue\PossiblyInvalidArrayAssignment;
use Psalm\Issue\PossiblyInvalidArrayOffset;
use Psalm\Issue\PossiblyNullArrayAccess;
use Psalm\Issue\PossiblyNullArrayAssignment;
use Psalm\Issue\PossiblyNullArrayOffset;
use Psalm\Issue\PossiblyUndefinedArrayOffset;
use Psalm\Issue\PossiblyUndefinedIntArrayOffset;
use Psalm\Issue\PossiblyUndefinedStringArrayOffset;
use Psalm\Issue\PossiblyUndefinedStringOffset;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualIdentifier;
use Psalm\Node\VirtualName;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TSingleLetter;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_filter;
use function array_find;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_pop;
use function array_push;
use function array_values;
use function assert;
use function count;
use function implode;
use function in_array;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function preg_match;
use function reset;
use function spl_object_id;
use function strlen;
use function strpbrk;
use function strtolower;

/**
 * @internal
 */
final class ArrayFetchAnalyzer
{
    /**
     * What a message names as the array: the variable, an item by its offsets or, as an expression with no
     * variable id, its constant, else a placeholder
     */
    private static function describeArrayVar(
        StatementsAnalyzer $statements_analyzer,
        ?string $extended_var_id,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
    ): string {
        if ($extended_var_id !== null) {
            return NullsafeAnalyzer::getDisplayName($extended_var_id, $statements_analyzer->getFilePath());
        }

        // an item under a computed offset, named as a write names it (`$a[int]`)
        if ($stmt->var instanceof PhpParser\Node\Expr\ArrayDimFetch
            && ($array_var_id = self::getItemVarId($statements_analyzer, $stmt->var)) !== null
        ) {
            return NullsafeAnalyzer::getDisplayName($array_var_id, $statements_analyzer->getFilePath());
        }

        if ($stmt->var instanceof PhpParser\Node\Expr\ConstFetch) {
            return $stmt->var->name->toString();
        }

        if ($stmt->var instanceof PhpParser\Node\Expr\ClassConstFetch
            && $stmt->var->class instanceof PhpParser\Node\Name
            && $stmt->var->name instanceof PhpParser\Node\Identifier
        ) {
            return $stmt->var->class->toString() . '::' . $stmt->var->name->name;
        }

        return '(expression)';
    }

    /**
     * The id of an item from its root variable and its offsets, as a write names them: one under an append has none
     */
    private static function getItemVarId(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $item,
    ): ?string {
        $var_id_additions = '';

        while ($item instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            if ($item->dim === null || !($dim_type = $statements_analyzer->node_data->getType($item->dim))) {
                return null;
            }

            $var_id_additions = ArrayAssignmentAnalyzer::getArrayAssignmentOffsetType(
                $statements_analyzer,
                $item,
                $dim_type,
            )[1] . $var_id_additions;
            $item = $item->var;
        }

        $root_var_id = ExpressionIdentifier::getExtendedVarId(
            $item,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        return $root_var_id === null ? null : $root_var_id . $var_id_additions;
    }

    /**
     * What the messages say of the offset after the word "offset": the expression of the offset when it has a name,
     * then the type given, if any
     */
    private static function describeOffset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        ?string $type = null,
    ): string {
        $offset_id = $stmt->dim === null ? null : ExpressionIdentifier::getExtendedVarId(
            $stmt->dim,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        $offset_id = NullsafeAnalyzer::getDisplayName($offset_id, $statements_analyzer->getFilePath());

        if ($offset_id === null) {
            return $type === null ? '' : ' ' . $type;
        }

        return ' ' . $offset_id . ($type === null ? '' : ' of type ' . $type);
    }

    /**
     * Whether nothing is known of the items of the array
     *
     * @psalm-capabilities read-props
     */
    private static function holdsOnlyMixed(TArray|TKeyedArray|TClassStringMap $array_type): bool
    {
        if ($array_type instanceof TClassStringMap) {
            return true;
        }

        if ($array_type instanceof TArray) {
            return $array_type->type_params[1]->isMixed();
        }

        // the value type of the whole shape is costly, and only mixed if some item is
        return (array_any($array_type->properties, static fn(Union $property): bool => $property->hasMixed())
                || ($array_type->fallback_params !== null && $array_type->fallback_params[1]->hasMixed()))
            && $array_type->getGenericValueType()->isMixed();
    }

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Context $context,
    ): bool {
        NullsafeChainState::reset($stmt);

        $extended_var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($stmt->dim) {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            $was_inside_unset = $context->inside_unset;
            $context->inside_unset = false;

            $was_inside_isset = $context->inside_isset;
            $context->inside_isset = false;

            $was_inside_by_ref_offset = $context->inside_by_ref_offset;
            $context->inside_by_ref_offset = false;

            $dim_analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $stmt->dim, $context);

            $context->inside_isset = $was_inside_isset;
            $context->inside_unset = $was_inside_unset;
            $context->inside_general_use = $was_inside_general_use;
            $context->inside_by_ref_offset = $was_inside_by_ref_offset;

            if ($dim_analyzed === false) {
                return false;
            }
        }

        $keyed_array_var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        $dim_var_id = null;
        $new_offset_type = null;

        $used_key_type = $stmt->dim
            ? $statements_analyzer->node_data->getType($stmt->dim) ?? Type::getMixed()
            : Type::getInt();

        // PHP creates the offsets passed by reference along the arrays only, not inside what the root is fetched from
        $was_inside_by_ref_offset = $context->inside_by_ref_offset;
        $context->inside_by_ref_offset = $was_inside_by_ref_offset
            && $stmt->var instanceof PhpParser\Node\Expr\ArrayDimFetch;

        $analyzed_var = ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $stmt->var,
            $context,
            // PHP creates the array too, where the variable is not defined; a superglobal is, and another file may
            // define a global variable
            $was_inside_by_ref_offset
                && $stmt->var instanceof PhpParser\Node\Expr\Variable
                && is_string($stmt->var->name)
                && !VariableFetchAnalyzer::isSuperGlobal('$' . $stmt->var->name)
                && !$context->is_global,
        );

        $context->inside_by_ref_offset = $was_inside_by_ref_offset;

        if ($analyzed_var === false) {
            return false;
        }

        $stmt_var_type = $statements_analyzer->node_data->getType($stmt->var);

        if ($keyed_array_var_id !== null
            && $context->hasVariable($keyed_array_var_id)
            && !$context->vars_in_scope[$keyed_array_var_id]->possibly_undefined
            && $stmt_var_type
            && !$stmt_var_type->hasClassStringMap()
            // a remembered offset may hold the null of a null array
            && ($context->inside_isset
                || !$stmt_var_type->isNullable()
                || !$context->vars_in_scope[$keyed_array_var_id]->isNullable()
                || self::wasReadOnThisPath($keyed_array_var_id, $context))
        ) {
            $stmt_type = $context->vars_in_scope[$keyed_array_var_id];

            if ($stmt_type->possibly_missing_offset) {
                // a value read from the item is there, whether or not the array has the item
                $stmt_type = $stmt_type->setProperties(['possibly_missing_offset' => false]);

                if ($context->inside_isset) {
                    $stmt_type = $stmt_type->getBuilder()->addType(new TNull())->freeze();
                } else {
                    $context->vars_in_scope[$keyed_array_var_id] = $stmt_type;
                }
            }

            self::taintArrayFetch(
                $statements_analyzer,
                $stmt->var,
                $keyed_array_var_id,
                $stmt_type,
                $used_key_type,
                $context,
                key_prefix_path_suffix: $statements_analyzer->data_flow_graph
                    ? self::getKeyPrefixPathSuffix($statements_analyzer, $stmt->dim)
                    : null,
                may_fetch_character: true,
            );

            // what is written through a reference to the item doesn't flow through the array, and what a method of an
            // ArrayAccess object returned for it doesn't flow through the object
            if (isset($context->referenced_counts[$keyed_array_var_id]) || $stmt_var_type->hasObjectType()) {
                $stmt_type = $stmt_type->addParentNodes($context->vars_in_scope[$keyed_array_var_id]->parent_nodes);
            }

            // PHP calls the offset methods of an ArrayAccess object whatever is known of the item
            if ($stmt->dim && $stmt_var_type->hasObjectType()) {
                $stmt_type = $stmt_type->addParentNodes(
                    self::callOffsetMethodsOfRememberedItem($statements_analyzer, $stmt, $stmt_var_type, $context),
                );
            }

            // the offset methods may return something else than what was checked
            if (!$stmt_var_type->hasObjectType()) {
                $stmt_type = self::removeTaintsOfChecks(
                    $statements_analyzer,
                    $keyed_array_var_id,
                    $stmt_type,
                    $context,
                );
            }

            self::setKeyType($statements_analyzer, $stmt->dim, $used_key_type);

            $statements_analyzer->node_data->setType(
                $stmt,
                $stmt_type,
            );

            return true;
        }

        $can_store_result = false;
        $chain_state = NullsafeChainState::None;
        $own_type = null;
        $offset_call_nodes = [];

        if ($stmt_var_type) {
            $codebase = $statements_analyzer->codebase;

            if ($stmt_var_type->isNull()) {
                // an offset passed by reference turns null into an array
                if (!$context->inside_isset
                    && !UnsetAnalyzer::isOnTargetChain($context, $stmt)
                    && !$context->inside_by_ref_offset
                ) {
                    IssueBuffer::maybeAdd(
                        new NullArrayAccess(
                            'Cannot access array value on null variable ' .
                                self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt),
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $stmt_type = $statements_analyzer->node_data->getType($stmt);
                $statements_analyzer->node_data->setType(
                    $stmt,
                    Type::combineUnionTypes($stmt_type, Type::getNull()),
                );

                return true;
            }

            $chain_state = $stmt_var_type->isNullable() ? NullsafeChainState::of($stmt->var) : NullsafeChainState::None;

            if ($chain_state->isNullOnlyByShortCircuit()) {
                // the null of a `?->` short-circuit is not an array to fetch from, it is added to the result below
                $non_null_var_type = $stmt_var_type->getBuilder();
                $non_null_var_type->removeType('null');
                $stmt_var_type = $non_null_var_type->freeze();
            }

            $stmt_type = TypeVariableResolver::resolveTopLevel(
                self::getArrayAccessTypeGivenOffset(
                    $statements_analyzer,
                    $stmt,
                    $stmt_var_type,
                    $used_key_type,
                    false,
                    $extended_var_id,
                    $context,
                    null,
                    offset_call_nodes: $offset_call_nodes,
                ),
                $codebase,
            );

            $own_type = $stmt_type;

            // the result is only stored for a fetch with an id, outside isset
            if ($stmt->dim
                && $keyed_array_var_id !== null
                && !$context->inside_isset
                && ($stmt_var_type->hasArray() || $stmt_var_type->getCallableTypes())
            ) {
                $can_store_result = $context->inside_assignment
                    || !$stmt_var_type->hasArray()
                    || !self::holdsOnlyMixed($stmt_var_type->getArray());
            }

            // an item of a value that cannot be is not there to be missing either
            if ($context->inside_isset && !$stmt_type->hasMixed() && !$stmt_var_type->isNever()) {
                // a required key of a shape is there, unlike one of an array of unknown keys, if the shape is
                $dim_type = $stmt->dim ? $statements_analyzer->node_data->getType($stmt->dim) : null;
                $key_is_declared = !$stmt_type->possibly_undefined
                    && !$stmt_var_type->possibly_undefined
                    && !$stmt_var_type->possibly_undefined_from_try
                    && $dim_type !== null
                    && $stmt_var_type->isSingleAtomic()
                    && ($var_atomic = $stmt_var_type->getSingleAtomic()) instanceof TKeyedArray
                    && (($dim_type->isSingleStringLiteral()
                            && ($var_atomic->properties[$dim_type->getSingleStringLiteral()->value] ?? null)
                                ?->possibly_undefined === false)
                        || ($dim_type->isSingleIntLiteral()
                            && ($var_atomic->properties[$dim_type->getSingleIntLiteral()->value] ?? null)
                                ?->possibly_undefined === false));

                if (!$key_is_declared) {
                    $stmt_type = Type::combineUnionTypes($stmt_type, Type::getNull());
                }
            }

            $statements_analyzer->node_data->setType($stmt, $stmt_type);

            if ($context->inside_isset
                && $stmt->dim
                && ($stmt_dim_type = $statements_analyzer->node_data->getType($stmt->dim))
                && $stmt_var_type->hasArray()
                && ($stmt->var instanceof PhpParser\Node\Expr\ClassConstFetch
                    || $stmt->var instanceof PhpParser\Node\Expr\ConstFetch)
            ) {
                /**
                 * @var TArray|TKeyedArray
                 */
                $array_type = $stmt_var_type->getArray();

                if ($array_type instanceof TArray) {
                    $const_array_key_type = $array_type->type_params[0];
                } else {
                    $const_array_key_type = $array_type->getGenericKeyType();
                }

                $dim_var_id = ExpressionIdentifier::getExtendedVarId(
                    $stmt->dim,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                );

                if ($dim_var_id !== null
                    && !$const_array_key_type->hasMixed()
                    && !$stmt_dim_type->hasMixed()
                ) {
                    $new_offset_type = $stmt_dim_type->getBuilder();
                    $const_array_key_atomic_types = $const_array_key_type->getAtomicTypes();

                    foreach ($new_offset_type->getAtomicTypes() as $offset_key => $offset_atomic_type) {
                        if ($offset_atomic_type instanceof TString
                            || $offset_atomic_type instanceof TInt
                        ) {
                            if (!isset($const_array_key_atomic_types[$offset_key])
                                && !UnionTypeComparator::isContainedBy(
                                    $codebase,
                                    new Union([$offset_atomic_type]),
                                    $const_array_key_type,
                                )
                            ) {
                                $new_offset_type->removeType($offset_key);
                            }
                        } elseif (!UnionTypeComparator::isContainedBy(
                            $codebase,
                            $const_array_key_type,
                            new Union([$offset_atomic_type]),
                        )) {
                            $new_offset_type->removeType($offset_key);
                        }
                    }

                    $new_offset_type = $new_offset_type->freeze();
                }
            }
        }

        if ($keyed_array_var_id !== null
            && $context->hasVariable($keyed_array_var_id)
            && (!($stmt_type = $statements_analyzer->node_data->getType($stmt)) || $stmt_type->isVanillaMixed())
        ) {
            $statements_analyzer->node_data->setType($stmt, $context->vars_in_scope[$keyed_array_var_id]);
        }

        if (!($stmt_type = $statements_analyzer->node_data->getType($stmt))) {
            $stmt_type = Type::getMixed();
        } else {
            if ($stmt_type->possibly_undefined
                && ($context->inside_isset
                    || $context->inside_unset
                    || $context->inside_by_ref_offset
                    || !$stmt_var_type
                    || $stmt_var_type->hasMixed()
                    || IssueBuffer::acceptsOrRecords(
                        new PossiblyUndefinedArrayOffset(
                            'Possibly undefined array key '
                                . ExpressionIdentifier::getNameForMessage(
                                    NullsafeAnalyzer::getDisplayName(
                                        $keyed_array_var_id,
                                        $statements_analyzer->getFilePath(),
                                    ),
                                    $stmt,
                                )
                                . ' on ' . $stmt_var_type->getId(),
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    ))
            ) {
                $stmt_type = $stmt_type->getBuilder()->addType(new TNull())->freeze();
            }

            $stmt_type = $stmt_type->setPossiblyUndefined(false);
        }

        if ($chain_state !== NullsafeChainState::None) {
            $chain_state->afterLink($own_type, $own_type && $own_type->possibly_undefined)->markOn($stmt);
            $stmt_type = Type::combineUnionTypes($stmt_type, Type::getNull());
        }

        if ($dim_var_id !== null && $new_offset_type && !$new_offset_type->isUnionEmpty()) {
            $context->vars_in_scope[$dim_var_id] = $new_offset_type;
        }

        self::taintArrayFetch(
            $statements_analyzer,
            $stmt->var,
            $keyed_array_var_id,
            $stmt_type,
            $used_key_type,
            $context,
            key_prefix_path_suffix: $statements_analyzer->data_flow_graph
                ? self::getKeyPrefixPathSuffix($statements_analyzer, $stmt->dim)
                : null,
            may_fetch_character: true,
            taint_key: false,
        );

        // an item of an ArrayAccess object is what the method called for it returns, not a part of the object
        if ($offset_call_nodes) {
            $stmt_type = $stmt_type->addParentNodes($offset_call_nodes);
        }

        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        self::setKeyType($statements_analyzer, $stmt->dim, $used_key_type);

        if ($can_store_result && $keyed_array_var_id !== null) {
            $context->vars_in_scope[$keyed_array_var_id] = $stmt_type;
            $context->vars_possibly_in_scope[$keyed_array_var_id] = true;

            if ($stmt_var_type && $stmt_var_type->isNullable()) {
                $context->null_array_offsets_read[$keyed_array_var_id] = true;
            }

            // reference the variable too
            $context->hasVariable($keyed_array_var_id);
        }

        return true;
    }

    /**
     * Gives an item nodes that the taints the checks of it showed it can't carry don't go through. They aren't removed
     * on the paths from the array: two nodes have one path, and the fetch may be analysed where no check was made too.
     */
    private static function removeTaintsOfChecks(
        StatementsAnalyzer $statements_analyzer,
        string $keyed_array_var_id,
        Union $type,
        Context $context,
    ): Union {
        if (!$statements_analyzer->taint_flow_graph
            || $type->parent_nodes === []
            || !($graph = $statements_analyzer->getDataFlowGraphWithSuppressed())
        ) {
            return $type;
        }

        [$removed_taints, $whole_removed_taints] = $context->getTaintsRemovedByChecks($keyed_array_var_id);

        if ($removed_taints === 0 && $whole_removed_taints === 0) {
            return $type;
        }

        $narrowed_nodes = [];

        foreach ($type->parent_nodes as $parent_node) {
            $narrowed_node = DataFlowNode::getForNarrowingAway(
                $parent_node,
                $removed_taints | TaintShadows::of($whole_removed_taints),
            );

            if ($narrowed_node->id !== $parent_node->id) {
                $graph->addNode($narrowed_node);
                $graph->addPath($parent_node, $narrowed_node, '=', 0, $removed_taints, $whole_removed_taints);
            }

            $narrowed_nodes[$narrowed_node->id] = $narrowed_node;
        }

        return $type->setParentNodes($narrowed_nodes);
    }

    /**
     * Whether the remembered offset is still the one read earlier from the same array: what Psalm knows of it was not
     * dropped since (an assignment, a by-reference pass, a mutation, or a branch or loop that dropped it). An
     * assertion that only narrows the array or the offset does not end it.
     *
     * @psalm-capabilities read-props
     */
    private static function wasReadOnThisPath(string $keyed_array_var_id, Context $context): bool
    {
        return isset($context->null_array_offsets_read[$keyed_array_var_id]);
    }

    /**
     * Most entries of $_SERVER, and of the server params of a PSR-7 request built from it, come from the server, but
     * the client sends the request headers and the URI (see ServerVariableTaints). The client also chooses the type
     * of the files it uploads, and their path in a directory it uploads, in $_FILES (their names are tainted from
     * $_FILES itself, see VariableFetchAnalyzer::taintFiles()).
     */
    private static function taintSuperGlobalFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $var,
        Union $offset_type,
        Union &$stmt_type,
    ): void {
        if (!$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return;
        }

        $key = $offset_type->isSingleStringLiteral() && !$offset_type->isFromTypeVariable()
            ? $offset_type->getSingleStringLiteral()->value
            : null;
        $whole_removed_taints = 0;

        if ($var instanceof PhpParser\Node\Expr\Variable && $var->name === '_SERVER') {
            if ($key !== null && !ServerVariableTaints::isUserControlled($key)) {
                return;
            }

            $label = $key === null ? '$_SERVER[]' : '$_SERVER[\'' . $key . '\']';
            $whole_removed_taints = $key === null ? 0 : ServerVariableTaints::getTaintsRemovedWhileWhole($key);
        } elseif (ServerVariableTaints::isServerParamsCall($statements_analyzer, $var)) {
            if ($key !== null && !ServerVariableTaints::isUserControlled($key)) {
                return;
            }

            $label = 'getServerParams()' . ($key === null ? '[]' : '[\'' . $key . '\']');
            $whole_removed_taints = $key === null ? 0 : ServerVariableTaints::getTaintsRemovedWhileWhole($key);
        } elseif ($var instanceof PhpParser\Node\Expr\ArrayDimFetch
            && $var->var instanceof PhpParser\Node\Expr\Variable
            && $var->var->name === '_FILES'
            && ($key === 'type' || $key === 'full_path')
        ) {
            $label = '$_FILES[][\'' . $key . '\']';
        } elseif ($var instanceof PhpParser\Node\Expr\Variable && $var->name === 'GLOBALS' && $key === 'argv') {
            // see VariableFetchAnalyzer::getArgvTaintSource()
            $label = '$GLOBALS[\'argv\']';
        } else {
            return;
        }

        $taint_source = DataFlowNode::getForTaint(
            $label,
            new CodeLocation($statements_analyzer, $var),
            $statements_analyzer->codebase->getInputTaints() & ~$whole_removed_taints
                | TaintShadows::of($whole_removed_taints),
        );
        $graph->addSource($taint_source);

        $stmt_type = $stmt_type->addParentNodes([$taint_source->id => $taint_source]);
    }

    /**
     * The key of the path of a fetch whose key is one of a few literals (at least two, and as many as for assignments,
     * see ArrayAssignmentAnalyzer::MAX_KEY_VALUES): each quoted, separated by '|' (see
     * DataFlowGraph::fetchMayTake()). What it fetches is what is under one of them. Null if the key isn't
     * one of a few literals, or if one of them has a quote or a '|', which would split it.
     *
     * @psalm-pure
     */
    private static function getFetchedKeys(Union $offset_type): ?string
    {
        $string_literals = $offset_type->getLiteralStrings();
        $int_literals = $offset_type->getLiteralInts();
        $count = count($string_literals) + count($int_literals);

        if ($count < 2
            || $count > ArrayAssignmentAnalyzer::MAX_KEY_VALUES
            || $count !== count($offset_type->getAtomicTypes())
        ) {
            return null;
        }

        $keys = [];
        foreach ($string_literals as $string_literal) {
            if (strpbrk($string_literal->value, '\'|') !== false) {
                return null;
            }

            $keys[] = '\'' . $string_literal->value . '\'';
        }
        foreach ($int_literals as $int_literal) {
            $keys[] = '\'' . $int_literal->value . '\'';
        }

        return implode('|', $keys);
    }

    /**
     * Used to create a path between a variable $foo and $foo["a"]
     *
     * The array is $var, or what $var_type holds when it isn't what $var evaluates to (the item of an array a
     * foreach goes over, ...).
     *
     * @param ?string $key_prefix_path_suffix how the paths encode the key, if only its start is known (see
     *                                        getKeyPrefixPathSuffix())
     * @param non-falsy-string|null $keyed_array_var_id
     */
    public static function taintArrayFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $var,
        ?string $keyed_array_var_id,
        Union &$stmt_type,
        Union &$offset_type,
        ?Context $context = null,
        ?Union $var_type = null,
        ?string $key_prefix_path_suffix = null,
        ?string $foreach_marker = null,
        bool $may_fetch_character = false,
        bool $taint_key = true,
    ): void {
        if ($statements_analyzer->data_flow_graph
            && ($stmt_var_type = $var_type ?? $statements_analyzer->node_data->getType($var))
            && $stmt_var_type->parent_nodes
        ) {
            if (!$graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
                if (!$var_type) {
                    $statements_analyzer->node_data->setType($var, $stmt_var_type->setParentNodes([]));
                }
                return;
            }

            $var_location = new CodeLocation($statements_analyzer, $var);

            $new_parent_node = DataFlowNode::getForAssignment(
                $keyed_array_var_id ?: 'arrayvalue-fetch',
                $var_location,
            );

            $added_taints = 0;
            $removed_taints = 0;

            if ($context) {
                [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($var, $context);

                $taints = $added_taints & ~$removed_taints;
                if ($taints !== 0 && !$graph instanceof VariableUseGraph) {
                    $taint_source = $new_parent_node->setTaints($taints);
                    $graph->addSource($taint_source);
                }
            }

            $array_key_node = null;

            $graph->addNode($new_parent_node);

            $is_known_key = !$offset_type->isFromTypeVariable();
            $dim_value = $is_known_key && $offset_type->isSingleStringLiteral()
                ? $offset_type->getSingleStringLiteral()->value
                : ($is_known_key && $offset_type->isSingleIntLiteral()
                    ? $offset_type->getSingleIntLiteral()->value
                    : null);

            if ($taint_key && $keyed_array_var_id === null && $dim_value === null) {
                $array_key_node = DataFlowNode::getForAssignment(
                    'arraykey-fetch',
                    $var_location,
                );

                $graph->addNode($array_key_node);
            }

            $key_path_suffix = $dim_value !== null
                ? '-\'' . $dim_value . '\''
                : $key_prefix_path_suffix ?? '';

            // the variable use graph only knows the key is one of several, and nothing of characters
            $taint_graph = $graph instanceof CombinedFlowGraph ? $graph->taint_flow_graph : $graph;
            $is_taint_graph = $taint_graph instanceof TaintFlowGraph;

            // the taint flow graph tells the element values a foreach loop fetches (see ForeachAnalyzer)
            $marks_elements = $is_taint_graph && $foreach_marker !== null && $key_path_suffix === '';

            // a key that is one of a few literals fetches what is under one of them (see getFetchedKeys()): an
            // assignment through a reference only knows the key is one of them
            $fetched_keys = $is_taint_graph && $dim_value === null && $is_known_key && !$marks_elements
                ? self::getFetchedKeys($offset_type)
                : null;

            $parent_nodes = $stmt_var_type->parent_nodes;

            // a character of a string is a part of it: a value after a URL start can be one alone (see TaintShadows)
            $restored_taints = $is_taint_graph
                && $may_fetch_character
                && self::mayBeCharacterOffset($stmt_var_type, $offset_type)
                ? TaintShadows::ALL
                : 0;

            // a global read by its name gets what is written to that name, not all of them
            if ($dim_value !== null
                && $var instanceof PhpParser\Node\Expr\Variable
                && $var->name === 'GLOBALS'
                && ($taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
            ) {
                unset($parent_nodes[DataFlowNode::getForGlobals()->id]);

                foreach (GlobalAnalyzer::getGlobalReadNodes($taint_flow_graph, (string) $dim_value) as $global_node) {
                    $taint_flow_graph->addPath($global_node, $new_parent_node, '=', $added_taints, $removed_taints);
                }
            }

            $path_type = 'arrayvalue-fetch' . $key_path_suffix;
            $taint_path_type = $path_type;

            if ($marks_elements) {
                $taint_path_type = 'arrayvalue-fetch@' . $foreach_marker;
            } elseif ($fetched_keys !== null) {
                $taint_path_type = 'arrayvalue-fetch-' . $fetched_keys;
            }

            foreach ($parent_nodes as $parent_node) {
                if ($graph instanceof CombinedFlowGraph && $taint_path_type !== $path_type) {
                    $graph->taint_flow_graph->addPath(
                        $parent_node,
                        $new_parent_node,
                        $taint_path_type,
                        $added_taints,
                        $removed_taints,
                        0,
                        $restored_taints,
                    );
                    $graph->variable_use_graph->addPath(
                        $parent_node,
                        $new_parent_node,
                        $path_type,
                        $added_taints,
                        $removed_taints,
                    );
                } else {
                    $graph->addPath(
                        $parent_node,
                        $new_parent_node,
                        $taint_path_type,
                        $added_taints,
                        $removed_taints,
                        0,
                        $restored_taints,
                    );
                }

                // only taking the item by reference can write through it into the array it was fetched from
                if ($stmt_type->by_ref
                    && $context !== null
                    && $context->inside_by_ref_offset
                ) {
                    $graph->addPath(
                        $new_parent_node,
                        $parent_node,
                        'arrayvalue-assignment' . $key_path_suffix,
                        $added_taints,
                        $removed_taints,
                    );
                }

                if ($array_key_node) {
                    $graph->addPath(
                        $parent_node,
                        $array_key_node,
                        'arraykey-fetch',
                        $added_taints,
                        $removed_taints,
                    );
                }
            }

            $stmt_type = $stmt_type->setParentNodes([$new_parent_node->id => $new_parent_node]);

            if (!$is_known_key || $stmt_var_type->isFromTypeVariable()) {
                $stmt_type = $stmt_type->setFromTypeVariable(true);
            }

            if ($array_key_node) {
                $offset_type = $offset_type->setParentNodes([$array_key_node->id => $array_key_node]);
            }
        }

        self::taintSuperGlobalFetch($statements_analyzer, $var, $offset_type, $stmt_type);

        PropertyBagTaints::taintFetch($statements_analyzer, $var, $offset_type, $stmt_type, $context);
    }

    /**
     * Gives the key of a fetch the type it was used with. A key evaluated before the fetch (`??=`, `++`,
     * by-reference writes) keeps its own type.
     */
    private static function setKeyType(
        StatementsAnalyzer $statements_analyzer,
        ?PhpParser\Node\Expr $dim,
        Union $used_key_type,
    ): void {
        if ($dim
            && $statements_analyzer->node_data->getType($dim)
            && !$statements_analyzer->node_data->isEvaluated($dim)
        ) {
            $statements_analyzer->node_data->setType($dim, $used_key_type);
        }
    }

    /**
     * Whether an offset of $offset_type of a value of $type may be a character of a string
     *
     * @psalm-pure
     */
    public static function mayBeCharacterOffset(Union $type, Union $offset_type): bool
    {
        if ($offset_type->allStringLiterals()
            && !$offset_type->isFromTypeVariable()
            && array_all(
                $offset_type->getLiteralStrings(),
                static fn(TLiteralString $offset): bool => preg_match('/^[a-z_]/i', $offset->value) === 1,
            )
        ) {
            return false;
        }

        return CastAnalyzer::mayBeString($type);
    }

    /**
     * How the paths of the fetches and assignments of the array key $dim encode it when only its start is
     * known statically, as for "k{$x}" or 'k' . $x: quoted and followed by a star (see
     * DataFlowGraph::keysMayBeEqual()). Null if not even its start is known, or if it is known exactly (the
     * paths encode it quoted then).
     *
     * @psalm-capabilities read-props
     */
    public static function getKeyPrefixPathSuffix(
        StatementsAnalyzer $statements_analyzer,
        ?PhpParser\Node\Expr $dim,
    ): ?string {
        if ($dim === null) {
            return null;
        }

        $dim_type = $statements_analyzer->node_data->getType($dim);

        if ($dim_type !== null && ($dim_type->isSingleStringLiteral() || $dim_type->isSingleIntLiteral())) {
            return null;
        }

        $prefix = self::getLiteralStart($statements_analyzer, $dim);

        return $prefix === null || $prefix === '' ? null : '-\'' . $prefix . '\'*';
    }

    /**
     * The literal string $expr starts with, as far as it is known statically
     *
     * @psalm-capabilities read-props
     */
    public static function getLiteralStart(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $expr): ?string
    {
        $type = $statements_analyzer->node_data->getType($expr);

        if ($type !== null && $type->isSingleStringLiteral()) {
            return $type->isFromTypeVariable() ? null : $type->getSingleStringLiteral()->value;
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $left_start = self::getLiteralStart($statements_analyzer, $expr->left);
            $left_type = $statements_analyzer->node_data->getType($expr->left);

            // all of the left side is known: the start of the right side follows it
            if ($left_start !== null && $left_type !== null && $left_type->isSingleStringLiteral()) {
                return $left_start . (self::getLiteralStart($statements_analyzer, $expr->right) ?? '');
            }

            return $left_start;
        }

        if ($expr instanceof PhpParser\Node\Scalar\InterpolatedString) {
            $start = '';

            foreach ($expr->parts as $part) {
                if (!$part instanceof PhpParser\Node\InterpolatedStringPart) {
                    break;
                }

                $start .= $part->value;
            }

            return $start;
        }

        return null;
    }

    /**
     * The offset of a write without its null, which PHP casts to an empty string
     *
     * @psalm-external-mutation-free
     */
    private static function replaceNull(Union $offset_type, bool $with_empty_string): Union
    {
        $empty_string = new Union([TLiteralString::make('')]);

        if ($offset_type->isNull()) {
            return $empty_string;
        }

        $offset_type = $offset_type->getBuilder();
        $offset_type->removeType('null');
        $offset_type = $offset_type->freeze();

        return $with_empty_string ? Type::combineUnionTypes($offset_type, $empty_string) : $offset_type;
    }

    /**
     * @psalm-suppress ComplexMethod to be refactored.
     * Good type/bad type behaviour could be mutualised with ArrayAnalyzer
     * @param bool $by_reference whether the item is written by a call it is passed to by reference
     * @param array<string, DataFlowNode> $offset_call_nodes
     * @param-out array<string, DataFlowNode> $offset_call_nodes the nodes of what the methods called to read an item
     *      of an object return
     * @param bool $has_array_access set to whether some type of the array has offsets
     * @param-out bool $has_array_access
     * @param bool $defer_non_array_report set the types without offsets in $deferred_non_array_types instead of
     *     reporting them, for the caller to report with its own
     * @param array{non_array: list<string>, non_indexable: list<string>} $deferred_non_array_types
     * @param-out array{non_array: list<string>, non_indexable: list<string>} $deferred_non_array_types
     */
    public static function getArrayAccessTypeGivenOffset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union &$array_type,
        Union &$offset_type_original,
        bool $in_assignment,
        ?string $extended_var_id,
        Context $context,
        ?PhpParser\Node\Expr $assign_value = null,
        ?Union $replacement_type = null,
        bool $by_reference = false,
        array &$offset_call_nodes = [],
        bool &$has_array_access = false,
        bool $defer_non_array_report = false,
        array &$deferred_non_array_types = ['non_array' => [], 'non_indexable' => []],
    ): Union {
        $offset_type = $offset_type_original;

        $codebase = $statements_analyzer->codebase;

        // A bare type variable minted for a class template stands for the shape
        // inferred at its construction site; resolve it so the array it holds is
        // seen as an array here rather than as an unrecognised atomic.
        $array_type = TypeVariableResolver::resolveTopLevel($array_type, $codebase);
        $array_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $array_type);

        $has_array_access = false;
        $non_array_types = [];
        // unlike other non-array types, these throw inside isset() too
        $non_indexable_object_types = [];
        $offset_call_receiver_type = false;

        $has_valid_expected_offset = false;
        $expected_offset_types = [];

        $key_values = [];

        if ($codebase->store_node_types
            && !$context->collect_initializations
        ) {
            $codebase->analyzer->addNodeType(
                $statements_analyzer->getFilePath(),
                $stmt->var,
                $array_type->getId(),
            );
        }

        if ($stmt->dim instanceof PhpParser\Node\Scalar\String_) {
            $value_type = Type::getAtomicStringFromLiteral($stmt->dim->value);
            if ($value_type instanceof TLiteralString) {
                $key_values[] = $value_type;
            }
        } elseif ($stmt->dim instanceof PhpParser\Node\Scalar\Int_) {
            $key_values[] = new TLiteralInt($stmt->dim->value);
        } elseif ($stmt->dim && ($stmt_dim_type = $statements_analyzer->node_data->getType($stmt->dim))) {
            $stmt_dim_type = self::replaceTemplatesWithBounds($stmt_dim_type);
            $string_literals = $stmt_dim_type->getLiteralStrings();
            $int_literals = $stmt_dim_type->getLiteralInts();

            $all_atomic_types = $stmt_dim_type->getAtomicTypes();

            if (count($string_literals) + count($int_literals) === count($all_atomic_types)) {
                foreach ($string_literals as $string_literal) {
                    $key_values[] = $string_literal;
                }

                foreach ($int_literals as $int_literal) {
                    $key_values[] = $int_literal;
                }
            }
        }

        $array_access_type = null;

        // only read for a null offset
        $only_array_access_objects = $offset_type->isNullable() && array_all(
            $array_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic->hasArrayAccessInterface($codebase),
        );

        if ($offset_type->isNull() && !$only_array_access_objects) {
            IssueBuffer::maybeAdd(
                new NullArrayOffset(
                    'Cannot access value on variable ' .
                        self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt) . ' using null offset'
                        . self::describeOffset($statements_analyzer, $stmt),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            if ($in_assignment) {
                $offset_type = self::replaceNull($offset_type, true);
            }
        }

        if ($codebase->literal_array_key_check && !$in_assignment) {
            self::validateArrayOffset(
                $statements_analyzer,
                $stmt,
                $array_type,
                $offset_type,
            );
        }

        if ($offset_type->isNullable()) {
            if (!$offset_type->ignore_nullable_issues && !$only_array_access_objects) {
                IssueBuffer::maybeAdd(
                    new PossiblyNullArrayOffset(
                        'Cannot access value on variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                            . ' using possibly null offset'
                            . self::describeOffset($statements_analyzer, $stmt, $offset_type->getId()),
                        new CodeLocation($statements_analyzer, $stmt->var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            if ($in_assignment) {
                $offset_type = self::replaceNull($offset_type, !$offset_type->ignore_nullable_issues);
            }
        }

        // a null takes the offsets of an array: a read gives null for any of them, and a write makes an array of it
        if (self::isArrayOrNull($array_type)) {
            $has_valid_absolute_offset = self::canBeAnArrayKey($offset_type->getAtomicTypes(), $codebase);

            if (!$has_valid_absolute_offset) {
                //we didn't find a single type that could be valid
                $expected_offset_types[] = 'array-key';
            } elseif ($in_assignment
                ? self::hasOffsetTypeThatIsNotAKey($offset_type, $codebase)
                : self::hasScalarOffsetType($offset_type, $codebase)
            ) {
                $expected_offset_types[] = 'array-key';

                // an assignment gives the array the keys it is written with, so only an offset that can't be a key
                // at all is wrong; a read is valid where the keys of the array take the offset, which the receiver
                // checks
                if ($in_assignment) {
                    $has_valid_expected_offset = true;
                }
            }
        } else {
            //on not-arrays, the type is considered valid
            $has_valid_absolute_offset = true;
        }

        // an iterable is read and written as the array and the Traversable it may be, a callable as the string, the
        // array and the object; an array-key, a numeric or a scalar (or a template bounded by one) is read as each kind
        // of value it may be, but stays whole in the type
        $types = AtomicParts::splitIterablesAndCallables($array_type->getAtomicTypes(), $codebase);
        $changed = false;
        foreach (AtomicParts::splitKinds($types, true) as $type_string => $type) {
            $original_type = $type;

            if ($type instanceof TTypeVariable) {
                // A type variable minted for a class template at its construction
                // site (Hack's `new Foo<_>(...)`) prints as, and is fetched
                // through, the bound its constructor arguments inferred — just as
                // the TTemplateParam branch below reads through `as`. Resolve it to
                // that bound so `$var[0]` reaches the inferred element type; without
                // this the bare variable falls through every array branch and is
                // reported as a non-array despite printing like one.
                $resolved = TypeVariableTracker::resolveTypeVariables(
                    new Union([$type]),
                    $codebase,
                );

                if ($resolved->isSingleAtomic()) {
                    $type = $resolved->getSingleAtomic();
                    $original_type = $type;
                }
            }

            // a value that cannot be has no item either
            if ($type instanceof TNever) {
                $array_access_type = Type::combineUnionTypes(
                    $array_access_type,
                    CastAnalyzer::getNeverFrom($array_type),
                );
                $has_valid_expected_offset = true;

                continue;
            }

            // the item read from or written to a template is the one each type of its bound gives
            if ($type instanceof TTemplateParam
                && !$type->as->isMixed()
                && (!$type->as->isSingleAtomic() || $type->as->hasIterable() || $type->as->getCallableTypes())
            ) {
                $bound_type = $type->as;
                $bound_offset_type = $offset_type;
                $bound_has_array_access = false;
                $bound_non_array_types = ['non_array' => [], 'non_indexable' => []];

                $bound_item_type = self::getArrayAccessTypeGivenOffset(
                    $statements_analyzer,
                    $stmt,
                    $bound_type,
                    $bound_offset_type,
                    $in_assignment,
                    $extended_var_id,
                    $context,
                    $assign_value,
                    $replacement_type,
                    $by_reference,
                    $offset_call_nodes,
                    $bound_has_array_access,
                    true,
                    $bound_non_array_types,
                );

                // a bound without offsets has no item (mixed), unless it holds null: the report of the types without
                // offsets is the caller's
                if ($bound_has_array_access || !$bound_item_type->isMixed()) {
                    $array_access_type = Type::combineUnionTypes($array_access_type, $bound_item_type);
                }

                $non_array_types = [...$non_array_types, ...$bound_non_array_types['non_array']];
                $non_indexable_object_types = [
                    ...$non_indexable_object_types,
                    ...$bound_non_array_types['non_indexable'],
                ];

                $has_array_access = $has_array_access || $bound_has_array_access;
                $has_valid_expected_offset = true;

                continue;
            }

            if ($type instanceof TMixed || ($type instanceof TTemplateParam && $type->as->isMixed())) {
                $array_access_type = self::handleMixedArrayAccess(
                    $context,
                    $statements_analyzer,
                    $in_assignment,
                    $extended_var_id,
                    $stmt,
                    $array_access_type,
                    $type,
                    $by_reference,
                );

                $has_array_access = true;
                $has_valid_expected_offset = true;

                continue;
            }

            if ($type instanceof TTemplateParam) {
                $type = $type->as->getSingleAtomic();
            }

            // the offsets of `object{a: int}&ArrayAccess` are those of the ArrayAccess
            if ($type instanceof TObjectWithProperties) {
                $type = array_find(
                    $type->extra_types,
                    static fn(Atomic $part): bool => $part instanceof TNamedObject
                        && self::isIndexableObject($codebase, $part, !$in_assignment && !$context->inside_unset),
                ) ?? $type;
            }

            if ($type instanceof TNull) {
                if ($array_type->ignore_nullable_issues && !$array_type->isNull()) {
                    continue;
                }

                if ($in_assignment) {
                    if ($replacement_type) {
                        // the write makes an array of the null, which has the keys of an array
                        $key_type = self::replaceTemplatesWithBounds($offset_type);
                        $invalid_offset_types = self::getUncastableOffsetTypes($key_type);

                        if ($invalid_offset_types !== []) {
                            $expected_offset_types[] = 'array-key';

                            if (count($invalid_offset_types) < count($key_type->getAtomicTypes())) {
                                $has_valid_expected_offset = true;
                            }
                        }

                        $array_access_type = Type::combineUnionTypes($array_access_type, $replacement_type);
                    } else {
                        IssueBuffer::maybeAdd(
                            new PossiblyNullArrayAssignment(
                                'Cannot access array value on possibly null variable ' .
                                    self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt) .
                                    ' of type ' . (string) $array_type,
                                new CodeLocation($statements_analyzer, $stmt),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );

                        // the array the write makes of the null doesn't have the item
                        $array_access_type = Type::combineUnionTypes(
                            $array_access_type,
                            Type::getNever()->setPossiblyUndefined(true),
                        );
                    }
                } else {
                    if (!$context->inside_isset
                        && !UnsetAnalyzer::isOnTargetChain($context, $stmt)
                        && !$context->inside_by_ref_offset
                    ) {
                        IssueBuffer::maybeAdd(
                            new PossiblyNullArrayAccess(
                                'Cannot access array value on possibly null variable ' .
                                    self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt) .
                                    ' of type ' . (string) $array_type,
                                new CodeLocation($statements_analyzer, $stmt),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }

                    $array_access_type = Type::combineUnionTypes($array_access_type, Type::getNull());
                }

                continue;
            }

            // an included file Psalm doesn't analyze may have filled the empty array
            if ($type instanceof TArray
                && $type->isEmptyArray()
                && $array_type->possibly_filled_by_include
                && !$in_assignment
            ) {
                $has_array_access = true;
                $has_valid_expected_offset = true;
                $array_access_type = Type::combineUnionTypes($array_access_type, Type::getMixed());

                continue;
            }

            // next to an object or a string that may have the offset, the empty array only lacks it
            if ($type instanceof TArray
                && $type->isEmptyArray()
                && !$in_assignment
                && !$context->inside_unset
                && !$context->inside_by_ref_offset
                && self::hasOffsetsOutsideArrays($codebase, $array_type, $offset_type)
            ) {
                $has_array_access = true;
                $has_valid_expected_offset = true;
                $array_access_type = Type::combineUnionTypes(
                    $array_access_type,
                    Type::getNever()->setPossiblyUndefined(true),
                );

                continue;
            }

            if ($type instanceof TArray
                || $type instanceof TKeyedArray
                || $type instanceof TClassStringMap
            ) {
                $has_array_access = true;
                $accessed_type = $type;
                self::handleArrayAccessOnArray(
                    $in_assignment,
                    $type,
                    $key_values,
                    $array_type->hasMixed(),
                    $stmt,
                    $replacement_type,
                    $offset_type,
                    $original_type,
                    $codebase,
                    $extended_var_id,
                    $context,
                    $statements_analyzer,
                    $expected_offset_types,
                    $array_access_type,
                    $has_valid_expected_offset,
                );

                if ($type !== $accessed_type
                    // the array a write makes is not one of the template: its shapes replace it
                    || ($in_assignment
                        && $key_values
                        && $original_type instanceof TTemplateParam
                        && $type instanceof TKeyedArray
                        && $type->disjoint_shapes !== null)
                ) {
                    $changed = true;
                    unset($types[$type_string]);
                    $types[$type->getKey()] = $type;
                }

                continue;
            }

            if ($type instanceof TString) {
                $has_array_access = true;
                $string_offset_type = self::getOffsetOfStringAsInt($offset_type);

                if ($codebase->config->ensure_string_offsets_exist && !$in_assignment) {
                    self::checkLiteralIntStringOffset(
                        $codebase,
                        $type,
                        $string_offset_type,
                        $extended_var_id,
                        $stmt,
                        $context,
                        $statements_analyzer,
                    );
                }

                self::handleArrayAccessOnString(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $in_assignment,
                    $context,
                    $replacement_type,
                    $type,
                    $string_offset_type,
                    $expected_offset_types,
                    $array_access_type,
                    $has_valid_expected_offset,
                );

                continue;
            }

            $statements_analyzer->countMixed($context, false);

            if ($type instanceof TFalse && $array_type->ignore_falsable_issues) {
                continue;
            }

            if ($type instanceof TNamedObject
                && self::isIndexableObject($codebase, $type, !$in_assignment && !$context->inside_unset)
            ) {
                if ($offset_call_receiver_type === false) {
                    $offset_call_receiver_type = self::getOffsetCallReceiverType(
                        $codebase,
                        $array_type,
                        !$in_assignment && !$context->inside_unset,
                    );
                }

                $has_array_access = true;

                // offsetSet() may take a key that the other types don't
                if ($in_assignment && $type->hasArrayAccessInterface($codebase)) {
                    $has_valid_expected_offset = true;
                }

                // the object may have the item that the arrays before it lack
                if (!$in_assignment
                    && self::canBeAnArrayKey($offset_type->getAtomicTypes(), $codebase)
                    && self::getUncastableOffsetTypes(self::replaceTemplatesWithBounds($offset_type)) === []
                ) {
                    if ($expected_offset_types !== []
                        && !$has_valid_expected_offset
                        && $array_access_type?->isMixed()
                    ) {
                        $array_access_type = null;
                    }

                    $has_valid_expected_offset = true;
                }

                $array_access_type = self::handleArrayAccessOnNamedObject(
                    $statements_analyzer,
                    $stmt,
                    $type,
                    $context,
                    $in_assignment,
                    $assign_value,
                    $array_access_type,
                    $by_reference,
                    $offset_call_receiver_type,
                    $replacement_type,
                    $offset_call_nodes,
                );
            } elseif (!$array_type->hasMixed()) {
                $non_array_types[] = (string)$type;

                if ($type instanceof TNamedObject || $type instanceof TObject) {
                    $non_indexable_object_types[] = (string)$type;
                }
            }
        }
        if ($changed) {
            $array_type = $array_type->setTypes($types);
        }

        if ($defer_non_array_report) {
            $deferred_non_array_types = [
                'non_array' => $non_array_types,
                'non_indexable' => $non_indexable_object_types,
            ];
        } elseif ($non_array_types !== []) {
            if ($has_array_access) {
                if ($in_assignment) {
                    IssueBuffer::maybeAdd(
                        new PossiblyInvalidArrayAssignment(
                            'Cannot access array value on non-array variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                            . ' of type ' . $non_array_types[0],
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                } elseif (!$context->inside_isset || $non_indexable_object_types) {
                    IssueBuffer::maybeAdd(
                        new PossiblyInvalidArrayAccess(
                            'Cannot access array value on non-array variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt) . ' of type '
                                . ($context->inside_isset ? $non_indexable_object_types[0] : $non_array_types[0]),
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            } else {
                if ($in_assignment) {
                    IssueBuffer::maybeAdd(
                        new InvalidArrayAssignment(
                            'Cannot access array value on non-array variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                            . ' of type ' . $non_array_types[0],
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                } else {
                    IssueBuffer::maybeAdd(
                        new InvalidArrayAccess(
                            'Cannot access array value on non-array variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                            . ' of type ' . $non_array_types[0],
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $array_access_type = Type::getMixed();
            }
        }

        // an expression that is read and written (`$a[$k]++`, a by-reference argument) is analyzed twice: its offset
        // is reported by the first analysis only
        $offset_reported = $statements_analyzer->node_data->isOffsetChecked($stmt);

        if ($offset_type->hasMixed()) {
            $statements_analyzer->countMixed($context, true);

            if (!$offset_reported) {
                $statements_analyzer->node_data->markOffsetChecked($stmt);

                IssueBuffer::maybeAdd(
                    new MixedArrayOffset(
                        'Cannot access value on variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                            . ' using mixed offset' . self::describeOffset($statements_analyzer, $stmt),
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        } else {
            $statements_analyzer->countMixed($context, false);

            if ($expected_offset_types !== [] && $offset_type->isNever()) {
                if (!$offset_reported) {
                    $statements_analyzer->node_data->markOffsetChecked($stmt);

                    ExpressionAnalyzer::reportNoValue($statements_analyzer, $offset_type, $stmt, 'offset');
                }
            } elseif ($expected_offset_types !== []) {
                $invalid_offset_type = $expected_offset_types[0];

                $offset_name = self::describeOffset($statements_analyzer, $stmt);
                $used_offset = 'using a ' . $offset_type->getId() . ' offset' . $offset_name;

                if ($key_values !== []) {
                    $used_offset = 'using offset' . ($offset_name === '' ? ' value of ' : $offset_name . ' of value ')
                        . "'" . implode('|', array_map(static fn(Atomic $atomic_type)
                            => $atomic_type->value, $key_values)) . "'";
                }

                if ($has_valid_expected_offset && $has_valid_absolute_offset) {
                    if (!$context->inside_isset && !$context->inside_unset && !$offset_reported) {
                        $statements_analyzer->node_data->markOffsetChecked($stmt);

                        IssueBuffer::maybeAdd(
                            new PossiblyInvalidArrayOffset(
                                'Cannot access value on variable ' .
                                    self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                                    . ' ' . $used_offset
                                    . ', expecting ' . $invalid_offset_type,
                                new CodeLocation($statements_analyzer, $stmt),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                } else {
                    [$bad_types, $good_types] = self::splitInvalidOffsetTypes($offset_type);

                    if ($bad_types && $good_types) {
                        $offset_type = $offset_type->getBuilder()->substitute(
                            TypeCombiner::combine($bad_types, $codebase),
                            TypeCombiner::combine($good_types, $codebase),
                        )->freeze();
                    }

                    if (!$offset_reported) {
                        $statements_analyzer->node_data->markOffsetChecked($stmt);

                        IssueBuffer::maybeAdd(
                            new InvalidArrayOffset(
                                'Cannot access value on variable ' .
                                    self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                                    . ' ' . $used_offset
                                    . ', expecting ' . $invalid_offset_type,
                                new CodeLocation($statements_analyzer, $stmt),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }
            } elseif (!$context->inside_isset
                && self::isArrayOrNull($array_type)
                && !$offset_type->ignore_falsable_issues
                && isset(self::replaceTemplatesWithBounds($offset_type)->getAtomicTypes()['false'])
                && !$offset_reported
            ) {
                // PHP turns a false offset of an array into 0, and `false` alone is already an invalid offset
                $statements_analyzer->node_data->markOffsetChecked($stmt);

                IssueBuffer::maybeAdd(
                    new PossiblyInvalidArrayOffset(
                        'Cannot access value on variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                            . ' using possibly false offset'
                            . self::describeOffset($statements_analyzer, $stmt, $offset_type->getId()) . ', which is 0',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } elseif (!$offset_reported
                && $offset_type->hasTemplate()
                && self::hasTemplateOfAnyType(
                    $offset_type,
                    $in_assignment
                        ? self::getArrayBeforeTheWrite(
                            ExpressionIdentifier::getExtendedVarId(
                                $stmt->var,
                                $statements_analyzer->getFQCLN(),
                                $statements_analyzer,
                            ),
                            $array_type,
                            $context,
                        )
                        : $array_type,
                )
            ) {
                // a template without a bound may be given anything, like mixed
                $statements_analyzer->node_data->markOffsetChecked($stmt);

                IssueBuffer::maybeAdd(
                    new MixedArrayOffset(
                        'Cannot access value on variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                            . ' using an offset' . self::describeOffset($statements_analyzer, $stmt)
                            . ' of type ' . $offset_type->getId() . ', which may be anything',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        $offset_type_original = $offset_type;

        if ($array_access_type === null) {
            // no part of the type can be read at this offset
            return Type::getMixed();
        }

        if ($array_type->by_ref) {
            return $array_access_type->setByRef(true);
        }

        return $array_access_type;
    }

    /**
     * The array a write to it is checked against: the array holds the keys written before (in a loop, those of the
     * earlier iterations), which don't make a template without a bound a key of it, so it is the array as it was
     * before the write, and before the loops it is in (none if the loops define it)
     *
     * @psalm-capabilities read-props
     */
    private static function getArrayBeforeTheWrite(?string $array_var_id, Union $array_type, Context $context): ?Union
    {
        $loop_scope = $context->loop_scope;
        $outer_context = $context;

        while ($loop_scope !== null) {
            $outer_context = $loop_scope->loop_parent_context;
            $loop_scope = $outer_context->loop_scope;
        }

        if ($array_var_id !== null && isset($outer_context->vars_in_scope[$array_var_id])) {
            return $outer_context->vars_in_scope[$array_var_id];
        }

        return $outer_context === $context ? $array_type : null;
    }

    /**
     * Whether the offset holds a template without a bound that is not a key of the accessed array: a key of the array
     * itself is an array key (`$a[array_key_first($a)]`)
     *
     * @psalm-pure
     */
    private static function hasTemplateOfAnyType(Union $offset_type, ?Union $array_type = null): bool
    {
        $key_templates = [];

        foreach ($array_type?->getAtomicTypes() ?? [] as $array_atomic_type) {
            $key_type = match (true) {
                $array_atomic_type instanceof TArray => $array_atomic_type->type_params[0],
                $array_atomic_type instanceof TKeyedArray => $array_atomic_type->fallback_params[0] ?? null,
                default => null,
            };

            foreach ($key_type?->getAtomicTypes() ?? [] as $key_atomic_type) {
                if ($key_atomic_type instanceof TTemplateParam) {
                    $key_templates[$key_atomic_type->param_name][$key_atomic_type->defining_class] = true;
                }
            }
        }

        foreach ($offset_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam
                && $atomic_type->as->hasMixed()
                && !isset($key_templates[$atomic_type->param_name][$atomic_type->defining_class])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether each of the literal offsets of the array is known to be set
     *
     * @param array<TLiteralInt|TLiteralString> $offsets
     * @psalm-capabilities read-props
     */
    private static function areKnownToBeSet(?string $array_var_id, array $offsets, Context $context): bool
    {
        if ($array_var_id === null) {
            return false;
        }

        foreach ($offsets as $offset) {
            $item_var_id = $array_var_id . '[' . ExpressionIdentifier::getLiteralOffsetId($offset->value) . ']';

            if (!isset($context->vars_in_scope[$item_var_id])
                || $context->vars_in_scope[$item_var_id]->possibly_undefined
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Like a non-literal int, a range beside literal ints makes them unchecked
     *
     * @psalm-pure
     */
    private static function hasNonLiteralInt(Union $offset_type): bool
    {
        return array_any(
            $offset_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TInt && !$atomic instanceof TLiteralInt,
        );
    }

    /**
     * Whether a literal offset, which the array can have, may be missing: reported if the config asks for it, but
     * where PHP creates it when it is
     */
    private static function checkLiteralArrayOffset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union $offset_type,
        TArray|TKeyedArray $array_type,
        ?string $extended_var_id,
        Context $context,
    ): bool {
        $config = $statements_analyzer->codebase->config;

        if ((!$config->ensure_array_string_offsets_exist && !$config->ensure_array_int_offsets_exist)
            || $context->inside_isset
            || $context->inside_unset
        ) {
            return false;
        }

        if ($array_type instanceof TArray) {
            $key_type = $array_type->type_params[0]->hasMixed() ? Type::getArrayKey() : $array_type->type_params[0];

            // the only key a non-empty array can have is there
            if ($array_type instanceof TNonEmptyArray
                && ($key_type->isSingleStringLiteral() || $key_type->isSingleIntLiteral())
            ) {
                return false;
            }
        } else {
            $key_type = $array_type->getGenericKeyType();
        }

        $string_offset_may_be_missing = $config->ensure_array_string_offsets_exist
            && $offset_type->hasLiteralString()
            && !$key_type->hasLiteralClassString()
            && !self::areKnownToBeSet($extended_var_id, $offset_type->getLiteralStrings(), $context);

        $int_offset_may_be_missing = $config->ensure_array_int_offsets_exist
            && $offset_type->hasLiteralInt()
            && !self::hasNonLiteralInt($offset_type)
            && !self::areKnownToBeSet($extended_var_id, $offset_type->getLiteralInts(), $context);

        if (!$context->inside_by_ref_offset && ($string_offset_may_be_missing || $int_offset_may_be_missing)) {
            $message = 'Possibly undefined array offset \'' . $offset_type->getId()
                . '\' is risky given expected type \'' . $key_type->getId()
                . '\'. Consider using isset beforehand.';
            $location = new CodeLocation($statements_analyzer, $stmt);

            if ($string_offset_may_be_missing) {
                IssueBuffer::maybeAdd(
                    new PossiblyUndefinedStringArrayOffset($message, $location),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            if ($int_offset_may_be_missing) {
                IssueBuffer::maybeAdd(
                    new PossiblyUndefinedIntArrayOffset($message, $location),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        return $string_offset_may_be_missing || $int_offset_may_be_missing;
    }

    /**
     * @psalm-pure
     */
    public static function replaceOffsetTypeWithInts(Union $offset_type): Union
    {
        $offset_type = ArrayAnalyzer::castArrayKeyType($offset_type);

        if (!$offset_type->hasBool()) {
            return $offset_type;
        }

        $offset_type = $offset_type->getBuilder();

        foreach ($offset_type->getAtomicTypes() as $key => $offset_type_part) {
            if (!$offset_type_part instanceof TBool
                || ($offset_type_part instanceof TFalse && $offset_type->ignore_falsable_issues)
            ) {
                continue;
            }

            foreach (self::getOffsetCastTypes($offset_type_part) as $cast_type) {
                $offset_type->addType($cast_type);
            }

            $offset_type->removeType($key);
        }

        return $offset_type->freeze();
    }

    /**
     * The key a write gives the array: PHP casts a float or resource offset to an int and null to an empty string, and
     * throws for an object or an array, so those are not keys the array can get. Neither is the false that
     * replaceOffsetTypeWithInts() leaves, whose issues are ignored
     *
     * @psalm-pure
     */
    public static function castOffsetTypeOfAWrite(Union $offset_type): Union
    {
        $atomic_types = [];
        $changed = false;

        foreach ($offset_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralFloat) {
                $int = LiteralCast::toInt($atomic_type->value);
                $atomic_type = $int === null
                    ? new TInt($atomic_type->from_docblock)
                    : new TLiteralInt($int, $atomic_type->from_docblock);
                $changed = true;
            } elseif ($atomic_type instanceof TFloat
                || $atomic_type instanceof TResource
                || $atomic_type instanceof TClosedResource
            ) {
                $atomic_type = new TInt($atomic_type->from_docblock);
                $changed = true;
            } elseif ($atomic_type instanceof TNumeric) {
                $atomic_types['int'] ??= new TInt($atomic_type->from_docblock);
                $atomic_type = new TNumericString($atomic_type->from_docblock);
                $changed = true;
            } elseif ($atomic_type instanceof TNull) {
                $atomic_type = TLiteralString::make('', $atomic_type->from_docblock);
                $changed = true;
            } elseif ($atomic_type instanceof TFalse
                || $atomic_type instanceof TObject
                || $atomic_type instanceof TNamedObject
                || $atomic_type instanceof TArray
                || $atomic_type instanceof TKeyedArray
                || $atomic_type instanceof TIterable
            ) {
                $changed = true;
                continue;
            } elseif ($atomic_type instanceof TCallable) {
                // only a callable that is a string is a key
                $atomic_type = new TCallableString();
                $changed = true;
            } elseif ($atomic_type instanceof TScalar) {
                // PHP casts a bool and a float to an int, a string stays: what is left is an array key
                $atomic_type = new TArrayKey();
                $changed = true;
            }

            $atomic_types[$atomic_type->getKey()] ??= $atomic_type;
        }

        if (!$changed) {
            return $offset_type;
        }

        return $atomic_types === [] ? Type::getArrayKey() : $offset_type->setTypes($atomic_types);
    }

    /**
     * @param  TMixed|TTemplateParam $type
     */
    private static function handleMixedArrayAccess(
        Context $context,
        StatementsAnalyzer $statements_analyzer,
        bool $in_assignment,
        ?string $extended_var_id,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        ?Union $array_access_type,
        Atomic $type,
        bool $by_reference = false,
    ): Union {
        $statements_analyzer->countMixed($context, true);

        // an item passed by reference was reported as accessed when the argument was read
        if (!$context->inside_isset
            && !$by_reference
            && $stmt->getAttribute(CoalesceAnalyzer::COALESCED_OFFSET_ATTRIBUTE) !== true
        ) {
            if ($in_assignment) {
                IssueBuffer::maybeAdd(
                    new MixedArrayAssignment(
                        'Cannot access array value on mixed variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt),
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } else {
                IssueBuffer::maybeAdd(
                    new MixedArrayAccess(
                        'Cannot access array value on mixed variable ' .
                            self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt),
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        if (($graph = $statements_analyzer->getDataFlowGraphWithSuppressed())
            && ($stmt_var_type = $statements_analyzer->node_data->getType($stmt->var))
            && $stmt_var_type->parent_nodes
        ) {
            $var_location = new CodeLocation($statements_analyzer, $stmt->var);

            $new_parent_node = DataFlowNode::getForAssignment('mixed-var-array-access', $var_location);

            $graph->addNode($new_parent_node);

            foreach ($stmt_var_type->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $new_parent_node, '=');

                $graph->addPath(
                    $parent_node,
                    DataFlowNode::getForVariableUse(),
                    'variable-use',
                );
            }

            $statements_analyzer->node_data->setType($stmt->var, $stmt_var_type->setParentNodes([
                $new_parent_node->id => $new_parent_node,
            ]));
        }

        return Type::combineUnionTypes(
            $array_access_type,
            Type::getMixed($type instanceof TMixed && $type->from_loop_isset),
        );
    }

    /**
     * `value-of<T>` for `$arr[$k]` with `$arr: T` and `$k: key-of<T>`: an item of `T`
     *
     * @psalm-pure
     */
    private static function getValueOfTemplateAtItsKey(Atomic $array_type, Union $offset_type): ?TTemplateValueOf
    {
        $offset_atomic_types = $offset_type->getAtomicTypes();
        $key_of = reset($offset_atomic_types);

        if (!$array_type instanceof TTemplateParam
            || count($offset_atomic_types) !== 1
            || !$key_of instanceof TTemplateKeyOf
            || $key_of->param_name !== $array_type->param_name
            || $key_of->defining_class !== $array_type->defining_class
        ) {
            return null;
        }

        return new TTemplateValueOf($key_of->param_name, $key_of->defining_class, $key_of->as);
    }

    /**
     * `T[K]` for `$arr[$k]` with `$arr: T` and `$k: K` where `K as key-of<T>`, as for a generic array bound: an item of
     * `T` at the key `K`, which the literal keys of a shape bound can't tell. Of several such templates, `T[K|L]`.
     * A null offset is reported on its own.
     *
     * @psalm-pure
     */
    private static function getIndexedAccessOfTemplateAtItsKey(
        Atomic $array_type,
        Union $offset_type,
    ): ?TTemplateIndexedAccess {
        if (!$array_type instanceof TTemplateParam) {
            return null;
        }

        $keys = [];
        foreach ($offset_type->getAtomicTypes() as $key) {
            if ($key instanceof TNull) {
                continue;
            }

            $key_of = $key instanceof TTemplateParam && $key->as->isSingleAtomic() ? $key->as->getSingleAtomic() : null;

            if (!$key_of instanceof TTemplateKeyOf
                || $key_of->param_name !== $array_type->param_name
                || $key_of->defining_class !== $array_type->defining_class
            ) {
                return null;
            }

            $keys[] = $key;
        }

        if ($keys === []) {
            return null;
        }

        return new TTemplateIndexedAccess(
            $array_type->param_name,
            new Union($keys),
            $array_type->defining_class,
            false,
            new Union([$array_type]),
        );
    }

    /**
     * Whether the offset can be read from an object or a string the type may be
     */
    private static function hasOffsetsOutsideArrays(Codebase $codebase, Union $array_type, Union $offset_type): bool
    {
        // the offsets of a string are integers
        $offset_type = self::getOffsetOfStringAsInt($offset_type);
        $may_be_in_string = $offset_type->hasInt() || $offset_type->hasMixed();

        return array_any(
            self::replaceTemplatesWithBounds($array_type)->getAtomicTypes(),
            static fn(Atomic $type): bool => ($type instanceof TString && $may_be_in_string)
                || ($type instanceof TNamedObject && self::isIndexableObject($codebase, $type, true)),
        );
    }

    /**
     * @param list<string> $expected_offset_types
     * @param TArray|TKeyedArray|TClassStringMap $type
     * @param-out TArray|TKeyedArray|TClassStringMap $type
     * @param list<TLiteralInt|TLiteralString> $key_values
     */
    private static function handleArrayAccessOnArray(
        bool $in_assignment,
        Atomic &$type,
        array $key_values,
        bool $hasMixed,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        ?Union $replacement_type,
        Union $offset_type,
        Atomic $original_type,
        Codebase $codebase,
        ?string $extended_var_id,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
        array &$expected_offset_types,
        ?Union &$array_access_type,
        bool &$has_valid_offset,
    ): void {
        if ($in_assignment) {
            if ($type instanceof TArray) {
                $from_empty_array = $type->isEmptyArray();

                if (count($key_values) === 1) {
                    $single_atomic = $key_values[0];
                    $from_mixed_array = $type->type_params[1]->isMixed();

                    // ok, type becomes a TKeyedArray: the item an assignment writes into (no replacement type) is the
                    // one the array may hold already, an ArrayAccess object whose offsetSet() is called
                    $type = TKeyedArray::make(
                        [
                            $single_atomic->value => match (true) {
                                $from_mixed_array => Type::getMixed(),
                                $replacement_type === null && !$from_empty_array
                                    => $type->type_params[1]->setPossiblyUndefined(true),
                                default => Type::getNever(),
                            },
                        ],
                        $single_atomic instanceof TLiteralClassString ? [
                            $single_atomic->value => true,
                        ] : null,
                        $from_empty_array ? null : $type->type_params,
                    );
                } elseif (!$stmt->dim && $from_empty_array && $replacement_type) {
                    $type = $type->next_key === null
                        ? TKeyedArray::make([$replacement_type], null, null, true)
                        : new TNonEmptyArray([Type::getListKey(), $replacement_type]);
                    return;
                }
            } elseif ($type instanceof TKeyedArray
                && $type->fallback_params !== null
                && $type->fallback_params[1]->isMixed()
                && count($key_values) === 1
                // the fallback is about the keys the shape doesn't list: a listed key holds its own type
                && !isset($type->properties[$key_values[0]->value])
            ) {
                $properties = $type->properties;
                $properties[$key_values[0]->value] = Type::getMixed();
                $type = $type->setProperties($properties);
            }
        }

        $offset_type = self::replaceOffsetTypeWithInts($offset_type);

        $reads_any_item_of_the_list = $type instanceof TKeyedArray
            && $type->is_list
            // a template bound to a list reads the item of a key the list surely has, any other key the union of them
            && (($original_type instanceof TTemplateParam
                    && ($in_assignment || !self::knowsWhichKeysTheListHas($type, $key_values)))
                || (!(($in_assignment || $context->inside_by_ref_offset)
                        && self::knowsWhichKeysTheListHas($type, $key_values))
                    && (($in_assignment && $stmt->dim) || !$offset_type->isInt())));

        if ($type instanceof TArray || ($type instanceof TKeyedArray && $reads_any_item_of_the_list)) {
            $generic_array_type = $type instanceof TArray ? $type : $type->getGenericArrayType();
            self::handleArrayAccessOnTArray(
                $statements_analyzer,
                $codebase,
                $context,
                $stmt,
                $hasMixed,
                $extended_var_id,
                $generic_array_type,
                $offset_type,
                $in_assignment,
                $expected_offset_types,
                $array_access_type,
                $original_type,
                $has_valid_offset,
            );

            // a list stays one
            if ($type instanceof TArray) {
                $type = $generic_array_type;
            }
        } elseif ($type instanceof TClassStringMap) {
            self::handleArrayAccessOnClassStringMap(
                $codebase,
                $type,
                $offset_type,
                $replacement_type,
                $array_access_type,
            );
        } elseif (!$in_assignment
            && ($value_of = self::getValueOfTemplateAtItsKey($original_type, $offset_type)) !== null
        ) {
            $array_access_type = Type::combineUnionTypes($array_access_type, new Union([$value_of]));

            $has_valid_offset = true;
        } elseif (!$in_assignment
            && ($indexed_access = self::getIndexedAccessOfTemplateAtItsKey($original_type, $offset_type)) !== null
        ) {
            $array_access_type = Type::combineUnionTypes($array_access_type, new Union([$indexed_access]));

            $has_valid_offset = true;
        } else {
            self::handleArrayAccessOnKeyedArray(
                $statements_analyzer,
                $codebase,
                $key_values,
                $replacement_type,
                $array_access_type,
                $in_assignment,
                $stmt,
                $offset_type,
                $extended_var_id,
                $context,
                $type,
                $hasMixed,
                $expected_offset_types,
                $has_valid_offset,
            );
        }
    }

    /**
     * Whether each of the keys is known to be a key of the list, or known not to be one
     *
     * @param list<TLiteralInt|TLiteralString> $key_values
     * @psalm-pure
     */
    private static function knowsWhichKeysTheListHas(TKeyedArray $list, array $key_values): bool
    {
        foreach ($key_values as $key_value) {
            $key = ArrayAnalyzer::getLiteralArrayKeyInt($key_value->value);

            if ($key !== false
                && $key >= 0
                && (isset($list->properties[$key])
                    ? $list->properties[$key]->possibly_undefined
                    : $list->fallback_params !== null)
            ) {
                return false;
            }
        }

        return $key_values !== [];
    }

    /**
     * @param list<string> $expected_offset_types
     * @param-out TArray $type
     */
    private static function handleArrayAccessOnTArray(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        bool $hasMixed,
        ?string $extended_var_id,
        TArray &$type,
        Union $offset_type,
        bool $in_assignment,
        array &$expected_offset_types,
        ?Union &$array_access_type,
        Atomic $original_type,
        bool &$has_valid_offset,
    ): void {
        $offset_possibly_missing = false;

        // if we're assigning to an empty array with a key offset, refashion that array
        if ($in_assignment) {
            if ($type->isEmptyArray()) {
                $type = $type->setTypeParams([
                    $offset_type->hasMixed()
                        ? Type::getArrayKey()
                        : self::castOffsetTypeOfAWrite($offset_type),
                    $type->type_params[1],
                ]);
            }

            $invalid_offset_types = self::getUncastableOffsetTypes($offset_type);

            if ($invalid_offset_types !== []) {
                $expected_offset_types[] = 'array-key';

                if (count($invalid_offset_types) < count($offset_type->getAtomicTypes())) {
                    $has_valid_offset = true;
                }
            } else {
                $has_valid_offset = true;
            }
        } elseif (!$type->isEmptyArray()) {
            if ($value_of = self::getValueOfTemplateAtItsKey($original_type, $offset_type)) {
                $type = $type->setTypeParams([$type->type_params[0], new Union([$value_of])]);

                $has_valid_offset = true;
            } elseif ($indexed_access = self::getIndexedAccessOfTemplateAtItsKey($original_type, $offset_type)) {
                $type = $type->setTypeParams([$type->type_params[0], new Union([$indexed_access])]);

                $has_valid_offset = true;
            } else {
                $expected_offset_type = $type->type_params[0]->hasMixed()
                    ? new Union([new TArrayKey])
                    : $type->type_params[0];
                $union_comparison_results = new TypeComparisonResult();

                $offset_type_contained_by_expected = UnionTypeComparator::isContainedBy(
                    $codebase,
                    $offset_type,
                    $expected_offset_type,
                    true,
                    $offset_type->ignore_falsable_issues,
                    $union_comparison_results,
                )
                    // isset() of a string that is numeric looks for the int key it reads as
                    || ($context->inside_isset
                        && self::mayReadAsAnIntKey($codebase, $offset_type, $expected_offset_type))
                    || self::mayBeAHiddenIntKey($codebase, $context, $stmt, $offset_type, $expected_offset_type);

                if ($offset_type_contained_by_expected) {
                    $offset_possibly_missing = self::checkLiteralArrayOffset(
                        $statements_analyzer,
                        $stmt,
                        $offset_type,
                        $type,
                        $extended_var_id,
                        $context,
                    );
                }

                if ((!$offset_type_contained_by_expected
                        && !$union_comparison_results->type_coerced_from_scalar)
                    || $union_comparison_results->to_string_cast
                ) {
                    if ($union_comparison_results->type_coerced_from_mixed
                        && !$offset_type->isMixed()
                    ) {
                        // a template that may be anything is reported once
                        if (!$offset_type->hasMixed() && self::hasTemplateOfAnyType($offset_type)) {
                            $statements_analyzer->node_data->markOffsetChecked($stmt);
                        }

                        IssueBuffer::maybeAdd(
                            new MixedArrayTypeCoercion(
                                'Coercion from array offset type \'' . $offset_type->getId() . '\' '
                                . 'to the expected type \'' . $expected_offset_type->getId() . '\'',
                                new CodeLocation($statements_analyzer, $stmt),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    } else {
                        $expected_offset_types[] = $expected_offset_type->getId();
                    }

                    if (UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        $offset_type,
                        $expected_offset_type,
                    )) {
                        $has_valid_offset = true;
                    }
                } else {
                    $has_valid_offset = true;
                }
            }
        }

        if (!$stmt->dim) {
            if ($type instanceof TNonEmptyArray) {
                if ($type->count !== null) {
                    $type = $type->setCount($type->count+1);
                }
            } else {
                $type = new TNonEmptyArray(
                    $type->type_params,
                    null,
                    null,
                    'non-empty-array',
                    $type->from_docblock,
                );
            }
        }

        $array_access_type = Type::combineUnionTypes(
            $array_access_type,
            $type->type_params[1],
        );

        if ($context->inside_by_ref_offset && ($offset_possibly_missing || $array_access_type->isNever())) {
            // PHP creates the missing offset, as null
            $array_access_type = $array_access_type->isNever()
                ? Type::getNull()
                : Type::combineUnionTypes($array_access_type, Type::getNull());
        }

        if ($array_access_type->isNever()
            && !$hasMixed
            && !$in_assignment
            && !$context->inside_isset
            // unsetting an offset an array doesn't have does nothing
            && !$context->inside_unset
        ) {
            IssueBuffer::maybeAdd(
                new EmptyArrayAccess(
                    'Cannot access value on empty array variable ' .
                        self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            if (!IssueBuffer::isRecordingRepeatedAnalysis()) {
                $array_access_type = Type::getMixed(true);
            }
        }
    }

    private static function handleArrayAccessOnClassStringMap(
        Codebase $codebase,
        TClassStringMap &$type,
        Union $offset_type,
        ?Union $replacement_type,
        ?Union &$array_access_type,
    ): void {
        $offset_type_parts = array_values($offset_type->getAtomicTypes());

        foreach ($offset_type_parts as $offset_type_part) {
            // `Foo::class` is the class-string of Foo
            $is_literal = $offset_type_part instanceof TLiteralClassString;

            if ($offset_type_part instanceof TLiteralClassString) {
                $offset_type_part = new TClassString(
                    $offset_type_part->value,
                    new TNamedObject($offset_type_part->value),
                );
            }

            if ($offset_type_part instanceof TClassString) {
                if ($offset_type_part instanceof TTemplateParamClass) {
                    $template_result_get = new TemplateResult(
                        [],
                        [
                            $type->param_name => [
                                'class-string-map' => new Union([$offset_type_part->getTemplateParam()]),
                            ],
                        ],
                    );

                    $template_result_set = new TemplateResult(
                        [],
                        [
                            $offset_type_part->param_name => [
                                $offset_type_part->defining_class => new Union([
                                    new TTemplateParam(
                                        $type->param_name,
                                        $type->as_type
                                            ? new Union([$type->as_type])
                                            : Type::getObject(),
                                        'class-string-map',
                                    ),
                                ]),
                            ],
                        ],
                    );
                } else {
                    $template_result_get = new TemplateResult(
                        [],
                        [
                            $type->param_name => [
                                'class-string-map' => new Union([
                                    $offset_type_part->as_type
                                        ?: new TObject(),
                                ]),
                            ],
                        ],
                    );
                    $template_result_set = new TemplateResult(
                        [],
                        [],
                    );
                }

                $expected_value_param_get = TemplateInferredTypeReplacer::replace(
                    $type->value_param,
                    $template_result_get,
                    $codebase,
                );

                // what the map holds under `Foo::class` is a Foo: writing one leaves the map as it is
                if ($replacement_type
                    && !($is_literal
                        && UnionTypeComparator::isContainedBy($codebase, $replacement_type, $expected_value_param_get))
                ) {
                    $replacement_type = TemplateInferredTypeReplacer::replace(
                        $replacement_type,
                        $template_result_set,
                        $codebase,
                    );

                    $type = new TClassStringMap(
                        $type->param_name,
                        $type->as_type,
                        Type::combineUnionTypes(
                            $replacement_type,
                            $type->value_param,
                            $codebase,
                        ),
                    );
                }

                $array_access_type = Type::combineUnionTypes(
                    $array_access_type,
                    $expected_value_param_get,
                    $codebase,
                );
            }
        }
    }

    /**
     * Whether isset() or unset() of an int offset can find an item of an array with string keys: PHP turns the key
     * `'5'` into 5
     */
    private static function mayBeAHiddenIntKey(
        Codebase $codebase,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union $offset_type,
        Union $key_type,
    ): bool {
        if (!$context->inside_isset && !UnsetAnalyzer::isOnTargetChain($context, $stmt)) {
            return false;
        }

        $offset_type = self::replaceTemplatesWithBounds($offset_type);

        return $offset_type->hasInt()
            && array_any(
                self::replaceTemplatesWithBounds($key_type)->getAtomicTypes(),
                static fn(Atomic $atomic): bool => ArrayAnalyzer::mayHideIntKey(new Union([$atomic])),
            )
            && UnionTypeComparator::isContainedBy(
                $codebase,
                $offset_type,
                $key_type->getBuilder()->addType(new TInt())->freeze(),
                true,
                $offset_type->ignore_falsable_issues,
            );
    }

    /**
     * Whether isset() of the offset can find an int key: the strings it may be are numeric ones, read as ints
     */
    private static function mayReadAsAnIntKey(Codebase $codebase, Union $offset_type, Union $key_type): bool
    {
        if (!$key_type->hasInt()) {
            return false;
        }

        $other_types = [];
        $has_string = false;

        foreach ($offset_type->getAtomicTypes() as $offset_atomic_type) {
            // a string Psalm knows stays a string key can never be read as an int one
            if ($offset_atomic_type instanceof TString
                && !$offset_atomic_type instanceof TLiteralString
                && !$offset_atomic_type instanceof TClassString
                && !$offset_atomic_type instanceof TNonDecimalIntString
                && !$offset_atomic_type instanceof TTraitString
            ) {
                $has_string = true;
            } else {
                $other_types[] = $offset_atomic_type;
            }
        }

        return $has_string
            && ($other_types === []
                || UnionTypeComparator::isContainedBy($codebase, new Union($other_types), $key_type));
    }

    /**
     * A shape that surely has an item keeps, when written under a key whose value isn't known, the items the key can't
     * be: they are what they were. An append writes under a key the shape doesn't have yet. A write under keys the
     * shape already has (`$key_exists`, or a key type all of whose values are its items) keeps its keys
     *
     * @psalm-capabilities read-props|write-this-props
     */
    public static function writeUnknownKeyOfAShape(
        TKeyedArray $type,
        Union $key_type,
        Union $value_type,
        bool $appends = false,
        bool $key_exists = false,
        bool $holds_nested_write = false,
    ): ?TKeyedArray {
        // a shape that may be empty is no longer once written: only a shape whose keys say it can't be keeps its items
        $has_an_item = $type->isNonEmpty() && !$type->is_non_empty;

        if ($holds_nested_write) {
            $value_type = self::withoutTypesOfANestedWrite($value_type) ?? $value_type;
        }

        $existing_keys = $appends || !$has_an_item ? null : self::getItemKeysOfAWrittenKey($type, $key_type);

        $keeps_keys = $existing_keys !== null || ($key_exists && !$appends && $has_an_item);

        if (!$keeps_keys && ($type->is_list || !$has_an_item)) {
            return null;
        }

        $last_int_key = null;

        // an append is under the int key after the largest one, none of which is negative unless one is
        if ($appends) {
            $key_type = Type::getListKey();

            foreach ($type->properties as $key => $property) {
                if (is_int($key) && $key < 0) {
                    $key_type = Type::getInt();
                }

                if (is_int($key) && !$property->possibly_undefined) {
                    $last_int_key = max($last_int_key ?? $key, $key);
                }
            }
        }

        [$can_be_int, $can_be_string] = self::getKindsOfAWrittenKey($key_type);

        $properties = $type->properties;

        foreach ($properties as $key => $property) {
            $may_be_written = match (true) {
                // an append may fill a missing item after the last int key, if the key before it can be the last one
                $appends => is_int($key)
                    && $property->possibly_undefined
                    && ($last_int_key === null || $key > $last_int_key)
                    && ($key === 0 || isset($type->properties[$key - 1])),
                $existing_keys !== null => in_array($key, $existing_keys, true),
                default => is_int($key) ? $can_be_int : $can_be_string,
            };

            if ($may_be_written && (!$holds_nested_write || self::canHoldANestedWrite($property))) {
                // an item the write may not have reached may still be missing
                $properties[$key] = Type::combineUnionTypes(
                    $property,
                    $value_type,
                    literal_limit: TypeCombiner::LITERAL_LIMIT,
                    possibly_undefined: $property->possibly_undefined,
                );
            }
        }

        if ($keeps_keys) {
            $shape = $type->setIsCallable(false)->withItems(
                $properties,
                $type->fallback_params === null || $existing_keys !== null
                    ? $type->fallback_params
                    : [$type->fallback_params[0], Type::combineUnionTypes($type->fallback_params[1], $value_type)],
            );

            return $shape instanceof TKeyedArray ? $shape->setNonEmpty() : null;
        }

        $shape = TKeyedArray::make(
            $properties,
            $type->class_strings,
            $type->fallback_params === null
                ? [$key_type, $value_type]
                : [
                    Type::combineUnionTypes($type->fallback_params[0], $key_type),
                    Type::combineUnionTypes($type->fallback_params[1], $value_type),
                ],
        );

        return $shape instanceof TKeyedArray ? $shape->setNonEmpty() : null;
    }

    /**
     * The array a shape is after a write under a key whose value isn't known, or an append to a shape that is no list
     */
    private static function writeUnknownKeyOfAnArray(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        TKeyedArray $type,
        Union $offset_type,
        Union $value_type,
    ): TArray|TKeyedArray {
        $written_key_type = $offset_type->hasMixed()
            ? Type::getArrayKey()
            : self::castOffsetTypeOfAWrite($offset_type);

        $offset_atomic_types = $offset_type->getAtomicTypes();
        $offset_atomic_type = reset($offset_atomic_types);

        $shape = self::writeUnknownKeyOfAShape(
            $type,
            $written_key_type,
            $value_type,
            !$stmt->dim,
            // a key of the list from a foreach over it
            count($offset_atomic_types) === 1
                && $offset_atomic_type instanceof TIntRange
                && $offset_atomic_type->dependent_list_key !== null
                && $offset_atomic_type->dependent_list_key === ExpressionIdentifier::getExtendedVarId(
                    $stmt->var,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ),
        );

        if ($shape) {
            return $shape;
        }

        $type_params = [
            Type::combineUnionTypes($type->getGenericKeyType(), $written_key_type),
            Type::combineUnionTypes($type->getGenericValueType(), $value_type),
        ];
        $min_count = $type->getMinCount() + ($stmt->dim ? 0 : 1);

        return $min_count ? new TNonEmptyArray($type_params, null, $min_count) : new TArray($type_params);
    }

    /**
     * An item that is a string, a number or true is not written under: the write throws, and an item of another type
     * is the one that gets it. An item that may be missing may be created by it.
     *
     * @psalm-pure
     */
    private static function canHoldANestedWrite(Union $item_type): bool
    {
        return $item_type->possibly_undefined || self::withoutTypesOfANestedWrite($item_type) !== null;
    }

    /**
     * What an item is after a nested write went through it: the types that are not written under are gone
     *
     * @psalm-pure
     */
    private static function withoutTypesOfANestedWrite(Union $item_type): ?Union
    {
        $kept = [];

        foreach ($item_type->getAtomicTypes() as $key => $atomic_type) {
            if (!$atomic_type instanceof TString
                && !$atomic_type instanceof TInt
                && !$atomic_type instanceof TFloat
                && !$atomic_type instanceof TTrue
            ) {
                $kept[$key] = $atomic_type;
            }
        }

        return $kept === [] ? null : $item_type->setTypes($kept);
    }

    /**
     * The keys of the items of a shape a written key can be, when it can only be those (and, for a list, only items
     * it surely has: a write past them may make it no list)
     *
     * @return non-empty-list<int|string>|null
     * @psalm-pure
     */
    private static function getItemKeysOfAWrittenKey(TKeyedArray $type, Union $key_type): ?array
    {
        $keys = [];

        foreach ($key_type->getAtomicTypes() as $key_atomic_type) {
            if ($key_atomic_type instanceof TLiteralInt) {
                $keys[] = $key_atomic_type->value;
            } elseif ($key_atomic_type instanceof TLiteralString) {
                $int_key = ArrayAnalyzer::getLiteralArrayKeyInt($key_atomic_type->value);
                $keys[] = $int_key === false ? $key_atomic_type->value : $int_key;
            } elseif ($key_atomic_type instanceof TIntRange
                && $key_atomic_type->min_bound !== null
                && $key_atomic_type->max_bound !== null
                && $key_atomic_type->max_bound - $key_atomic_type->min_bound < count($type->properties)
            ) {
                // counted from the lower bound: the upper one may be PHP_INT_MAX, past which an int can't go
                $count = $key_atomic_type->max_bound - $key_atomic_type->min_bound;
                for ($offset = 0; $offset <= $count; $offset++) {
                    $keys[] = $key_atomic_type->min_bound + $offset;
                }
            } else {
                return null;
            }
        }

        foreach ($keys as $key) {
            if (!isset($type->properties[$key]) || ($type->is_list && $type->properties[$key]->possibly_undefined)) {
                return null;
            }
        }

        return $keys ?: null;
    }

    /**
     * Whether a written key can be an int and a string. PHP writes a string of a decimal int (`'0'`) under the int key,
     * and a key type that isn't known to be only one of them can be both.
     *
     * @return array{bool, bool}
     * @psalm-pure
     */
    private static function getKindsOfAWrittenKey(Union $key_type): array
    {
        $can_be_int = false;
        $can_be_string = false;

        foreach ($key_type->getAtomicTypes() as $key_atomic_type) {
            if ($key_atomic_type instanceof TTemplateParam) {
                [$bound_can_be_int, $bound_can_be_string] = self::getKindsOfAWrittenKey($key_atomic_type->as);
                $can_be_int = $can_be_int || $bound_can_be_int;
                $can_be_string = $can_be_string || $bound_can_be_string;
            } elseif ($key_atomic_type instanceof TInt) {
                $can_be_int = true;
            } elseif ($key_atomic_type instanceof TLiteralString) {
                $can_be_string = true;
                $can_be_int = $can_be_int
                    || ArrayAnalyzer::getLiteralArrayKeyInt($key_atomic_type->value) !== false;
            } elseif ($key_atomic_type instanceof TClassString) {
                $can_be_string = true;
            } else {
                $can_be_int = true;
                $can_be_string = true;
            }
        }

        return [$can_be_int, $can_be_string];
    }

    /**
     * @param list<string> $expected_offset_types
     * @param list<TLiteralString|TLiteralInt> $key_values
     * @param-out TArray|TKeyedArray $type
     */
    private static function handleArrayAccessOnKeyedArray(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        array $key_values,
        ?Union $replacement_type,
        ?Union &$array_access_type,
        bool $in_assignment,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union $offset_type,
        ?string $extended_var_id,
        Context $context,
        TKeyedArray &$type,
        bool $hasMixed,
        array &$expected_offset_types,
        bool &$has_valid_offset,
    ): void {
        // a write under a literal key goes to each shape
        if ($in_assignment && $stmt->dim && $key_values && $type->disjoint_shapes !== null) {
            $written_shapes = [];
            foreach ($type->disjoint_shapes as $shape) {
                self::handleArrayAccessOnKeyedArray(
                    $statements_analyzer,
                    $codebase,
                    $key_values,
                    $replacement_type,
                    $array_access_type,
                    $in_assignment,
                    $stmt,
                    $offset_type,
                    $extended_var_id,
                    $context,
                    $shape,
                    $hasMixed,
                    $expected_offset_types,
                    $has_valid_offset,
                );
                $written_shapes[] = $shape;
            }

            // reading the array a nested write goes through leaves its shapes as they are
            if ($written_shapes === $type->disjoint_shapes) {
                return;
            }

            $written_type = TypeCombiner::combine($written_shapes, $codebase)->getSingleAtomic();
            assert($written_type instanceof TKeyedArray || $written_type instanceof TArray);
            $type = $written_type;

            return;
        }

        // unset() removed the last items: the item may be under a key after the next one, which makes it no list
        if (!$stmt->dim && $type->next_key !== null) {
            $type = TKeyedArray::make(
                $type->properties,
                $type->class_strings,
                $type->fallback_params,
                false,
                $type->from_docblock,
            );
            assert($type instanceof TKeyedArray);
        }

        if (!$stmt->dim && $type->fallback_params === null && $type->is_list) {
            if (count($type->properties) < $codebase->config->max_shaped_array_size) {
                $key_values = [new TLiteralInt(count($type->properties))];
            } else {
                // a list already as long as a shape gets is appended to as any list is
                Perf\Collector::cap('shaped_array.size');
            }
        }

        if ($key_values !== []) {
            $properties = $type->properties;
            $is_key_missing = false;
            $distinct_keys = [];
            foreach ($key_values as $key_value) {
                $distinct_keys[$key_value->value] = true;
            }
            $has_several_keys = count($distinct_keys) > 1;
            // a write into the item of a listed key is checked against its type
            $has_listed_key = array_intersect_key($distinct_keys, $properties) !== [];
            // another of the keys may be the one written
            $unwritten_item_type = Type::getNever()->setPossiblyUndefined($has_several_keys);
            $creates_missing_offset = $context->inside_by_ref_offset
                || ($context->inside_isset && $stmt->getAttribute('coalesceAssignmentTarget') === true);
            // a nested write creates the item where it is missing, as under an optional key
            $writes_a_missing_item = false;
            foreach ($key_values as $key_value) {
                $string_to_int = ArrayAnalyzer::getLiteralArrayKeyInt($key_value->value);
                $key_value = $string_to_int === false ? $key_value : new TLiteralInt($string_to_int);

                $is_no_key_of_the_list = $type->is_list
                    && (!is_int($key_value->value) || $key_value->value < 0);

                // a write creates the offset, so does a read by reference (as null)
                if ($is_no_key_of_the_list && !$in_assignment && !$context->inside_by_ref_offset) {
                    $expected_offset_types[] = $type->getGenericKeyType()->getId();
                } elseif ((isset($properties[$key_value->value]) && !(
                    $key_value->value === 0 && AtomicTypeComparator::isLegacyTListLike($type)
                ))
                    || $replacement_type
                ) {
                    $has_valid_offset = true;

                    if ($replacement_type && $has_several_keys && !isset($properties[$key_value->value])) {
                        $properties[$key_value->value] = $unwritten_item_type;
                    } elseif ($replacement_type) {
                        $properties[$key_value->value] = Type::combineUnionTypes(
                            $properties[$key_value->value] ?? null,
                            $replacement_type,
                        );
                        if (is_int($key_value->value)
                            && !$stmt->dim
                            && $type->is_list
                            && $type->properties[$key_value->value-1]->possibly_undefined
                        ) {
                            $first = true;
                            for ($x = 0; $x < $key_value->value; $x++) {
                                if (!$properties[$x]->possibly_undefined) {
                                    continue;
                                }
                                $properties[$x] = Type::combineUnionTypes(
                                    $properties[$x],
                                    $replacement_type,
                                );
                                if ($first) {
                                    $first = false;
                                    $properties[$x] = $properties[$x]->setPossiblyUndefined(false);
                                }
                            }
                            $properties[$key_value->value] = $properties[$key_value->value]->
                                setPossiblyUndefined(true)
                            ;
                        }
                    }

                    $item_type = $properties[$key_value->value];
                    $array_access_type = Type::combineUnionTypes(
                        $array_access_type,
                        $item_type === $unwritten_item_type ? Type::getNever() : $item_type,
                    );
                } elseif ($in_assignment) {
                    $properties[$key_value->value] = $unwritten_item_type;

                    // the item may be there with any type, as for a single key
                    if (!$has_listed_key
                        && $type->fallback_params !== null
                        && $type->fallback_params[1]->isMixed()
                        && UnionTypeComparator::canExpressionTypesBeIdentical(
                            $codebase,
                            new Union([$key_value]),
                            $type->fallback_params[0],
                        )
                    ) {
                        $array_access_type = Type::combineUnionTypes($array_access_type, Type::getMixed());
                    } else {
                        $writes_a_missing_item = true;
                    }
                } elseif ($type->fallback_params !== null && !$is_no_key_of_the_list) {
                    $key_type = new Union([$key_value]);
                    $rest_key_type = $type->fallback_params[0];
                    $item_type = $type->fallback_params[1];

                    if (UnionTypeComparator::isContainedBy($codebase, $key_type, $rest_key_type)) {
                        $has_valid_offset = true;

                        if (self::checkLiteralArrayOffset(
                            $statements_analyzer,
                            $stmt,
                            $offset_type,
                            $type,
                            $extended_var_id,
                            $context,
                        ) && $context->inside_by_ref_offset) {
                            // PHP creates the missing offset, as null
                            $item_type = Type::combineUnionTypes($item_type, Type::getNull());
                        }
                    } else {
                        $may_be_a_key = UnionTypeComparator::canExpressionTypesBeIdentical(
                            $codebase,
                            $key_type,
                            $rest_key_type,
                        );

                        if (self::mayBeAHiddenIntKey($codebase, $context, $stmt, $key_type, $rest_key_type)) {
                            $may_be_a_key = true;
                        } elseif ($creates_missing_offset) {
                            // PHP creates the missing offset, as null
                            $item_type = Type::combineUnionTypes($may_be_a_key ? $item_type : null, Type::getNull());
                        } else {
                            $expected_offset_types[] = $type->getGenericKeyType()->getId();
                        }

                        $has_valid_offset = $has_valid_offset || $may_be_a_key || $creates_missing_offset;
                    }

                    $array_access_type = Type::combineUnionTypes($array_access_type, $item_type);
                } elseif ($hasMixed) {
                    $has_valid_offset = true;

                    $array_access_type = Type::getMixed();
                } elseif ($creates_missing_offset) {
                    // PHP creates the missing offset, as null
                    $has_valid_offset = true;

                    $array_access_type = Type::combineUnionTypes($array_access_type, Type::getNull());
                } else {
                    $object_like_keys = array_keys($properties);

                    $last_key = array_pop($object_like_keys);

                    $key_string = '';

                    if ($object_like_keys !== []) {
                        $formatted_keys = implode(
                            ', ',
                            array_map(
                                /** @param int|string $key */
                                static fn($key): string => is_int($key) ? "$key" : '\'' . $key . '\'',
                                $object_like_keys,
                            ),
                        );

                        $key_string = $formatted_keys . ' or ';
                    }

                    $key_string .= is_int($last_key) ? $last_key : '\'' . $last_key . '\'';

                    $expected_offset_types[] = $key_string;

                    $is_key_missing = true;
                }
            }

            if ($writes_a_missing_item) {
                $array_access_type = ($array_access_type ?? Type::getNever())->setPossiblyUndefined(true);
            }

            // the offset of a key the shape has gives its value, the missing ones are reported (as null in isset())
            if ($is_key_missing && $array_access_type === null) {
                $array_access_type = $context->inside_isset ? Type::getNull() : Type::getMixed();
            }

            // a read leaves the shape as it is
            if ($in_assignment) {
                $type = $type->setProperties($properties);
            }
        } else {
            $generic_key_type = $type->getGenericKeyType();
            $key_type = $generic_key_type->hasMixed()
                ? Type::getArrayKey()
                : $generic_key_type;

            $union_comparison_results = new TypeComparisonResult();

            $is_contained = UnionTypeComparator::isContainedBy(
                $codebase,
                $offset_type,
                $key_type,
                true,
                $offset_type->ignore_falsable_issues,
                $union_comparison_results,
            );

            if ($context->inside_isset && !$is_contained) {
                $is_contained = UnionTypeComparator::isContainedBy(
                    $codebase,
                    $key_type,
                    self::replaceTemplatesWithBounds($offset_type),
                    true,
                    $offset_type->ignore_falsable_issues,
                )
                    // a string that is numeric is the int key it reads as
                    || self::mayReadAsAnIntKey($codebase, $offset_type, $key_type);
            }

            $is_contained = $is_contained
                || self::mayBeAHiddenIntKey($codebase, $context, $stmt, $offset_type, $key_type);

            if (($is_contained
                    || $union_comparison_results->type_coerced_from_scalar
                    || $union_comparison_results->type_coerced_from_mixed
                    || $in_assignment)
                && !$union_comparison_results->to_string_cast
            ) {
                $int_offset_value_type = self::getValueTypeForIntOffset($type, $offset_type);

                if ($replacement_type) {
                    $item_type = Type::combineUnionTypes(
                        $int_offset_value_type ?? $type->getGenericValueType(),
                        $replacement_type,
                    );

                    if (!$stmt->dim && $type->is_list) {
                        // The item goes past the items the list surely has, which keep their values:
                        // it may only be one of those it may not have yet, the first of which it now has.
                        $properties = $type->properties;
                        $is_first_possibly_undefined = true;
                        foreach ($properties as $key => $property) {
                            if ($property->possibly_undefined) {
                                $properties[$key] = Type::combineUnionTypes($property, $replacement_type)
                                    ->setPossiblyUndefined(!$is_first_possibly_undefined);
                                $is_first_possibly_undefined = false;
                            }
                        }

                        $type = TKeyedArray::make(
                            $properties,
                            null,
                            [
                                Type::getListKey(),
                                Type::combineUnionTypes($type->fallback_params[1] ?? null, $replacement_type),
                            ],
                            true,
                        );
                    } else {
                        $type = self::writeUnknownKeyOfAnArray(
                            $statements_analyzer,
                            $stmt,
                            $type,
                            $offset_type,
                            $replacement_type,
                        );
                    }

                    $array_access_type = Type::combineUnionTypes($array_access_type, $item_type);
                } else {
                    $array_access_type = Type::combineUnionTypes(
                        $array_access_type,
                        $int_offset_value_type ?? $type->getValueTypeOfUnknownKey(),
                    );
                }

                $has_valid_offset = true;
            } else {
                if (!$context->inside_isset
                    || ($type->fallback_params === null && !$union_comparison_results->type_coerced)
                ) {
                    $expected_offset_types[] = $generic_key_type->getId();
                }

                // an offset that may be one of the keys is possibly valid, and reads a value of the array where it is
                if (UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $offset_type,
                    $key_type,
                )) {
                    $has_valid_offset = true;

                    $array_access_type = Type::combineUnionTypes(
                        $array_access_type,
                        self::getValueTypeForIntOffset($type, $offset_type)
                            ?? $type->getValueTypeOfUnknownKey(),
                    );
                } else {
                    $array_access_type = Type::getMixed();
                }
            }
        }
    }

    /**
     * The values of the shape an int offset that is not a literal may read, or null where they are all of them: an int
     * offset never reads a listed string key, which PHP would have made an int key if it were numeric, but the unlisted
     * keys of a `string` fallback may be such int keys
     *
     * @psalm-external-mutation-free
     */
    public static function getValueTypeForIntOffset(
        TKeyedArray $type,
        Union $offset_type,
        bool $possibly_undefined = false,
    ): ?Union {
        if (!$offset_type->isInt(true)
            || ($type->fallback_params !== null && $type->fallback_params[1]->isVanillaMixed())
        ) {
            return null;
        }

        $value_type = null;

        foreach ($type->properties as $key => $property) {
            if (is_int($key)) {
                $value_type = Type::combineUnionTypes($property, $value_type);
            }
        }

        $fallback_value_type = $type->fallback_params !== null
            && (!self::replaceTemplatesWithBounds($type->fallback_params[0])->isString()
                || (ArrayAnalyzer::mayHideIntKey($type->fallback_params[0])
                    && self::mayBeAnUnlistedIntKey($type, $offset_type)))
            ? $type->fallback_params[1]
            : null;

        if ($value_type === null && $fallback_value_type === null) {
            return null;
        }

        return Type::combineUnionTypes(
            $fallback_value_type,
            $value_type,
            literal_limit: TypeCombiner::LITERAL_LIMIT,
            possibly_undefined: $possibly_undefined,
        );
    }

    /**
     * Whether an int offset may be another key than those the shape lists, as `int<0, 1>` is not where it lists 0 and 1
     *
     * @psalm-pure
     */
    public static function mayBeAnUnlistedIntKey(TKeyedArray $type, Union $offset_type): bool
    {
        foreach ($offset_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TInt) {
                return true;
            }

            $range = TIntRange::convertToIntRange($atomic_type);

            if ($range->min_bound === null
                || $range->max_bound === null
                || $range->max_bound - $range->min_bound >= count($type->properties)
            ) {
                return true;
            }

            for ($key = $range->min_bound; $key <= $range->max_bound; $key++) {
                if (!isset($type->properties[$key])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The type with each template param replaced by its bound, which is what a value of the type may be
     *
     * @psalm-pure
     */
    public static function replaceTemplatesWithBounds(Union $type): Union
    {
        if (!array_any($type->getAtomicTypes(), static fn(Atomic $atomic): bool => $atomic instanceof TTemplateParam)) {
            return $type;
        }

        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                foreach (self::replaceTemplatesWithBounds($atomic_type->as)->getAtomicTypes() as $bound_type) {
                    $atomic_types[] = $bound_type;
                }
            } else {
                $atomic_types[] = $atomic_type;
            }
        }

        return $type->setTypes($atomic_types);
    }

    public static function validateArrayOffset(
        StatementsAnalyzer $statements_analyzer,
        Expr $stmt,
        Union $array_type,
        Union $offset_type,
    ): void {
        $literal_offsets = array_keys($offset_type->getLiteralStrings());
        if ($literal_offsets === []) {
            return;
        }

        foreach (self::replaceTemplatesWithBounds($array_type)->getAtomicTypes() as $t) {
            if ($t instanceof TKeyedArray) {
                return;
            }
            if ($t instanceof TArray && $t->type_params[0]->allLiterals()) {
                return;
            }
        }
        IssueBuffer::maybeAdd(
            new LiteralKeyUnshapedArray(
                'Literal offset ' . implode('|', $literal_offsets) . ' was used on unshaped array '
                    . (string) $array_type,
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Calls the offset methods of each ArrayAccess object the array may be, a template being indexed as its bound is
     *
     * @return array<string, DataFlowNode> the nodes of what the calls returned
     */
    private static function callOffsetMethodsOfRememberedItem(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union $stmt_var_type,
        Context $context,
    ): array {
        $codebase = $statements_analyzer->getCodebase();
        $is_read = !$context->inside_unset;
        $offset_call_nodes = [];
        $receiver_types = [$stmt_var_type];

        while ($receiver_types) {
            $receiver_type = array_pop($receiver_types);
            $offset_call_receiver_type = false;

            foreach ($receiver_type->getAtomicTypes() as $type) {
                if ($type instanceof TTemplateParam) {
                    $receiver_types[] = $type->as;
                } elseif ($type instanceof TNamedObject && self::isIndexableObject($codebase, $type, $is_read)) {
                    if ($offset_call_receiver_type === false) {
                        $offset_call_receiver_type = self::getOffsetCallReceiverType(
                            $codebase,
                            $receiver_type,
                            $is_read,
                        );
                    }

                    self::handleArrayAccessOnNamedObject(
                        $statements_analyzer,
                        $stmt,
                        $type,
                        $context,
                        false,
                        null,
                        null,
                        false,
                        $offset_call_receiver_type,
                        null,
                        $offset_call_nodes,
                    );
                }
            }
        }

        return $offset_call_nodes;
    }

    /**
     * The type to call the offset methods on: without the parts that can't be indexed (the non-indexable objects
     * and false, and null), which are reported as non-array types instead. Null when there are none.
     */
    private static function getOffsetCallReceiverType(Codebase $codebase, Union $array_type, bool $is_read): ?Union
    {
        $receiver_types = $array_type->getAtomicTypes();

        foreach ($receiver_types as $key => $type) {
            if ($type instanceof TTemplateParam && $type->as->isSingleAtomic()) {
                $type = $type->as->getSingleAtomic();
            }

            if ($type instanceof TFalse
                || $type instanceof TNull
                || ($type instanceof TNamedObject && !self::isIndexableObject($codebase, $type, $is_read))
            ) {
                unset($receiver_types[$key]);
            }
        }

        if (!$receiver_types || count($receiver_types) === count($array_type->getAtomicTypes())) {
            return null;
        }

        return $array_type->setTypes($receiver_types);
    }

    /**
     * The return type the offsetGet() of an object declares, with the type arguments of the object, as a call would
     * have them. Without an analyzer, a method that only has a signature return type gives the docblock type of the
     * method it overrides.
     */
    public static function getDeclaredOffsetGetType(
        Codebase $codebase,
        TNamedObject $type,
        ?StatementsAnalyzer $statements_analyzer = null,
    ): ?Union {
        return self::getDeclaredOffsetMethodType($codebase, $type, 'offsetget', $statements_analyzer);
    }

    /**
     * DOM collections and ResourceBundle declare the same item type for positional and named reads.
     */
    public static function getDeclaredNativeOffsetType(Codebase $codebase, TNamedObject $type): ?Union
    {
        $accessor = $type->getNativeOffsetAccessor();

        return $accessor === null
            ? null
            : self::getDeclaredOffsetMethodType($codebase, $accessor['type'], strtolower($accessor['method']));
    }

    /** @param lowercase-string $method */
    private static function getDeclaredOffsetMethodType(
        Codebase $codebase,
        TNamedObject $type,
        string $method,
        ?StatementsAnalyzer $statements_analyzer = null,
    ): ?Union {
        $get_method_id = new MethodIdentifier($type->value, $method);

        if (!$codebase->methods->methodExists($codebase, $get_method_id)) {
            return null;
        }

        $self_class = $type->value;
        $return_type = $codebase->methods->getMethodReturnType(
            $codebase,
            $get_method_id,
            $self_class,
            $statements_analyzer,
        );

        if ($return_type === null) {
            return null;
        }

        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $codebase->methods->getClassLikeStorageForMethod($get_method_id),
            $codebase->classlike_storage_provider->get($type->value),
            $method,
            $type,
        );

        if ($class_template_params !== null) {
            $return_type = TemplateInferredTypeReplacer::replace(
                $return_type,
                new TemplateResult([], $class_template_params),
                $codebase,
            );
        }

        $receiver_storage = $codebase->classlike_storage_provider->get($type->value);

        return TypeExpander::expandUnion(
            $codebase,
            $return_type,
            $self_class,
            $type,
            $codebase->classlike_storage_provider->get($self_class ?? $type->value)->parent_class,
            evaluate_class_constants: true,
            evaluate_conditional_types: false,
            final: $receiver_storage->final,
            expand_generic: true,
        );
    }

    /**
     * Unknown classlikes (traits included), and those with an unknown parent, are left to the method calls, which
     * report them. The DOM collections and ResourceBundle are indexable for reads only: PHP throws for a write or an
     * unset of an offset.
     */
    public static function isIndexableObject(Codebase $codebase, TNamedObject $type, bool $is_read): bool
    {
        return ($is_read && $type->getNativeOffsetAccessor() !== null) || array_any(
            [$type, ...$type->extra_types],
            static fn(Atomic $part): bool => !$part instanceof TNamedObject
                || !$codebase->classOrInterfaceOrEnumExists($part->value)
                || in_array(strtolower($part->value), ['arrayaccess', 'simplexmlelement'], true)
                || $codebase->classExtendsOrImplements($part->value, 'ArrayAccess')
                || $codebase->classExtendsOrImplements($part->value, 'SimpleXMLElement')
                || $codebase->interfaceExtends($part->value, 'ArrayAccess')
                || ($codebase->classlikes->getStorageFor($part->value)->invalid_dependencies ?? []) !== [],
        );
    }

    /**
     * Analyses the call of a method of an ArrayAccess object an item is read or written with. The nodes of the user's
     * code it is given aren't passed to the methods of the classes the object may be of.
     *
     * @param list<PhpParser\Node\Expr> $non_virtual_args
     */
    private static function analyzeOffsetCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $call,
        Context $context,
        bool $real_method_call,
        array $non_virtual_args,
    ): void {
        foreach ($non_virtual_args as $arg) {
            $arg->setAttribute(ArgumentAnalyzer::NON_VIRTUAL_CALL_ATTRIBUTE, true);
        }

        try {
            MethodCallAnalyzer::analyze(
                $statements_analyzer,
                $call,
                $context,
                $real_method_call,
                receiver_analyzed: true,
            );
        } finally {
            foreach ($non_virtual_args as $arg) {
                $arg->setAttribute(ArgumentAnalyzer::NON_VIRTUAL_CALL_ATTRIBUTE, false);
            }
        }
    }

    /**
     * The call of a method of the object with the offset only, analyzed
     *
     * @param list<PhpParser\Node\Expr> $non_virtual_args
     */
    private static function analyzeCallWithOffset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        PhpParser\Node\Expr $dim,
        string $method_name,
        Context $context,
        bool $real_method_call,
        array $non_virtual_args = [],
    ): VirtualMethodCall {
        $call = new VirtualMethodCall(
            $stmt->var,
            new VirtualIdentifier($method_name, $stmt->var->getAttributes()),
            [new VirtualArg($dim)],
        );

        self::analyzeOffsetCall($statements_analyzer, $call, $context, $real_method_call, $non_virtual_args);

        return $call;
    }

    /**
     * @param bool $by_reference whether the item is written by a call it is passed to by reference
     * @param ?Union $receiver_type the part of the receiver's type the calls are made on, null if they are made on
     *      all of it
     * @param array<string, DataFlowNode> $offset_call_nodes
     * @param-out array<string, DataFlowNode> $offset_call_nodes
     */
    private static function handleArrayAccessOnNamedObject(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        TNamedObject $type,
        Context $context,
        bool $in_assignment,
        ?PhpParser\Node\Expr $assign_value,
        ?Union $array_access_type,
        bool $by_reference,
        ?Union $receiver_type,
        ?Union $replacement_type,
        array &$offset_call_nodes,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        if (strtolower($type->value) === 'simplexmlelement'
            || ($codebase->classExists($type->value, null, $context)
                && $codebase->classExtendsOrImplements($type->value, 'SimpleXMLElement'))
        ) {
            return Type::combineUnionTypes(
                $array_access_type,
                new Union([new TNull(), $type]),
            );
        }

        $dim_type = $stmt->dim ? $statements_analyzer->node_data->getType($stmt->dim) : null;
        $native_method = $type->getNativeOffsetAccessor($dim_type?->isString() ?? false)['method'] ?? null;

        if ($native_method === 'get'
            && $context->inside_isset
            && $context->isset_root_id === spl_object_id($stmt)
            && $stmt->getAttribute(CoalesceAnalyzer::COALESCED_READ_ATTRIBUTE) !== true
        ) {
            if (!$type->hasArrayAccessInterface($codebase)) {
                $message = 'isset() and empty() throw for an offset of a ResourceBundle, which can only be read';
                $code_location = new CodeLocation($statements_analyzer, $stmt);
                $var_type = $statements_analyzer->node_data->getType($stmt->var) ?? new Union([$type]);

                IssueBuffer::maybeAdd(
                    self::replaceTemplatesWithBounds($var_type)->isSingleAtomic()
                        ? new InvalidArrayAccess($message, $code_location)
                        : new PossiblyInvalidArrayAccess($message, $code_location),
                    $statements_analyzer->getSuppressedIssues(),
                );

                return Type::getMixed();
            }

            // a child class that implements ArrayAccess is read natively, but isset() calls its offsetExists()
            $native_method = null;
        }

        $suppressions = [
            'PossiblyInvalidMethodCall' => 'PossiblyInvalidMethodCall',
            'MixedMethodCall' => 'MixedMethodCall',
        ];

        if ($stmt->dim && $native_method !== null) {
            // an `int|string` offset is read by position or by name, whichever it is, with the same result; the DOM
            // collections cast the others, ResourceBundle throws for them
            if ($native_method !== 'get' && $dim_type !== null && !$dim_type->isInt() && !$dim_type->isString()) {
                $suppressions['InvalidScalarArgument'] = 'InvalidScalarArgument';
            }
        } elseif ($context->inside_isset || $context->inside_unset) {
            // a null receiver is what isset() and unset() are for
            $suppressions['PossiblyNullReference'] = 'PossiblyNullReference';
        }

        $suppressions = array_diff_key($suppressions, $statements_analyzer->getSuppressedIssues());
        $statements_analyzer->addSuppressedIssues($suppressions);

        $outer_receiver_type = null;

        if ($receiver_type !== null) {
            $outer_receiver_type = $statements_analyzer->node_data->getType($stmt->var);
            $statements_analyzer->node_data->setType($stmt->var, $receiver_type);
        }

        try {
            if ($stmt->dim && $native_method !== null) {
                $call = self::analyzeCallWithOffset(
                    $statements_analyzer,
                    $stmt,
                    $stmt->dim,
                    $native_method,
                    $context,
                    true,
                );
                $item_type = $statements_analyzer->node_data->getType($call) ?? Type::getMixed();
                $offset_call_nodes += $item_type->parent_nodes;
            } else {
                $item_type = self::callOffsetMethods(
                    $statements_analyzer,
                    $stmt,
                    $type,
                    $context,
                    $in_assignment,
                    $assign_value,
                    $by_reference,
                    $receiver_type === null,
                    $replacement_type,
                    $offset_call_nodes,
                );
            }
        } finally {
            if ($outer_receiver_type !== null) {
                $statements_analyzer->node_data->setType($stmt->var, $outer_receiver_type);
            }

            $statements_analyzer->removeSuppressedIssues($suppressions);
        }

        return Type::combineUnionTypes($array_access_type, $item_type);
    }

    /**
     * Analyzes the calls PHP makes to the offset methods of an ArrayAccess object
     *
     * @param array<string, DataFlowNode> $offset_call_nodes
     * @param-out array<string, DataFlowNode> $offset_call_nodes
     * @return Union the type of the item, void when none is read
     */
    private static function callOffsetMethods(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        TNamedObject $type,
        Context $context,
        bool $in_assignment,
        ?PhpParser\Node\Expr $assign_value,
        bool $by_reference,
        bool $real_method_call,
        ?Union $replacement_type,
        array &$offset_call_nodes,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        // nothing replaces an item an assignment writes into, which is modified in place as well
        $is_written_into = $in_assignment && !$by_reference && $replacement_type === null;
        $in_place = $by_reference || $is_written_into;

        // a mixed or object value narrowed to builtin interfaces only (what isset() makes of a mixed item is
        // ArrayAccess) may be of any class, like a mixed value: what the calls give it goes into no implementation,
        // and what they return not into the item
        $of_any_class = $type->from_mixed && array_all(
            [$type, ...$type->extra_types],
            static fn(Atomic $part): bool => $part instanceof TNamedObject
                && $codebase->classlike_storage_provider->has($part->value)
                && ($storage = $codebase->classlike_storage_provider->get($part->value))->is_interface
                && !$storage->user_defined,
        );
        $non_virtual_args = $of_any_class
            ? array_values(array_filter(
                [$stmt->dim, $assign_value],
                static fn(?PhpParser\Node\Expr $arg): bool => $arg !== null
                    && $arg->getAttribute(ArgumentAnalyzer::NON_VIRTUAL_CALL_ATTRIBUTE) !== true,
            ))
            : [];

        if ($in_assignment) {
            // PHP does not call offsetSet() for an item modified in place, passed by reference or written into:
            // the call is analysed for what calling the method implies, but has no arguments to check
            $arg_attributes = $in_place ? [ArgumentAnalyzer::NOT_PASSED => true] : [];

            // the value of a destructured item or of a `foreach` target is not that of the expression the
            // assignment was given: the call has no value to check
            $assign_value_type = $assign_value !== null
                ? $statements_analyzer->node_data->getType($assign_value)
                : null;
            $value_is_given = $assign_value !== null
                && ($replacement_type === null
                    || $assign_value_type === null
                    || $assign_value_type->getId() === $replacement_type->getId());
            $value_expr = $assign_value;

            // the type assigned is that of the item, which the call checks like a value it was given
            if (!$value_is_given && $replacement_type !== null && !$in_place) {
                $value_expr = new VirtualConstFetch(
                    new VirtualName('null'),
                    [...$stmt->getAttributes(), ArgumentAnalyzer::NON_VIRTUAL_CALL_ATTRIBUTE => $of_any_class],
                );
                $statements_analyzer->node_data->setType($value_expr, $replacement_type);
                $statements_analyzer->node_data->markEvaluated([$value_expr]);
                $value_is_given = true;
            }

            $offset_set_call = new VirtualMethodCall(
                $stmt->var,
                new VirtualIdentifier('offsetSet', $stmt->var->getAttributes()),
                [
                    new VirtualArg(
                        $stmt->dim
                            ?? new VirtualConstFetch(
                                new VirtualName('null'),
                                $stmt->var->getAttributes(),
                            ),
                        attributes: $arg_attributes,
                    ),
                    new VirtualArg(
                        $value_expr ?? new VirtualConstFetch(
                            new VirtualName('null'),
                            $stmt->var->getAttributes(),
                        ),
                        attributes: $value_is_given
                            ? $arg_attributes
                            : [ArgumentAnalyzer::NOT_PASSED => true],
                    ),
                ],
            );

            self::analyzeOffsetCall(
                $statements_analyzer,
                $offset_set_call,
                $context,
                $real_method_call,
                $non_virtual_args,
            );
        }

        // an item written directly is only passed to offsetSet()
        if (!$stmt->dim || ($in_assignment && !$in_place)) {
            return Type::getVoid();
        }

        // `unset($a[$k])` calls offsetUnset, `isset($a[$k])` and `$a[$k] ?? ...` call offsetExists (the latter then
        // offsetGet), everything else calls offsetGet. Only the element unset() removes calls offsetUnset(), the
        // others of its chain are read
        $is_unset_target = $context->inside_unset
            && $stmt->getAttribute(UnsetAnalyzer::TARGET_ATTRIBUTE) === true;

        if ($is_unset_target) {
            self::analyzeCallWithOffset(
                $statements_analyzer,
                $stmt,
                $stmt->dim,
                'offsetUnset',
                $context,
                $real_method_call,
                $non_virtual_args,
            );
        }

        if ($context->inside_isset) {
            self::analyzeCallWithOffset(
                $statements_analyzer,
                $stmt,
                $stmt->dim,
                'offsetExists',
                $context,
                $real_method_call,
                $non_virtual_args,
            );
        }

        if ($is_unset_target) {
            return Type::getVoid();
        }

        if ($context->inside_isset && $context->isset_root_id === spl_object_id($stmt)) {
            // a plain isset() never calls offsetGet: only its declared type is of interest
            return self::getDeclaredOffsetGetType($codebase, $type, $statements_analyzer) ?? Type::getMixed();
        }

        $offset_get_call = self::analyzeCallWithOffset(
            $statements_analyzer,
            $stmt,
            $stmt->dim,
            'offsetGet',
            $context,
            $real_method_call,
            $non_virtual_args,
        );

        $item_type = $statements_analyzer->node_data->getType($offset_get_call) ?? Type::getMixed();

        // a nested write (`$a[$k][] = $v`) writes into what offsetGet() returns, which is not stored back into the
        // object: what the method returns doesn't flow into the value written
        if ($is_written_into) {
            $item_type = $item_type->setParentNodes([]);
        }

        if (!$of_any_class) {
            $offset_call_nodes += $item_type->parent_nodes;
        }

        return $item_type;
    }

    private static function checkLiteralIntStringOffset(
        Codebase $codebase,
        TString $type,
        Union $offset_type,
        ?string $extended_var_id,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
    ): void {
        if ($context->inside_isset
            || $context->inside_unset
            // the offsets a literal string has are known
            || $type instanceof TLiteralString
            || !$offset_type->hasLiteralInt()
            || self::hasNonLiteralInt($offset_type)
            || AtomicTypeComparator::isContainedBy($codebase, $type, new TNonEmptyString())
            || self::areKnownToBeSet($extended_var_id, $offset_type->getLiteralInts(), $context)
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new PossiblyUndefinedStringOffset(
                'Possibly undefined string offset ' . $offset_type->getId() . ': '
                    .
                        self::describeArrayVar($statements_analyzer, $extended_var_id, $stmt)
                        . ' of type ' . $type->getId()
                    . ' may be empty. Consider using isset beforehand.',
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * @param list<string> $expected_offset_types
     */
    private static function handleArrayAccessOnString(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        bool $in_assignment,
        Context $context,
        ?Union $replacement_type,
        TString $type,
        Union $offset_type,
        array &$expected_offset_types,
        ?Union &$array_access_type,
        bool &$has_valid_offset,
    ): void {
        if ($in_assignment && $replacement_type) {
            if ($replacement_type->hasMixed()) {
                $statements_analyzer->countMixed($context, true);

                IssueBuffer::maybeAdd(
                    new MixedStringOffsetAssignment(
                        'Right-hand-side of string offset assignment cannot be mixed',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } else {
                $statements_analyzer->countMixed($context, false);
            }
        }

        if ($in_assignment
            && ($type instanceof TSingleLetter
                || ($type instanceof TLiteralString && strlen($type->value) < 10))
        ) {
            // a write past the end pads the string with spaces
            $valid_offset_type = new Union([new TIntRange(
                $type instanceof TLiteralString ? -strlen($type->value) : -1,
                null,
            )]);
        } elseif ($type instanceof TSingleLetter) {
            $valid_offset_type = Type::getInt(false, 0);
        } elseif ($type instanceof TLiteralString) {
            if ($type->value === '') {
                $valid_offset_type = Type::getNever();
            } elseif (strlen($type->value) < 10) {
                $valid_offsets = [];

                for ($i = -strlen($type->value), $l = strlen($type->value); $i < $l; $i++) {
                    $valid_offsets[] = new TLiteralInt($i);
                }

                if ($valid_offsets === []) {
                    throw new UnexpectedValueException('This is weird');
                }

                $valid_offset_type = new Union($valid_offsets);
            } else {
                $valid_offset_type = Type::getInt();
            }
        } else {
            $valid_offset_type = Type::getInt();
        }

        $is_valid_offset = UnionTypeComparator::isContainedBy(
            $codebase,
            $offset_type,
            $valid_offset_type,
            true,
        );

        if (!$is_valid_offset) {
            $expected_offset_types[] = $valid_offset_type->getId();
        }

        if ($is_valid_offset
            || (!$valid_offset_type->isNever()
                && UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $offset_type,
                    $valid_offset_type,
                ))
        ) {
            $has_valid_offset = true;

            $array_access_type = Type::combineUnionTypes(
                $array_access_type,
                Type::getSingleLetter(),
            );
        }
    }

    /**
     * PHP reads a string holding an int, with or without spaces around it, as that int, and refuses the other ones
     *
     * @psalm-pure
     */
    private static function getOffsetOfStringAsInt(Union $offset_type): Union
    {
        $offset_types = [];

        foreach (self::replaceTemplatesWithBounds($offset_type)->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralString
                && is_numeric($atomic_type->value)
                && is_int(+$atomic_type->value)
            ) {
                $offset_types[] = new TLiteralInt((int) $atomic_type->value);
            } elseif ($atomic_type instanceof TDecimalIntString) {
                $offset_types[] = new TInt();
            } elseif ($atomic_type instanceof TNumericString) {
                // it may hold a float
                $offset_types[] = new TInt();
                $offset_types[] = $atomic_type;
            } else {
                $offset_types[] = $atomic_type;
            }
        }

        return new Union($offset_types);
    }

    /**
     * Whether some part of the offset type, or of the bound of a template in it, can't be an array key
     */
    private static function hasOffsetTypeThatIsNotAKey(Union $offset_type, Codebase $codebase): bool
    {
        foreach (self::replaceTemplatesWithBounds($offset_type)->getAtomicTypes() as $atomic_offset_type) {
            // a bool is cast to an int, as when the offset is read, and null is reported on its own
            if ($atomic_offset_type instanceof TBool || $atomic_offset_type instanceof TNull) {
                continue;
            }

            if (self::isScalarOffsetType($atomic_offset_type, $codebase)
                || !self::canBeAnArrayKey([$atomic_offset_type], $codebase)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function isArrayOrNull(Union $type): bool
    {
        return array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TNull
                || $atomic instanceof TArray
                || $atomic instanceof TKeyedArray
                || $atomic instanceof TClassStringMap,
        );
    }

    /**
     * Whether some part of the offset is a scalar, which may be a key, a float or a bool
     */
    private static function hasScalarOffsetType(Union $offset_type, Codebase $codebase): bool
    {
        return array_any(
            $offset_type->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => self::isScalarOffsetType($atomic_type, $codebase),
        );
    }

    /**
     * Whether the offset is a scalar, or a template or a type derived from one that may be one
     */
    public static function isScalarOffsetType(Atomic $offset_type, Codebase $codebase): bool
    {
        if ($offset_type instanceof TScalar) {
            return true;
        }

        $held_types = self::getHeldOffsetTypes($offset_type, $codebase);

        return $held_types !== null
            && array_any(
                $held_types,
                static fn(Atomic $held_type): bool => self::isScalarOffsetType($held_type, $codebase),
            );
    }

    /**
     * Whether one of the types can be an array key
     *
     * @param array<Atomic> $offset_types
     */
    public static function canBeAnArrayKey(array $offset_types, Codebase $codebase): bool
    {
        foreach ($offset_types as $offset_type) {
            if ($offset_type instanceof TString
                || $offset_type instanceof TInt
                || $offset_type instanceof TArrayKey
                || $offset_type instanceof TNumeric
                || $offset_type instanceof TScalar
                || $offset_type instanceof TMixed
            ) {
                return true;
            }

            $held_types = self::getHeldOffsetTypes($offset_type, $codebase);

            if ($held_types !== null && self::canBeAnArrayKey($held_types, $codebase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The types a constant, a template or a type derived from a template used as an offset stands for: null for
     * another type
     *
     * @return ?array<Atomic>
     */
    private static function getHeldOffsetTypes(Atomic $offset_type, Codebase $codebase): ?array
    {
        if ($offset_type instanceof TClassConstant) {
            // a constant that doesn't exist is left as it is
            return array_filter(
                TypeExpander::expandAtomic(
                    $codebase,
                    $offset_type,
                    $offset_type->fq_classlike_name,
                    $offset_type->fq_classlike_name,
                    null,
                    true,
                    true,
                ),
                static fn(Atomic $held_type): bool => !$held_type instanceof TClassConstant,
            );
        }

        if ($offset_type instanceof TTemplateParam) {
            return $offset_type->as->getAtomicTypes();
        }

        if ($offset_type instanceof TTemplateKeyOf
            || $offset_type instanceof TTemplateValueOf
            || $offset_type instanceof TTemplateIndexedAccess
        ) {
            $offset_union = new Union([$offset_type]);
            $expanded_offset_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $offset_union);

            if ($expanded_offset_type === $offset_union) {
                // a key of a bound that can't be resolved is still an array key
                return $offset_type instanceof TTemplateKeyOf ? [new TArrayKey()] : null;
            }

            return $expanded_offset_type->getAtomicTypes();
        }

        if (TemplateKeyOrValueOf::isOfPropertiesOfATemplate($offset_type)) {
            return TemplateKeyOrValueOf::getBound($offset_type, $codebase)?->getAtomicTypes() ?? [];
        }

        return null;
    }

    /**
     * The atomic types of an offset type that can't be used as an array key and that PHP doesn't cast to one
     *
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getUncastableOffsetTypes(Union $offset_type): array
    {
        $uncastable = [];

        foreach (self::splitInvalidOffsetTypes($offset_type)[0] as $atomic_type) {
            // a scalar is a key or one of these
            if (!$atomic_type instanceof TNull
                && !$atomic_type instanceof TBool
                && !$atomic_type instanceof TFloat
                && !$atomic_type instanceof TScalar
            ) {
                $uncastable[] = $atomic_type;
            }
        }

        return $uncastable;
    }

    /**
     * The atomic types of an offset type PHP can't use as an array key, and what it casts them to
     *
     * @return array{list<Atomic>, list<Atomic>}
     * @psalm-pure
     */
    private static function splitInvalidOffsetTypes(Union $offset_type): array
    {
        $good_types = [];
        $bad_types = [];
        foreach ($offset_type->getAtomicTypes() as $atomic_key_type) {
            if (!$atomic_key_type instanceof TString
                && !$atomic_key_type instanceof TInt
                && !$atomic_key_type instanceof TArrayKey
                && !$atomic_key_type instanceof TMixed
                && !$atomic_key_type instanceof TTemplateParam
                && !$atomic_key_type instanceof TTemplateKeyOf
                && !$atomic_key_type instanceof TTemplateValueOf
                && !$atomic_key_type instanceof TTemplateIndexedAccess
                && !TemplateKeyOrValueOf::isOfPropertiesOfATemplate($atomic_key_type)
                && !(
                    $atomic_key_type instanceof TObjectWithProperties
                    && isset($atomic_key_type->methods['__tostring'])
                )
            ) {
                $bad_types[] = $atomic_key_type;

                array_push($good_types, ...self::getOffsetCastTypes($atomic_key_type));
            }
        }

        return [$bad_types, $good_types];
    }

    /**
     * What PHP casts an offset of a type it can't use as an array key to
     *
     * @return non-empty-list<Atomic>
     * @psalm-pure
     */
    public static function getOffsetCastTypes(Atomic $offset_type): array
    {
        if ($offset_type instanceof TFalse) {
            return [new TLiteralInt(0)];
        }

        if ($offset_type instanceof TTrue) {
            return [new TLiteralInt(1)];
        }

        if ($offset_type instanceof TBool) {
            return [new TLiteralInt(0), new TLiteralInt(1)];
        }

        if ($offset_type instanceof TLiteralFloat) {
            $int = LiteralCast::toInt($offset_type->value);

            return [$int === null ? new TInt : new TLiteralInt($int)];
        }

        return [$offset_type instanceof TFloat ? new TInt : new TArrayKey];
    }
}
