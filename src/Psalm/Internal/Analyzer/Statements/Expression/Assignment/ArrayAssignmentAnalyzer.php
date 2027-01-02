<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Assignment;

use Closure;
use InvalidArgumentException;
use PhpParser;
use PhpParser\Node\Expr\Variable;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ReturnsThisAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\DynamicPropertyTaints;
use Psalm\Internal\Codebase\PropertyBagTaints;
use Psalm\Internal\Codebase\ReceiverPropertyTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\Comparator\ArrayTypeComparator;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\TypeVisitor\DisjointShapeCollapser;
use Psalm\Internal\TypeVisitor\ItemNodesGatherer;
use Psalm\Issue\ImpurePropertyAssignment;
use Psalm\Issue\InvalidArrayAssignment;
use Psalm\IssueBuffer;
use Psalm\Node\Scalar\VirtualInt;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyLowercaseString;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_column;
use function array_fill;
use function array_filter;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_pop;
use function array_reverse;
use function array_shift;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function end;
use function implode;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function ord;
use function preg_match;
use function reset;
use function sort;
use function spl_object_id;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class ArrayAssignmentAnalyzer
{
    /**
     * How many literals the key of an array assignment can be, at most, to be assigned under each of them
     */
    public const MAX_KEY_VALUES = 8;

    /**
     * @param bool $by_reference whether the item is passed by reference, and $assignment_value_type is what the call
     *     leaves in it
     * @param bool $keeps_item whether the item may still hold its old value too
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Context $context,
        ?PhpParser\Node\Expr $assign_value,
        Union $assignment_value_type,
        bool $by_reference = false,
        bool $keeps_item = false,
    ): void {
        $root = $stmt->var;

        while ($root instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $root = $root->var;
        }

        $var_id = ExpressionIdentifier::getVarId($root, $statements_analyzer->getFQCLN(), $statements_analyzer);

        self::updateArrayType(
            $statements_analyzer,
            $stmt,
            $assign_value,
            $assignment_value_type,
            $context,
            by_reference: $by_reference,
            keeps_item: $keeps_item,
        );

        PropertyBagTaints::taintAssignment($statements_analyzer, $stmt, $assignment_value_type, $context);

        if (!$statements_analyzer->node_data->getType($stmt->var) && $var_id) {
            $context->vars_in_scope[$var_id] = Type::getMixed();
        }
    }

    /**
     * An unset can remove an item also known under a different offset expression.
     *
     * @param Closure(Union, non-empty-list<Union>): Union $update_aliased_container
     */
    public static function forgetOffsetsAliasedByUnset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Context $context,
        Closure $update_aliased_container,
    ): void {
        $written_offsets = [];

        while ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $dim_type = $stmt->dim === null ? null : $statements_analyzer->node_data->getType($stmt->dim);

            if ($dim_type === null) {
                return;
            }

            [, $offset_id] = self::getArrayAssignmentOffsetType($statements_analyzer, $stmt, $dim_type);
            $written_offsets[] = [$offset_id, self::getArrayKeysOfOffsetType($dim_type)];
            $stmt = $stmt->var;
        }

        $root_var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($root_var_id === null) {
            return;
        }

        $written_offsets = array_reverse($written_offsets);
        $codebase = $statements_analyzer->codebase;
        self::removeAliasedOffsets($codebase, $context, $root_var_id, $written_offsets, $update_aliased_container);
        self::removeOffsetsOfBoundArrays(
            $codebase,
            $context,
            $root_var_id,
            array_column($written_offsets, 0),
            $written_offsets,
            $update_aliased_container,
        );
    }

    /**
     * What was known of a variable or an item a call writes to no longer holds, nor what was known of the array
     * holding it when the key isn't known
     */
    public static function forgetClausesOfWrittenLocation(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): void {
        $class_name = $statements_analyzer->getFQCLN();
        $var_id = ExpressionIdentifier::getExtendedVarId($stmt, $class_name, $statements_analyzer);

        while ($var_id === null && $stmt instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $stmt = $stmt->var;
            $var_id = ExpressionIdentifier::getExtendedVarId($stmt, $class_name, $statements_analyzer);
        }

        if ($var_id !== null) {
            $context->removeVarFromConflictingClauses(
                $var_id,
                $context->vars_in_scope[$var_id] ?? null,
                $statements_analyzer,
            );
        }
    }

    /**
     * @param bool $assigns_root_property false when a reference to the item is only taken: a property holding the
     *     array then only has its type updated, it isn't assigned
     * @param bool $by_reference whether the item is passed by reference (or a reference to it is taken)
     * @param bool $root_is_analyzed whether the expression holding the array was analyzed already
     * @param bool $keeps_item whether the item may still hold its old value too
     * @return false|null
     */
    public static function updateArrayType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        ?PhpParser\Node\Expr $assign_value,
        Union $assignment_type,
        Context $context,
        bool $assigns_root_property = true,
        bool $by_reference = false,
        bool $root_is_analyzed = false,
        bool $keeps_item = false,
    ): ?bool {
        $root_array_expr = $stmt;

        $child_stmts = [];

        while ($root_array_expr->var instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $child_stmts[] = $root_array_expr;
            $root_array_expr = $root_array_expr->var;
        }

        $child_stmts[] = $root_array_expr;
        $root_array_expr = $root_array_expr->var;

        if (!$root_is_analyzed) {
            ExpressionAnalyzer::analyze(
                $statements_analyzer,
                $root_array_expr,
                $context,
                true,
            );
        }

        $codebase = $statements_analyzer->codebase;

        $root_type = $statements_analyzer->node_data->getType($root_array_expr) ?? Type::getMixed();
        $root_type_before_write = $root_type;

        // in a loop, the append may have been done already
        $append = $context->inside_loop
            ? null
            : self::getAppendUnderAnotherKey($statements_analyzer, $root_type, $child_stmts);

        if ($append !== null) {
            [$append_stmt, $next_key] = $append;
            $append_stmt->dim = new VirtualInt($next_key, $append_stmt->getAttributes());

            try {
                return self::updateArrayType(
                    $statements_analyzer,
                    $stmt,
                    $assign_value,
                    $assignment_type,
                    $context,
                    $assigns_root_property,
                    $by_reference,
                    true,
                    $keeps_item,
                );
            } finally {
                $append_stmt->dim = null;
            }
        }

        [$types_before_write, $keeps_types] = self::getTypesBeforeWrite($statements_analyzer, $context, $child_stmts);

        $root_is_mixed = $root_type->hasMixed();

        if ($root_is_mixed) {
            self::readTheWrittenChain($statements_analyzer, $stmt, $context, $child_stmts);
        }

        $current_type = $root_type;

        $current_dim = $stmt->dim;

        // gets a variable id that *may* contain array keys
        $root_var_id = ExpressionIdentifier::getExtendedVarId(
            $root_array_expr,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        $parent_var_id = null;

        $offset_already_existed = false;

        $root_is_from_type_variable = $root_type->isFromTypeVariable();

        self::forgetWritesUnderAnotherItem($statements_analyzer, $context, $child_stmts);

        $write_below = null;
        $written_offsets = [];

        self::analyzeNestedArrayAssignment(
            $statements_analyzer,
            $codebase,
            $context,
            $assign_value,
            $assignment_type,
            $child_stmts,
            $root_var_id,
            $parent_var_id,
            $root_type,
            $current_type,
            $current_dim,
            $offset_already_existed,
            $by_reference,
            $keeps_item,
            $write_below,
            $written_offsets,
        );

        self::addItemsToPossibleAliases(
            $statements_analyzer,
            $context,
            $root_array_expr,
            $root_var_id,
            $written_offsets,
        );

        $key_values = self::getDimKeyValues($statements_analyzer, $current_dim);
        $root_type = self::withoutNullThatCannotBeWritten($statements_analyzer, $root_type, $current_dim);

        if ($key_values !== []) {
            $new_child_type = self::updateTypeWithKeyValues(
                $codebase,
                $root_type,
                $current_type,
                $key_values,
                $write_below,
            );
        } else {
            $new_child_type = self::updateTypeAtAnOffsetThatIsNoLiteral(
                $statements_analyzer,
                $codebase,
                $current_dim,
                $context,
                $current_type,
                $root_type,
                $child_stmts,
                $offset_already_existed,
                $parent_var_id,
                $stmt->var instanceof PhpParser\Node\Expr\ArrayDimFetch,
                count($child_stmts) === 2 && self::canBeAStringOffset($statements_analyzer, $stmt->dim),
            );
        }

        $new_child_type = self::withoutNull($new_child_type);

        if ($keeps_types || self::isUnderAKeyThatCannotBe($statements_analyzer, $context, $child_stmts)) {
            $root_type = self::restoreKeptTypes($context, $types_before_write, $new_child_type);
        } elseif (self::writeMakesAnArrayOf($root_type)) {
            $root_type = $new_child_type;
        }

        // what else the array may hold stays in it
        if ($root_is_from_type_variable) {
            $root_type = $root_type->setFromTypeVariable(true);
        }

        $statements_analyzer->node_data->setType($root_array_expr, $root_type);

        // an element of an object (an ArrayAccess) is written by its offsetSet(), charged as that call: the
        // property keeps holding the same object, so it isn't assigned
        if ($assigns_root_property
            && $root_array_expr instanceof PhpParser\Node\Expr\PropertyFetch
            && !$root_type->isObjectType()
        ) {
            $prop_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $root_array_expr);

            if ($prop_name !== null) {
                InstancePropertyAssignmentAnalyzer::analyze(
                    $statements_analyzer,
                    $root_array_expr,
                    $prop_name,
                    null,
                    $root_type,
                    $context,
                    false,
                    true,
                );

                self::trackPropertyElementImpurity($statements_analyzer, $root_array_expr, $context);
            } else {
                if (!self::assignPropertyOfUnknownName(
                    $statements_analyzer,
                    $root_array_expr,
                    $root_var_id,
                    $root_type,
                    $context,
                )) {
                    return false;
                }
            }
        } elseif ($assigns_root_property
            && $root_array_expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            if (!StaticPropertyAssignmentAnalyzer::analyze(
                $statements_analyzer,
                $root_array_expr,
                null,
                $root_type,
                $context,
            )) {
                return false;
            }
        } elseif ($root_var_id) {
            self::updateRootVariable(
                $statements_analyzer,
                $context,
                $stmt,
                $root_var_id,
                $root_type,
                $child_stmts,
            );
        }

        // the clauses of an item that is assigned are dropped by AssignmentAnalyzer
        if ($by_reference) {
            self::forgetClausesOfWrittenLocation($statements_analyzer, $stmt, $context);
        }

        // the count of the list is no longer its count once an item may have been added to it
        if ($root_var_id !== null
            && ($stmt->var instanceof PhpParser\Node\Expr\ArrayDimFetch
                ? self::mayAddAnItem(
                    $statements_analyzer,
                    $child_stmts[count($child_stmts) - 1],
                    $root_type_before_write,
                    $root_var_id,
                )
                : !$offset_already_existed
                    && !self::isKeyOfList(
                        $current_dim ? $statements_analyzer->node_data->getType($current_dim) : null,
                        $root_var_id,
                    ))
        ) {
            $context->releaseKeysBoundToList($root_var_id, count_only: true);
        }

        if ($root_array_expr instanceof PhpParser\Node\Expr\MethodCall
            || $root_array_expr instanceof PhpParser\Node\Expr\StaticCall
            || $root_array_expr instanceof PhpParser\Node\Expr\FuncCall
        ) {
            // a function returning by reference returns the array itself, and one of an unknown type may do so
            if (!$root_is_mixed && $root_type->hasArray() && !$root_type->by_ref) {
                IssueBuffer::maybeAdd(
                    new InvalidArrayAssignment(
                        'Assigning to the output of a function has no effect',
                        new CodeLocation($statements_analyzer, $root_array_expr),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        return null;
    }

    /**
     * For the first write under a key that is not known, which adds the nodes of the value to those of the other items.
     * The next ones under this key start from the array before it, and a write under a known key adds to no other item:
     * going through all the items for each of them would take a time growing with the square of their number
     */
    private static function gatherItemNodes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union $array_type,
    ): Union {
        if ($statements_analyzer->data_flow_graph) {
            (new ItemNodesGatherer(
                $statements_analyzer->data_flow_graph,
                new CodeLocation($statements_analyzer, $stmt),
            ))->traverse($array_type);
        }

        return $array_type;
    }

    /**
     * @param list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     */
    private static function updateArraysHoldingWrittenItems(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        string $root_var_id,
        array $child_stmts,
    ): void {
        $location = new CodeLocation($statements_analyzer, $stmt);

        self::updateArraysHoldingBoundItem($statements_analyzer, $context, $root_var_id, $location);

        foreach ($child_stmts as $child_stmt) {
            $child_var_id = ExpressionIdentifier::getExtendedVarId(
                $child_stmt,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($child_var_id !== null) {
                self::updateArraysHoldingBoundItem($statements_analyzer, $context, $child_var_id, $location);
            }
        }
    }
    /**
     * What is written to a variable bound by reference to array items (`$r = &$a['k']`, `$a['k'] = &$r`) is written
     * to the arrays holding those items: their types are rebuilt from its new type
     */
    public static function updateArraysHoldingBoundItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        CodeLocation $location,
    ): void {
        if (!isset($context->references_in_scope[$var_id]) && !($context->referenced_counts[$var_id] ?? 0)) {
            return;
        }

        $referenced_id = $context->getReferencedVarId($var_id);

        foreach ([$referenced_id => $referenced_id] + $context->references_in_scope as $item_id => $_) {
            if ($item_id !== $var_id
                && str_ends_with($item_id, ']')
                && isset($context->vars_in_scope[$item_id])
                && $context->getReferencedVarId($item_id) === $referenced_id
            ) {
                self::updateArraysHoldingItem($statements_analyzer, $context, $item_id, $location);
            }
        }
    }

    /**
     * Reads the chain as PHP does for a write: missing offsets along the arrays are created.
     *
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     */
    private static function readTheWrittenChain(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Context $context,
        array $child_stmts,
    ): void {
        $vars_before_read = $context->vars_in_scope;

        $was_inside_by_ref_offset = $context->inside_by_ref_offset;
        $context->inside_by_ref_offset = true;

        ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $stmt->var,
            $context,
            true,
        );

        $context->inside_by_ref_offset = $was_inside_by_ref_offset;

        // the read creates the missing offsets as null, the write below creates them as arrays
        foreach (array_slice($child_stmts, 1) as $child_stmt) {
            $child_var_id = ExpressionIdentifier::getExtendedVarId(
                $child_stmt,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($child_var_id === null
                || isset($vars_before_read[$child_var_id])
                || !isset($context->vars_in_scope[$child_var_id])
                || !$context->vars_in_scope[$child_var_id]->hasType('null')
                // an object isn't replaced by the array the write creates from null
                || $context->vars_in_scope[$child_var_id]->hasObjectType()
            ) {
                continue;
            }

            if ($context->vars_in_scope[$child_var_id]->isNull()) {
                unset($context->vars_in_scope[$child_var_id]);
            } else {
                $offset_type = $context->vars_in_scope[$child_var_id]->getBuilder();
                $offset_type->removeType('null');
                $context->vars_in_scope[$child_var_id] = $offset_type->freeze();
            }
        }

        if ($stmt->dim) {
            ExpressionAnalyzer::analyze(
                $statements_analyzer,
                $stmt->dim,
                $context,
            );
        }
    }

    /**
     * The append that writes under a known key which isn't the one after the last item, as unset() removed items
     * there, and that key: it is a write under it
     *
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts the written item first, then the
     *     arrays holding it
     * @return array{PhpParser\Node\Expr\ArrayDimFetch, int}|null
     */
    private static function getAppendUnderAnotherKey(
        StatementsAnalyzer $statements_analyzer,
        Union $array_type,
        array $child_stmts,
    ): ?array {
        foreach (array_reverse($child_stmts) as $child_stmt) {
            $array = $array_type->isSingleAtomic() ? $array_type->getSingleAtomic() : null;

            if (!$array instanceof TKeyedArray && !$array instanceof TArray) {
                return null;
            }

            if ($child_stmt->dim === null) {
                return $array->next_key !== null && $array->next_key !== false ? [$child_stmt, $array->next_key] : null;
            }

            $key_values = self::getDimKeyValues($statements_analyzer, $child_stmt->dim);

            if (!$array instanceof TKeyedArray
                || count($key_values) !== 1
                || !isset($array->properties[$key_values[0]->value])
                // the append may create the array
                || $array->properties[$key_values[0]->value]->possibly_undefined
            ) {
                return null;
            }

            $array_type = $array->properties[$key_values[0]->value];
        }

        return null;
    }

    /**
     * The type of the array $stmt writes an item to
     */
    private static function getWrittenArrayType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        ?string $array_var_id,
        Union $array_type,
        bool $keeps_item,
    ): Union {
        $array_type = self::fetchItemOfAnOverwrittenKey(
            $statements_analyzer,
            $stmt->var,
            $array_var_id,
            $array_type,
            $keeps_item,
        );

        return $stmt->dim ? $array_type : self::addArrayAnAppendCreates($statements_analyzer, $stmt, $array_type);
    }

    /**
     * An append to an array that may be missing, as an array holding it may be, creates it: its key is then 0, not
     * the one after the items unset() removed
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addArrayAnAppendCreates(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $append_stmt,
        Union $array_type,
    ): Union {
        $array = $array_type->getAtomicTypes()['array'] ?? null;

        if ((!$array instanceof TKeyedArray && !$array instanceof TArray) || $array->next_key === null) {
            return $array_type;
        }

        $may_be_missing = $array_type->possibly_undefined;

        for ($expr = $append_stmt->var; !$may_be_missing && $expr instanceof PhpParser\Node\Expr\ArrayDimFetch;) {
            $expr = $expr->var;
            $may_be_missing = $statements_analyzer->node_data->getType($expr)->possibly_undefined ?? false;
        }

        return $may_be_missing
            ? Type::combineUnionTypes($array_type, Type::getEmptyArray(), $statements_analyzer->getCodebase())
            : $array_type;
    }

    /**
     * An array that cannot be (in code a condition proved unreachable) is not made by writing to it, nor changed by
     * writing to an item a condition proved to have no value where the array has one under its offset (an item that
     * may be undefined, as in an empty array or after `!isset()`, is only not set): the array and the items the
     * write goes through keep their types. A property is also never where it is not initialized yet
     * (`!isset($this->p)`), which the write initializes.
     *
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts the written item first, then the
     *     arrays holding it
     * @return array{array{Union, array<string, ?Union>}, bool} the types of the array and of the items, and whether
     *     they keep them
     */
    private static function getTypesBeforeWrite(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $child_stmts,
    ): array {
        $root_array_expr = $child_stmts[count($child_stmts) - 1]->var;
        $root_type = $statements_analyzer->node_data->getType($root_array_expr) ?? Type::getMixed();
        $item_types = [];
        $item_cannot_be = false;

        foreach ($child_stmts as $i => $child_stmt) {
            $item_var_id = ExpressionIdentifier::getExtendedVarId(
                $child_stmt,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($item_var_id === null) {
                continue;
            }

            $item_type = $context->vars_in_scope[$item_var_id] ?? null;
            $item_types[$item_var_id] = $item_type;

            $dim = $child_stmt->dim;

            $item_cannot_be = $item_cannot_be
                || ($i > 0
                    && $item_type?->isNever()
                    && !$item_type->possibly_undefined
                    && ($array_var_id = ExpressionIdentifier::getExtendedVarId(
                        $child_stmt->var,
                        $statements_analyzer->getFQCLN(),
                        $statements_analyzer,
                    )) !== null
                    && isset($context->vars_in_scope[$array_var_id])
                    && self::holdsAnItemUnder(
                        $context->vars_in_scope[$array_var_id],
                        $dim instanceof PhpParser\Node\Scalar\String_ || $dim instanceof PhpParser\Node\Scalar\Int_
                            ? $dim->value
                            : null,
                    ));
        }

        $keeps_types = $root_type->isNever()
            ? !$root_array_expr instanceof PhpParser\Node\Expr\PropertyFetch
                && !$root_array_expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
            : $item_cannot_be;

        return [[$root_type, $item_types], $keeps_types];
    }

    /**
     * Whether a condition proved that one of the keys has no value (`array_key_last([]) !== null`): nothing is written.
     * The keys are analyzed, as a call is only remembered from then on.
     *
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     */
    private static function isUnderAKeyThatCannotBe(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $child_stmts,
    ): bool {
        foreach ($child_stmts as $child_stmt) {
            $key_var_id = $child_stmt->dim !== null
                ? ExpressionIdentifier::getExtendedVarId(
                    $child_stmt->dim,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                )
                : null;
            $key_type = $key_var_id !== null ? $context->vars_in_scope[$key_var_id] ?? null : null;

            if ($key_type?->isNever()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     */
    private static function forgetWritesUnderAnotherItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $child_stmts,
    ): void {
        if ($context->arrays_before_item_writes === []) {
            return;
        }

        foreach ($child_stmts as $child_stmt) {
            $item_var_id = ExpressionIdentifier::getExtendedVarId(
                $child_stmt,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($item_var_id !== null && !$context->isItemOfItsLastWrite($item_var_id)) {
                unset($context->arrays_before_item_writes[$item_var_id]);
            }
        }
    }

    /**
     * A write under the key of an item already written changes that item, and leaves the other items as they were
     * before the first write: they are not overwritten again
     *
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     */
    private static function writeUnderAComputedKey(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        ?PhpParser\Node\Expr $current_dim,
        Context $context,
        Union $current_type,
        Union $root_type,
        array $child_stmts,
        bool $offset_already_existed,
        ?string $parent_var_id,
        bool $is_nested_write,
        bool $is_string_offset_write,
    ): Union {
        $item_var_id = ExpressionIdentifier::getExtendedVarId(
            $child_stmts[count($child_stmts) - 1],
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        $array_before_item_writes = self::getArrayBeforeItemWrites($context, $item_var_id, $root_type);
        $array_type = $array_before_item_writes ?? $root_type;

        // the key a later write is under didn't exist in the array before the first one if a write added it
        if ($array_before_item_writes !== null && $item_var_id !== null) {
            $offset_already_existed = $offset_already_existed && !$context->arrays_before_item_writes[$item_var_id][4];
        }

        // an append writes to an item of its own
        $fills_items = $array_before_item_writes === null && $is_nested_write && $current_dim !== null;

        $key_type = $current_dim ? $statements_analyzer->node_data->getType($current_dim) : null;

        // the item written at count($list) is the one an append adds
        $writes_at_count = !$is_nested_write && self::isCountOfList($key_type, $parent_var_id, $array_type);

        $new_child_type = self::updateArrayAssignmentChildType(
            $statements_analyzer,
            $codebase,
            $writes_at_count ? null : $current_dim,
            $context,
            $fills_items ? self::keepItemsPossiblyEmpty($array_type, $current_type, $codebase) : $current_type,
            $array_type,
            $offset_already_existed || self::isKeyOfList($key_type, $parent_var_id),
            $parent_var_id,
            $fills_items,
            $is_nested_write && $current_dim !== null && !$is_string_offset_write,
        );
        $new_child_type = self::withoutDisjointShapesOfAWrite($new_child_type, $array_type, $current_type);

        if ($array_before_item_writes === null) {
            $new_child_type = self::gatherItemNodes($statements_analyzer, $child_stmts[0], $new_child_type);
        }

        self::rememberArrayBeforeItemWrites(
            $context,
            $item_var_id,
            ExpressionIdentifier::getExtendedVarId(
                $child_stmts[count($child_stmts) - 1]->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            ),
            $array_type,
            $new_child_type,
            !$offset_already_existed,
        );

        return $new_child_type;
    }

    /**
     * The type of an item a nested write wrote, to be combined with the items of the array: a list or an array that
     * may be empty in them is not taken to be non-empty in all of them because the write added to the one of its item
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function keepItemsPossiblyEmpty(Union $array_type, Union $item_type, Codebase $codebase): Union
    {
        $array = $array_type->getAtomicTypes()['array'] ?? null;

        // an item a sealed shape doesn't list can only be the one the write added
        $items_type = $array instanceof TKeyedArray
            ? $array->fallback_params[1] ?? null
            : ($array instanceof TArray ? $array->type_params[1] : null);

        return $items_type === null ? $item_type : self::keepPossiblyEmpty($items_type, $item_type, $codebase);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function keepPossiblyEmpty(Union $type, Union $written_type, Codebase $codebase): Union
    {
        if ($type->getRecursiveParts() !== null || $written_type->getRecursiveParts() !== null) {
            return $written_type;
        }

        $array = $type->getAtomicTypes()['array'] ?? null;
        $written_array = $written_type->getAtomicTypes()['array'] ?? null;

        if ((!$array instanceof TArray && !$array instanceof TKeyedArray)
            || (!$written_array instanceof TArray && !$written_array instanceof TKeyedArray)
        ) {
            return $written_type;
        }

        $new_array = self::keepArrayPossiblyEmpty($array, $written_array, $codebase);

        return $new_array === $written_array
            ? $written_type
            : $written_type->setTypes([...$written_type->getAtomicTypes(), 'array' => $new_array]);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function keepArrayPossiblyEmpty(
        TArray|TKeyedArray $array,
        TArray|TKeyedArray $written_array,
        Codebase $codebase,
    ): Atomic {
        $may_be_empty = !($array instanceof TKeyedArray ? $array->isNonEmpty() : $array instanceof TNonEmptyArray);

        if ($written_array instanceof TArray) {
            $items_type = $array instanceof TKeyedArray ? $array->getGenericValueType() : $array->type_params[1];
            $type_params = [
                $written_array->type_params[0],
                self::keepPossiblyEmpty($items_type, $written_array->type_params[1], $codebase),
            ];

            return $may_be_empty
                ? new TArray($type_params, $written_array->from_docblock)
                : $written_array->setTypeParams($type_params);
        }

        if ($written_array->fallback_params === null && !$written_array->is_list) {
            if ($array instanceof TArray && $array->isEmptyArray()) {
                return $written_array;
            }

            // the keys written to a shape are taken as defined in the others
            $may_be_empty = $may_be_empty && ($array instanceof TArray || $array->fallback_params !== null);
        }

        if ($written_array->disjoint_shapes !== null) {
            $shapes = [];

            foreach ($written_array->disjoint_shapes as $shape) {
                $shapes[] = self::keepArrayPossiblyEmpty($array, $shape, $codebase);
            }

            return $shapes === $written_array->disjoint_shapes
                ? $written_array
                : TypeCombiner::combine($shapes, $codebase)->getAtomicTypes()['array'] ?? $written_array;
        }

        $items_type = $array instanceof TKeyedArray ? $array->fallback_params[1] ?? null : $array->type_params[1];
        $properties = [];

        foreach ($written_array->properties as $key => $property) {
            $property_type = $array instanceof TKeyedArray ? $array->properties[$key] ?? $items_type : $items_type;

            if ($property_type !== null) {
                $property = self::keepPossiblyEmpty($property_type, $property, $codebase);
            }

            $properties[$key] = $may_be_empty ? $property->setPossiblyUndefined(true) : $property;
        }

        $fallback_params = $written_array->fallback_params;

        if ($fallback_params !== null && $items_type !== null) {
            $fallback_params[1] = self::keepPossiblyEmpty($items_type, $fallback_params[1], $codebase);
        }

        if (!$may_be_empty && $fallback_params === $written_array->fallback_params) {
            return $written_array->setProperties($properties);
        }

        $new_array = TKeyedArray::make(
            $properties,
            $written_array->class_strings,
            $fallback_params,
            $written_array->is_list,
            $written_array->from_docblock,
        );

        return !$may_be_empty && $new_array instanceof TKeyedArray ? $new_array->setNonEmpty() : $new_array;
    }

    /**
     * The array before the first write under the key of an item, while the item was written under it since and the
     * array has the type the last write gave it, with what was written since
     *
     * @psalm-mutation-free
     */
    private static function getArrayBeforeItemWrites(Context $context, ?string $item_var_id, Union $array_type): ?Union
    {
        if ($item_var_id === null || !isset($context->arrays_before_item_writes[$item_var_id])) {
            return null;
        }

        [$array_before_item_writes, $array_type_id] = $context->arrays_before_item_writes[$item_var_id];

        return $array_type_id === $array_type->getId()
            ? $array_before_item_writes->setParentNodes($array_type->parent_nodes)
            : null;
    }

    private static function rememberArrayBeforeItemWrites(
        Context $context,
        ?string $item_var_id,
        ?string $array_var_id,
        Union $array_before_item_writes,
        Union $array_type,
        bool $key_added,
    ): void {
        if ($item_var_id !== null && $array_var_id !== null) {
            $context->arrays_before_item_writes[$item_var_id] = [
                $array_before_item_writes,
                $array_type->getId(),
                $array_var_id,
                $context->parent_remove_vars,
                $key_added,
            ];
        }
    }

    /**
     * Whether a write into a value of this type gives the written array as its new type: an object it may be is
     * written through its offsetSet() and stays as it is, while an array or a null (unless ignored) it may be is
     * replaced by the array
     *
     * @psalm-pure
     */
    private static function writeMakesAnArrayOf(Union $type): bool
    {
        return !$type->hasObjectType()
            || $type->hasArray()
            || ($type->isNullable() && !$type->ignore_nullable_issues);
    }

    /**
     * @param array{Union, array<string, ?Union>} $kept_types
     */
    private static function restoreKeptTypes(Context $context, array $kept_types, Union $new_root_type): Union
    {
        [$root_type, $item_types] = $kept_types;

        foreach ($item_types as $item_var_id => $item_type) {
            if ($item_type === null) {
                unset($context->vars_in_scope[$item_var_id]);
            } else {
                $context->vars_in_scope[$item_var_id] = $item_type;
            }
        }

        return $root_type->setParentNodes($new_root_type->parent_nodes);
    }
    /**
     * Whether the array has an item that isn't never under the offset, any offset where it isn't a literal.
     *
     * @psalm-pure
     */
    private static function holdsAnItemUnder(Union $array_type, int|string|null $offset): bool
    {
        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray && !$atomic_type->type_params[1]->isNever()) {
                return true;
            }

            if (!$atomic_type instanceof TKeyedArray) {
                continue;
            }

            if ($atomic_type->fallback_params && !$atomic_type->fallback_params[1]->isNever()) {
                return true;
            }

            foreach ($atomic_type->properties as $key => $property) {
                if (($offset === null || $key === $offset) && !$property->isNever()) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function updateArraysHoldingItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $item_id,
        CodeLocation $location,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $item_type = $context->vars_in_scope[$item_id];
        $key_parts = Reconciler::breakUpPathIntoParts($item_id);

        while (count($key_parts) > 3 && end($key_parts) === ']') {
            array_pop($key_parts);
            $key = array_pop($key_parts);
            array_pop($key_parts);
            $array_id = implode('', $key_parts);

            if ($key === null || !isset($context->vars_in_scope[$array_id])) {
                return;
            }

            $array_type = $context->vars_in_scope[$array_id];

            foreach ($array_type->getAtomicTypes() as $atomic_type) {
                if (!$atomic_type instanceof TKeyedArray && !$atomic_type instanceof TArray) {
                    return;
                }
            }

            $key_values = self::getKeyValuesOfOffset($context, $key);

            if (count($key_values) === 1) {
                $array_type = self::setItemOfKey($codebase, $array_type, $key_values[0], $item_type);
            } elseif ($key_values !== []) {
                $array_type = self::updateTypeWithKeyValues($codebase, $array_type, $item_type, $key_values);
            } else {
                // the key the item is under, as an assignment to it has it
                $key_type = Type::getArrayKey();

                if (str_starts_with($key, '$')
                    && isset($context->vars_in_scope[$key])
                    && !$context->vars_in_scope[$key]->hasMixed()
                ) {
                    $key_type = $context->vars_in_scope[$key];

                    // PHP takes null as the empty string
                    if ($key_type->isNullable()) {
                        $key_type = $key_type->getBuilder();
                        $key_type->removeType('null');
                        $key_type = $key_type->addType(Type::getAtomicStringFromLiteral(''))->freeze();
                    }

                    $key_type = ArrayFetchAnalyzer::castOffsetTypeOfAWrite(
                        ArrayFetchAnalyzer::replaceOffsetTypeWithInts($key_type),
                    );
                }

                // as for an assignment, an item under any of the keys that may be anything is mixed
                $holds_mixed = $item_type->hasMixed();

                foreach ($array_type->getAtomicTypes() as $atomic_type) {
                    if ($atomic_type instanceof TKeyedArray) {
                        $holds_mixed = $holds_mixed || $atomic_type->getGenericValueType()->hasMixed();
                    } elseif ($atomic_type instanceof TArray) {
                        $holds_mixed = $holds_mixed || $atomic_type->type_params[1]->hasMixed();
                    }
                }

                $array_type = Type::combineUnionTypes(
                    $array_type,
                    new Union([new TNonEmptyArray([$key_type, $holds_mixed ? Type::getMixed() : $item_type])]),
                    $codebase,
                );
            }

            if ($graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
                // the array holds what was written under the key, as for an assignment of the item
                $array_node = DataFlowNode::getForAssignment($array_id . ' through ' . $item_id, $location);
                $graph->addNode($array_node);

                $old_array_type = $context->vars_in_scope[$array_id];
                $copy_path_type = count($key_values) === 1
                    ? self::getOverwritePathType($old_array_type, $key_values[0])
                    : '=';

                foreach ($old_array_type->parent_nodes as $old_array_node) {
                    $graph->addPath($old_array_node, $array_node, $copy_path_type);
                }

                foreach ($item_type->parent_nodes as $item_node) {
                    if (count($key_values) > 1) {
                        self::taintAssignmentUnderKeys($graph, $item_node, $array_node, $key_values, $location, 0);
                    } else {
                        $graph->addPath(
                            $item_node,
                            $array_node,
                            $key_values !== []
                                ? 'arrayvalue-assignment-\'' . $key_values[0]->value . '\''
                                : 'arrayvalue-assignment',
                        );
                    }
                }

                if (isset($context->vars_in_scope[$key])) {
                    self::taintKey(
                        $statements_analyzer,
                        $context->vars_in_scope[$key],
                        $old_array_type,
                        $array_node,
                        $location,
                    );
                }

                $array_type = $array_type->setParentNodes([$array_node->id => $array_node]);
            }

            $context->vars_in_scope[$array_id] = $array_type;
            $item_type = $array_type;
        }
    }

    /**
     * The key an offset of a var id stands for, or null when it is a variable or an expression
     *
     * @psalm-pure
     */
    public static function getLiteralKeyOfOffset(string $offset): int|string|null
    {
        if (preg_match('/^-?[0-9]+$/', $offset) === 1) {
            return (int) $offset;
        }

        if (!str_starts_with($offset, '\'') && !str_starts_with($offset, '"')) {
            return null;
        }

        $key = ExpressionIdentifier::unquoteOffset($offset);

        // PHP takes a decimal integer string key in the int range as that integer
        $int_key = ArrayAnalyzer::getLiteralArrayKeyInt($key);

        return $int_key === false ? $key : $int_key;
    }

    /**
     * The class an offset `A::class` names, or null for any other offset, `static::class` included
     *
     * @psalm-pure
     */
    private static function getClassNameOfOffset(string $offset): ?string
    {
        return preg_match('/^(?!(?:self|static|parent)::)([\w\\\\\x80-\xff]+)::class$/Di', $offset, $matches) === 1
            ? $matches[1]
            : null;
    }

    /**
     * The type of the array with $type added to the items under the keys (null: any key, an array: any of its keys or
     * one the shape does not list), or null when it holds no such item
     *
     * @param non-empty-list<int|string|array<int|string, true>|null> $keys
     * @param bool $replaces whether $type is all that a shape holds under the literal key it has
     * @psalm-external-mutation-free
     */
    public static function addToItemsUnderKeys(
        Union $array_type,
        array $keys,
        Union $type,
        Codebase $codebase,
        bool $replaces = false,
    ): ?Union {
        $all_keys = $keys;
        $key = array_shift($keys);
        $atomic_types = [];
        $holds_item = false;

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray && $atomic_type->hasDisjointMembers()) {
                $members = [];

                foreach ($atomic_type->getDisjointMembers() as $member) {
                    $member_type = new Union([$member]);
                    $new_member_type = self::addToItemsUnderKeys($member_type, $all_keys, $type, $codebase, $replaces);
                    $holds_item = $holds_item || $new_member_type !== null;
                    $members = [...$members, ...array_values(($new_member_type ?? $member_type)->getAtomicTypes())];
                }

                $atomic_types = [
                    ...$atomic_types,
                    ...array_values(TypeCombiner::combine($members, $codebase)->getAtomicTypes()),
                ];

                continue;
            }

            if ($atomic_type instanceof TKeyedArray) {
                $properties = $atomic_type->properties;

                foreach ($properties as $property_key => $property_type) {
                    if (($key === null || $property_key === $key || (is_array($key) && isset($key[$property_key])))
                        && ($new_property_type = self::addToItem(
                            $property_type,
                            $keys,
                            $type,
                            $codebase,
                            $replaces,
                        ))
                    ) {
                        $properties[$property_key] = $new_property_type;
                        $holds_item = true;
                    }
                }

                $fallback_params = $atomic_type->fallback_params;

                if ($fallback_params !== null
                    && ($key === null || is_array($key) || !isset($properties[$key]))
                    && ($new_value_type = self::addToItem($fallback_params[1], $keys, $type, $codebase))
                ) {
                    $fallback_params[1] = $new_value_type;
                    $holds_item = true;
                }

                $atomic_type = $atomic_type->setIsCallable(false)->withItems($properties, $fallback_params);
            } elseif ($atomic_type instanceof TArray
                && !$atomic_type->isEmptyArray()
                && ($new_value_type = self::addToItem($atomic_type->type_params[1], $keys, $type, $codebase))
            ) {
                $atomic_type = $atomic_type->setTypeParams([$atomic_type->type_params[0], $new_value_type]);
                $holds_item = true;
            }

            $atomic_types[] = $atomic_type;
        }

        if (!$holds_item) {
            return null;
        }

        // what is written through the item is used where the array is
        return $array_type->setTypes($atomic_types)->addParentNodes($type->parent_nodes);
    }

    /**
     * @param list<int|string|array<int|string, true>|null> $keys the keys of the item under this one
     * @psalm-external-mutation-free
     */
    private static function addToItem(
        Union $item_type,
        array $keys,
        Union $type,
        Codebase $codebase,
        bool $replaces = false,
    ): ?Union {
        if ($keys !== []) {
            $new_item_type = self::addToItemsUnderKeys($item_type, $keys, $type, $codebase);
        } else {
            $new_item_type = $replaces ? $type : Type::combineUnionTypes($item_type, $type, $codebase);
        }

        return $new_item_type?->setPossiblyUndefined($item_type->possibly_undefined);
    }

    /**
     * The array with $item_type under the key, which it holds whether it had it before or not, as an assignment to
     * the item leaves it
     */
    private static function setItemOfKey(
        Codebase $codebase,
        Union $array_type,
        TLiteralInt|TLiteralString $key_value,
        Union $item_type,
    ): Union {
        $key = $key_value->value;
        $item_type = $item_type->setPossiblyUndefined(false);
        $atomic_types = [];

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                if ($atomic_type->is_list && !isset($atomic_type->properties[$key])) {
                    // which keys the list holds then depends on the ones before
                    return self::updateTypeWithKeyValues($codebase, $array_type, $item_type, [$key_value]);
                }

                $properties = $atomic_type->properties;
                $properties[$key] = $item_type;
                $atomic_types[] = $atomic_type->setIsCallable(false)->setProperties($properties);
            } elseif ($atomic_type instanceof TArray) {
                $atomic_types[] = TKeyedArray::make(
                    [$key => $item_type],
                    null,
                    $atomic_type->isEmptyArray() ? null : $atomic_type->type_params,
                );
            } else {
                return self::updateTypeWithKeyValues($codebase, $array_type, $item_type, [$key_value]);
            }
        }

        return (new Union($atomic_types))->setParentNodes($array_type->parent_nodes);
    }

    /**
     * The literal keys the offset of a var id (`'k'`, `0`, `$k`) can be, or none when one of them isn't known
     *
     * @return list<TLiteralInt|TLiteralString>
     */
    private static function getKeyValuesOfOffset(Context $context, string $offset): array
    {
        if (str_starts_with($offset, '\'') || str_starts_with($offset, '"')) {
            $key_value = Type::getAtomicStringFromLiteral(ExpressionIdentifier::unquoteOffset($offset));

            return $key_value instanceof TLiteralString ? [$key_value] : [];
        }

        if (preg_match('/^-?[0-9]+$/', $offset) === 1) {
            return [new TLiteralInt((int) $offset)];
        }

        $class_name = self::getClassNameOfOffset($offset);

        if ($class_name !== null) {
            return [new TLiteralClassString($class_name)];
        }

        if (!str_starts_with($offset, '$') || !isset($context->vars_in_scope[$offset])) {
            return [];
        }

        $key_values = self::getLiteralKeyValues($context->vars_in_scope[$offset]);

        if (count($key_values) > self::MAX_KEY_VALUES) {
            Perf\Collector::cap('array_assignment.key_values');

            return [];
        }

        return $key_values;
    }

    /**
     * The literal keys a key type can be: its literals, or the literal a template stands for when its bound is a
     * single one (`@template T of 'a'`); none when the type can be another key
     *
     * @return list<TLiteralInt|TLiteralString>
     * @psalm-pure
     */
    private static function getLiteralKeyValues(Union $key_type): array
    {
        $atomic_types = $key_type->getAtomicTypes();

        if (count($atomic_types) === 1 && reset($atomic_types) instanceof TTemplateParam) {
            $bound_types = self::getAtomicTypesOfBounds($key_type);

            return count($bound_types) === 1
                && ($bound_types[0] instanceof TLiteralInt || $bound_types[0] instanceof TLiteralString)
                ? [$bound_types[0]]
                : [];
        }

        $string_literals = [];
        $int_literals = [];

        foreach ($atomic_types as $atomic_type) {
            if ($atomic_type instanceof TLiteralString) {
                $string_literals[] = $atomic_type;
            } elseif ($atomic_type instanceof TLiteralInt) {
                $int_literals[] = $atomic_type;
            } else {
                return [];
            }
        }

        return [...$string_literals, ...$int_literals];
    }

    /**
     * The expressions an item is reached through besides the arrays holding it: the keys, what the root array is
     * fetched from, or the root itself when it is not a variable or a property
     *
     * @return list<PhpParser\Node\Expr>
     * @psalm-capabilities read-props
     */
    public static function getOperands(PhpParser\Node\Expr\ArrayDimFetch $stmt): array
    {
        $operands = [];
        $root = $stmt;

        while ($root instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            if ($root->dim) {
                $operands[] = $root->dim;
            }

            $root = $root->var;
        }

        if ($root instanceof PhpParser\Node\Expr\PropertyFetch) {
            $operands[] = $root->var;
            $root_children = [$root->name];
        } elseif ($root instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
            $root_children = [$root->class, $root->name];
        } elseif ($root instanceof Variable) {
            $root_children = [$root->name];
        } else {
            $operands[] = $root;
            $root_children = [];
        }

        foreach ($root_children as $root_child) {
            if ($root_child instanceof PhpParser\Node\Expr) {
                $operands[] = $root_child;
            }
        }

        return $operands;
    }

    /**
     * Writing an element of a property writes the object holding the property.
     * InstancePropertyAssignmentAnalyzer::trackPropertyImpurity() charges this when the object is in
     * a variable, or was reached from global state, but not when it is anything else, like what a
     * call returns: `$box->get()->items[] = 1`. That object is not known to be fresh or `$this`.
     */
    private static function trackPropertyElementImpurity(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $property_fetch,
        Context $context,
    ): void {
        $object_var_id = ExpressionIdentifier::getVarId(
            $property_fetch->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        $object_type = $statements_analyzer->node_data->getType($property_fetch->var);

        if (($object_var_id !== null && isset($context->vars_in_scope[$object_var_id]))
            || ($object_type !== null && $object_type->from_global_state)
        ) {
            return;
        }

        $is_this = ReturnsThisAnalyzer::isReceiverThis($property_fetch->var);
        $mutations = $is_this ? Capabilities::WRITE_THIS_PROPS : Capabilities::WRITE_PROPS;

        $statements_analyzer->signalMutation(
            !$is_this && $statements_analyzer->node_data->isPureCompatible($property_fetch->var)
                ? Capabilities::NONE
                : $mutations,
            $context,
            'property assignment',
            ImpurePropertyAssignment::class,
            $property_fetch,
            $mutations,
        );
    }

    /**
     * The shape with an item for a key it lists none of, which is one its rest type has: the items it has stay, and a
     * list stays one when the key is the next one
     *
     * @psalm-pure
     */
    private static function writeKeyOfTheRestOfAShape(
        TKeyedArray $type,
        TLiteralInt|TLiteralString $key_value,
        Union $value_type,
    ): TKeyedArray {
        $properties = $type->properties;
        $properties[$key_value->value] = $value_type->setPossiblyUndefined(false);

        $written = $type->withItems(
            $properties,
            $type->fallback_params,
            $key_value instanceof TLiteralClassString ? [$key_value->value => true] : [],
        );

        return $written instanceof TKeyedArray ? $written : $type;
    }

    /**
     * The item of a shape after a write under its key, or under another key when there are several: then an item
     * that is there may stay, and one the shape lacks (read as never) may still be missing, or be one of the rest
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private static function writeItemUnderOneOfTheKeys(
        Codebase $codebase,
        Union $item_type,
        Union $written_type,
        bool $has_several_keys,
        ?Union $rest_type,
    ): Union {
        if (!$has_several_keys) {
            return $written_type->setPossiblyUndefined(false);
        }

        if ($item_type->isNever()) {
            return Type::combineUnionTypes($rest_type, $written_type, $codebase)->setPossiblyUndefined(true);
        }

        $type = Type::combineUnionTypes($item_type, $written_type, $codebase);

        return $item_type->possibly_undefined ? $type->setPossiblyUndefined(true) : $type;
    }

    /**
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     */
    private static function updateTypeAtAnOffsetThatIsNoLiteral(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        ?PhpParser\Node\Expr $current_dim,
        Context $context,
        Union $current_type,
        Union $root_type,
        array $child_stmts,
        bool $offset_already_existed,
        ?string $parent_var_id,
        bool $is_nested_write,
        bool $is_string_offset_write,
    ): Union {
        $string_type = self::writeCharacterAtAnUnknownOffset(
            $root_type,
            $current_type,
            $current_dim ? $statements_analyzer->node_data->getType($current_dim) : null,
        );

        if ($string_type !== null) {
            return $string_type;
        }

        return self::writeUnderAComputedKey(
            $statements_analyzer,
            $codebase,
            $current_dim,
            $context,
            $current_type,
            $root_type,
            $child_stmts,
            $offset_already_existed,
            $parent_var_id,
            $is_nested_write,
            $is_string_offset_write,
        );
    }

    /**
     * The type after a write at an unknown offset, or null if the write can create an array
     *
     * @psalm-pure
     */
    private static function writeCharacterAtAnUnknownOffset(Union $type, Union $value, ?Union $key_type): ?Union
    {
        if (!$type->isString()) {
            return self::writesIntoAString($type, $key_type) ? $type : null;
        }

        return $type->setTypes(array_map(
            static fn(Atomic $string): Atomic => $string instanceof TString
                ? self::writeCharacterIntoString($string, $value)
                : $string,
            $type->getAtomicTypes(),
        ));
    }

    /**
     * A string with a character written into it is not empty, and is as literal or lowercase as it was
     * if the character is too
     *
     * @psalm-pure
     */
    private static function writeCharacterIntoString(TString $string, Union $value): TString
    {
        $is_literal_value = true;
        $is_lowercase_value = true;

        foreach ($value->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralString && !$atomic instanceof TNonspecificLiteralString) {
                $is_literal_value = false;
            }

            if ($atomic instanceof TLiteralString) {
                $is_lowercase_value = $is_lowercase_value
                    && $atomic->value !== ''
                    && ord($atomic->value[0]) < 128
                    && strtolower($atomic->value[0]) === $atomic->value[0];
            } elseif (!$atomic instanceof TLowercaseString
                && !$atomic instanceof TNonEmptyLowercaseString
                && !$atomic instanceof TNonFalsyLowercaseString
            ) {
                $is_lowercase_value = false;
            }
        }

        if ($is_literal_value
            && ($string instanceof TLiteralString || $string instanceof TNonspecificLiteralString)
        ) {
            return new TNonEmptyNonspecificLiteralString();
        }

        if ($is_lowercase_value
            && ($string instanceof TLowercaseString
                || $string instanceof TNonEmptyLowercaseString
                || $string instanceof TNonFalsyLowercaseString
                || ($string instanceof TLiteralString && strtolower($string->value) === $string->value))
        ) {
            return new TNonEmptyLowercaseString();
        }

        return new TNonEmptyString();
    }

    /**
     * The offsets of a string the keys write at: PHP throws for a key that is no integer string
     *
     * @param non-empty-list<TLiteralInt|TLiteralString> $key_values
     * @return list<int>
     * @psalm-pure
     */
    private static function getStringOffsets(array $key_values): array
    {
        $offsets = [];
        foreach ($key_values as $key_value) {
            if ($key_value instanceof TLiteralInt) {
                $offsets[] = $key_value->value;
            } elseif (preg_match('/^\s*[+-]?\d+\s*$/D', $key_value->value) === 1) {
                $offsets[] = (int) $key_value->value;
            }
        }

        return $offsets;
    }

    /**
     * The string a value's first character is written into at an offset, at one that isn't known when null
     */
    private static function writeCharacter(Codebase $codebase, TString $string, ?int $offset, Union $value): TString
    {
        if ($string instanceof TLiteralString
            && $offset !== null
            // PHP pads a string written past its end with spaces
            && $offset < $codebase->config->max_string_length
            && $offset >= -strlen($string->value)
            && $value->isSingleStringLiteral()
            && ($character = $value->getSingleStringLiteral()->value) !== ''
        ) {
            $written = $string->value;
            $written[$offset] = $character[0];

            return Type::getAtomicStringFromLiteral($written);
        }

        return self::writeCharacterIntoString($string, $value);
    }

    /**
     * Whether a write under an int offset of a value goes into the characters of the string it may be: a string, an
     * array-key, a numeric or a scalar (each has a string kind), or a template bounded by one of them
     *
     * @psalm-pure
     */
    private static function isWrittenAsAString(Atomic $type): bool
    {
        if ($type instanceof TTemplateParam && $type->as->isSingleAtomic()) {
            $type = $type->as->getSingleAtomic();
        }

        return $type instanceof TString || AtomicParts::getKindParts($type) !== null;
    }

    /**
     * Whether a write under a computed int offset can only go into a string the root may be: with no array, nor a
     * null or a false that becomes one, it adds no array to the root
     *
     * @psalm-pure
     */
    private static function writesIntoAString(Union $root_type, ?Union $key_type): bool
    {
        if ($key_type === null || !$key_type->isInt()) {
            return false;
        }

        $has_string = false;

        foreach ($root_type->getAtomicTypes() as $type) {
            if ($type instanceof TTemplateParam && $type->as->isSingleAtomic()) {
                $type = $type->as->getSingleAtomic();
            }

            // a scalar or an empty-scalar may be false, which becomes an array
            foreach (AtomicParts::getKindParts($type) ?? [$type] as $part) {
                if ($part instanceof TString) {
                    $has_string = true;
                } elseif (!$part instanceof TInt && !$part instanceof TFloat && !$part instanceof TTrue) {
                    return false;
                }
            }
        }

        return $has_string;
    }

    /**
     * Keys such as 0 and "0" are one array key: a write under it is certain.
     *
     * @param non-empty-list<TLiteralInt|TLiteralString> $key_values
     * @psalm-pure
     */
    private static function hasSeveralArrayKeys(array $key_values): bool
    {
        $distinct_keys = [];
        foreach ($key_values as $key_value) {
            $distinct_keys[$key_value->value] = true;
        }

        return count($distinct_keys) > 1;
    }

    /**
     * @param non-empty-list<TLiteralInt|TLiteralString> $key_values
     * @param (Closure(Union): ?Union)|null $write_below the write below the keys of a nested write, which gives
     *     what $current_type is for the item of one key
     */
    private static function updateTypeWithKeyValues(
        Codebase $codebase,
        Union $child_stmt_type,
        Union $current_type,
        array $key_values,
        ?Closure $write_below = null,
        bool $item_may_be_missing = false,
    ): Union {
        // The key written may be another one, and so may be what is there.
        if (array_any(
            $key_values,
            static fn(TLiteralInt|TLiteralString $key_value): bool => $key_value->from_type_variable,
        )) {
            $current_type = $current_type->setFromTypeVariable(true);
        }

        $has_several_keys = self::hasSeveralArrayKeys($key_values);

        $has_matching_objectlike_property = false;
        $has_matching_string = false;
        // an array of no shape is written by adding the offset, whatever the other types match
        $has_unwritten_array = false;

        $changed = false;
        // an item that may be missing becomes, like null, an array holding only the assigned offset
        $had_null = $item_may_be_missing;
        $types = [];
        foreach ($child_stmt_type->getAtomicTypes() as $type) {
            $old_type = $type;
            if ($type instanceof TNull) {
                // null becomes an array holding only the assigned offset, unless it is one to ignore
                $had_null = $had_null
                    || !$child_stmt_type->ignore_nullable_issues
                    || $child_stmt_type->isSingleAtomic();
                $changed = true;
                continue;
            }

            if ($type instanceof TTemplateParam) {
                $type = $type->replaceAs(self::updateTypeWithKeyValues(
                    $codebase,
                    $type->as,
                    $current_type,
                    $key_values,
                    $write_below,
                ));
                $has_matching_objectlike_property = true;
            } elseif ($type instanceof TKeyedArray && $type->disjoint_shapes !== null) {
                foreach (self::writeToDisjointShapes(
                    $codebase,
                    $type,
                    $current_type,
                    $key_values,
                    $has_several_keys,
                    $write_below,
                ) as $written_type) {
                    $types[$written_type->getKey()] = $written_type;
                }
                $has_matching_objectlike_property = true;
                $changed = true;
                continue;
            } elseif ($type instanceof TKeyedArray) {
                $properties = $type->properties;
                $previous_write = null;
                foreach ($key_values as $key_value) {
                    if (isset($properties[$key_value->value])) {
                        $has_matching_objectlike_property = true;

                        // an object whose offset is written stays the one of the callable, any other write replaces it
                        if (!$write_below || !$properties[$key_value->value]->isObjectType()) {
                            $type = $type->setIsCallable(false);
                        }

                        $item_type = $properties[$key_value->value];
                        $written_type = ($write_below && $has_several_keys
                            // a key the shape lacks holds an item of its rest, if any
                            ? $write_below(
                                $item_type->isNever() && $type->fallback_params !== null
                                    ? $type->fallback_params[1]
                                    : $item_type,
                            )
                            : null) ?? $current_type;

                        // the keys of an earlier write often hold the same type: they share the new one too
                        if ($previous_write === null
                            || $previous_write[1] !== $written_type
                            || !$previous_write[0]->equals($item_type)
                        ) {
                            $previous_write = [
                                $item_type,
                                $written_type,
                                self::writeItemUnderOneOfTheKeys(
                                    $codebase,
                                    $item_type,
                                    $written_type,
                                    $has_several_keys,
                                    $type->fallback_params[1] ?? null,
                                ),
                            ];
                        }

                        $properties[$key_value->value] = $previous_write[2];
                    }
                }

                $leaves_a_gap = false;
                if ($has_matching_objectlike_property && $has_several_keys) {
                    foreach ($key_values as $key_value) {
                        $properties[$key_value->value] ??= self::writeItemUnderOneOfTheKeys(
                            $codebase,
                            new Union([new TNever()]),
                            ($write_below && $type->fallback_params === null
                                ? $write_below(Type::getNull())
                                : null) ?? $current_type,
                            true,
                            $type->fallback_params[1] ?? null,
                        );
                        $leaves_a_gap = $leaves_a_gap || (is_int($key_value->value)
                            && $key_value->value > 0
                            && ($properties[$key_value->value - 1]->possibly_undefined ?? true));
                    }
                }

                // a key the shape doesn't list is one of its rest keys: it is written there, the items stay
                if (!$has_matching_objectlike_property
                    && $type->fallback_params !== null
                    && count($key_values) === 1
                ) {
                    $type = self::writeKeyOfTheRestOfAShape($type, $key_values[0], $current_type);
                    $has_matching_objectlike_property = true;
                } elseif ($type->is_list && $leaves_a_gap) {
                    // the key written may be one after an item that is missing
                    $type = TKeyedArray::make(
                        $properties,
                        $type->class_strings,
                        $type->fallback_params,
                        false,
                        $type->from_docblock,
                    );
                } else {
                    $type = $type->setProperties($properties);
                }

                // whichever of the keys is written, the shape has an item
                if ($has_matching_objectlike_property && $type instanceof TKeyedArray) {
                    $type = $type->setNonEmpty();
                }
            } elseif ($type instanceof TClassStringMap
                && self::isItemOfClassStringMap($codebase, $type, $key_values, $current_type)
            ) {
                // `$map[Foo::class] = new Foo()` is what the class-string-map holds
                $has_matching_objectlike_property = true;
            } elseif ($type instanceof TString && ($offsets = self::getStringOffsets($key_values)) !== []) {
                $has_matching_string = true;
                $type = self::writeCharacter(
                    $codebase,
                    $type,
                    count($key_values) === 1 ? $offsets[0] : null,
                    $current_type,
                );
            } elseif ($type instanceof TArray) {
                $has_unwritten_array = true;
            } elseif (!$type instanceof TString && self::isWrittenAsAString($type)) {
                foreach ($key_values as $key_value) {
                    if ($key_value instanceof TLiteralInt) {
                        $has_matching_string = true;
                    }
                }
            }
            $types[$type->getKey()] = $type;
            $changed = $changed || $old_type !== $type;
        }

        if ($changed && $types !== []) {
            $child_stmt_type = $child_stmt_type->setTypes($types);
        }

        // A missing key is replayed with null. Its array contains only the written offset.
        $adds_offset = ($has_unwritten_array || (!$has_matching_objectlike_property && !$has_matching_string))
            && !($item_may_be_missing && $child_stmt_type->isNull());

        return $adds_offset || $had_null
            ? self::addArrayOfTheWrittenOffsets(
                $codebase,
                $child_stmt_type,
                $current_type,
                $key_values,
                $adds_offset,
                $had_null,
                $item_may_be_missing ? null : $write_below,
            )
            : $child_stmt_type;
    }

    /**
     * The type with the written offsets in its arrays when they lack them, and an array of these offsets only when it
     * had null
     *
     * @param non-empty-list<TLiteralInt|TLiteralString> $key_values
     * @param (Closure[_](Union): ?Union)|null $write_below as in updateTypeWithKeyValues()
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addArrayOfTheWrittenOffsets(
        Codebase $codebase,
        Union $child_stmt_type,
        Union $current_type,
        array $key_values,
        bool $adds_offset,
        bool $had_null,
        ?Closure $write_below,
    ): Union {
        $properties = [];
        $classStrings = [];
        $offset_type = $current_type->setPossiblyUndefined(
            $current_type->possibly_undefined || count($key_values) > 1,
        );
        foreach ($key_values as $key_value) {
            $properties[$key_value->value] = $offset_type;
            if ($key_value instanceof TLiteralClassString) {
                $classStrings[$key_value->value] = true;
            }
        }
        if ($adds_offset) {
            $child_stmt_type = Type::combineUnionTypes(
                $child_stmt_type,
                new Union([
                    TKeyedArray::make(
                        $properties,
                        $classStrings ?: null,
                    ),
                ]),
                $codebase,
                true,
                false,
            );
        }

        if ($had_null) {
            if ($write_below && count($properties) > 1) {
                // $current_type holds what is under each of the keys, the array made of null only what is written
                $written_type = ($write_below(Type::getNull()) ?? $current_type)->setPossiblyUndefined(true);
                $properties = array_map(static fn(Union $_): Union => $written_type, $properties);
            }

            // the other offsets of the array may be missing
            $child_stmt_type = Type::combineUnionTypes(
                $child_stmt_type,
                new Union([
                    TKeyedArray::make(
                        $properties,
                        $classStrings ?: null,
                        null,
                        array_keys($properties) === [0],
                    ),
                ]),
                $codebase,
            );
        }

        return $child_stmt_type;
    }

    /**
     * Each shape, sealed, gets the item under the key, whether it has the key or not
     *
     * @param non-empty-list<TLiteralInt|TLiteralString> $key_values
     * @param (Closure(Union): ?Union)|null $write_below
     * @return non-empty-array<Atomic>
     */
    private static function writeToDisjointShapes(
        Codebase $codebase,
        TKeyedArray $type,
        Union $current_type,
        array $key_values,
        bool $has_several_keys,
        ?Closure $write_below,
    ): array {
        if (!$has_several_keys) {
            $write_below = null;
            $written_type = TypeCombiner::writeItemOfEachShape(
                $type,
                $key_values[0]->value,
                $current_type,
                $codebase,
            );

            if ($written_type !== null) {
                return [$written_type];
            }
        }

        $written_shapes = [];
        foreach ($type->getDisjointShapes() as $shape) {
            $properties = $shape->properties;
            foreach ($key_values as $key_value) {
                $item_type = $properties[$key_value->value] ?? Type::getNever();
                $written_item = $write_below !== null ? $write_below($item_type) : null;
                $properties[$key_value->value] = self::writeItemUnderOneOfTheKeys(
                    $codebase,
                    $item_type,
                    $written_item ?? $current_type,
                    $has_several_keys,
                    null,
                );
            }
            $written_shape = $shape->setProperties($properties);
            // whichever of the keys is written, the shape has an item
            $written_shapes[] = $written_shape instanceof TKeyedArray
                ? $written_shape->setNonEmpty()
                : $written_shape;
        }

        return TypeCombiner::combine($written_shapes, $codebase)->getAtomicTypes();
    }

    /**
     * Whether the value is an item the class-string-map holds under each of the literal class-strings
     *
     * @param non-empty-list<TLiteralInt|TLiteralString> $key_values
     */
    private static function isItemOfClassStringMap(
        Codebase $codebase,
        TClassStringMap $map,
        array $key_values,
        Union $value_type,
    ): bool {
        foreach ($key_values as $key_value) {
            if (!$key_value instanceof TLiteralClassString) {
                return false;
            }

            $item_type = TemplateInferredTypeReplacer::replace(
                $map->value_param,
                new TemplateResult(
                    [],
                    [$map->param_name => ['class-string-map' => new Union([new TNamedObject($key_value->value)])]],
                ),
                $codebase,
            );

            if (!UnionTypeComparator::isContainedBy($codebase, $value_type, $item_type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The ids of the parent nodes of a variable of type $type, where those of narrowings (see
     * DataFlowNode::getNarrowedNodeId()) count as the nodes they narrow: a variable is the same value while they are
     * (see getElementCopySource()), and a narrowing keeps it
     *
     * @return list<string>
     * @psalm-capabilities read-props
     */
    public static function getValueNodeIds(?Union $type): array
    {
        $ids = [];

        foreach ($type->parent_nodes ?? [] as $node) {
            $ids[$node->getNarrowedNodeId() ?? $node->id] = true;
        }

        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /**
     * Whether the elements of a value of type $type are taken from the value itself (those of an array, or of what
     * is taken for one), not made by it (those of an object).
     *
     * @psalm-pure
     */
    public static function hasElementsOfItsOwn(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TArray
                && !$atomic_type instanceof TKeyedArray
                && !$atomic_type instanceof TMixed
                && !$atomic_type instanceof TNull
                && !$atomic_type instanceof TFalse
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The parent nodes of the array whose elements assignment $stmt = $assign_value copies under their own key, if
     * it does. It may copy only some of them. $stmt is analyzed already, $target_type is the type of $stmt->var.
     * The target is an array too (see hasElementsOfItsOwn()), not mixed: an object puts the value where its
     * offsetSet() does, maybe under another key. The copies are:
     * - $r[$k] = $y[$k], with $y an array (see hasElementsOfItsOwn()) and $k the same at both dims;
     * - $r[$k] = $v in the body of a foreach loop over an array, with $k and $v the key and value variables of
     *   the loop, not reassigned since (see Context::$foreach_element_copies).
     * A variable is the same as long as its parent nodes are: an assignment gives it other ones, a narrowing
     * keeps them.
     * A key known statically is assigned and fetched under its own key already. The fetch of an element may take
     * more than the array holds (a taint source: an entry of $_SERVER or $_FILES, what a plugin adds), which a copy
     * of the array would lose: the assignment of such an element is no copy.
     *
     * @return array<string, DataFlowNode>|null
     * @psalm-capabilities read-props
     */
    private static function getElementCopySource(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union $target_type,
        ?PhpParser\Node\Expr $assign_value,
        Context $context,
    ): ?array {
        if (!$stmt->dim instanceof PhpParser\Node\Expr\Variable
            || !is_string($stmt->dim->name)
            || $assign_value === null
            || !self::hasElementsOfItsOwn($target_type)
            || $target_type->hasMixed()
        ) {
            return null;
        }

        $key_type = $statements_analyzer->node_data->getType($stmt->dim);
        $key_node_ids = self::getValueNodeIds($key_type);
        $value_type = $statements_analyzer->node_data->getType($assign_value);

        if ($key_type === null
            || $key_node_ids === []
            || $value_type === null
            || $key_type->isSingleStringLiteral()
            || $key_type->isSingleIntLiteral()
        ) {
            return null;
        }

        if ($taint_flow_graph = $statements_analyzer->taint_flow_graph) {
            foreach ($value_type->parent_nodes as $value_node) {
                if ($taint_flow_graph->isSource($value_node)) {
                    return null;
                }
            }
        }

        if ($assign_value instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $fetched_key_type = $assign_value->dim instanceof PhpParser\Node\Expr\Variable
                && $assign_value->dim->name === $stmt->dim->name
                ? $statements_analyzer->node_data->getType($assign_value->dim)
                : null;
            $array_type = $statements_analyzer->node_data->getType($assign_value->var);

            return $fetched_key_type !== null
                && self::getValueNodeIds($fetched_key_type) === $key_node_ids
                && $array_type !== null
                && $array_type->parent_nodes !== []
                && self::hasElementsOfItsOwn($array_type)
                ? $array_type->parent_nodes
                : null;
        }

        $value_var_id = $assign_value instanceof PhpParser\Node\Expr\Variable && is_string($assign_value->name)
            ? '$' . $assign_value->name
            : null;

        if ($value_var_id === null || !isset($context->foreach_element_copies[$value_var_id])) {
            return null;
        }

        [$key_var_id, $loop_key_node_ids, $loop_value_node_ids, $array_nodes] =
            $context->foreach_element_copies[$value_var_id];

        return $key_var_id === '$' . $stmt->dim->name
            && $loop_key_node_ids === $key_node_ids
            && $loop_value_node_ids === self::getValueNodeIds($value_type)
            ? $array_nodes
            : null;
    }

    /**
     * The marker of the foreach loop (see ForeachAnalyzer::getForeachMarker()) whose body assignment $stmt is
     * in, if it assigns under the key variable of the loop, not reassigned since (see getElementCopySource()):
     * the taint analysis puts the value of the element of the iteration back under its key there, as it was in
     * the array iterated over, if that's what is assigned or what it's made of. $stmt is analyzed already.
     *
     * @psalm-capabilities read-props
     */
    private static function getForeachMarker(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Context $context,
    ): ?string {
        $dim = $stmt->dim;

        if (!$dim instanceof PhpParser\Node\Expr\Variable || !is_string($dim->name)) {
            return null;
        }

        $key_var_id = '$' . $dim->name;

        if (!isset($context->foreach_keys[$key_var_id])) {
            return null;
        }

        [$key_node_ids, $foreach_marker] = $context->foreach_keys[$key_var_id];
        $key_type = $statements_analyzer->node_data->getType($dim);

        return $key_type !== null && self::getValueNodeIds($key_type) === $key_node_ids ? $foreach_marker : null;
    }

    /**
     * The nodes of what reading $expr, which is assigned, gives before the assignment
     *
     * @return array<string, DataFlowNode>
     */
    private static function getReadNodes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
    ): array {
        $code_use_graph = $statements_analyzer->codebase->code_use_graph;
        $record_edges = $code_use_graph->record_edges;
        $recorded_targets = $code_use_graph->recorded_targets;
        // writing the property doesn't use it
        $code_use_graph->record_edges = false;
        $code_use_graph->recorded_targets = null;

        $read_expr = clone $expr;
        $statements_analyzer->node_data->startTrial();

        // the assignment reports what is wrong with the property
        $edits_before = IssueBuffer::startDiscardedRecording();

        try {
            ExpressionAnalyzer::analyze($statements_analyzer, $read_expr, clone $context);

            return $statements_analyzer->node_data->getType($read_expr)->parent_nodes ?? [];
        } finally {
            IssueBuffer::stopDiscardedRecording($edits_before);
            $statements_analyzer->node_data->rollbackTrial();
            $code_use_graph->record_edges = $record_edges;
            $code_use_graph->recorded_targets = $recorded_targets;
        }
    }

    /**
     * @param list<TLiteralInt|TLiteralString> $key_values $key_values
     * @param ?Context $assignment_context the context of the assignment if $child_stmt_type is the type of
     *                                     the value it assigns, $assign_value: not of an operand of it
     * @param bool $keeps_item whether the array may still hold its old value under the key assigned
     * @param non-falsy-string|null $var_var_id
     */
    private static function taintArrayAssignment(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $expr,
        Union &$stmt_type,
        Union $child_stmt_type,
        ?string $var_var_id,
        array $key_values,
        ?PhpParser\Node\Expr $assign_value = null,
        ?Context $assignment_context = null,
        bool $keeps_item = false,
    ): void {
        if ($graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
            $element_copy_source = $assignment_context
                ? self::getElementCopySource(
                    $statements_analyzer,
                    $expr,
                    $stmt_type,
                    $assign_value,
                    $assignment_context,
                )
                : null;
            // an object (which a mixed value may be) puts the value where its offsetSet() does, maybe under another key
            $foreach_marker = $assignment_context
                && $element_copy_source === null
                && self::hasElementsOfItsOwn($stmt_type)
                && !$stmt_type->hasMixed()
                ? self::getForeachMarker($statements_analyzer, $expr, $assignment_context)
                : null;

            $var_location = new CodeLocation($statements_analyzer, $expr->var);

            $parent_node = DataFlowNode::getForAssignment(
                $var_var_id ?: 'assignment',
                $var_location,
            );

            $graph->addNode($parent_node);

            $old_parent_nodes = $stmt_type->parent_nodes;

            foreach ($key_values as $key_value) {
                if ($key_value->from_type_variable) {
                    $key_values = [];
                    break;
                }
            }

            // what the array held under the key assigned, if only one, is replaced, unless a call may have left it
            $copy_path_type = $keeps_item ? '=' : self::getCopyPathType($stmt_type, $key_values);

            $stmt_type = $stmt_type->setParentNodes([$parent_node->id => $parent_node]);

            // the elements a foreach loop copies (see getElementCopySource()) are copied with their keys
            if ($expr->dim
                && ($key_type = $statements_analyzer->node_data->getType($expr->dim))
                && ($element_copy_source === null || $assign_value instanceof PhpParser\Node\Expr\ArrayDimFetch)
            ) {
                self::taintKey(
                    $statements_analyzer,
                    $key_type,
                    $stmt_type,
                    $parent_node,
                    new CodeLocation($statements_analyzer, $expr->dim),
                );
            }

            // the start of the items, for the keys of a keyed store a list of keys names: $assign_value is the
            // value assigned only with $assignment_context, not an operand of it
            $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
            if ($assign_value !== null && $assignment_context !== null && $taint_flow_graph && !$stmt_type->by_ref) {
                TaintStore::recordItemAssignment(
                    $statements_analyzer,
                    $taint_flow_graph,
                    $old_parent_nodes,
                    $assign_value,
                    $parent_node,
                );
            }

            // a character of a string overwritten may be one of a URL start (see TaintShadows): only the paths from
            // the old nodes restore taints, and only in a taint graph
            $restored_taints = $old_parent_nodes !== []
                && !$graph instanceof VariableUseGraph
                && ArrayFetchAnalyzer::mayBeCharacterOffset(
                    $stmt_type,
                    $key_values === [] ? Type::getArrayKey() : new Union($key_values),
                )
                ? TaintShadows::ALL
                : 0;

            foreach ($old_parent_nodes as $old_parent_node) {
                $graph->addPath(
                    $old_parent_node,
                    $parent_node,
                    $copy_path_type,
                    0,
                    0,
                    0,
                    $restored_taints,
                );

                if ($stmt_type->by_ref) {
                    $graph->addPath(
                        $parent_node,
                        $old_parent_node,
                        '=',
                    );
                }
            }

            // a property fetched to be assigned has the node of the assignment: what it holds flows from a read of it
            if ($restored_taints !== 0
                && !$graph instanceof VariableUseGraph
                && $assignment_context !== null
                && isset($old_parent_nodes[$parent_node->id])
                && ($expr->var instanceof PhpParser\Node\Expr\PropertyFetch
                    || $expr->var instanceof PhpParser\Node\Expr\StaticPropertyFetch)
            ) {
                $string_node = DataFlowNode::getForAssignment('string with a character written', $var_location);
                $graph->addNode($string_node);
                $graph->addPath($string_node, $parent_node, '=');

                foreach (self::getReadNodes($statements_analyzer, $expr->var, $assignment_context) as $read_node) {
                    $graph->addPath($read_node, $string_node, '=', 0, 0, 0, $restored_taints);
                }
            }

            // what the assigned value cannot hold, given its type
            $removed_taints = $graph instanceof VariableUseGraph
                ? 0
                : $child_stmt_type->getTaintsToRemove($statements_analyzer->codebase->getInputTaints());

            $value_graph = self::getGraphOfValue($statements_analyzer, $graph, $expr, $assign_value, $child_stmt_type);

            $taint_graph = $graph instanceof CombinedFlowGraph ? $graph->taint_flow_graph : $graph;

            if ($element_copy_source !== null && $taint_graph instanceof TaintFlowGraph) {
                // the elements of the array, under the same keys: the array, as far as its taints go
                foreach ($element_copy_source as $source_node) {
                    $taint_graph->addPath($source_node, $parent_node, '=');
                }

                // the value is used all the same
                $value_graph = $graph instanceof CombinedFlowGraph ? $graph->variable_use_graph : null;
            }

            if (count($key_values) > self::MAX_KEY_VALUES) {
                Perf\Collector::cap('array_assignment.key_values');
                $key_values = [];
            }

            // a global variable, by its name if known: also where the value is a copy of the elements of another array
            if ($expr->var instanceof Variable
                && $expr->var->name === 'GLOBALS'
                && ($taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
            ) {
                foreach ($key_values === [] ? [null] : $key_values as $key_value) {
                    $global_node = GlobalAnalyzer::getGlobalNode(
                        $taint_flow_graph,
                        $key_value === null ? null : (string) $key_value->value,
                    );

                    foreach ($child_stmt_type->parent_nodes as $child_parent_node) {
                        $taint_flow_graph->addPath($child_parent_node, $global_node, '=', 0, $removed_taints);
                    }
                }
            }

            if ($expr->var instanceof Variable
                && $expr->var->name === '_SESSION'
                && ($taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
            ) {
                $session_node = GlobalAnalyzer::getSessionNode($taint_flow_graph);

                $taint_flow_graph->addPath($parent_node, $session_node, '=');
            }

            if ($value_graph === null) {
                return;
            }

            self::addValuePaths(
                $statements_analyzer,
                $expr,
                $value_graph,
                $taint_graph,
                $stmt_type->parent_nodes,
                $child_stmt_type->parent_nodes,
                $key_values,
                $foreach_marker,
                $removed_taints,
            );
        }
    }

    /**
     * Adds the paths of the value assigned to $expr, of the nodes $value_nodes, to the array it is assigned to, of
     * the nodes $array_nodes, under $key_values if known, or under the key of the element of the iteration of
     * $foreach_marker
     *
     * @param array<string, DataFlowNode> $array_nodes
     * @param array<string, DataFlowNode> $value_nodes
     * @param list<TLiteralInt|TLiteralString> $key_values
     */
    private static function addValuePaths(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $expr,
        TaintFlowGraph|CombinedFlowGraph|VariableUseGraph $value_graph,
        TaintFlowGraph|VariableUseGraph $taint_graph,
        array $array_nodes,
        array $value_nodes,
        array $key_values,
        ?string $foreach_marker,
        int $removed_taints,
    ): void {
        foreach ($array_nodes as $parent_node) {
            foreach ($value_nodes as $child_parent_node) {
                if (count($key_values) > 1) {
                    self::taintAssignmentUnderKeys(
                        $value_graph,
                        $child_parent_node,
                        $parent_node,
                        $key_values,
                        new CodeLocation($statements_analyzer, $expr->var),
                        $removed_taints,
                    );
                } elseif ($key_values !== []) {
                    $value_graph->addPath(
                        $child_parent_node,
                        $parent_node,
                        'arrayvalue-assignment-\'' . $key_values[0]->value . '\'',
                        0,
                        $removed_taints,
                    );
                } else {
                    $key_path_suffix = ArrayFetchAnalyzer::getKeyPrefixPathSuffix($statements_analyzer, $expr->dim);

                    if ($foreach_marker !== null
                        && $key_path_suffix === null
                        && $taint_graph instanceof TaintFlowGraph
                    ) {
                        // under the key of the element of the iteration (see getForeachMarker())
                        $taint_graph->addPath(
                            $child_parent_node,
                            $parent_node,
                            'arrayvalue-assignment@' . $foreach_marker,
                            0,
                            $removed_taints,
                        );

                        if ($value_graph instanceof CombinedFlowGraph) {
                            $value_graph->variable_use_graph->addPath(
                                $child_parent_node,
                                $parent_node,
                                'arrayvalue-assignment',
                            );
                        }
                    } else {
                        $value_graph->addPath(
                            $child_parent_node,
                            $parent_node,
                            'arrayvalue-assignment' . ($key_path_suffix ?? ''),
                            0,
                            $removed_taints,
                        );
                    }
                }
            }
        }
    }

    /**
     * The graph to add the paths of $value, of type $value_type, assigned to $expr to: not the taint flow graph for a
     * write a `return->` flow of the method declares, which each call sets under the key it is given (see
     * ReceiverPropertyTaints::isDeclaredCopyElementWrite()). The value is used all the same.
     */
    private static function getGraphOfValue(
        StatementsAnalyzer $statements_analyzer,
        CombinedFlowGraph|TaintFlowGraph|VariableUseGraph $graph,
        PhpParser\Node\Expr\ArrayDimFetch $expr,
        ?PhpParser\Node\Expr $value,
        Union $value_type,
    ): CombinedFlowGraph|TaintFlowGraph|VariableUseGraph|null {
        if ($value === null
            || $graph instanceof VariableUseGraph
            || !ReceiverPropertyTaints::isDeclaredCopyElementWrite($statements_analyzer, $expr, $value, $value_type)
        ) {
            return $graph;
        }

        return $graph instanceof CombinedFlowGraph ? $graph->variable_use_graph : null;
    }

    /**
     * Adds the paths of the key of type $key_type an element is written under at $location to the keys of the array
     * written to, of type $array_type: through a node of their own, as the value written may have the nodes of the key
     */
    private static function taintKey(
        StatementsAnalyzer $statements_analyzer,
        Union $key_type,
        Union $array_type,
        DataFlowNode $array_node,
        CodeLocation $location,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        // the offset of a character isn't kept
        if (!$graph
            || $key_type->parent_nodes === []
            || $key_type->allSpecificLiterals()
            || $array_type->isString()
        ) {
            return;
        }

        $removed_taints = $key_type->getTaintsToRemove($statements_analyzer->codebase->getInputTaints());

        $key_node = DataFlowNode::getForAssignment($array_node->label . ' key', $location);
        $graph->addNode($key_node);
        $graph->addPath($key_node, $array_node, '=');

        foreach ($key_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $key_node, 'arraykey-assignment', 0, $removed_taints);
        }
    }

    /**
     * Propagates only key taints along an array-fetch chain bound by reference when `assignByRef()` cannot track the
     * reference itself, without mutating variable/property types or variable-use edges.
     */
    public static function taintReferencedArrayKeys(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Context $context,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if (!$graph) {
            return;
        }

        $fetches = [];
        $current = $stmt;
        while ($current instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $fetches[] = $current;
            $current = $current->var;
        }

        $child_node = null;

        foreach ($fetches as $fetch) {
            $array_type = $statements_analyzer->node_data->getType($fetch->var) ?? Type::getMixed();
            $key_type = $fetch->dim ? $statements_analyzer->node_data->getType($fetch->dim) : null;
            $has_key_taint = $key_type !== null
                && $key_type->parent_nodes !== []
                && !$key_type->allSpecificLiterals()
                && !$array_type->isString();

            if (!$has_key_taint && $child_node === null) {
                continue;
            }

            $var_id = ExpressionIdentifier::getExtendedVarId(
                $fetch->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
            $location = new CodeLocation($statements_analyzer, $fetch->var);
            $assignment_node = DataFlowNode::getForAssignment($var_id ?? 'assignment', $location);
            // a node of its own: the fetch may have created the variable, whose uses are those of the assignment node
            $array_node = DataFlowNode::getForAssignment(
                ($var_id ?? 'assignment') . ' bound by reference',
                $location,
                label: $assignment_node->label,
            );
            $graph->addNode($array_node);
            $graph->addNode($assignment_node);
            $graph->addPath($array_node, $assignment_node, '=');
            $statements_analyzer->variable_use_graph?->addTaintOnlySource($array_node);

            if ($has_key_taint && $fetch->dim) {
                self::taintKey(
                    $statements_analyzer,
                    $key_type,
                    $array_type,
                    $array_node,
                    new CodeLocation($statements_analyzer, $fetch->dim),
                );
            }

            if ($child_node !== null) {
                $key_values = self::getDimKeyValues($statements_analyzer, $fetch->dim);
                if (count($key_values) > 1) {
                    self::taintAssignmentUnderKeys(
                        $graph,
                        $child_node,
                        $array_node,
                        $key_values,
                        $location,
                        0,
                    );
                } else {
                    $graph->addPath(
                        $child_node,
                        $array_node,
                        $key_values
                            ? 'arrayvalue-assignment-\'' . $key_values[0]->value . '\''
                            : 'arrayvalue-assignment',
                    );
                }
            }

            if ($var_id !== null && isset($context->vars_in_scope[$var_id])) {
                $context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id]->addParentNodes([
                    $array_node->id => $array_node,
                ]);
            }

            $child_node = $array_node;
        }

        if ($child_node !== null
            && $current instanceof PhpParser\Node\Expr\PropertyFetch
            && $current->name instanceof PhpParser\Node\Identifier
            && ($object_type = $statements_analyzer->node_data->getType($current->var))
        ) {
            foreach ($object_type->getAtomicTypes() as $atomic) {
                if (!$atomic instanceof TNamedObject) {
                    continue;
                }

                $appearing_class = $statements_analyzer->codebase->properties->getAppearingClassForProperty(
                    $atomic->value . '::$' . $current->name->name,
                );
                if ($appearing_class === null) {
                    continue;
                }

                $property_node = DataFlowNode::getForPropertyFetch($appearing_class . '::$' . $current->name->name);
                $graph->addNode($property_node);
                $graph->addPath($child_node, $property_node, 'property-assignment');
            }
        }
    }

    /**
     * The type of the path from an array to the array it becomes once it is written to under one of $key_values
     *
     * @param list<TLiteralInt|TLiteralString> $key_values
     * @psalm-pure
     */
    public static function getCopyPathType(Union $array_type, array $key_values): string
    {
        return count($key_values) === 1 && !$array_type->by_ref
            ? self::getOverwritePathType($array_type, $key_values[0])
            : '=';
    }

    /**
     * The type of $item, which a nested write writes to, with the node of its fetch from the array holding it: where
     * the write replaces what the array held under the key of $item, what $item keeps only flows through it. The
     * variable use graph follows the array through that write whatever the key.
     *
     * @param bool $after_call whether a call writes to the item: the array may not be the one its argument was fetched
     *     from, which has a node of its own
     */
    public static function fetchItemOfAnOverwrittenKey(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $item,
        ?string $item_var_id,
        Union $item_type,
        bool $after_call = false,
    ): Union {
        if (!$item instanceof PhpParser\Node\Expr\ArrayDimFetch
            || !($taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
            || !($array_type = $statements_analyzer->node_data->getType($item->var))
        ) {
            return $item_type;
        }

        $key_values = self::getDimKeyValues($statements_analyzer, $item->dim);

        if (self::getCopyPathType($array_type, $key_values) === '=' || !isset($key_values[0])) {
            return $item_type;
        }

        $item_node = DataFlowNode::getForAssignment(
            ($item_var_id ?? 'arrayvalue-fetch') . ($after_call ? ' after a call' : ''),
            new CodeLocation($statements_analyzer, $item->var),
        );
        $taint_flow_graph->addNode($item_node);
        $statements_analyzer->variable_use_graph?->addTaintOnlySource($item_node);

        foreach ($array_type->parent_nodes as $array_node) {
            $taint_flow_graph->addPath($array_node, $item_node, 'arrayvalue-fetch-\'' . $key_values[0]->value . '\'');
        }

        return $item_type->addParentNodes([$item_node->id => $item_node]);
    }

    /**
     * The type of the path from an array to the array it becomes once its value under $key is replaced: one
     * keeping what it held under its other keys only (see TaintFlowResolution::getNextOpenAssignments()).
     * Assigning an offset of anything that may not be an array (an ArrayAccess object, a string...) may do anything
     * else with what it held, so the path keeps it all then.
     *
     * @psalm-pure
     */
    public static function getOverwritePathType(Union $array_type, TLiteralInt|TLiteralString $key): string
    {
        if ($array_type->isFromTypeVariable() || $key->from_type_variable) {
            return '=';
        }

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TArray
                && !$atomic_type instanceof TKeyedArray
                && !$atomic_type instanceof TNull
                && !$atomic_type instanceof TNever
            ) {
                return '=';
            }
        }

        return 'arrayvalue-overwrite-\'' . $key->value . '\'';
    }

    /**
     * The type the write leaves to a variable or an item: PHP throws for an object key written to null
     */
    private static function withoutNullThatCannotBeWritten(
        StatementsAnalyzer $statements_analyzer,
        Union $type,
        ?PhpParser\Node\Expr $dim,
    ): Union {
        $key_type = $dim !== null && $type->isNullable() ? $statements_analyzer->node_data->getType($dim) : null;

        return $key_type !== null
            && ArrayFetchAnalyzer::replaceTemplatesWithBounds($key_type)->isObjectType()
            && array_any(
                $type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => self::takesOffsetWrites($statements_analyzer->codebase, $atomic),
            )
                ? self::withoutNull($type)
                : $type;
    }

    /** @psalm-pure */
    private static function withoutNull(Union $type): Union
    {
        $type = $type->getBuilder();
        $type->removeType('null');

        return $type->freeze();
    }

    /**
     * Whether the offset write check accepts a write into the object
     */
    private static function takesOffsetWrites(Codebase $codebase, Atomic $atomic): bool
    {
        if ($atomic instanceof TTemplateParam) {
            return array_any(
                $atomic->as->getAtomicTypes(),
                static fn(Atomic $bound): bool => self::takesOffsetWrites($codebase, $bound),
            );
        }

        // the offsets of `object{a: int}&ArrayAccess` are those of the ArrayAccess
        if ($atomic instanceof TObjectWithProperties) {
            return array_any(
                $atomic->extra_types,
                static fn(Atomic $part): bool => $part instanceof TNamedObject
                    && ArrayFetchAnalyzer::isIndexableObject($codebase, $part, false),
            );
        }

        return $atomic instanceof TNamedObject && ArrayFetchAnalyzer::isIndexableObject($codebase, $atomic, false);
    }

    /**
     * The array with the item written to it next to the others it may have is one shape with them, not a union of
     * shapes: the array does not say which of its items has which
     */
    private static function withoutDisjointShapesOfAWrite(
        Union $combined_type,
        Union $array_type,
        Union $written_type,
    ): Union {
        $collapsed_type = $combined_type;
        (new DisjointShapeCollapser())->traverse($collapsed_type);

        return $collapsed_type === $combined_type
            || ArrayTypeComparator::containsDisjointShapes($array_type)
            || ArrayTypeComparator::containsDisjointShapes($written_type)
                ? $combined_type
                : $collapsed_type;
    }

    /**
     * Adds the paths of the assignment of $value to array $array at $location under a key that is one of
     * $key_values: one for each, in the taint flow graph, the others than the first through a node of their own (a
     * path between two nodes has one type). The variable use graph only knows the key is one of them: an unkeyed
     * assignment there.
     *
     * @param non-empty-list<TLiteralInt|TLiteralString> $key_values
     */
    private static function taintAssignmentUnderKeys(
        TaintFlowGraph|CombinedFlowGraph|VariableUseGraph $graph,
        DataFlowNode $value,
        DataFlowNode $array,
        array $key_values,
        CodeLocation $location,
        int $removed_taints,
    ): void {
        if ($graph instanceof CombinedFlowGraph) {
            $graph->variable_use_graph->addPath($value, $array, 'arrayvalue-assignment', 0, $removed_taints);
            $graph = $graph->taint_flow_graph;
        } elseif ($graph instanceof VariableUseGraph) {
            $graph->addPath($value, $array, 'arrayvalue-assignment', 0, $removed_taints);

            return;
        }

        foreach ($key_values as $index => $key_value) {
            $path_type = 'arrayvalue-assignment-\'' . $key_value->value . '\'';

            if ($index === 0) {
                $graph->addPath($value, $array, $path_type, 0, $removed_taints);

                continue;
            }

            $key_node = DataFlowNode::getForAssignment($array->label . ' ' . $path_type, $location);
            $graph->addNode($key_node);
            $graph->addPath($value, $key_node, $path_type, 0, $removed_taints);
            $graph->addPath($key_node, $array, '=');
        }
    }

    private static function updateArrayAssignmentChildType(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        ?PhpParser\Node\Expr $current_dim,
        Context $context,
        Union $value_type,
        Union $root_type,
        bool $offset_already_existed,
        ?string $parent_var_id,
        bool $is_nested_write,
        bool $holds_nested_write = false,
    ): Union {
        $templated_assignment = false;

        $array_atomic_key_type = null;
        if ($current_dim) {
            $key_type = $statements_analyzer->node_data->getType($current_dim);

            if ($key_type) {
                if ($key_type->hasMixed()) {
                    $key_type = Type::getArrayKey();
                }

                if ($key_type->isSingleAtomic()) {
                    $key_type_type = $key_type->getSingleAtomic();

                    if ($key_type_type instanceof TTemplateParam
                        && $key_type_type->as->isSingleAtomic()
                        && $root_type->isSingleAtomic()
                        && $value_type->isSingleAtomic()
                    ) {
                        $key_type_as_type = $key_type_type->as->getSingleAtomic();
                        $value_atomic_type = $value_type->getSingleAtomic();
                        $root_atomic_type = $root_type->getSingleAtomic();

                        if ($key_type_as_type instanceof TTemplateKeyOf
                            && $root_atomic_type instanceof TTemplateParam
                            && $value_atomic_type instanceof TTemplateIndexedAccess
                            && $key_type_as_type->param_name === $root_atomic_type->param_name
                            && $key_type_as_type->defining_class === $root_atomic_type->defining_class
                            && $value_atomic_type->array_param_name === $root_atomic_type->param_name
                            && $value_atomic_type->offset->isSingleAtomic()
                            && ($offset_atomic_type = $value_atomic_type->offset->getSingleAtomic())
                                instanceof TTemplateParam
                            && $offset_atomic_type->param_name === $key_type_type->param_name
                            && $offset_atomic_type->defining_class === $key_type_type->defining_class
                            && $value_atomic_type->defining_class === $root_atomic_type->defining_class
                        ) {
                            $templated_assignment = true;
                            $offset_already_existed = true;
                        }
                    }
                }

                $array_atomic_key_type = ArrayFetchAnalyzer::castOffsetTypeOfAWrite(
                    ArrayFetchAnalyzer::replaceOffsetTypeWithInts($key_type),
                );
            } else {
                $array_atomic_key_type = Type::getArrayKey();
            }

            $parent_type = $parent_var_id ? $context->vars_in_scope[$parent_var_id] ?? null : null;

            if ($offset_already_existed && $parent_type?->hasList()) {
                $default_atomic_type = Type::getNonEmptyListAtomic($value_type);
            } elseif ($parent_type?->hasClassStringMap() && $key_type?->isTemplatedClassString()) {
                /**
                 * @var TClassStringMap
                 */
                $class_string_map = $parent_type->getArray();
                /**
                 * @var TTemplateParamClass
                 */
                $offset_type_part = $key_type->getSingleAtomic();

                $template_result = new TemplateResult(
                    [],
                    [
                        $offset_type_part->param_name => [
                            $offset_type_part->defining_class => new Union([
                                new TTemplateParam(
                                    $class_string_map->param_name,
                                    $offset_type_part->getTemplateParam()->as,
                                    'class-string-map',
                                ),
                            ]),
                        ],
                    ],
                );

                $value_type = TemplateInferredTypeReplacer::replace(
                    $value_type,
                    $template_result,
                    $codebase,
                );

                $default_atomic_type = new TClassStringMap(
                    $class_string_map->param_name,
                    $class_string_map->as_type,
                    $value_type,
                );
            } else {
                $default_atomic_type = new TNonEmptyArray([$array_atomic_key_type, $value_type]);
            }
        } else {
            $default_atomic_type = Type::getNonEmptyListAtomic($value_type);
        }

        $array_atomic_type = self::writeUnknownKeyOfTheRootShape(
            $root_type,
            $array_atomic_key_type,
            $value_type,
            $offset_already_existed,
            $holds_nested_write,
        );

        // an append: $value_type is the appended item
        if ($array_atomic_type === null && !$current_dim && !$context->inside_loop) {
            $atomic_root_type_array = $root_type->getAtomicTypes()['array'] ?? null;

            if ($atomic_root_type_array instanceof TKeyedArray
                && $atomic_root_type_array->is_list
                && $atomic_root_type_array->fallback_params === null
            ) {
                $array_atomic_type = $atomic_root_type_array;

                // the item an append in the middle of a nested write added holds nothing yet: it is the value
                $last_item_key = array_key_last($atomic_root_type_array->properties);

                if ($atomic_root_type_array->properties[$last_item_key]->isNever()) {
                    $array_atomic_type = $atomic_root_type_array->setProperties([
                        ...$atomic_root_type_array->properties,
                        $last_item_key => $value_type,
                    ]);
                }
            } elseif ($atomic_root_type_array instanceof TNonEmptyArray) {
                if ($atomic_root_type_array->count !== null) {
                    $array_atomic_type = TKeyedArray::make(
                        array_fill(
                            0,
                            $atomic_root_type_array->count,
                            $value_type,
                        ),
                        null,
                        [
                            Type::getListKey(),
                            $value_type,
                        ],
                        true,
                    );
                }
            } elseif ($atomic_root_type_array !== null
                // the items a list surely has keep their values, see below
                && !($atomic_root_type_array instanceof TKeyedArray
                    && $atomic_root_type_array->is_list
                    && $atomic_root_type_array->isNonEmpty())
            ) {
                $array_atomic_type = Type::getNonEmptyListAtomic($value_type);
            }
        }

        if ($array_atomic_type === null && !$current_dim) {
            $atomic_root_type_array = $root_type->getAtomicTypes()['array'] ?? null;

            // Items are appended to a list (any number of them in a loop) past the items it surely has, which
            // keep their values: only the items it may not have yet and the rest of it can be appended ones.
            if ($atomic_root_type_array instanceof TKeyedArray && $atomic_root_type_array->is_list) {
                $properties = [];
                foreach ($atomic_root_type_array->properties as $key => $property) {
                    $properties[$key] = $property->possibly_undefined
                        ? Type::combineUnionTypes($property, $value_type, $codebase)
                        : $property;
                }

                $item_type = Type::combineUnionTypes(
                    $atomic_root_type_array->fallback_params[1] ?? null,
                    $value_type,
                    $codebase,
                );

                // the list has its first item once one is appended
                $properties[0] = isset($properties[0]) ? $properties[0]->setPossiblyUndefined(false) : $item_type;

                $array_atomic_type = TKeyedArray::make(
                    $properties,
                    null,
                    [
                        Type::getListKey(),
                        $item_type,
                    ],
                    true,
                );
            }
        }

        $array_assignment_type = new Union([$array_atomic_type ?? $default_atomic_type]);

        if ($templated_assignment) {
            $new_child_type = $root_type;
        } else {
            // a written value leaves the values of the other keys as they are, but a nested write is taken to define
            // its keys in them too, as the nested writes under one key in a loop do
            $new_child_type = Type::combineArrayWithWrite(
                $root_type,
                $array_assignment_type,
                $codebase,
                $is_nested_write,
            );
        }

        return $new_child_type;
    }

    /**
     * The shape an array is after a write under a key whose value isn't known, or an append (no key)
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private static function writeUnknownKeyOfTheRootShape(
        Union $root_type,
        ?Union $key_type,
        Union $value_type,
        bool $key_exists,
        bool $holds_nested_write = false,
    ): ?TKeyedArray {
        $root_array_type = $root_type->getAtomicTypes()['array'] ?? null;

        if (!$root_array_type instanceof TKeyedArray) {
            return null;
        }

        return $key_type !== null
            ? ArrayFetchAnalyzer::writeUnknownKeyOfAShape(
                $root_array_type,
                $key_type,
                $value_type,
                false,
                $key_exists,
                $holds_nested_write,
            )
            : ArrayFetchAnalyzer::writeUnknownKeyOfAShape($root_array_type, Type::getInt(), $value_type, true);
    }

    /**
     * Whether the offset a chain of several writes starts or ends with existed before the write
     *
     * @param array<int, bool> $existing_offsets by the object id of the offset
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $stmts the offsets, outermost first
     * @psalm-pure
     */
    private static function hasExistingEndOffset(array $existing_offsets, array $stmts): bool
    {
        return count($stmts) > 1
            && (($existing_offsets[spl_object_id($stmts[0])] ?? false)
                || ($existing_offsets[spl_object_id(end($stmts))] ?? false));
    }

    /**
     * @param  non-empty-list<PhpParser\Node\Expr\ArrayDimFetch>  $child_stmts
     * @param-out PhpParser\Node\Expr $child_stmt
     * @param (Closure(Union): ?Union)|null $write_below
     * @param-out (Closure(Union): ?Union)|null $write_below the write below the outermost key, for the item of one key
     * @param list<array{string, Union}|null> $written_offsets empty
     * @param-out list<array{string, Union}|null> $written_offsets see removeAliasedOffsets()
     * @param non-falsy-string|null $root_var_id
     */
    private static function analyzeNestedArrayAssignment(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        ?PhpParser\Node\Expr $assign_value,
        Union $assignment_type,
        array $child_stmts,
        ?string $root_var_id,
        ?string &$parent_var_id,
        Union &$root_type,
        Union &$current_type,
        ?PhpParser\Node\Expr &$current_dim,
        bool &$offset_already_existed,
        bool $by_reference,
        bool $keeps_item,
        ?Closure &$write_below,
        array &$written_offsets,
    ): void {
        $var_id_additions = [];
        $existing_offsets = [];
        $parent_types = [];

        $previous_dim_is_append = false;

        // First go from the root element up, and go as far as we can to figure out what
        // array types there are
        foreach (array_reverse($child_stmts) as $i => $child_stmt) {
            $child_stmt_dim_type = null;

            $offset_type = null;

            if ($child_stmt->dim) {
                $child_stmt_dim_type = self::analyzeDim($statements_analyzer, $child_stmt->dim, $context);

                if (!$child_stmt_dim_type) {
                    return;
                }

                [$offset_type, $var_id_addition, $full_var_id] = self::getArrayAssignmentOffsetType(
                    $statements_analyzer,
                    $child_stmt,
                    $child_stmt_dim_type,
                );

                $var_id_additions[] = $var_id_addition;
                $written_offset = [$var_id_addition, self::getArrayKeysOfOffsetType($child_stmt_dim_type)];
            } else {
                $var_id_additions[] = '';
                $written_offset = null;
                $full_var_id = false;
            }

            if (!($array_type = $statements_analyzer->node_data->getType($child_stmt->var))) {
                return;
            }

            if ($array_type->isNever()) {
                $array_type = Type::getEmptyArray();
                $statements_analyzer->node_data->setType($child_stmt->var, $array_type);
            }

            $extended_var_id = $root_var_id . implode('', $var_id_additions);

            $existing_offsets[spl_object_id($child_stmt)] = isset($context->vars_in_scope[$extended_var_id])
                && !$context->vars_in_scope[$extended_var_id]->possibly_undefined
                && !$context->vars_in_scope[$extended_var_id]->possibly_undefined_from_try;

            if ($parent_var_id && !$previous_dim_is_append && isset($context->vars_in_scope[$parent_var_id])) {
                $array_type = $context->vars_in_scope[$parent_var_id];
                $statements_analyzer->node_data->setType($child_stmt->var, $array_type);
            }

            $array_type = self::getWrittenArrayType(
                $statements_analyzer,
                $child_stmt,
                $parent_var_id,
                $array_type,
                $keeps_item,
            );

            // a string's negative offset counts from its end; an ArrayAccess is taken to key its items as an array does
            if ($written_offset !== null && !self::isArrayOnWrite($array_type)) {
                $written_offset[1] = self::getStringOffsetsOfKeyType($written_offset[1]);
            }

            $written_offsets[] = $written_offset;

            $is_last = $i === count($child_stmts) - 1;

            // an item that is an object (an ArrayAccess) is written through its offsetSet(), which reads the array
            // holding it
            if ($i > 0 && $array_type->hasObjectType() && $statements_analyzer->data_flow_graph) {
                foreach ($root_type->parent_nodes as $parent_node) {
                    $statements_analyzer->data_flow_graph->addPath(
                        $parent_node,
                        DataFlowNode::getForVariableUse(),
                        'use-inside-call',
                    );
                }
            }

            // Fetching for a write can add the key to shapes that lack it.
            $parent_types[spl_object_id($child_stmt)] = $array_type;
            $child_stmt_dim_type_or_int = $child_stmt_dim_type ?? Type::getInt();
            $child_stmt_type = ArrayFetchAnalyzer::getArrayAccessTypeGivenOffset(
                $statements_analyzer,
                $child_stmt,
                $array_type,
                $child_stmt_dim_type_or_int,
                true,
                ExpressionIdentifier::getExtendedVarId(
                    $child_stmt->var,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ),
                $context,
                $assign_value,
                !$is_last ? null : $assignment_type,
                $by_reference,
            );
            if ($child_stmt->dim) {
                $statements_analyzer->node_data->setType(
                    $child_stmt->dim,
                    $child_stmt_dim_type_or_int,
                );
            }

            // the element an append creates holds nothing yet
            if (!$child_stmt->dim && !$is_last) {
                $child_stmt_type = Type::getNever();
            }

            if ($is_last) {
                // we need this slight hack as the type we're putting it has to be
                // different from the type we're getting out
                if ($array_type->isSingleAtomic() && $array_type->hasClassStringMap()) {
                    $assignment_type = $child_stmt_type;
                }

                $child_stmt_type = $assignment_type;
            }

            $statements_analyzer->node_data->setType($child_stmt, $child_stmt_type);

            if ($is_last && $statements_analyzer->data_flow_graph) {
                self::taintNestedArrayAssignment(
                    $statements_analyzer,
                    $child_stmt,
                    $array_type,
                    $assignment_type,
                    $offset_type,
                    $assign_value,
                    $context,
                    $keeps_item,
                );
            }

            $statements_analyzer->node_data->setType($child_stmt->var, $array_type);

            if ($root_var_id) {
                if (!$parent_var_id) {
                    $rooted_parent_id = $root_var_id;
                    $root_type = $array_type;
                } else {
                    $rooted_parent_id = $parent_var_id;
                }

                $context->vars_in_scope[$rooted_parent_id] = $array_type;
                $context->possibly_assigned_var_ids[$rooted_parent_id] = true;
            }

            $current_type = $child_stmt_type;
            $current_dim = $child_stmt->dim;

            $parent_var_id = $extended_var_id;
            $previous_dim_is_append = !$child_stmt->dim;
        }

        if ($root_var_id !== null) {
            self::removeAliasedOffsets($codebase, $context, $root_var_id, $written_offsets);
            self::removeOffsetsOfBoundArrays($codebase, $context, $root_var_id, $var_id_additions, $written_offsets);
        }

        self::markExternalReferenceAsUsed($statements_analyzer, $context, $root_var_id, end($child_stmts)->var);

        // what the outermost key is eventually written to
        if ($root_var_id !== null) {
            $parent_var_id = $root_var_id;
        }

        if ($root_var_id
            && $full_var_id
            && ($child_stmt_var_type = $statements_analyzer->node_data->getType($child_stmt->var))
            && !$child_stmt_var_type->hasObjectType()
        ) {
            if (isset($context->vars_in_scope[$extended_var_id])
                && !$context->vars_in_scope[$extended_var_id]->possibly_undefined
                && !$context->vars_in_scope[$extended_var_id]->possibly_undefined_from_try
            ) {
                $offset_already_existed = true;
            }

            $context->vars_in_scope[$extended_var_id] = $assignment_type;
            $context->possibly_assigned_var_ids[$extended_var_id] = true;
        }

        if (self::hasExistingEndOffset($existing_offsets, $child_stmts)) {
            $offset_already_existed = true;
        }

        self::updateParentTypes(
            $statements_analyzer,
            $codebase,
            $context,
            $child_stmts,
            $existing_offsets,
            $parent_types,
            $root_var_id,
            $root_type,
            $current_type,
            $current_dim,
            $var_id_additions,
            $write_below,
        );
    }

    /**
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     */
    private static function updateRootVariable(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        string $root_var_id,
        Union $root_type,
        array $child_stmts,
    ): void {
        // PHP creates the array an item is assigned to: it's defined from now on
        $context->vars_in_scope[$root_var_id] = $root_type->possibly_undefined
            && !$root_type->possibly_undefined_from_try
                ? $root_type->setPossiblyUndefined(false)
                : $root_type;
        $context->forgetFunctionCallsDependingOn($root_var_id);
        $context->writeToReferencesPossiblyBound($root_var_id, $root_type, $statements_analyzer->codebase);

        if ($context->references_possibly_bound_to) {
            foreach ($child_stmts as $child_stmt) {
                $child_var_id = ExpressionIdentifier::getExtendedVarId(
                    $child_stmt,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                );

                if ($child_var_id !== null && isset($context->vars_in_scope[$child_var_id])) {
                    $context->writeToReferencesPossiblyBound(
                        $child_var_id,
                        $context->vars_in_scope[$child_var_id],
                        $statements_analyzer->codebase,
                    );
                }
            }
        }

        if ($context->references_in_scope) {
            self::updateArraysHoldingWrittenItems(
                $statements_analyzer,
                $context,
                $stmt,
                $root_var_id,
                $child_stmts,
            );
        }
    }

    /**
     * `$object->{$name}['k'] = 1`
     */
    private static function assignPropertyOfUnknownName(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $root_array_expr,
        ?string $root_var_id,
        Union $root_type,
        Context $context,
    ): bool {
        assert(!$root_array_expr->name instanceof PhpParser\Node\Identifier);

        if (ExpressionAnalyzer::analyze($statements_analyzer, $root_array_expr->name, $context) === false) {
            return false;
        }

        if (ExpressionAnalyzer::analyze($statements_analyzer, $root_array_expr->var, $context) === false) {
            return false;
        }

        PropertyWrites::record($statements_analyzer, $context, $root_array_expr);
        InstancePropertyAssignmentAnalyzer::markPossiblyInitialized($statements_analyzer, $root_array_expr, $context);

        $object_type = $statements_analyzer->node_data->getType($root_array_expr->var);

        if ($object_type !== null) {
            // the node of the array after the assignment (see taintArrayAssignment())
            $array_node = DataFlowNode::getForAssignment(
                $root_var_id ?? 'assignment',
                new CodeLocation($statements_analyzer, $root_array_expr),
            );

            DynamicPropertyTaints::taintAssignment(
                $statements_analyzer,
                $root_array_expr,
                $root_array_expr->name,
                $object_type,
                null,
                $root_type->addParentNodes([$array_node->id => $array_node]),
                $context,
                is_indirect: true,
            );
        }

        return true;
    }

    /**
     * The property holding the written array may be one of an object another variable holds (`$other->p['k'] = 1`
     * where `$other` may be `$this`): its items on the way to the written one hold what they held or what they hold
     * after the write, and the others the write may overwrite aren't known any more
     *
     * @param list<array{string, Union}|null> $written_offsets see removeAliasedOffsets()
     */
    private static function addItemsToPossibleAliases(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $root_var,
        ?string $root_var_id,
        array $written_offsets,
    ): void {
        if ($root_var_id === null || !$root_var instanceof PhpParser\Node\Expr\PropertyFetch) {
            return;
        }

        foreach (InstancePropertyAssignmentAnalyzer::getPossibleAliases(
            $statements_analyzer,
            $context,
            $root_var_id,
        ) as $alias_id => $_) {
            $types_before_write = $context->vars_in_scope;

            self::removeAliasedOffsets($statements_analyzer->codebase, $context, $alias_id, $written_offsets);

            $item = '';

            foreach ($written_offsets as $written_offset) {
                // an appended item is a new one
                if ($written_offset === null) {
                    break;
                }

                $item .= $written_offset[0];
                $type_before_write = $types_before_write[$alias_id . $item] ?? null;
                $written_type = $context->vars_in_scope[$root_var_id . $item] ?? null;

                if ($type_before_write === null) {
                    continue;
                }

                if ($written_type === null) {
                    $context->remove($alias_id . $item, false);
                } else {
                    InstancePropertyAssignmentAnalyzer::addTypeToPossibleAlias(
                        $statements_analyzer->codebase,
                        $context,
                        $alias_id . $item,
                        $type_before_write,
                        $written_type,
                        null,
                    );
                }
            }

            $context->removeVarFromConflictingClauses($alias_id . $item);
        }
    }

    /**
     * Whether an offset written on a string can be one: a string takes a write at an integer offset
     * (`$string[0] = 'x'`)
     *
     * @psalm-capabilities read-props
     */
    private static function canBeAStringOffset(
        StatementsAnalyzer $statements_analyzer,
        ?PhpParser\Node\Expr $dim,
    ): bool {
        if ($dim === null) {
            return false;
        }

        $offset_type = $statements_analyzer->node_data->getType($dim);

        if ($offset_type === null) {
            return true;
        }

        foreach ($offset_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TInt
                || $atomic_type instanceof TMixed
                || $atomic_type instanceof TArrayKey
                || $atomic_type instanceof TNumeric
                || ($atomic_type instanceof TString
                    && !($atomic_type instanceof TLiteralString && !is_numeric($atomic_type->value)))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     * @param array<int, bool> $existing_offsets
     * @param array<int, Union> $parent_types
     * @param list<string> $var_id_additions
     * @param (Closure(Union): ?Union)|null $write_below
     * @param-out (Closure(Union): ?Union)|null $write_below
     * @param non-falsy-string|null $root_var_id
     */
    private static function updateParentTypes(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        array $child_stmts,
        array $existing_offsets,
        array $parent_types,
        ?string $root_var_id,
        Union &$root_type,
        Union &$current_type,
        ?PhpParser\Node\Expr &$current_dim,
        array $var_id_additions,
        ?Closure &$write_below,
    ): void {
        $written_child_stmt = array_shift($child_stmts);
        $previous_child_stmt = null;
        // a string item holds a write whose offset is the last one and can be an int (`$a[$k][0] = 'x'`)
        $is_string_offset_write = self::canBeAStringOffset($statements_analyzer, $written_child_stmt->dim);
        $level = 0;

        // an item that may be missing becomes an array holding only what is written under it, and so do the items
        // below it under keys written in the code; an item under a variable, several keys or a computed one is taken
        // as one of an array that exists, as the key may come from it (`foreach ($a['k'] ?? [] as $i =>`)
        $items_may_be_missing = [];
        $item_above_may_be_missing = false;
        $can_write_character = $is_string_offset_write;
        for ($i = count($child_stmts) - 1; $i >= 0; $i--) {
            $key_values = self::getDimKeyValues($statements_analyzer, $child_stmts[$i]->dim);

            if ($can_write_character) {
                $parent_type = $parent_types[spl_object_id($child_stmts[$i])];
                $parent = $parent_type->isSingleAtomic() ? $parent_type->getSingleAtomic() : null;
                $can_write_character = $parent instanceof TKeyedArray && $key_values !== [] && array_all(
                    $key_values,
                    static fn(TLiteralInt|TLiteralString $key): bool => isset($parent->properties[$key->value])
                        && !$parent->properties[$key->value]->possibly_undefined,
                );
            }

            $item_above_may_be_missing = self::isKeyWrittenInTheCode($child_stmts[$i]->dim)
                && count($key_values) === 1
                && ($item_above_may_be_missing
                    || ($statements_analyzer->node_data->getType($child_stmts[$i])->possibly_undefined ?? false));
            $items_may_be_missing[$i] = $item_above_may_be_missing;
        }

        // only update as many child stmts are we were able to process above
        foreach ($child_stmts as $i => $child_stmt) {
            $child_stmt_type = $statements_analyzer->node_data->getType($child_stmt);

            if (!$child_stmt_type) {
                throw new InvalidArgumentException('Should never get here');
            }

            $child_stmt_type = self::withoutNullThatCannotBeWritten(
                $statements_analyzer,
                $child_stmt_type,
                $current_dim,
            );

            $is_nested = $previous_child_stmt !== null;
            $holds_nested_write = $is_nested && !($level === 1 && $is_string_offset_write);
            $offset_existed = $existing_offsets[spl_object_id($previous_child_stmt ?? $written_child_stmt)] ?? false;
            $write_character = !$is_nested && $can_write_character && !$items_may_be_missing[$i];
            $new_child_type = self::writeItemOfChild(
                $statements_analyzer,
                $codebase,
                $child_stmt,
                $child_stmt_type,
                $current_type,
                $current_dim,
                $is_nested,
                $holds_nested_write,
                $offset_existed,
                $write_below,
                $context,
                $root_var_id !== null && $current_dim ? $root_var_id . implode('', $var_id_additions) : null,
                $root_var_id . implode('', array_slice($var_id_additions, 0, -1)),
                $items_may_be_missing[$i],
                $write_character,
            );

            $written_keys = self::getDimKeyValues($statements_analyzer, $current_dim);
            $writes_string_offset = !$is_nested && $written_keys !== [] && self::getStringOffsets($written_keys) !== [];
            $item_exists = $writes_string_offset
                && (($existing_offsets[spl_object_id($child_stmt)] ?? false)
                    || self::isExistingIteratedKey($statements_analyzer, $context, $child_stmt));

            // the same write, for the item of one key when the array is written under one of several keys
            $write_below = static function (Union $item_type) use (
                $statements_analyzer,
                $codebase,
                $child_stmt,
                $current_type,
                $current_dim,
                $is_nested,
                $holds_nested_write,
                $offset_existed,
                $context,
                $write_character,
                $written_keys,
                $writes_string_offset,
                $item_exists,
            ): ?Union {
                if ($item_exists && $item_type->isNever()) {
                    return null;
                }

                $holds_string = $writes_string_offset && $item_type->hasString();
                $item_may_be_missing = $item_type->isNever()
                    || ($holds_string && $item_type->possibly_undefined && !$item_exists);
                $item_type = $item_type->setPossiblyUndefined(false);
                if (!$holds_string) {
                    $item_type = self::getItemTakingTheKeys($item_type, $written_keys);
                }

                if ($item_type === null) {
                    return null;
                }

                $written_item_type = self::writeItemOfChild(
                    $statements_analyzer,
                    $codebase,
                    $child_stmt,
                    $item_type,
                    $current_type,
                    $current_dim,
                    $is_nested,
                    $holds_nested_write,
                    $offset_existed,
                    null,
                    $context,
                    item_may_be_missing: $item_may_be_missing,
                    can_write_character: $write_character,
                );

                if (!$written_item_type->hasNull() && !$written_item_type->possibly_undefined) {
                    return $written_item_type;
                }

                $written_item_type = $written_item_type->getBuilder();
                $written_item_type->removeType('null');
                $written_item_type->possibly_undefined = false;

                return $written_item_type->isUnionEmpty() ? null : $written_item_type->freeze();
            };
            if ($new_child_type->hasNull()
                || $new_child_type->possibly_undefined
                || $new_child_type->possibly_undefined_from_try
                || $new_child_type->possibly_missing_offset
            ) {
                $new_child_type = $new_child_type->getBuilder();
                $new_child_type->removeType('null');
                $new_child_type->possibly_undefined = false;
                $new_child_type->possibly_undefined_from_try = false;
                $new_child_type->possibly_missing_offset = false;
                $new_child_type = $new_child_type->freeze();
            }
            // an object that may be missing is replaced by an array where it is, as one that may be null, unless the
            // key is an object, which an array doesn't take
            $child_stmt_type = self::writeMakesAnArrayOf($child_stmt_type)
                || ($items_may_be_missing[$i]
                    && !($current_dim && $statements_analyzer->node_data->getType($current_dim)?->isObjectType()))
                ? $new_child_type
                : $child_stmt_type->setPossiblyUndefined(false);
            $statements_analyzer->node_data->setType($child_stmt, $child_stmt_type);

            $current_type = $child_stmt_type;
            $current_dim = $child_stmt->dim;
            $previous_child_stmt = $child_stmt;
            ++$level;

            array_pop($var_id_additions);

            $parent_array_var_id = null;

            if ($root_var_id) {
                $extended_var_id = $root_var_id . implode('', $var_id_additions);
                $parent_array_var_id = $root_var_id . implode('', array_slice($var_id_additions, 0, -1));
                $context->vars_in_scope[$extended_var_id] = $child_stmt_type;
                $context->possibly_assigned_var_ids[$extended_var_id] = true;
            }

            if ($statements_analyzer->data_flow_graph) {
                $t_orig = $statements_analyzer->node_data->getType($child_stmt->var);
                $array_type = $t_orig ?? Type::getMixed();
                self::taintArrayAssignment(
                    $statements_analyzer,
                    $child_stmt,
                    $array_type,
                    $new_child_type,
                    $parent_array_var_id,
                    self::getDimKeyValues($statements_analyzer, $child_stmt->dim),
                );
                if ($t_orig) {
                    $statements_analyzer->node_data->setType($child_stmt->var, $array_type);
                }
                if ($parent_array_var_id !== null) {
                    if ($parent_array_var_id === $root_var_id) {
                        $root_type = $array_type;
                    }

                    $context->vars_in_scope[$parent_array_var_id] = $array_type;
                }
            }
        }
    }

    /**
     * Whether the offset is still the current foreach key of this array, directly or through array_keys().
     */
    private static function isExistingIteratedKey(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
    ): bool {
        $loop = $context->loop_scope;
        if ($loop === null || !$stmt->dim instanceof Variable || !is_string($stmt->dim->name)) {
            return false;
        }

        $key_id = '$' . $stmt->dim->name;
        $array_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        while ($loop !== null) {
            if (isset($loop->iteration_var_ids[$key_id])) {
                return $loop->iterated_array_key !== null
                    && $loop->iterated_array_key === [
                        $array_id,
                        $key_id,
                        $context->parent_remove_vars['#keys ' . $array_id] ?? null,
                        $context->parent_remove_vars[$key_id] ?? null,
                    ];
            }
            $loop = $loop->loop_parent_context->loop_scope;
        }

        return false;
    }

    /**
     * An item of a nested write as it is when the keys are written to it: a shape has them. Null when the write is
     * not that of the keys alone (a list, several shapes).
     *
     * @param list<TLiteralInt|TLiteralString> $key_values
     * @psalm-capabilities read-props
     */
    private static function getItemTakingTheKeys(Union $item_type, array $key_values): ?Union
    {
        // a key the array may not have holds nothing the write keeps
        if ($item_type->isNever() || $item_type->isNull()) {
            return Type::getNull();
        }

        if ($key_values === []) {
            return $item_type;
        }

        if (!$item_type->isSingleAtomic()) {
            return null;
        }

        $shape = $item_type->getSingleAtomic();

        if (!$shape instanceof TKeyedArray
            || $shape->is_list
            || $shape->fallback_params !== null
            || $shape->disjoint_shapes !== null
        ) {
            return null;
        }

        $properties = $shape->properties;

        foreach ($key_values as $key_value) {
            $properties[$key_value->value] ??= new Union([new TNever()], ['possibly_undefined' => true]);
        }

        return $item_type->setTypes([$shape->setProperties($properties)]);
    }

    /**
     * The type of an array of a nested write after the write under $current_dim of what is written below it
     *
     * @param (Closure(Union): ?Union)|null $write_below
     * @param ?string $item_var_id the item whose key is written under, held by the array $array_var_id: $context
     *     remembers the array before the writes under it. Null for the write to an item of one key that $write_below
     *     gives.
     */
    private static function writeItemOfChild(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\ArrayDimFetch $child_stmt,
        Union $child_stmt_type,
        Union $current_type,
        ?PhpParser\Node\Expr $current_dim,
        bool $is_nested,
        bool $holds_nested_write,
        bool $offset_existed,
        ?Closure $write_below,
        Context $context,
        ?string $item_var_id = null,
        ?string $array_var_id = null,
        bool $item_may_be_missing = false,
        bool $can_write_character = false,
    ): Union {
        $key_values = self::getDimKeyValues($statements_analyzer, $current_dim);

        if ($key_values !== []) {
            return self::updateTypeWithKeyValues(
                $codebase,
                $child_stmt_type,
                $current_type,
                $key_values,
                $write_below,
                $item_may_be_missing,
            );
        }

        $written_key_type = $current_dim ? $statements_analyzer->node_data->getType($current_dim) : null;

        if ($can_write_character) {
            $string_type = self::writeCharacterAtAnUnknownOffset($child_stmt_type, $current_type, $written_key_type);
            if ($string_type !== null) {
                return $string_type;
            }
        }

        $array_before_item_writes = self::getArrayBeforeItemWrites($context, $item_var_id, $child_stmt_type);
        $array_type = $array_before_item_writes ?? $child_stmt_type;

        if ($array_before_item_writes !== null && $item_var_id !== null) {
            $offset_existed = $offset_existed && !$context->arrays_before_item_writes[$item_var_id][4];
        }

        // the deepest array holds the written value, as the root of a write that is not nested does, and an append
        // writes to an item of its own
        $fills_items = $array_before_item_writes === null && $is_nested && $current_dim !== null;

        $is_existing_offset_of_list = $current_dim && self::isExistingOffsetOfList(
            $statements_analyzer,
            $child_stmt_type,
            $current_dim,
            $array_var_id,
            $offset_existed,
        );

        if ($written_key_type) {
            $written_key_type = $written_key_type->hasMixed()
                ? Type::getArrayKey()
                : ArrayFetchAnalyzer::castOffsetTypeOfAWrite(
                    ArrayFetchAnalyzer::replaceOffsetTypeWithInts($written_key_type),
                );
        }

        $child_shape = $current_dim && !$written_key_type
            ? null
            : self::writeUnknownKeyOfTheRootShape(
                $array_type,
                $written_key_type,
                $current_type,
                $is_existing_offset_of_list,
                $holds_nested_write,
            );

        $item_type = $fills_items
            ? self::keepItemsPossiblyEmpty($array_type, $current_type, $codebase)
            : $current_type;
        $array_assignment_type = !$current_dim || $is_existing_offset_of_list
            ? Type::getNonEmptyList($item_type)
            : new Union([
                new TNonEmptyArray([
                    $written_key_type ?? Type::getArrayKey(),
                    $item_type,
                ]),
            ]);

        if ($child_shape) {
            // an object of the item that takes offset writes takes this one itself; anything else becomes the array or
            // throws
            $new_child_type = $array_type->setTypes([
                ...array_filter(
                    $array_type->getAtomicTypes(),
                    static fn(Atomic $atomic): bool => self::takesOffsetWrites($codebase, $atomic),
                ),
                'array' => $child_shape,
            ]);
        } else {
            $new_child_type = self::withoutDisjointShapesOfAWrite(
                Type::combineArrayWithWrite(
                    $array_type,
                    $array_assignment_type,
                    $codebase,
                    $fills_items,
                ),
                $array_type,
                $array_assignment_type,
            );
        }

        if ($item_may_be_missing || ($array_type->isNullable() && !$array_type->ignore_nullable_issues)) {
            $new_child_type = self::withAnArrayOfTheWrittenOffsetOnly($new_child_type, $array_assignment_type);
        }

        if ($array_before_item_writes === null) {
            $new_child_type = self::gatherItemNodes($statements_analyzer, $child_stmt, $new_child_type);
        }

        self::rememberArrayBeforeItemWrites(
            $context,
            $item_var_id,
            $array_var_id,
            $array_type,
            $new_child_type,
            !$offset_existed,
        );

        return $new_child_type;
    }

    /**
     * The type of an array written under a key that isn't literal, which may also have been missing or null: such an
     * array becomes one holding only the written offset
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private static function withAnArrayOfTheWrittenOffsetOnly(Union $written_type, Union $array_assignment_type): Union
    {
        $holds_any_key = false;
        $types = [];

        foreach ($written_type->getAtomicTypes() as $atomic) {
            // a shape that takes the written key in its other keys holds that array once its keys may be missing
            if ($atomic instanceof TKeyedArray && !$atomic->is_list && $atomic->fallback_params !== null) {
                $holds_any_key = true;
                $atomic = $atomic->setProperties(array_map(
                    static fn(Union $property): Union => $property->setPossiblyUndefined(true),
                    $atomic->properties,
                ));
            }

            $types[] = $atomic;
        }

        $written_type = $written_type->setTypes($types);

        return $holds_any_key ? $written_type : Type::combineUnionTypes($written_type, $array_assignment_type);
    }

    /**
     * @return Union|null the type of the key, null when it can't be analyzed
     */
    private static function analyzeDim(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $dim,
        Context $context,
    ): ?Union {
        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;
        $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $dim, $context);
        $context->inside_general_use = $was_inside_general_use;

        if (!$analyzed) {
            return null;
        }

        // an expression that was reported (a property an interface can't have, a method that doesn't exist) gives no
        // type: the key is of any type, and what is written under it is still written
        return $statements_analyzer->node_data->getType($dim) ?? Type::getMixed();
    }

    private static function markExternalReferenceAsUsed(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ?string $root_var_id,
        PhpParser\Node\Expr $root_var,
    ): void {
        if ($statements_analyzer->data_flow_graph
            && $root_var_id !== null
            && isset($context->references_to_external_scope[$root_var_id])
            && $root_var instanceof Variable && is_string($root_var->name)
            && $root_var_id === '$' . $root_var->name
        ) {
            // Array is a reference to an external scope, mark it as used
            $statements_analyzer->data_flow_graph->addPath(
                DataFlowNode::getForAssignment(
                    $root_var_id,
                    new CodeLocation($statements_analyzer, $root_var),
                ),
                DataFlowNode::getForVariableUse(),
                'variable-use',
            );
        }
    }

    /**
     * Writing to an offset that is known to exist, with an int key, or under a key taken from the list, leaves a list
     * a list.
     *
     * @psalm-capabilities read-props
     */
    private static function isExistingOffsetOfList(
        StatementsAnalyzer $statements_analyzer,
        Union $array_type,
        PhpParser\Node\Expr $dim,
        ?string $array_var_id,
        bool $offset_existed,
    ): bool {
        $key_type = $statements_analyzer->node_data->getType($dim);

        return $array_type->hasList()
            && (($offset_existed && $key_type?->isInt() === true) || self::isKeyOfList($key_type, $array_var_id));
    }

    /**
     * Whether a write nested in the item of $root_dim_fetch may add an item to the root list: it doesn't under a key of
     * the list, or under a key the list has for sure
     *
     * @psalm-capabilities read-props
     */
    private static function mayAddAnItem(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $root_dim_fetch,
        Union $root_type,
        string $root_var_id,
    ): bool {
        $key_type = $root_dim_fetch->dim ? $statements_analyzer->node_data->getType($root_dim_fetch->dim) : null;

        if ($key_type === null) {
            return true;
        }

        if (self::isKeyOfList($key_type, $root_var_id)) {
            return false;
        }

        $key = $key_type->isSingleIntLiteral() ? $key_type->getSingleIntLiteral()->value : null;

        return $key === null
            || !array_all(
                $root_type->getAtomicTypes(),
                static fn(Atomic $root_atomic_type): bool => $root_atomic_type instanceof TKeyedArray
                    && isset($root_atomic_type->properties[$key])
                    && !$root_atomic_type->properties[$key]->possibly_undefined,
            );
    }

    /**
     * Whether the key was taken from the list (by a foreach over it, array_key_last()...), which has not lost it since
     *
     * @psalm-pure
     */
    private static function isKeyOfList(?Union $key_type, ?string $list_var_id): bool
    {
        if ($key_type === null || $list_var_id === null || !$key_type->isSingleAtomic()) {
            return false;
        }

        $key_atomic_type = $key_type->getSingleAtomic();

        return $key_atomic_type instanceof TIntRange
            && $key_atomic_type->dependent_list_key === $list_var_id
            && $key_atomic_type->isPositiveOrZero();
    }

    /**
     * Whether the key is the count of the list (see CountReturnTypeProvider), which has not changed since. The count
     * of a list with a known number of items is a literal one, and a list without more items (`list{0: int, 1?: int}`)
     * is left to the write under a key whose value isn't known.
     *
     * @psalm-pure
     */
    private static function isCountOfList(?Union $key_type, ?string $list_var_id, Union $array_type): bool
    {
        if ($key_type === null || $list_var_id === null || !$key_type->isSingleAtomic()) {
            return false;
        }

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TKeyedArray
                || !$atomic_type->is_list
                || $atomic_type->fallback_params === null
            ) {
                return false;
            }
        }

        $key_atomic_type = $key_type->getSingleAtomic();

        return $key_atomic_type instanceof TIntRange && $key_atomic_type->dependent_list_count === $list_var_id;
    }

    /**
     * Forgets what is known about the offsets of an array that the write may overwrite. A known offset at some
     * depth may be overwritten when, at every depth down to it, its key and the written one may be the same: they
     * are equal, or their types may hold the same key. What is under the written offset is overwritten with it. An
     * appended offset is a new one, so no known offset is under it, but a known offset it may be appended to grows.
     *
     * @param list<array{string, Union}|null> $written_offsets each written key with the keys it may write to (see
     *     getArrayKeysOfOffsetType()), with the offsets of a string it may write to when what it is written to may
     *     not be an array, null for an appended one
     * @param (Closure(Union, non-empty-list<Union>): Union)|null $update_aliased_container
     */
    private static function removeAliasedOffsets(
        Codebase $codebase,
        Context $context,
        string $root_var_id,
        array $written_offsets,
        ?Closure $update_aliased_container = null,
    ): void {
        $key_types = [];
        $vars_in_scope = $context->vars_in_scope;
        $offset_prefix = $root_var_id . '[';
        $nested_offset_prefix = '[' . $offset_prefix;
        $written_literal_keys = [];
        $literal_keys = [];
        $is_unset = $update_aliased_container !== null;
        $excluded_string_keys = $is_unset ? self::getExcludedStringKeys($context) : [];

        $known_ids = $vars_in_scope + $context->list_key_bound_lists;

        if ($is_unset) {
            $known_ids += $context->references_possibly_bound_to;
        }

        // a clause may be all that is known of an offset
        foreach ($context->clauses as $clause) {
            $known_ids += $clause->possibilities;
        }

        foreach ($known_ids as $var_id => $_) {
            if (!str_starts_with($var_id, $offset_prefix)) {
                $offset_position = strpos($var_id, $nested_offset_prefix);

                // the written item may be the offset of another array's item (`$b[$a['k']]`)
                while ($offset_position !== false) {
                    if (self::mayBeWritten(
                        $codebase,
                        $context,
                        $var_id,
                        $offset_position + 1,
                        $offset_position + strlen($offset_prefix),
                        $written_offsets,
                        $excluded_string_keys,
                    )) {
                        $context->releaseKeysBoundToList($var_id);
                        // A changed key forgets which item the expression names. The item itself can still exist.
                        $context->remove($var_id, false, keep_references_possibly_bound: $is_unset);
                        $context->removeVarFromConflictingClauses($var_id);

                        break;
                    }

                    $offset_position = strpos($var_id, $nested_offset_prefix, $offset_position + 1);
                }

                continue;
            }

            $position = strlen($root_var_id);
            $array_position = $position;
            $is_written_path = true;
            $is_under_written_offset = true;
            $reference_may_survive = false;

            foreach ($written_offsets as $depth => $written_offset) {
                if ($written_offset === null) {
                    $key = self::getKeyAt($var_id, $position);

                    if ($key !== null) {
                        $offset_type = $vars_in_scope[substr($var_id, 0, $position + strlen($key))] ?? null;
                        $key_types[$key] ??= self::getArrayKeysOfOffsetType(
                            self::getTypeOfOffset($context, substr($key, 1, -1)),
                        );

                        // the appended int key may be an offset that !isset() left possibly undefined: its null is
                        // not a value
                        if ($offset_type?->isNull() === true
                            && $offset_type->possibly_undefined
                            && $key_types[$key]->hasInt()
                        ) {
                            $is_written_path = false;

                            break;
                        }
                    }

                    if ($is_written_path || $position < strlen($var_id)) {
                        continue 2;
                    }

                    break;
                }

                [$written_key, $written_key_type] = $written_offset;
                $key = self::getKeyAt($var_id, $position);

                if ($key === null) {
                    if (!$is_written_path
                        && $update_aliased_container !== null
                        && $position === strlen($var_id)
                        && isset($vars_in_scope[$var_id])
                    ) {
                        // Unsetting a nested item can change its container's shape without removing the container.
                        $path = [$written_key_type, ...array_column(array_slice($written_offsets, $depth + 1), 1)];
                        $container_type = $update_aliased_container($vars_in_scope[$var_id], $path);
                        $context->vars_in_scope[$var_id] = $container_type;
                        $context->releaseKeysBoundToList($var_id);
                        $context->removeVarFromConflictingClauses($var_id, $container_type);
                        continue 2;
                    }

                    $is_under_written_offset = false;
                    break;
                }

                if ($key !== $written_key) {
                    $written_literal_key = $written_literal_keys[$depth]
                        ??= self::getOnlyLiteralKey($written_key_type) ?? false;

                    if ($written_literal_key !== false) {
                        $literal_key = $literal_keys[$key]
                            ??= self::getLiteralKeyOfOffset(substr($key, 1, -1))
                                ?? self::getClassNameOfOffset(substr($key, 1, -1))
                                ?? false;

                        // two different literal keys never alias, which spares comparing their types
                        if ($literal_key !== false && $literal_key !== $written_literal_key) {
                            continue 2;
                        }

                        if (is_string($written_literal_key)
                            && isset($excluded_string_keys[substr($key, 1, -1)][$written_literal_key])
                            && ($vars_in_scope[substr($var_id, 0, $position)] ?? null)?->isArray()
                        ) {
                            continue 2;
                        }
                    }

                    $key_types[$key] ??= self::getArrayKeysOfOffsetType(
                        self::getTypeOfOffset($context, substr($key, 1, -1)),
                    );

                    if (!UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        $written_key_type,
                        $key_types[$key],
                    )) {
                        continue 2;
                    }

                    $is_written_path = false;
                    $reference_may_survive = $reference_may_survive
                        || ($is_unset && ($written_literal_key === false
                            || self::getOnlyLiteralKey($key_types[$key]) !== $written_literal_key));
                }

                $array_position = $position;
                $position += strlen($key);
            }

            if (!$is_written_path || ($is_under_written_offset && $position < strlen($var_id))) {
                $context->releaseKeysBoundToList($var_id);
                $context->remove($var_id, false, keep_references_possibly_bound: $reference_may_survive);
                $context->removeVarFromConflictingClauses($var_id);
            } elseif ($is_under_written_offset
                && ($vars_in_scope[substr($var_id, 0, $array_position)] ?? null)?->hasObjectType()
            ) {
                // what offsetGet() of an object returns after its offsetSet() isn't known, but it isn't the old value
                // anymore; unlike an unset item, it stays possibly set
                $context->remove($var_id, false);
                $context->removeVarFromConflictingClauses($var_id);
                $context->vars_possibly_in_scope[$var_id] = true;
            }
        }
    }

    /**
     * Forgets the offsets (see removeAliasedOffsets()) of what is bound by reference to the arrays the written item is
     * in: `$d['l']['k'] = 1` writes `$r['k']` with `$r = &$d['l']`
     *
     * @param list<string> $var_id_additions
     * @param list<array{string, Union}|null> $written_offsets
     * @param (Closure(Union, non-empty-list<Union>): Union)|null $update_aliased_container
     */
    private static function removeOffsetsOfBoundArrays(
        Codebase $codebase,
        Context $context,
        string $array_id,
        array $var_id_additions,
        array $written_offsets,
        ?Closure $update_aliased_container = null,
    ): void {
        foreach ($var_id_additions as $depth => $var_id_addition) {
            foreach ($context->getVarsBoundTo($array_id) as $bound_var_id) {
                self::removeAliasedOffsets(
                    $codebase,
                    $context,
                    $bound_var_id,
                    array_slice($written_offsets, $depth),
                    $update_aliased_container,
                );
            }

            $array_id .= $var_id_addition;
        }
    }

    /**
     * Whether a write under $written_offsets (see removeAliasedOffsets()) may change the item whose keys start at
     * $position in $var_id
     *
     * @param list<array{string, Union}|null> $written_offsets
     * @param array<string, array<array-key, true>> $excluded_string_keys
     */
    private static function mayBeWritten(
        Codebase $codebase,
        Context $context,
        string $var_id,
        int $array_start,
        int $position,
        array $written_offsets,
        array $excluded_string_keys,
    ): bool {
        foreach ($written_offsets as $written_offset) {
            $key = self::getKeyAt($var_id, $position);

            if ($key === null) {
                return true;
            }

            // an append creates an item
            if ($written_offset === null) {
                return false;
            }

            if ($key !== $written_offset[0]) {
                $offset_id = substr($key, 1, -1);

                if (isset($excluded_string_keys[$offset_id])) {
                    $written_literal_key = self::getOnlyLiteralKey($written_offset[1]);
                    $array_id = substr($var_id, $array_start, $position - $array_start);

                    if (is_string($written_literal_key)
                        && isset($excluded_string_keys[$offset_id][$written_literal_key])
                        && ($context->vars_in_scope[$array_id] ?? null)?->isArray()
                    ) {
                        return false;
                    }
                }

                if (!UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $written_offset[1],
                    self::getArrayKeysOfOffsetType(self::getTypeOfOffset($context, $offset_id)),
                )) {
                    return false;
                }
            }

            $position += strlen($key);
        }

        return true;
    }

    /**
     * An inequality can exclude a nonempty string key that PHP keeps as a string.
     * Integer keys and the empty string can also come from coerced values.
     *
     * @return array<string, array<array-key, true>>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getExcludedStringKeys(Context $context): array
    {
        $excluded = [];

        foreach (Algebra::getTruthsFromFormula($context->clauses) as $offset_id => $clauses) {
            if (!ExpressionIdentifier::isPlainVarId($offset_id)) {
                continue;
            }

            foreach ($clauses as $assertions) {
                $assertion = $assertions[0] ?? null;

                if (count($assertions) === 1
                    && ($assertion instanceof IsNotLooselyEqual
                        || ($assertion instanceof IsNotIdentical && !$assertion->of_operands))
                    && $assertion->comparand === null
                    && $assertion->type instanceof TLiteralString
                    && $assertion->type->value !== ''
                    && ArrayAnalyzer::getLiteralArrayKeyInt($assertion->type->value) === false
                ) {
                    $excluded[$offset_id][$assertion->type->value] = true;
                }
            }
        }

        return $excluded;
    }

    /**
     * The key a written offset is when it can only be one literal, null otherwise
     *
     * @psalm-pure
     */
    public static function getOnlyLiteralKey(Union $written_key_type): int|string|null
    {
        // not isSingle(): that takes several literals of one kind for a single type
        $written_atomics = $written_key_type->getAtomicTypes();

        if (count($written_atomics) !== 1) {
            return null;
        }

        $written_atomic = reset($written_atomics);

        if ($written_atomic instanceof TLiteralInt) {
            return $written_atomic->value;
        }

        if ($written_atomic instanceof TLiteralString) {
            $int_key = ArrayAnalyzer::getLiteralArrayKeyInt($written_atomic->value);

            return $int_key === false ? $written_atomic->value : $int_key;
        }

        return null;
    }

    /**
     * The type of the offset of a var id (`'k'`, `0`, `$k`), array-key when it isn't known
     */
    public static function getTypeOfOffset(Context $context, string $offset): Union
    {
        $key = self::getLiteralKeyOfOffset($offset);

        if ($key !== null) {
            return is_int($key) ? Type::getInt(false, $key) : Type::getString($key);
        }

        $class_name = self::getClassNameOfOffset($offset);

        if ($class_name !== null) {
            return new Union([new TLiteralClassString($class_name)]);
        }

        return $context->vars_in_scope[$offset] ?? Type::getArrayKey();
    }

    /**
     * The keys an offset of this type writes to, an int for a string that may be a decimal integer, any key for an
     * offset that isn't a scalar
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getArrayKeysOfOffsetType(Union $offset_type): Union
    {
        $atomic_types = self::getAtomicTypesOfBounds($offset_type);

        foreach ($atomic_types as $atomic_type) {
            if (!$atomic_type instanceof TInt
                && !$atomic_type instanceof TString
                && !$atomic_type instanceof TBool
                && !$atomic_type instanceof TFloat
                && !$atomic_type instanceof TNull
            ) {
                return Type::getArrayKey();
            }
        }

        $key_type = ArrayFetchAnalyzer::castOffsetTypeOfAWrite(
            ArrayFetchAnalyzer::replaceOffsetTypeWithInts(new Union($atomic_types)),
        );

        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TString && !$atomic_type instanceof TLiteralString) {
                return Type::combineUnionTypes($key_type, Type::getInt());
            }
        }

        return $key_type;
    }

    /**
     * The atomic types of a type with each template param replaced by those of its bound
     *
     * @return non-empty-list<Atomic>
     * @psalm-pure
     */
    private static function getAtomicTypesOfBounds(Union $type): array
    {
        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...self::getAtomicTypesOfBounds($atomic_type->as)];
            } else {
                $atomic_types[] = $atomic_type;
            }
        }

        return $atomic_types;
    }

    /**
     * Whether a write to an offset of the type writes to an array: the type is one, or null or false that the write
     * makes one
     *
     * @psalm-pure
     */
    private static function isArrayOnWrite(Union $type): bool
    {
        return array_all(
            self::getAtomicTypesOfBounds($type),
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TArray
                || $atomic_type instanceof TKeyedArray
                || $atomic_type instanceof TClassStringMap
                || $atomic_type instanceof TNull
                || $atomic_type instanceof TFalse
                || $atomic_type instanceof TNever,
        );
    }

    /**
     * The offsets of a string the key may write to: a negative int offset counts from its end, so it may be any
     * non-negative one, and a non-negative one any negative one
     *
     * @psalm-pure
     */
    private static function getStringOffsetsOfKeyType(Union $key_type): Union
    {
        $atomic_types = $key_type->getAtomicTypes();

        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralInt) {
                $offsets = $atomic_type->value < 0 ? new TIntRange(0, null) : new TIntRange(null, -1);
            } elseif ($atomic_type instanceof TInt) {
                $offsets = new TInt();
            } else {
                continue;
            }

            // not combined: the range would take in the literal, and the offsets between them
            $atomic_types[$offsets->getKey()] = $offsets;
        }

        return new Union($atomic_types);
    }

    /**
     * Returns the bracketed key of a var id that starts at the given position, null if no key starts there.
     *
     * @psalm-pure
     */
    private static function getKeyAt(string $var_id, int $position): ?string
    {
        if (substr($var_id, $position, 1) !== '[') {
            return null;
        }

        $length = strlen($var_id);

        // most keys are a literal, a variable or a quoted string without an escape: no need to walk them as the loop
        // below does, which reads the same syntax
        if (substr($var_id, $position + 1, 1) === "'") {
            $end = $position + 2 + strcspn($var_id, "'\\", $position + 2);

            if ($end + 1 < $length && $var_id[$end] === "'" && $var_id[$end + 1] === ']') {
                return substr($var_id, $position, $end - $position + 2);
            }
        } else {
            $end = $position + 1 + strcspn($var_id, "[]'", $position + 1);

            if ($end < $length && $var_id[$end] === ']') {
                return substr($var_id, $position, $end - $position + 1);
            }
        }

        $depth = 0;

        for ($i = $position; $i < $length; $i++) {
            if ($var_id[$i] === "'") {
                // a string literal ends at the first quote that isn't escaped
                for ($i++; $i < $length && $var_id[$i] !== "'"; $i++) {
                    if ($var_id[$i] === '\\') {
                        $i++;
                    }
                }

                if ($i >= $length) {
                    return null;
                }
            } elseif ($var_id[$i] === '[') {
                $depth++;
            } elseif ($var_id[$i] === ']') {
                $depth--;

                if ($depth === 0) {
                    return substr($var_id, $position, $i - $position + 1);
                }
            }
        }

        return null;
    }

    /**
     * The arrays holding the item $expr have its new type once a foreach by reference over it wrote its items. Unlike
     * an assignment, it adds no key to them.
     */
    public static function updateArraysHoldingItemWrittenByRef(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Union $item_type,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $class_name = $statements_analyzer->getFQCLN();
        $location = new CodeLocation($statements_analyzer, $expr);
        $item_var_id = ExpressionIdentifier::getExtendedVarId($expr, $class_name, $statements_analyzer);
        $written_offsets = [];

        while (true) {
            $is_in_scope = $item_var_id !== null && isset($context->vars_in_scope[$item_var_id]);

            if ($is_in_scope) {
                $context->writeToReferencesPossiblyBound($item_var_id, $item_type, $codebase);
                self::updateArraysHoldingBoundItem($statements_analyzer, $context, $item_var_id, $location);
            }

            if (!$expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                break;
            }

            $dim_type = $expr->dim ? $statements_analyzer->node_data->getType($expr->dim) : null;
            $array_var_id = ExpressionIdentifier::getExtendedVarId(
                $expr->var,
                // in a trait, the class using it (see StaticPropertyFetchAnalyzer)
                $expr->var instanceof PhpParser\Node\Expr\StaticPropertyFetch
                    ? $context->self ?? $class_name
                    : $class_name,
                $statements_analyzer,
            );
            $array_type = ($array_var_id === null ? null : $context->vars_in_scope[$array_var_id] ?? null)
                ?? $statements_analyzer->node_data->getType($expr->var);

            if ($dim_type === null || $array_type === null) {
                return;
            }

            $key_type = self::getArrayKeysOfOffsetType($dim_type);
            $literal_keys = array_map(
                static fn(TLiteralInt|TLiteralString $key_value): int|string => $key_value->value,
                self::getLiteralKeyValues($key_type),
            );
            $keys = $literal_keys !== []
                ? $literal_keys
                : self::getItemKeysOfType($codebase, $array_type, $key_type);
            $holds_item = false;

            foreach ($keys as $key) {
                $new_array_type = self::addToItemsUnderKeys(
                    $array_type,
                    [$key],
                    $item_type->setParentNodes([]),
                    $codebase,
                    // what is no longer in scope was changed by the loop, or has a computed key
                    $is_in_scope && count($literal_keys) === 1,
                );

                if ($new_array_type !== null) {
                    $array_type = $new_array_type;
                    $holds_item = true;
                }
            }

            // an object is still the one the array holds
            if (!$holds_item) {
                return;
            }

            $written_offsets = [
                [self::getArrayAssignmentOffsetType($statements_analyzer, $expr, $dim_type)[1], $key_type],
                ...$written_offsets,
            ];

            if ($array_var_id !== null && isset($context->vars_in_scope[$array_var_id])) {
                $context->vars_in_scope[$array_var_id] = $array_type;
                self::removeAliasedOffsets($codebase, $context, $array_var_id, $written_offsets);
            }

            $item_var_id = $array_var_id;
            $item_type = $array_type;
            $expr = $expr->var;
        }
    }

    /**
     * The keys (see addToItemsUnderKeys()) of the items of the array that a key of the type can be
     *
     * @return list<int|string|array<int|string, true>>
     */
    private static function getItemKeysOfType(Codebase $codebase, Union $array_type, Union $key_type): array
    {
        $keys = [];
        $may_be_unlisted = false;

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TKeyedArray) {
                $may_be_unlisted = true;
                continue;
            }

            foreach ($atomic_type->properties as $key => $_) {
                if (UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $key_type,
                    is_int($key) ? Type::getInt(false, $key) : Type::getString($key),
                )) {
                    $keys[$key] = true;
                }
            }

            $may_be_unlisted = $may_be_unlisted
                || ($atomic_type->fallback_params !== null
                    && UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        $key_type,
                        $atomic_type->fallback_params[0],
                    ));
        }

        return $may_be_unlisted ? [$keys] : array_keys($keys);
    }

    /**
     * Taints the arrays holding the item $stmt with what is written into it by reference: returns what holds the
     * outermost of them, and its type
     *
     * @return array{PhpParser\Node\Expr, Union}
     */
    public static function taintArraysHoldingItem(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union $item_type,
        Context $context,
    ): array {
        $expr = $stmt;

        while ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $array_var_id = ExpressionIdentifier::getExtendedVarId(
                $expr->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
            $array_type = ($array_var_id === null ? null : $context->vars_in_scope[$array_var_id] ?? null)
                ?? $statements_analyzer->node_data->getType($expr->var)
                ?? Type::getMixed();

            self::taintArrayAssignment(
                $statements_analyzer,
                $expr,
                $array_type,
                $item_type,
                $array_var_id,
                self::getDimKeyValues($statements_analyzer, $expr->dim),
            );

            if ($array_var_id !== null && isset($context->vars_in_scope[$array_var_id])) {
                $context->vars_in_scope[$array_var_id] = $array_type;
            }

            $item_type = $array_type;
            $expr = $expr->var;
        }

        return [$expr, $item_type];
    }

    /**
     * Taints the assignment of $assignment_type to $child_stmt, the innermost dim of a nested array assignment
     * (see taintArrayAssignment()), under $offset_type if known
     */
    private static function taintNestedArrayAssignment(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $child_stmt,
        Union &$array_type,
        Union $assignment_type,
        TLiteralInt|TLiteralString|null $offset_type,
        ?PhpParser\Node\Expr $assign_value,
        Context $assignment_context,
        bool $keeps_item,
    ): void {
        self::taintArrayAssignment(
            $statements_analyzer,
            $child_stmt,
            $array_type,
            $assignment_type,
            ExpressionIdentifier::getExtendedVarId(
                $child_stmt->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            ),
            $offset_type !== null ? [$offset_type] : self::getDimKeyValues($statements_analyzer, $child_stmt->dim),
            $assign_value,
            $assignment_context,
            $keeps_item && !self::isHeldByAnArrayCopiedWhole($statements_analyzer, $child_stmt->var),
        );
    }

    /**
     * Whether one of the arrays holding the array $item, which a nested write writes to, is copied with what it held
     * under all its keys (see getCopyPathType()): it then keeps what $item held, under the keys of $item only
     */
    private static function isHeldByAnArrayCopiedWhole(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $item,
    ): bool {
        while ($item instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $array_type = $statements_analyzer->node_data->getType($item->var);

            if ($array_type
                && self::getCopyPathType($array_type, self::getDimKeyValues($statements_analyzer, $item->dim)) === '='
            ) {
                return true;
            }

            $item = $item->var;
        }

        return false;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isKeyWrittenInTheCode(?PhpParser\Node\Expr $dim): bool
    {
        if ($dim instanceof PhpParser\Node\Expr\UnaryMinus || $dim instanceof PhpParser\Node\Expr\UnaryPlus) {
            $dim = $dim->expr;
        }

        return $dim instanceof PhpParser\Node\Scalar\String_
            || $dim instanceof PhpParser\Node\Scalar\Int_
            || $dim instanceof PhpParser\Node\Expr\ConstFetch
            || $dim instanceof PhpParser\Node\Expr\ClassConstFetch;
    }

    /**
     * The literal keys dim $dim can be: none if there is no dim (an append) or they aren't known
     *
     * @return list<TLiteralInt|TLiteralString>
     */
    private static function getDimKeyValues(
        StatementsAnalyzer $statements_analyzer,
        ?PhpParser\Node\Expr $dim,
    ): array {
        $key_values = [];

        if ($dim === null) {
            return $key_values;
        }

        if ($dim instanceof PhpParser\Node\Scalar\String_) {
            $value_type = Type::getAtomicStringFromLiteral($dim->value);
            if ($value_type instanceof TLiteralString) {
                $key_values[] = $value_type;
            }
        } elseif ($dim instanceof PhpParser\Node\Scalar\Int_) {
            $key_values[] = new TLiteralInt($dim->value);
        } else {
            $key_type = $statements_analyzer->node_data->getType($dim);

            if ($key_type) {
                $key_values = self::getLiteralKeyValues($key_type);
            }
        }

        return $key_values;
    }

    /**
     * The key written, if it is a literal the code names, the offset inside the id of the item, and whether that offset
     * names this item: a type (`[int]`) stands for the key otherwise
     *
     * @return array{TLiteralInt|TLiteralString|null, string, bool}
     */
    public static function getArrayAssignmentOffsetType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $child_stmt,
        Union $child_stmt_dim_type,
    ): array {
        $dim = $child_stmt->dim;
        $offset_type = null;

        if ($dim instanceof PhpParser\Node\Scalar\String_) {
            $offset_type = Type::getAtomicStringFromLiteral($dim->value);

            if (!$offset_type instanceof TLiteralString) {
                return [null, '[string]', false];
            }
        } elseif ($dim instanceof PhpParser\Node\Scalar\Int_) {
            $offset_type = new TLiteralInt($dim->value);
        } elseif (!$dim instanceof PhpParser\Node\Expr\Variable
            && !$dim instanceof PhpParser\Node\Expr\PropertyFetch
            && !$dim instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            if ($child_stmt_dim_type->isSingleStringLiteral()) {
                $offset_type = $child_stmt_dim_type->getSingleStringLiteral();
            } elseif ($child_stmt_dim_type->isSingleIntLiteral()) {
                $offset_type = $child_stmt_dim_type->getSingleIntLiteral();
            }
        }

        $offset_id = $dim !== null
            ? ExpressionIdentifier::getOffsetId(
                $dim,
                $child_stmt->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            )
            : null;

        return [$offset_type, '[' . ($offset_id ?? $child_stmt_dim_type->getId(false)) . ']', $offset_id !== null];
    }
}
