<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Assignment;

use InvalidArgumentException;
use PhpParser;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\DynamicPropertyTaints;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\PropertyBagTaints;
use Psalm\Internal\Codebase\ReceiverPropertyTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Perf;
use Psalm\Internal\PrettyPrinter;
use Psalm\Internal\Type\Comparator\ArrayTypeComparator;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\TypeVisitor\DisjointShapeCollapser;
use Psalm\Issue\ImpurePropertyAssignment;
use Psalm\Issue\InvalidArrayAssignment;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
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
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_fill;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_pop;
use function array_reverse;
use function array_shift;
use function array_slice;
use function assert;
use function count;
use function end;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function preg_match;
use function reset;
use function sort;
use function spl_object_id;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strtok;
use function substr;

/**
 * @internal
 */
final class ArrayAssignmentAnalyzer
{
    /**
     * How many literals the key of an array assignment can be, at most, to be assigned under each of them
     */
    private const MAX_KEY_VALUES = 8;

    /**
     * @param bool $by_reference whether the item is passed by reference, and $assignment_value_type is what the call
     *     leaves in it
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Context $context,
        ?PhpParser\Node\Expr $assign_value,
        Union $assignment_value_type,
        bool $by_reference = false,
    ): void {
        $nesting = 0;
        $var_id = ExpressionIdentifier::getVarId(
            $stmt->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
            $nesting,
        );

        self::updateArrayType(
            $statements_analyzer,
            $stmt,
            $assign_value,
            $assignment_value_type,
            $context,
            by_reference: $by_reference,
        );

        PropertyBagTaints::taintAssignment($statements_analyzer, $stmt, $assignment_value_type, $context);

        if (!$statements_analyzer->node_data->getType($stmt->var) && $var_id) {
            $context->vars_in_scope[$var_id] = Type::getMixed();
        }
    }

    /**
     * @param bool $assigns_root_property false when a reference to the item is only taken: a property holding the
     *     array then only has its type updated, it isn't assigned
     * @param bool $by_reference whether the item is passed by reference (or a reference to it is taken)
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
    ): ?bool {
        $root_array_expr = $stmt;

        $child_stmts = [];

        while ($root_array_expr->var instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $child_stmts[] = $root_array_expr;
            $root_array_expr = $root_array_expr->var;
        }

        $child_stmts[] = $root_array_expr;
        $root_array_expr = $root_array_expr->var;

        ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $root_array_expr,
            $context,
            true,
        );

        $codebase = $statements_analyzer->getCodebase();

        $root_type = $statements_analyzer->node_data->getType($root_array_expr) ?? Type::getMixed();

        $kept_types = self::getTypesKeptByTheWrite($statements_analyzer, $context, $child_stmts);

        if ($root_type->hasMixed()) {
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
        );

        $root_is_string = $root_type->isString();
        $key_values = [];

        if ($current_dim instanceof PhpParser\Node\Scalar\String_) {
            $value_type = Type::getAtomicStringFromLiteral($current_dim->value);
            if ($value_type instanceof TLiteralString) {
                $key_values[] = $value_type;
            }
        } elseif ($current_dim instanceof PhpParser\Node\Scalar\Int_ && !$root_is_string) {
            $key_values[] = new TLiteralInt($current_dim->value);
        } elseif ($current_dim
            && ($key_type = $statements_analyzer->node_data->getType($current_dim))
            && !$root_is_string
        ) {
            $key_values = self::getLiteralKeyValues($key_type);
        }

        if ($key_values) {
            $new_child_type = self::updateTypeWithKeyValues(
                $codebase,
                $root_type,
                $current_type,
                $key_values,
            );
        } elseif (!$root_is_string) {
            $new_child_type = self::writeUnderAComputedKey(
                $statements_analyzer,
                $codebase,
                $current_dim,
                $context,
                $current_type,
                $root_type,
                $child_stmts,
                $offset_already_existed,
                $parent_var_id,
            );
        } else {
            $new_child_type = $root_type;
        }

        $new_child_type = $new_child_type->getBuilder();
        $new_child_type->removeType('null');
        $new_child_type = $new_child_type->freeze();

        if ($kept_types) {
            $root_type = self::restoreKeptTypes($context, $kept_types, $new_child_type);
        } elseif (!$root_type->hasObjectType() || $root_type->hasArray()) {
            // an object the root may be is written through its offsetSet() and stays as it is in the new type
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
                assert(!$root_array_expr->name instanceof PhpParser\Node\Identifier);

                if (ExpressionAnalyzer::analyze($statements_analyzer, $root_array_expr->name, $context) === false) {
                    return false;
                }

                if (ExpressionAnalyzer::analyze($statements_analyzer, $root_array_expr->var, $context) === false) {
                    return false;
                }

                $object_type = $statements_analyzer->node_data->getType($root_array_expr->var);

                if ($object_type !== null) {
                    // the node of the array after the assignment (see taintArrayAssignment())
                    $array_node = DataFlowNode::getForAssignment(
                        $root_var_id ?? 'assignment',
                        new CodeLocation($statements_analyzer->getSource(), $root_array_expr),
                    );

                    DynamicPropertyTaints::taintAssignment(
                        $statements_analyzer,
                        $root_array_expr,
                        $root_array_expr->name,
                        $object_type,
                        null,
                        $root_type->addParentNodes([$array_node->id => $array_node]),
                        $context,
                    );
                }
            }
        } elseif ($assigns_root_property
            && $root_array_expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
            && $root_array_expr->name instanceof PhpParser\Node\Identifier
        ) {
            if (StaticPropertyAssignmentAnalyzer::analyze(
                $statements_analyzer,
                $root_array_expr,
                null,
                $root_type,
                $context,
            ) === false) {
                return false;
            }
        } elseif ($root_var_id) {
            // PHP creates the array an item is assigned to: it's defined from now on
            $context->vars_in_scope[$root_var_id] = $root_type->possibly_undefined
                && !$root_type->possibly_undefined_from_try
                    ? $root_type->setPossiblyUndefined(false)
                    : $root_type;
            $context->forgetFunctionCallsDependingOn($root_var_id);
            $context->writeToReferencesPossiblyBound($root_var_id, $root_type, $codebase);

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
                            $codebase,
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

        if ($root_array_expr instanceof PhpParser\Node\Expr\MethodCall
            || $root_array_expr instanceof PhpParser\Node\Expr\StaticCall
            || $root_array_expr instanceof PhpParser\Node\Expr\FuncCall
        ) {
            // a function returning by reference returns the array itself
            if ($root_type->hasArray() && !$root_type->by_ref) {
                IssueBuffer::maybeAdd(
                    new InvalidArrayAssignment(
                        'Assigning to the output of a function has no effect',
                        new CodeLocation($statements_analyzer->getSource(), $root_array_expr),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        return null;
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
        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);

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

        $referenced_id = self::getReferencedVarId($context, $var_id);

        foreach ([$referenced_id => $referenced_id] + $context->references_in_scope as $item_id => $_) {
            if ($item_id !== $var_id
                && str_ends_with($item_id, ']')
                && isset($context->vars_in_scope[$item_id])
                && self::getReferencedVarId($context, $item_id) === $referenced_id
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
     * An array that cannot be (in code a condition proved unreachable) is not made by writing to it, nor changed by
     * writing to an item a condition proved to have no value where the array has one under its offset (an item that
     * may be undefined, as in an empty array or after `!isset()`, is only not set): the array and the items the
     * write goes through keep their types. A property is also never where it is not initialized yet
     * (`!isset($this->p)`), which the write initializes.
     *
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts the written item first, then the
     *     arrays holding it
     * @return ?array{Union, array<string, ?Union>}
     */
    private static function getTypesKeptByTheWrite(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $child_stmts,
    ): ?array {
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

            $array_var_id = ExpressionIdentifier::getExtendedVarId(
                $child_stmt->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
            $dim = $child_stmt->dim;

            $item_cannot_be = $item_cannot_be
                || ($i > 0
                    && $array_var_id !== null
                    && $item_type?->isNever()
                    && !$item_type->possibly_undefined
                    && isset($context->vars_in_scope[$array_var_id])
                    && self::holdsAnItemUnder(
                        $context->vars_in_scope[$array_var_id],
                        $dim instanceof PhpParser\Node\Scalar\String_ || $dim instanceof PhpParser\Node\Scalar\Int_
                            ? $dim->value
                            : null,
                    ));
        }

        if ($root_type->isNever()) {
            return $root_array_expr instanceof PhpParser\Node\Expr\PropertyFetch
                || $root_array_expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
                ? null
                : [$root_type, $item_types];
        }

        return $item_cannot_be ? [$root_type, $item_types] : null;
    }

    /**
     * The id the writes to an item are remembered under. An item whose key has no id (`$a[$i . '-' . f($j)]`) is taken
     * to be the same wherever its key is written the same and what it reads did not change. Null when the key may be
     * another one each time it is computed (`$a[uniqid()]`).
     */
    private static function getIdOfWrittenItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
    ): ?string {
        $item_var_id = self::getExtendedVarId($statements_analyzer, $stmt);

        if ($item_var_id !== null || $stmt->dim === null) {
            return $item_var_id;
        }

        $array_id = $stmt->var instanceof PhpParser\Node\Expr\ArrayDimFetch
            ? self::getIdOfWrittenItem($statements_analyzer, $context, $stmt->var)
            : self::getExtendedVarId($statements_analyzer, $stmt->var);

        if ($array_id === null) {
            return null;
        }

        $root_var_id = (string) strtok($array_id, '[');
        // what the key reads, in the form Context::removeDescendents() finds
        $read_ids = '';

        foreach ((new NodeFinder())->findInstanceOf([$stmt->dim], PhpParser\Node\Expr::class) as $expr) {
            if ($expr instanceof PhpParser\Node\Expr\Yield_
                || ($expr instanceof PhpParser\Node\Expr\FuncCall
                    && self::isImpureBuiltinCall($statements_analyzer, $context, $expr))
            ) {
                return null;
            }

            if ($expr instanceof Variable
                || $expr instanceof PhpParser\Node\Expr\PropertyFetch
                || $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
                || $expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            ) {
                $read_id = self::getExtendedVarId($statements_analyzer, $expr);

                if ($read_id !== null) {
                    $read_ids .= $read_id . ',';
                }
            }
        }

        // the write itself may change a key read from the array (`$a['item' . count($a)]`)
        return ExpressionIdentifier::dependsOnVar($read_ids, $root_var_id)
            ? null
            : $array_id . '[' . $read_ids . PrettyPrinter::printExpr($stmt->dim) . ']';
    }

    private static function getExtendedVarId(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
    ): ?string {
        return ExpressionIdentifier::getExtendedVarId($expr, $statements_analyzer->getFQCLN(), $statements_analyzer);
    }

    private static function isImpureBuiltinCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $call,
    ): bool {
        $function_id = AssertionFinder::getCalledFunctionId($call, $statements_analyzer);

        if ($function_id === null
            || $call->isFirstClassCallable()
            || !InternalCallMapHandler::inCallMap($function_id)
        ) {
            return false;
        }

        $codebase = $statements_analyzer->getCodebase();
        $capabilities = $codebase->functions->getCallMapFunctionCapabilities(
            $statements_analyzer,
            $context,
            $codebase,
            $function_id,
            $call->getArgs(),
        );

        return ($capabilities & (Capabilities::IO | Capabilities::TIME | Capabilities::WRITE_OTHER_GLOBALS)) !== 0;
    }

    /**
     * Whether the key comes from declared code not known to be pure, which may give another key each time
     * (`$a[$o->next()]`). Nested writes under it are still taken to write to one item, as `$a[$o->getId()]` mostly is.
     */
    private static function isKeyOfDeclaredCode(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $dim,
    ): bool {
        foreach ((new NodeFinder())->findInstanceOf([$dim], PhpParser\Node\Expr\CallLike::class) as $call) {
            $function_id = $call instanceof PhpParser\Node\Expr\FuncCall
                ? AssertionFinder::getCalledFunctionId($call, $statements_analyzer)
                : null;

            if (($function_id === null || !InternalCallMapHandler::inCallMap($function_id))
                && self::getExtendedVarId($statements_analyzer, $call) === null
            ) {
                return true;
            }
        }

        return false;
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
    ): Union {
        $item_var_id = self::getIdOfWrittenItem($statements_analyzer, $context, $child_stmts[count($child_stmts) - 1]);

        $array_before_item_writes = $current_dim !== null
            && count($child_stmts) === 1
            && self::isKeyOfDeclaredCode($statements_analyzer, $current_dim)
                ? null
                : self::getArrayBeforeItemWrites($context, $item_var_id, $root_type);
        $array_type = $array_before_item_writes ?? $root_type;

        $new_child_type = self::updateArrayAssignmentChildType(
            $statements_analyzer,
            $codebase,
            $current_dim,
            $context,
            $current_type,
            $array_type,
            $offset_already_existed || self::isKeyOfList(
                $current_dim ? $statements_analyzer->node_data->getType($current_dim) : null,
                $parent_var_id,
            ),
            $parent_var_id,
        );
        $new_child_type = self::withoutDisjointShapesOfAWrite($new_child_type, $array_type, $current_type);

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
        );

        return $new_child_type;
    }

    /**
     * The array before the first write under the key of an item, while the item was written under it since and the
     * array has the type the last write gave it, with what was written since
     *
     * @psalm-mutation-free
     */
    private static function getArrayBeforeItemWrites(Context $context, ?string $item_var_id, Union $array_type): ?Union
    {
        return $item_var_id !== null
            && isset($context->arrays_before_item_writes[$item_var_id])
            && $context->wasOnlyItemWritten($item_var_id, $array_type)
                ? $context->arrays_before_item_writes[$item_var_id][0]->addParentNodes($array_type->parent_nodes)
                : null;
    }

    private static function rememberArrayBeforeItemWrites(
        Context $context,
        ?string $item_var_id,
        ?string $array_var_id,
        Union $array_before_item_writes,
        Union $array_type,
    ): void {
        if ($item_var_id !== null && $array_var_id !== null) {
            $context->arrays_before_item_writes[$item_var_id] = [
                $array_before_item_writes,
                $array_type->getId(),
                $array_var_id,
                $context->parent_remove_vars,
            ];
        }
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

    /**
     * The variable the reference chain from $var_id ends at
     *
     * @psalm-mutation-free
     */
    private static function getReferencedVarId(Context $context, string $var_id): string
    {
        $seen = [];

        while (isset($context->references_in_scope[$var_id]) && !isset($seen[$var_id])) {
            $seen[$var_id] = true;
            $var_id = $context->references_in_scope[$var_id];
        }

        return $var_id;
    }

    private static function updateArraysHoldingItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $item_id,
        CodeLocation $location,
    ): void {
        $codebase = $statements_analyzer->getCodebase();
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
            } elseif ($key_values) {
                $array_type = self::updateTypeWithKeyValues($codebase, $array_type, $item_type, $key_values);
            } else {
                // the key the item is under, as an assignment to it has it
                $key_type = Type::getArrayKey();

                if ($key[0] === '$'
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
                            $key_values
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

        if ($offset[0] !== '\'' && $offset[0] !== '"') {
            return null;
        }

        $key = ExpressionIdentifier::unquoteOffset($offset);

        // PHP takes a decimal integer string key in the int range as that integer
        $int_key = ArrayAnalyzer::getLiteralArrayKeyInt($key);

        return $int_key === false ? $key : $int_key;
    }

    /**
     * The type of the array with $type added to the items under the keys (null: any key), or null when it holds no
     * such item
     *
     * @param non-empty-list<int|string|null> $keys
     * @psalm-external-mutation-free
     */
    public static function addToItemsUnderKeys(
        Union $array_type,
        array $keys,
        Union $type,
        Codebase $codebase,
    ): ?Union {
        $key = array_shift($keys);
        $atomic_types = [];
        $holds_item = false;

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                $properties = $atomic_type->properties;

                foreach ($properties as $property_key => $property_type) {
                    if (($key === null || $property_key === $key)
                        && ($new_property_type = self::addToItem($property_type, $keys, $type, $codebase))
                    ) {
                        $properties[$property_key] = $new_property_type;
                        $holds_item = true;
                    }
                }

                $fallback_params = $atomic_type->fallback_params;

                if ($fallback_params !== null
                    && ($key === null || !isset($properties[$key]))
                    && ($new_value_type = self::addToItem($fallback_params[1], $keys, $type, $codebase))
                ) {
                    $fallback_params[1] = $new_value_type;
                    $holds_item = true;
                }

                $atomic_type = TKeyedArray::make(
                    $properties,
                    $atomic_type->class_strings,
                    $fallback_params,
                    $atomic_type->is_list,
                    $atomic_type->from_docblock,
                );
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
     * @param list<int|string|null> $keys the keys of the item under this one
     * @psalm-external-mutation-free
     */
    private static function addToItem(Union $item_type, array $keys, Union $type, Codebase $codebase): ?Union
    {
        $new_item_type = $keys
            ? self::addToItemsUnderKeys($item_type, $keys, $type, $codebase)
            : Type::combineUnionTypes($item_type, $type, $codebase);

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
                $atomic_types[] = $atomic_type->setProperties($properties);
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
        if ($offset[0] === '\'' || $offset[0] === '"') {
            $key_value = Type::getAtomicStringFromLiteral(ExpressionIdentifier::unquoteOffset($offset));

            return $key_value instanceof TLiteralString ? [$key_value] : [];
        }

        if (preg_match('/^-?[0-9]+$/', $offset) === 1) {
            return [new TLiteralInt((int) $offset)];
        }

        if ($offset[0] !== '$' || !isset($context->vars_in_scope[$offset])) {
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

        $is_this = MethodCallPurityAnalyzer::isReceiverThis($property_fetch->var);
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

        $class_strings = $type->class_strings ?? [];

        if ($key_value instanceof TLiteralClassString) {
            $class_strings[$key_value->value] = true;
        }

        $is_list = $type->is_list
            && $key_value instanceof TLiteralInt
            && $key_value->value === count($type->properties);

        $written = TKeyedArray::make(
            $properties,
            $class_strings ?: null,
            $type->fallback_params,
            $is_list,
            $type->from_docblock,
        );

        return $written instanceof TKeyedArray ? $written : $type;
    }

    /**
     * @param non-empty-list<TLiteralInt|TLiteralString> $key_values
     */
    private static function updateTypeWithKeyValues(
        Codebase $codebase,
        Union $child_stmt_type,
        Union $current_type,
        array $key_values,
    ): Union {
        foreach ($key_values as $key_value) {
            // the key written may be another one, and so may be what is there
            if ($key_value->from_type_variable) {
                $current_type = $current_type->setFromTypeVariable(true);
                break;
            }
        }

        // keys such as 0 and "0" are one array key: a write under it is certain
        $distinct_keys = [];
        foreach ($key_values as $key_value) {
            $distinct_keys[$key_value->value] = true;
        }
        $has_several_keys = count($distinct_keys) > 1;

        $has_matching_objectlike_property = false;
        $has_matching_string = false;

        $changed = false;
        $had_null = false;
        $types = [];
        foreach ($child_stmt_type->getAtomicTypes() as $type) {
            $old_type = $type;
            if ($type instanceof TNull) {
                // null becomes an array holding only the assigned offset
                $had_null = true;
                $changed = true;
                continue;
            }

            if ($type instanceof TTemplateParam) {
                $type = $type->replaceAs(self::updateTypeWithKeyValues(
                    $codebase,
                    $type->as,
                    $current_type,
                    $key_values,
                ));
                $has_matching_objectlike_property = true;
            } elseif ($type instanceof TKeyedArray && $type->disjoint_shapes !== null) {
                // each shape, sealed, gets the item under the key, whether it has the key or not
                $written_shapes = [];
                foreach ($type->disjoint_shapes as $shape) {
                    $properties = $shape->properties;
                    foreach ($key_values as $key_value) {
                        if ($has_several_keys
                            && isset($properties[$key_value->value])
                            && !$properties[$key_value->value]->possibly_undefined
                        ) {
                            // another of the keys may be the one written: the item there may stay
                            $properties[$key_value->value] = Type::combineUnionTypes(
                                $properties[$key_value->value],
                                $current_type,
                                $codebase,
                            );
                        } else {
                            $properties[$key_value->value] = isset($properties[$key_value->value])
                                || count($key_values) === 1
                                    ? $current_type
                                    : $current_type->setPossiblyUndefined(true);
                        }
                    }
                    $written_shapes[] = $shape->setProperties($properties);
                }
                foreach (TypeCombiner::combine($written_shapes, $codebase)->getAtomicTypes() as $written_type) {
                    $types[$written_type->getKey()] = $written_type;
                }
                $has_matching_objectlike_property = true;
                $changed = true;
                continue;
            } elseif ($type instanceof TKeyedArray) {
                $properties = $type->properties;
                foreach ($key_values as $key_value) {
                    if (isset($properties[$key_value->value])) {
                        $has_matching_objectlike_property = true;

                        // with several keys, another one may be the one written: an item that is there may stay
                        $properties[$key_value->value] = $has_several_keys
                            && !$properties[$key_value->value]->possibly_undefined
                                ? Type::combineUnionTypes($properties[$key_value->value], $current_type, $codebase)
                                : $current_type;
                    }
                }

                // a key the shape doesn't list is one of its rest keys: it is written there, the items stay
                if (!$has_matching_objectlike_property
                    && $type->fallback_params !== null
                    && count($key_values) === 1
                ) {
                    $type = self::writeKeyOfTheRestOfAShape($type, $key_values[0], $current_type);
                    $has_matching_objectlike_property = true;
                } else {
                    $type = $type->setProperties($properties);
                }
            } elseif ($type instanceof TClassStringMap
                && self::isItemOfClassStringMap($codebase, $type, $key_values, $current_type)
            ) {
                // `$map[Foo::class] = new Foo()` is what the class-string-map holds
                $has_matching_objectlike_property = true;
            } elseif ($type instanceof TString) {
                foreach ($key_values as $key_value) {
                    if ($key_value instanceof TLiteralInt) {
                        $has_matching_string = true;

                        if ($type instanceof TLiteralString
                            && $current_type->isSingleStringLiteral()
                        ) {
                            $new_char = $current_type->getSingleStringLiteral()->value;

                            if (strlen($new_char) === 1 && $type->value[0] !== $new_char) {
                                $v = $type->value;
                                $v[0] = $new_char;
                                $changed = true;
                                $type = Type::getAtomicStringFromLiteral($v);
                                break;
                            }
                        }
                    }
                }
            }
            $types[$type->getKey()] = $type;
            $changed = $changed || $old_type !== $type;
        }

        if ($changed && $types !== []) {
            $child_stmt_type = $child_stmt_type->getBuilder()->setTypes($types)->freeze();
        }

        $adds_offset = !$has_matching_objectlike_property && !$has_matching_string;

        if (!$adds_offset && !$had_null) {
            return $child_stmt_type;
        }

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
        $code_use_graph = $statements_analyzer->getCodebase()->code_use_graph;
        $record_edges = $code_use_graph->record_edges;
        $recorded_targets = $code_use_graph->recorded_targets;
        // writing the property doesn't use it
        $code_use_graph->record_edges = false;
        $code_use_graph->recorded_targets = null;

        $read_expr = clone $expr;
        $statements_analyzer->node_data->startTrial();

        // the assignment reports what is wrong with the property
        IssueBuffer::startRecording();

        try {
            ExpressionAnalyzer::analyze($statements_analyzer, $read_expr, clone $context);

            return $statements_analyzer->node_data->getType($read_expr)->parent_nodes ?? [];
        } finally {
            IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();
            $statements_analyzer->node_data->rollbackTrial();
            $code_use_graph->record_edges = $record_edges;
            $code_use_graph->recorded_targets = $recorded_targets;
        }
    }

    /**
     * @param list<TLiteralInt|TLiteralString> $key_values $key_values
     * @param ?Context $assignment_context the context of the assignment if $child_stmt_type is the type of
     *                                     the value it assigns, $assign_value: not of an operand of it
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

            $var_location = new CodeLocation($statements_analyzer->getSource(), $expr->var);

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

            // what the array held under the key assigned, if only one, is replaced
            $copy_path_type = count($key_values) === 1 && !$stmt_type->by_ref
                ? self::getOverwritePathType($stmt_type, $key_values[0])
                : '=';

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
                    new CodeLocation($statements_analyzer->getSource(), $expr->dim),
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

            // a character of a string overwritten may be one of a URL start (see TaintShadows)
            $restored_taints = ArrayFetchAnalyzer::mayBeCharacterOffset(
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
                : $child_stmt_type->getTaintsToRemove($statements_analyzer->getCodebase()->getInputTaints());

            $value_graph = self::getGraphOfValue($statements_analyzer, $graph, $expr, $assign_value, $child_stmt_type);

            $taint_graph = $graph instanceof CombinedFlowGraph ? $graph->taint_flow_graph : $graph;

            if ($element_copy_source !== null && $taint_graph instanceof TaintFlowGraph) {
                // the elements of the array, under the same keys: the array, as far as its taints go
                foreach ($stmt_type->parent_nodes as $parent_node) {
                    foreach ($element_copy_source as $source_node) {
                        $taint_graph->addPath($source_node, $parent_node, '=');
                    }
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

                foreach ($stmt_type->parent_nodes as $parent_node) {
                    $taint_flow_graph->addPath($parent_node, $session_node, '=');
                }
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
                        new CodeLocation($statements_analyzer->getSource(), $expr->var),
                        $removed_taints,
                    );
                } elseif ($key_values) {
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

        $removed_taints = $key_type->getTaintsToRemove($statements_analyzer->getCodebase()->getInputTaints());

        $key_node = DataFlowNode::getForAssignment($array_node->label . ' key', $location);
        $graph->addNode($key_node);
        $graph->addPath($key_node, $array_node, '=');

        foreach ($key_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $key_node, 'arraykey-assignment', 0, $removed_taints);
        }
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
     * The array with the item written to it next to the others it may have is one shape with them, not a union of
     * shapes: the array does not say which of its items has which
     */
    private static function withoutDisjointShapesOfAWrite(
        Union $combined_type,
        Union $array_type,
        Union $written_type,
    ): Union {
        if (ArrayTypeComparator::containsDisjointShapes($array_type)
            || ArrayTypeComparator::containsDisjointShapes($written_type)
        ) {
            return $combined_type;
        }

        (new DisjointShapeCollapser())->traverse($combined_type);

        return $combined_type;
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
    ): Union {
        $templated_assignment = false;

        $array_atomic_key_type = null;
        $array_atomic_type_class_string = null;
        $array_atomic_type_array = null;
        $array_atomic_type_list = null;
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

            if ($parent_var_id && ($parent_type = $context->vars_in_scope[$parent_var_id] ?? null)) {
                if ($offset_already_existed && $parent_type->hasList()) {
                    $array_atomic_type_list = $value_type;
                } elseif ($parent_type->hasClassStringMap()
                    && $key_type
                    && $key_type->isTemplatedClassString()
                ) {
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
                                        $offset_type_part->as_type
                                            ? new Union([$offset_type_part->as_type])
                                            : Type::getObject(),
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

                    $array_atomic_type_class_string = new TClassStringMap(
                        $class_string_map->param_name,
                        $class_string_map->as_type,
                        $value_type,
                    );
                } else {
                    $array_atomic_type_array = [
                        $array_atomic_key_type,
                        $value_type,
                    ];
                }
            } else {
                $array_atomic_type_array = [
                    $array_atomic_key_type,
                    $value_type,
                ];
            }
        } else {
            $array_atomic_type_list = $value_type;
        }

        $from_countable_object_like = false;

        $array_atomic_type = self::writeUnknownKeyOfTheRootShape(
            $root_type,
            $array_atomic_key_type,
            $value_type,
            $offset_already_existed,
        );
        if ($array_atomic_type === null && !$current_dim && !$context->inside_loop) {
            $atomic_root_types = $root_type->getAtomicTypes();

            if (isset($atomic_root_types['array'])) {
                $atomic_root_type_array = $atomic_root_types['array'];

                if ($array_atomic_type_class_string) {
                    $array_atomic_type = new TNonEmptyArray([
                        $array_atomic_type_class_string->getStandinKeyParam(),
                        $array_atomic_type_class_string->value_param,
                    ]);
                } elseif ($atomic_root_type_array instanceof TKeyedArray
                    && $atomic_root_type_array->is_list
                    && $atomic_root_type_array->fallback_params === null
                ) {
                    $array_atomic_type = $atomic_root_type_array;

                    // the item an append in the middle of a nested write added holds nothing yet: it is the value
                    $last_item_key = array_key_last($atomic_root_type_array->properties);

                    if ($array_atomic_type_list !== null
                        && $atomic_root_type_array->properties[$last_item_key]->isNever()
                    ) {
                        $array_atomic_type = $atomic_root_type_array->setProperties([
                            ...$atomic_root_type_array->properties,
                            $last_item_key => $array_atomic_type_list,
                        ]);
                    }
                } elseif ($atomic_root_type_array instanceof TNonEmptyArray
                    || ($atomic_root_type_array instanceof TKeyedArray
                        && $atomic_root_type_array->is_list
                        && $atomic_root_type_array->isNonEmpty()
                    )
                ) {
                    $prop_count = null;
                    if ($atomic_root_type_array instanceof TNonEmptyArray) {
                        $prop_count = $atomic_root_type_array->count;
                    } else {
                        $min_count = $atomic_root_type_array->getMinCount();
                        if ($min_count === $atomic_root_type_array->getMaxCount()) {
                            $prop_count = $min_count;
                        }
                    }
                    if ($array_atomic_type_array) {
                        $array_atomic_type = new TNonEmptyArray(
                            $array_atomic_type_array,
                            $prop_count,
                        );
                    } elseif ($prop_count !== null) {
                        assert($array_atomic_type_list !== null);
                        $array_atomic_type = TKeyedArray::make(
                            array_fill(
                                0,
                                $prop_count,
                                $array_atomic_type_list,
                            ),
                            null,
                            [
                                Type::getListKey(),
                                $array_atomic_type_list,
                            ],
                            true,
                        );
                    }
                } elseif ($atomic_root_type_array instanceof TKeyedArray
                    && $atomic_root_type_array->fallback_params === null
                    && $array_atomic_type_array
                ) {
                    $array_atomic_type = new TNonEmptyArray(
                        $array_atomic_type_array,
                        count($atomic_root_type_array->properties),
                    );
                    $from_countable_object_like = true;
                } elseif ($array_atomic_type_list) {
                    $array_atomic_type = Type::getNonEmptyListAtomic(
                        $array_atomic_type_list,
                    );
                } else {
                    assert($array_atomic_type_array !== null);
                    $array_atomic_type = new TNonEmptyArray(
                        $array_atomic_type_array,
                    );
                }
            }
        }

        if ($array_atomic_type === null && !$current_dim && $array_atomic_type_list !== null) {
            $atomic_root_type_array = $root_type->getAtomicTypes()['array'] ?? null;

            // Items are appended to a list (any number of them in a loop) past the items it surely has, which
            // keep their values: only the items it may not have yet and the rest of it can be appended ones.
            if ($atomic_root_type_array instanceof TKeyedArray && $atomic_root_type_array->is_list) {
                $properties = [];
                foreach ($atomic_root_type_array->properties as $key => $property) {
                    $properties[$key] = $property->possibly_undefined
                        ? Type::combineUnionTypes($property, $array_atomic_type_list, $codebase)
                        : $property;
                }

                $array_atomic_type = TKeyedArray::make(
                    $properties,
                    null,
                    [
                        Type::getListKey(),
                        Type::combineUnionTypes(
                            $atomic_root_type_array->fallback_params[1] ?? null,
                            $array_atomic_type_list,
                            $codebase,
                        ),
                    ],
                    true,
                );
            }
        }

        $array_atomic_type ??= $array_atomic_type_class_string
            ?? ($array_atomic_type_list !== null
                ? Type::getNonEmptyListAtomic($array_atomic_type_list)
                : null
            ) ?? ($array_atomic_type_array !== null
                ? new TNonEmptyArray($array_atomic_type_array)
                : null
            )
        ;
        assert($array_atomic_type !== null);

        $array_assignment_type = new Union([$array_atomic_type]);

        if ($templated_assignment) {
            $new_child_type = $root_type;
        } else {
            $new_child_type = Type::combineArrayWithWrite($root_type, $array_assignment_type, $codebase);
        }

        if ($from_countable_object_like) {
            $atomic_root_types = $new_child_type->getAtomicTypes();

            if (isset($atomic_root_types['array'])) {
                $atomic_root_type_array = $atomic_root_types['array'];

                if ($atomic_root_type_array instanceof TNonEmptyArray
                    && $atomic_root_type_array->count !== null
                ) {
                    $atomic_root_types['array'] =
                        $atomic_root_type_array->setCount($atomic_root_type_array->count+1);
                    $new_child_type = new Union($atomic_root_types);
                } elseif ($atomic_root_type_array instanceof TKeyedArray
                    && $atomic_root_type_array->is_list) {
                    $properties = $atomic_root_type_array->properties;
                    $had_undefined = false;
                    foreach ($properties as &$property) {
                        if ($property->possibly_undefined) {
                            $property = $property->setPossiblyUndefined(true);
                            $had_undefined = true;
                            break;
                        }
                    }

                    if (!$had_undefined && $atomic_root_type_array->fallback_params) {
                        $properties []= $atomic_root_type_array->fallback_params[1];
                    }

                    $atomic_root_types['array'] =
                        $atomic_root_type_array->setProperties($properties);

                    $new_child_type = new Union($atomic_root_types);
                }
            }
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
    ): ?TKeyedArray {
        $root_array_type = $root_type->getAtomicTypes()['array'] ?? null;

        if (!$root_array_type instanceof TKeyedArray) {
            return null;
        }

        return $key_type !== null
            ? ArrayFetchAnalyzer::writeUnknownKeyOfAShape($root_array_type, $key_type, $value_type, false, $key_exists)
            : ArrayFetchAnalyzer::writeUnknownKeyOfAShape($root_array_type, Type::getInt(), $value_type, true);
    }

    /**
     * @param  non-empty-list<PhpParser\Node\Expr\ArrayDimFetch>  $child_stmts
     * @param-out PhpParser\Node\Expr $child_stmt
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
    ): void {
        $var_id_additions = [];
        $written_offsets = [];
        $existing_offsets = [];

        $previous_dim_is_append = false;
        $may_create_item = false;

        // First go from the root element up, and go as far as we can to figure out what
        // array types there are
        foreach (array_reverse($child_stmts) as $i => $child_stmt) {
            $child_stmt_dim_type = $child_stmt->dim
                ? self::analyzeDim($statements_analyzer, $child_stmt->dim, $context)
                : null;

            if ($child_stmt->dim && !$child_stmt_dim_type) {
                return;
            }

            [$offset_type, $var_id_addition, $full_var_id] = $child_stmt_dim_type
                ? self::getArrayAssignmentOffsetType($statements_analyzer, $child_stmt, $child_stmt_dim_type)
                : [null, '', false];

            $var_id_additions[] = $var_id_addition;

            $extended_var_id = $root_var_id . implode('', $var_id_additions);

            $existing_offsets[spl_object_id($child_stmt)] = isset($context->vars_in_scope[$extended_var_id])
                && !$context->vars_in_scope[$extended_var_id]->possibly_undefined;

            $array_type = self::getTypeOfWrittenArray(
                $statements_analyzer,
                $context,
                $child_stmt,
                $previous_dim_is_append ? null : $parent_var_id,
                $may_create_item,
            );

            if (!$array_type) {
                return;
            }

            $written_offsets[] = $child_stmt_dim_type
                ? [$var_id_addition, self::getWrittenKeys($array_type, $child_stmt_dim_type)]
                : null;

            $is_last = $i === count($child_stmts) - 1;

            $may_create_item = self::mayCreateItem(
                $statements_analyzer,
                $context,
                $child_stmt,
                $child_stmt_dim_type,
                $array_type,
                $full_var_id ? $extended_var_id : null,
                $parent_var_id ?? $root_var_id,
            ) && !self::readsWrittenItem($assign_value, $child_stmts[0]);

            if ($i > 0 && $array_type->hasObjectType()) {
                self::markArrayOfWrittenObjectAsUsed($statements_analyzer, $root_type);
            }

            $child_stmt_type = self::getTypeOfItem(
                $statements_analyzer,
                $context,
                $child_stmt,
                $array_type,
                $child_stmt_dim_type,
                $extended_var_id,
                $assign_value,
                $is_last ? $assignment_type : null,
                $by_reference,
            );

            if ($is_last) {
                // we need this slight hack as the type we're putting it has to be
                // different from the type we're getting out
                if ($array_type->isSingleAtomic() && $array_type->hasClassStringMap()) {
                    $assignment_type = $child_stmt_type;
                }

                $child_stmt_type = $assignment_type;
                $statements_analyzer->node_data->setType($child_stmt, $assignment_type);

                if ($statements_analyzer->data_flow_graph) {
                    self::taintNestedArrayAssignment(
                        $statements_analyzer,
                        $child_stmt,
                        $array_type,
                        $assignment_type,
                        $offset_type,
                        $assign_value,
                        $context,
                    );
                }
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

        self::writeItem(
            $statements_analyzer,
            $context,
            $child_stmts,
            $assignment_type,
            $root_var_id,
            $full_var_id,
            $var_id_additions,
            $written_offsets,
            $existing_offsets,
            $parent_var_id,
            $offset_already_existed,
        );

        self::updateParentTypes(
            $statements_analyzer,
            $codebase,
            $context,
            $child_stmts,
            $existing_offsets,
            $root_var_id,
            $parent_var_id,
            $root_type,
            $current_type,
            $current_dim,
            $var_id_additions,
        );
    }

    /**
     * The item has the type of the written value, and what was known about the offsets the write may overwrite is
     * forgotten
     *
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     * @param bool $has_item_id whether the keys, $var_id_additions, make an id for the item
     * @param list<string> $var_id_additions
     * @param list<array{string, Union}|null> $written_offsets see removeAliasedOffsets()
     * @param array<int, bool> $existing_offsets
     */
    private static function writeItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $child_stmts,
        Union $assignment_type,
        ?string $root_var_id,
        bool $has_item_id,
        array $var_id_additions,
        array $written_offsets,
        array $existing_offsets,
        ?string &$parent_var_id,
        bool &$offset_already_existed,
    ): void {
        $codebase = $statements_analyzer->getCodebase();

        if ($root_var_id !== null) {
            self::removeAliasedOffsets($codebase, $context, $root_var_id, $written_offsets);
            self::removeOffsetsOfBoundArrays($codebase, $context, $root_var_id, $var_id_additions, $written_offsets);
        }

        if ($root_var_id !== null && $context->arrays_before_item_writes !== []) {
            $written_item_ids = [];

            foreach ($child_stmts as $child_stmt) {
                $written_item_ids[] = self::getIdOfWrittenItem($statements_analyzer, $context, $child_stmt);
            }

            self::markOtherItemsAsWritten($codebase, $context, $root_var_id, $written_item_ids, $written_offsets);
            $array_id = $root_var_id;

            foreach ($var_id_additions as $depth => $var_id_addition) {
                foreach ($context->getVarsBoundTo($array_id) as $bound_var_id) {
                    self::markOtherItemsAsWritten(
                        $codebase,
                        $context,
                        $bound_var_id,
                        [],
                        array_slice($written_offsets, $depth),
                    );
                }

                $array_id .= $var_id_addition;
            }
        }

        self::markExternalReferenceAsUsed($statements_analyzer, $context, $root_var_id, end($child_stmts)->var);

        // the array the item is written to, also when an offset isn't a variable (`$a[array_key_last($a)] = 1`)
        if ($root_var_id !== null) {
            $parent_var_id = $root_var_id . implode('', array_slice($var_id_additions, 0, -1));
        }

        if ($root_var_id
            && $has_item_id
            && self::assignItem(
                $statements_analyzer,
                $context,
                $child_stmts[0],
                $root_var_id . implode('', $var_id_additions),
                $assignment_type,
            )
        ) {
            $offset_already_existed = true;
        }

        if (count($child_stmts) > 1
            && (($existing_offsets[spl_object_id($child_stmts[0])] ?? false)
                || ($existing_offsets[spl_object_id(end($child_stmts))] ?? false))
        ) {
            // the root array is what the outermost key is eventually written to
            $parent_var_id = $root_var_id;
            $offset_already_existed = true;
        }
    }

    /**
     * Marks the items with a record in Context::$arrays_before_item_writes that a write under $written_offsets (see
     * removeAliasedOffsets()) in the array is not the only one to write around
     *
     * @param list<?string> $written_item_ids the item and the ones it is in, null for those that have no id
     * @param list<array{string, Union}|null> $written_offsets
     */
    private static function markOtherItemsAsWritten(
        Codebase $codebase,
        Context $context,
        string $array_id,
        array $written_item_ids,
        array $written_offsets,
    ): void {
        foreach ($context->arrays_before_item_writes as $item_var_id => [,, $array_var_id]) {
            if (($array_var_id === $array_id || str_starts_with($array_var_id, $array_id . '['))
                // the writes to a known item are followed there
                && !isset($context->vars_in_scope[$item_var_id])
                && !in_array($item_var_id, $written_item_ids, true)
                && self::mayBeWritten($codebase, $context, $array_var_id, strlen($array_id), $written_offsets)
            ) {
                $context->markOtherItemsAsWritten($item_var_id);
            }
        }
    }

    /**
     * The type of the item before the write, or of the one the write adds
     *
     * @param ?Union $written_type the type of the written value, when it is written to this item
     */
    private static function getTypeOfItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        Union &$array_type,
        ?Union $key_type,
        string $item_var_id,
        ?PhpParser\Node\Expr $assign_value,
        ?Union $written_type,
        bool $by_reference,
    ): Union {
        $key_type ??= Type::getInt();
        $type = ArrayFetchAnalyzer::getArrayAccessTypeGivenOffset(
            $statements_analyzer,
            $stmt,
            $array_type,
            $key_type,
            true,
            $item_var_id,
            $context,
            $assign_value,
            $written_type,
            $by_reference,
        );

        if ($stmt->dim) {
            $statements_analyzer->node_data->setType($stmt->dim, $key_type);
        } elseif ($written_type === null) {
            // the element an append creates holds nothing yet
            $type = Type::getNever();
        }

        $statements_analyzer->node_data->setType($stmt, $type);

        return $type;
    }

    /**
     * An item that is an object (an ArrayAccess) is written through its offsetSet(), which reads the array holding it
     */
    private static function markArrayOfWrittenObjectAsUsed(
        StatementsAnalyzer $statements_analyzer,
        Union $root_type,
    ): void {
        foreach ($root_type->parent_nodes as $parent_node) {
            $statements_analyzer->data_flow_graph?->addPath(
                $parent_node,
                DataFlowNode::getForVariableUse(),
                'use-inside-call',
            );
        }
    }

    /**
     * The type of the array an item of it is written to
     *
     * @param ?string $array_var_id the id of the array when it may be known by it: not when it was just appended
     * @param bool $may_be_new whether the write to the array holding it may add it
     */
    private static function getTypeOfWrittenArray(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        ?string $array_var_id,
        bool $may_be_new,
    ): ?Union {
        $type = $statements_analyzer->node_data->getType($stmt->var);

        if (!$type) {
            return null;
        }

        if ($array_var_id !== null && isset($context->vars_in_scope[$array_var_id])) {
            $type = $context->vars_in_scope[$array_var_id];
        } elseif ($type->isNever()) {
            $type = Type::getEmptyArray();
        }

        if ($may_be_new) {
            $type = self::addNewItem($type, $stmt->dim, $statements_analyzer->getCodebase());
        }

        $statements_analyzer->node_data->setType($stmt->var, $type);

        return $type;
    }

    /**
     * The keys of the array, or the offsets of the string, that a write under the key may write to
     */
    private static function getWrittenKeys(Union $array_type, Union $key_type): Union
    {
        $keys = self::getArrayKeysOfOffsetType($key_type);

        // a string's negative offset counts from its end; an ArrayAccess is taken to key its items as an array does
        return self::isArrayOnWrite($array_type) ? $keys : self::getStringOffsetsOfKeyType($keys);
    }

    /**
     * Gives the item the type of the written value
     *
     * @return bool whether the array is known to have had the item
     */
    private static function assignItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        string $item_var_id,
        Union $type,
    ): bool {
        if ($statements_analyzer->node_data->getType($stmt->var)?->hasObjectType() !== false) {
            return false;
        }

        $existed = isset($context->vars_in_scope[$item_var_id])
            && !$context->vars_in_scope[$item_var_id]->possibly_undefined;

        $context->vars_in_scope[$item_var_id] = $type;
        $context->possibly_assigned_var_ids[$item_var_id] = true;

        return $existed;
    }

    /**
     * @param non-empty-list<PhpParser\Node\Expr\ArrayDimFetch> $child_stmts
     * @param array<int, bool> $existing_offsets
     * @param list<string> $var_id_additions
     */
    private static function updateParentTypes(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        array $child_stmts,
        array $existing_offsets,
        ?string $root_var_id,
        ?string &$parent_var_id,
        Union &$root_type,
        Union &$current_type,
        ?PhpParser\Node\Expr &$current_dim,
        array &$var_id_additions,
    ): void {
        $written_child_stmt = array_shift($child_stmts);
        $previous_child_stmt = null;

        // only update as many child stmts are we were able to process above
        foreach ($child_stmts as $child_stmt) {
            $child_stmt_type = $statements_analyzer->node_data->getType($child_stmt);

            if (!$child_stmt_type) {
                throw new InvalidArgumentException('Should never get here');
            }

            $key_values = self::getDimKeyValues($statements_analyzer, $current_dim);

            if ($key_values) {
                $new_child_type = self::updateTypeWithKeyValues(
                    $codebase,
                    $child_stmt_type,
                    $current_type,
                    $key_values,
                );
            } else {
                $item_var_id = $root_var_id !== null && $current_dim
                    ? self::getIdOfWrittenItem(
                        $statements_analyzer,
                        $context,
                        $previous_child_stmt ?? $written_child_stmt,
                    )
                    : null;
                $array_before_item_writes = $current_dim !== null
                    && $previous_child_stmt === null
                    && self::isKeyOfDeclaredCode($statements_analyzer, $current_dim)
                        ? null
                        : self::getArrayBeforeItemWrites($context, $item_var_id, $child_stmt_type);
                $array_type = $array_before_item_writes ?? $child_stmt_type;

                $is_existing_offset_of_list = $current_dim && self::isExistingOffsetOfList(
                    $statements_analyzer,
                    $child_stmt_type,
                    $current_dim,
                    $root_var_id !== null
                        ? $root_var_id . implode('', array_slice($var_id_additions, 0, -1))
                        : null,
                    $existing_offsets[spl_object_id($previous_child_stmt ?? $written_child_stmt)] ?? false,
                );

                $key_type = $current_dim ? $statements_analyzer->node_data->getType($current_dim) : null;

                if ($current_dim) {
                    $key_type = $key_type && !$key_type->hasMixed()
                        ? ArrayFetchAnalyzer::castOffsetTypeOfAWrite(
                            ArrayFetchAnalyzer::replaceOffsetTypeWithInts($key_type),
                        )
                        : Type::getArrayKey();
                }

                $array_assignment_type = $key_type === null || $is_existing_offset_of_list
                    ? Type::getNonEmptyList($current_type)
                    : new Union([new TNonEmptyArray([$key_type, $current_type])]);

                $child_shape = self::writeUnknownKeyOfTheRootShape(
                    $array_type,
                    $key_type,
                    $current_type,
                    $is_existing_offset_of_list,
                );

                $new_child_type = $child_shape
                    ? $array_type->setTypes([$child_shape])
                    : self::withoutDisjointShapesOfAWrite(
                        Type::combineArrayWithWrite($array_type, $array_assignment_type, $codebase),
                        $array_type,
                        $array_assignment_type,
                    );

                self::rememberArrayBeforeItemWrites(
                    $context,
                    $item_var_id,
                    $root_var_id . implode('', array_slice($var_id_additions, 0, -1)),
                    $array_type,
                    $new_child_type,
                );
            }
            if ($new_child_type->hasNull()
                || $new_child_type->possibly_undefined
                || $new_child_type->possibly_missing_offset
            ) {
                $new_child_type = $new_child_type->getBuilder();
                $new_child_type->removeType('null');
                $new_child_type->possibly_undefined = false;
                $new_child_type->possibly_missing_offset = false;
                $new_child_type = $new_child_type->freeze();
            }
            if (!$child_stmt_type->hasObjectType()) {
                $child_stmt_type = $new_child_type;
                $statements_analyzer->node_data->setType($child_stmt, $new_child_type);
            }

            $current_type = $child_stmt_type;
            $current_dim = $child_stmt->dim;
            $previous_child_stmt = $child_stmt;

            array_pop($var_id_additions);

            $parent_array_var_id = null;

            if ($root_var_id) {
                $extended_var_id = $root_var_id . implode('', $var_id_additions);
                $parent_array_var_id = $root_var_id . implode('', array_slice($var_id_additions, 0, -1));
                $context->vars_in_scope[$extended_var_id] = $child_stmt_type;
                $context->possibly_assigned_var_ids[$extended_var_id] = true;
                // the next array to update is the one that holds this one
                $parent_var_id = $parent_array_var_id;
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
                if ($root_var_id) {
                    if ($parent_array_var_id === $root_var_id) {
                        $rooted_parent_id = $root_var_id;
                        $root_type = $array_type;
                    } else {
                        assert($parent_array_var_id !== null);
                        $rooted_parent_id = $parent_array_var_id;
                    }

                    $context->vars_in_scope[$rooted_parent_id] = $array_type;
                }
            }
        }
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

        return $analyzed ? $statements_analyzer->node_data->getType($dim) : null;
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
                    new CodeLocation($statements_analyzer->getSource(), $root_var),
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

        return $key_atomic_type instanceof TIntRange && $key_atomic_type->dependent_list_key === $list_var_id;
    }

    /**
     * Whether the write may add the item to the array, rather than change the one it has
     *
     * @param ?string $extended_var_id the id of the item, when its key has one
     */
    private static function mayCreateItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        ?Union $key_type,
        Union $array_type,
        ?string $extended_var_id,
        ?string $array_var_id,
    ): bool {
        return !self::isKnownItem($statements_analyzer, $context, $stmt, $extended_var_id)
            && $stmt->dim !== null
            && $key_type !== null
            && self::mayLackItemUnder($array_type, $key_type, $array_var_id)
            && !self::isFirstOrLastKeyOf($statements_analyzer, $stmt->dim, $array_type, $array_var_id);
    }

    /**
     * Whether the assignment reads the item first: `$a[$k]['n'] += 1` and `$a[$k]['n']++` are analysed as
     * `$a[$k]['n'] = $a[$k]['n'] + 1`
     *
     * @psalm-mutation-free
     */
    private static function readsWrittenItem(
        ?PhpParser\Node\Expr $assign_value,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
    ): bool {
        return $assign_value instanceof PhpParser\Node\Expr\BinaryOp
            && !$assign_value instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            && $assign_value->left === $stmt;
    }

    /**
     * Whether the key is `array_key_first($a)` or `array_key_last($a)` for the array `$a`, which has items
     */
    private static function isFirstOrLastKeyOf(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $key,
        Union $array_type,
        ?string $array_var_id,
    ): bool {
        if ($array_var_id === null
            || !$key instanceof PhpParser\Node\Expr\FuncCall
            || $key->isFirstClassCallable()
            || !isset($key->getArgs()[0])
            || !in_array(
                AssertionFinder::getCalledFunctionId($key, $statements_analyzer),
                ['array_key_first', 'array_key_last'],
                true,
            )
            || self::getExtendedVarId($statements_analyzer, $key->getArgs()[0]->value) !== $array_var_id
        ) {
            return false;
        }

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNonEmptyArray
                && !($atomic_type instanceof TKeyedArray && $atomic_type->isNonEmpty())
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the array is known to have the item written to: it was written to or checked before, or a foreach is at
     * it. What is remembered of writes to another item under the same key is forgotten
     */
    private static function isKnownItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        ?string $extended_var_id,
    ): bool {
        $item_var_id = self::getIdOfWrittenItem($statements_analyzer, $context, $stmt);

        if ($item_var_id === null) {
            return false;
        }

        $is_item_of_last_write = $context->isItemOfItsLastWrite($item_var_id);

        if (!$is_item_of_last_write) {
            unset($context->arrays_before_item_writes[$item_var_id]);
        }

        if ($extended_var_id === null) {
            return $is_item_of_last_write;
        }

        return (isset($context->vars_in_scope[$extended_var_id])
                && !$context->vars_in_scope[$extended_var_id]->possibly_undefined)
            || $context->isItemOfForeach($extended_var_id);
    }

    /**
     * The type of an item, or of the new one the write may add instead, which holds only what is written
     *
     * @psalm-external-mutation-free
     */
    private static function addNewItem(Union $item_type, ?PhpParser\Node\Expr $written_dim, Codebase $codebase): Union
    {
        $array = $item_type->getAtomicTypes()['array'] ?? null;

        if ($array === null || $item_type->hasMixed()) {
            return $item_type;
        }

        if (!$array instanceof TKeyedArray || !$array->is_list || $array->fallback_params !== null) {
            return Type::combineUnionTypes($item_type, Type::getEmptyArray(), $codebase);
        }

        // each item of a tuple keeps its type, but a tuple written past its first item first is no list
        $new_array = TKeyedArray::make(
            array_map(static fn(Union $type): Union => $type->setPossiblyUndefined(true), $array->properties),
            $array->class_strings,
            null,
            $written_dim === null || ($written_dim instanceof PhpParser\Node\Scalar\Int_ && $written_dim->value === 0),
            $array->from_docblock,
        );

        return $item_type->setTypes([...$item_type->getAtomicTypes(), 'array' => $new_array]);
    }

    /**
     * Whether a write under the key may add an item to the array
     *
     * @psalm-pure
     */
    private static function mayLackItemUnder(Union $array_type, Union $key_type, ?string $array_var_id): bool
    {
        if (self::isKeyOfList($key_type, $array_var_id)) {
            return false;
        }

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray) {
                return true;
            }

            if (!$atomic_type instanceof TKeyedArray) {
                continue;
            }

            $keys = ArrayFetchAnalyzer::getItemKeysOfAWrittenKey($atomic_type, $key_type);

            if ($keys === null) {
                return true;
            }

            foreach ($keys as $key) {
                if ($atomic_type->properties[$key]->possibly_undefined) {
                    return true;
                }
            }
        }

        return false;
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
     */
    private static function removeAliasedOffsets(
        Codebase $codebase,
        Context $context,
        string $root_var_id,
        array $written_offsets,
    ): void {
        $key_types = [];
        $vars_in_scope = $context->vars_in_scope;
        $offset_prefix = $root_var_id . '[';
        $written_literal_keys = [];
        $literal_keys = [];

        foreach ($vars_in_scope + $context->list_key_bound_lists as $var_id => $_) {
            if (!str_starts_with($var_id, $offset_prefix)) {
                $offset_position = strpos($var_id, '[' . $offset_prefix);

                // the written item may be the offset of another array's item (`$b[$a['k']]`)
                while ($offset_position !== false) {
                    if (self::mayBeWritten(
                        $codebase,
                        $context,
                        $var_id,
                        $offset_position + strlen($offset_prefix),
                        $written_offsets,
                    )) {
                        $context->releaseKeysBoundToList($var_id);
                        $context->remove($var_id, false);
                        $context->removeVarFromConflictingClauses($var_id);

                        break;
                    }

                    $offset_position = strpos($var_id, '[' . $offset_prefix, $offset_position + 1);
                }

                continue;
            }

            $position = strlen($root_var_id);
            $is_written_path = true;
            $is_under_written_offset = true;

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
                    $is_under_written_offset = false;
                    break;
                }

                if ($key !== $written_key) {
                    $written_literal_key = $written_literal_keys[$depth]
                        ??= self::getOnlyLiteralKey($written_key_type) ?? false;

                    if ($written_literal_key !== false) {
                        $literal_key = $literal_keys[$key]
                            ??= self::getLiteralKeyOfOffset(substr($key, 1, -1)) ?? false;

                        // two different literal keys never alias, which spares comparing their types
                        if ($literal_key !== false && $literal_key !== $written_literal_key) {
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
                }

                $position += strlen($key);
            }

            if (!$is_written_path || ($is_under_written_offset && $position < strlen($var_id))) {
                $context->releaseKeysBoundToList($var_id);
                $context->remove($var_id, false);
                $context->removeVarFromConflictingClauses($var_id);
            }
        }
    }

    /**
     * Forgets the offsets (see removeAliasedOffsets()) of what is bound by reference to the arrays the written item is
     * in: `$d['l']['k'] = 1` writes `$r['k']` with `$r = &$d['l']`
     *
     * @param list<string> $var_id_additions
     * @param list<array{string, Union}|null> $written_offsets
     */
    private static function removeOffsetsOfBoundArrays(
        Codebase $codebase,
        Context $context,
        string $array_id,
        array $var_id_additions,
        array $written_offsets,
    ): void {
        foreach ($var_id_additions as $depth => $var_id_addition) {
            foreach ($context->getVarsBoundTo($array_id) as $bound_var_id) {
                self::removeAliasedOffsets($codebase, $context, $bound_var_id, array_slice($written_offsets, $depth));
            }

            $array_id .= $var_id_addition;
        }
    }

    /**
     * Whether a write under $written_offsets (see removeAliasedOffsets()) may change the item whose keys start at
     * $position in $var_id
     *
     * @param list<array{string, Union}|null> $written_offsets
     */
    private static function mayBeWritten(
        Codebase $codebase,
        Context $context,
        string $var_id,
        int $position,
        array $written_offsets,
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

            if ($key !== $written_offset[0]
                && !UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $written_offset[1],
                    self::getArrayKeysOfOffsetType(self::getTypeOfOffset($context, substr($key, 1, -1))),
                )
            ) {
                return false;
            }

            $position += strlen($key);
        }

        return true;
    }

    /**
     * The key a written offset is when it can only be one literal, null otherwise
     *
     * @psalm-pure
     */
    private static function getOnlyLiteralKey(Union $written_key_type): int|string|null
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
    private static function getTypeOfOffset(Context $context, string $offset): Union
    {
        $key = self::getLiteralKeyOfOffset($offset);

        if ($key !== null) {
            return is_int($key) ? Type::getInt(false, $key) : Type::getString($key);
        }

        return $context->vars_in_scope[$offset] ?? Type::getArrayKey();
    }

    /**
     * The keys an offset of this type writes to, an int for a string that may be a decimal integer, any key for an
     * offset that isn't a scalar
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
        foreach (self::getAtomicTypesOfBounds($type) as $atomic_type) {
            if (!$atomic_type instanceof TArray
                && !$atomic_type instanceof TKeyedArray
                && !$atomic_type instanceof TClassStringMap
                && !$atomic_type instanceof TNull
                && !$atomic_type instanceof TFalse
                && !$atomic_type instanceof TNever
            ) {
                return false;
            }
        }

        return true;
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
        );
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
     * @return array{TLiteralInt|TLiteralString|null, string, bool}
     */
    private static function getArrayAssignmentOffsetType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $child_stmt,
        Union $child_stmt_dim_type,
    ): array {
        if ($child_stmt->dim instanceof PhpParser\Node\Scalar\String_
            || (($child_stmt->dim instanceof PhpParser\Node\Expr\ConstFetch
                    || $child_stmt->dim instanceof PhpParser\Node\Expr\ClassConstFetch)
                && $child_stmt_dim_type->isSingleStringLiteral())
        ) {
            if ($child_stmt->dim instanceof PhpParser\Node\Scalar\String_) {
                $offset_type = Type::getAtomicStringFromLiteral($child_stmt->dim->value);
                if (!$offset_type instanceof TLiteralString) {
                    return [null, '[string]', false];
                }
            } else {
                $offset_type = $child_stmt_dim_type->getSingleStringLiteral();
            }

            $string_to_int = ArrayAnalyzer::getLiteralArrayKeyInt($offset_type->value);
            if ($string_to_int !== false) {
                $var_id_addition = '[' . $string_to_int . ']';
            } else {
                $var_id_addition = '[' . ExpressionIdentifier::quoteOffset($offset_type->value) . ']';
            }

            return [$offset_type, $var_id_addition, true];
        }

        if ($child_stmt->dim instanceof PhpParser\Node\Scalar\Int_
            || (($child_stmt->dim instanceof PhpParser\Node\Expr\ConstFetch
                    || $child_stmt->dim instanceof PhpParser\Node\Expr\ClassConstFetch)
                && $child_stmt_dim_type->isSingleIntLiteral())
        ) {
            if ($child_stmt->dim instanceof PhpParser\Node\Scalar\Int_) {
                $offset_type = new TLiteralInt($child_stmt->dim->value);
            } else {
                $offset_type = $child_stmt_dim_type->getSingleIntLiteral();
            }

            $var_id_addition = '[' . $offset_type->value . ']';

            return [$offset_type, $var_id_addition, true];
        }

        if (($child_stmt->dim instanceof PhpParser\Node\Expr\BinaryOp
                || $child_stmt->dim instanceof PhpParser\Node\Expr\UnaryMinus
                || $child_stmt->dim instanceof PhpParser\Node\Expr\UnaryPlus)
            && ($arithmetic_key = ExpressionIdentifier::getArithmeticOffsetKey($child_stmt->dim)) !== null
        ) {
            if ($child_stmt_dim_type->isSingleIntLiteral()) {
                $offset_type = $child_stmt_dim_type->getSingleIntLiteral();

                return [$offset_type, '[' . $offset_type->value . ']', true];
            }

            return [null, '[' . $arithmetic_key . ']', true];
        }

        if ($child_stmt->dim instanceof PhpParser\Node\Expr\Variable
            && is_string($child_stmt->dim->name)
        ) {
            $var_id_addition = '[$' . $child_stmt->dim->name . ']';

            return [null, $var_id_addition, true];
        }

        if ($child_stmt->dim instanceof PhpParser\Node\Expr\PropertyFetch
            && $child_stmt->dim->name instanceof PhpParser\Node\Identifier
        ) {
            $object_id = ExpressionIdentifier::getExtendedVarId(
                $child_stmt->dim->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($object_id) {
                $var_id_addition = '[' . $object_id . '->' . $child_stmt->dim->name->name . ']';
            } else {
                $var_id_addition = '[' . $child_stmt_dim_type->getId(false) . ']';
            }

            return [null, $var_id_addition, true];
        }

        if ($child_stmt->dim instanceof PhpParser\Node\Expr\ClassConstFetch
            && $child_stmt->dim->name instanceof PhpParser\Node\Identifier
            && $child_stmt->dim->class instanceof PhpParser\Node\Name
        ) {
            $object_name = ClassLikeAnalyzer::getFQCLNFromNameObject(
                $child_stmt->dim->class,
                $statements_analyzer->getAliases(),
            );
            $var_id_addition = '[' . $object_name . '::' . $child_stmt->dim->name->name . ']';

            return [null, $var_id_addition, true];
        }

        if ($child_stmt->dim instanceof PhpParser\Node\Expr\ArrayDimFetch
            && !$child_stmt_dim_type->isSingleStringLiteral()
            && !$child_stmt_dim_type->isSingleIntLiteral()
        ) {
            $item_id = ExpressionIdentifier::getIdOfItemOffset(
                $child_stmt,
                $child_stmt->dim,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($item_id !== null) {
                return [null, '[' . $item_id . ']', true];
            }
        }

        $var_id_addition = '[' . $child_stmt_dim_type->getId(false) . ']';

        return [null, $var_id_addition, false];
    }
}
