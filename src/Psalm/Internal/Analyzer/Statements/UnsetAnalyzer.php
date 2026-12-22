<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\DestructorAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\InvalidArrayAssignment;
use Psalm\Issue\InvalidScope;
use Psalm\Issue\PossiblyInvalidArrayAssignment;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_all;
use function array_key_first;
use function array_shift;
use function array_unshift;
use function count;
use function is_int;
use function is_string;
use function max;
use function strtolower;

/**
 * @internal
 */
final class UnsetAnalyzer
{
    /**
     * Marks an expression unset() is given, as opposed to one an unset expression goes through
     */
    public const TARGET_ATTRIBUTE = 'psalmUnsetTarget';

    /**
     * Marks an expression PHP fetches for unsetting rather than reads: the unset target, and the array or object
     * each element or property on its way is taken from. Accessing an element of null there is a silent no-op,
     * whereas offsets, call arguments, method receivers and dynamic names are read as usual
     */
    private const CHAIN_ATTRIBUTE = 'psalmUnsetChain';

    /**
     * Whether unset() fetches $stmt to remove something from it, so that its being null is not an error
     */
    public static function isOnTargetChain(Context $context, PhpParser\Node\Expr $stmt): bool
    {
        return $context->inside_unset && $stmt->getAttribute(self::CHAIN_ATTRIBUTE) === true;
    }

    /**
     * Whether unsetting writes the property the expression fetches: when it's the expression unset() removes, or
     * holds the array an element is removed from. An element of an object (an ArrayAccess) is removed by its
     * offsetUnset(), charged as that call, and the property keeps holding the same object
     */
    public static function writesFetchedProperty(Context $context, PhpParser\Node\Expr $stmt, ?Union $type): bool
    {
        return $context->inside_unset
            && ($stmt->getAttribute(self::TARGET_ATTRIBUTE) === true
                || $type === null
                || !$type->isObjectType());
    }

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Unset_ $stmt,
        Context $context,
    ): void {
        $context->inside_unset = true;

        foreach ($stmt->vars as $var) {
            if ($var instanceof PhpParser\Node\Expr\Variable
                && $var->name === 'this'
                && IssueBuffer::acceptsOrRecords(
                    new InvalidScope(
                        'Cannot unset $this',
                        new CodeLocation($statements_analyzer, $var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                )
            ) {
                continue;
            }

            AssignmentAnalyzer::checkConstantObjectWrite($statements_analyzer, $var);
            AssignmentAnalyzer::checkGlobalsWrite($statements_analyzer, $var);

            // unsetting an element of a variable captured by reference changes the array the reference shares, while
            // unsetting the variable only drops the closure's binding
            if ($var instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                AssignmentAnalyzer::markCapturedByRefWrite($statements_analyzer, $context, $var);
            }

            $var->setAttribute(self::TARGET_ATTRIBUTE, true);

            $chain_node = $var;
            do {
                $chain_node->setAttribute(self::CHAIN_ATTRIBUTE, true);
                $chain_node = $chain_node instanceof PhpParser\Node\Expr\ArrayDimFetch
                    || $chain_node instanceof PhpParser\Node\Expr\PropertyFetch
                    ? $chain_node->var
                    : null;
            } while ($chain_node !== null);

            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            ExpressionAnalyzer::analyze($statements_analyzer, $var, $context);

            $context->inside_general_use = $was_inside_general_use;

            if ($var instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                $container_type = $statements_analyzer->node_data->getType($var->var);

                if ($container_type !== null && $container_type->hasString()) {
                    // PHP throws an Error for a string, whatever the offset is
                    $issue_location = new CodeLocation($statements_analyzer, $var);
                    IssueBuffer::maybeAdd(
                        $container_type->isString()
                            ? new InvalidArrayAssignment(
                                'Cannot unset an offset of a string, ' . $container_type->getId() . ' given',
                                $issue_location,
                            )
                            : new PossiblyInvalidArrayAssignment(
                                'Cannot unset an offset of a string, possibly given ' . $container_type->getId(),
                                $issue_location,
                            ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }

            self::chargeWrite($statements_analyzer, $var, $context);

            $var_id = ExpressionIdentifier::getExtendedVarId(
                $var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($var_id) {
                $unset_type = $var instanceof PhpParser\Node\Expr\Variable
                    ? $context->vars_in_scope[$var_id] ?? null
                    : $statements_analyzer->node_data->getType($var);

                if ($unset_type !== null) {
                    // the object the variable, property or array element holds may die here
                    DestructorAnalyzer::chargeDestruction(
                        $statements_analyzer,
                        $context,
                        $unset_type,
                        $var_id,
                        $stmt,
                    );
                }

                FunctionLikeAnalyzer::unbindByRefParam($statements_analyzer->codebase, $context, $var_id);

                $context->forgetMethodResultsDependingOn($var_id);
                $context->remove($var_id);
                $context->forgetFoundProperty($var_id);
                // unsetting `$o->{$p}` unsets one of the properties `$p` names
                $context->forgetPropertiesAliasedBy($var_id);
                // "possibly assigned" also stands for "possibly unset": either way it differs from the outer scope
                $context->possibly_assigned_var_ids[$var_id] = true;
                unset($context->references_possibly_from_confusing_scope[$var_id]);
            } elseif ($var instanceof PhpParser\Node\Expr\PropertyFetch) {
                $object_var_id = ExpressionIdentifier::getExtendedVarId(
                    $var->var,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                );

                if ($object_var_id !== null) {
                    // a name that isn't known may be the name of any property of the object
                    $context->forgetFoundProperty($object_var_id . '->{}');
                }
            }

            if ($var instanceof PhpParser\Node\Expr\ArrayDimFetch && $var->dim) {
                $root_var_id = ExpressionIdentifier::getExtendedVarId(
                    $var->var,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                );

                $key_type = $statements_analyzer->node_data->getType($var->dim);
                if ($root_var_id && isset($context->vars_in_scope[$root_var_id]) && $key_type) {
                    $old_type = $context->vars_in_scope[$root_var_id];
                    $context->vars_in_scope[$root_var_id] = self::taintUnsetOffset(
                        $statements_analyzer,
                        $var,
                        $root_var_id,
                        $old_type,
                        new Union(self::removeOffset(
                            $statements_analyzer->codebase,
                            $old_type,
                            $key_type,
                        )),
                        $key_type,
                    );

                    self::recordPropertyUnset(
                        $statements_analyzer,
                        $var,
                        $var->dim,
                        $root_var_id,
                        $old_type,
                        $context->vars_in_scope[$root_var_id],
                        $context,
                    );

                    $context->possibly_assigned_var_ids[$root_var_id] = true;

                    $context->forgetFunctionCallsDependingOn($root_var_id);
                    $context->releaseKeysBoundToList($root_var_id);
                    $context->removeVarFromConflictingClauses(
                        $root_var_id,
                        $context->vars_in_scope[$root_var_id],
                        $statements_analyzer,
                    );

                    self::updateHoldingArrays(
                        $statements_analyzer,
                        $context,
                        $var->var,
                        $context->vars_in_scope[$root_var_id],
                        [$key_type],
                    );
                }
            }

            if ($var instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                ArrayAssignmentAnalyzer::removeAliasedOffsetsOfUnset($statements_analyzer, $context, $var);
            }
        }

        $context->inside_unset = false;
    }

    /**
     * Unsetting an element writes the variable holding the array, while unsetting a variable only drops the binding of
     * the local scope, unless it is a superglobal
     */
    private static function chargeWrite(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $var,
        Context $context,
    ): void {
        $root = $var;

        while ($root instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $root = $root->var;

            $container_type = $statements_analyzer->node_data->getType($root);

            // its offsetUnset() or offsetGet() is charged instead: what holds the object is not written. Nothing is
            // removed from null
            if ($container_type !== null
                && array_all(
                    $container_type->getAtomicTypes(),
                    static fn(Atomic $type): bool => $type instanceof TNull || $type->isObjectType(),
                )
            ) {
                return;
            }
        }

        if ($root instanceof PhpParser\Node\Expr\Variable
            && is_string($root->name)
            && ($root !== $var || VariableFetchAnalyzer::isSuperGlobal('$' . $root->name))
        ) {
            AssignmentAnalyzer::chargeRootWrite($statements_analyzer, $context, $root, $root->name, $root !== $var);
        }
    }

    /**
     * Removing the element $key of the array $array_var_id, of type $old_type, that a property holds may leave it
     * with a value the type of the property does not allow. The method may still give it an allowed one, so this is
     * checked where the method returns
     */
    private static function recordPropertyUnset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $var,
        PhpParser\Node\Expr $key,
        string $array_var_id,
        Union $old_type,
        Union $new_type,
        Context $context,
    ): void {
        $source = $statements_analyzer->getSource();

        if (!$source instanceof FunctionLikeAnalyzer || $context->collect_initializations || $old_type->hasMixed()) {
            return;
        }

        $property_ids = [];
        $declared_type = AssignmentAnalyzer::getReferencedPropertyType(
            $statements_analyzer,
            $var->var,
            $context,
            $property_ids,
        );

        if ($declared_type === null || $declared_type->hasMixed() || $property_ids === []) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        if (!UnionTypeComparator::isContainedBy($codebase, $old_type, $declared_type, true, true)) {
            return;
        }

        $array_type = $old_type->getAtomicTypes()['array'] ?? null;

        // the type of the array in the context does not say that it keeps an element of several, or stays a list
        if (($array_type instanceof TNonEmptyArray && max($array_type->count ?? 1, $array_type->min_count ?? 1) > 1)
            || (self::isLastKeyOf($statements_analyzer, $key, $array_var_id)
                && (($array_type instanceof TKeyedArray && $array_type->getMinCount() > 1)
                    || UnionTypeComparator::isContainedBy($codebase, Type::getEmptyArray(), $declared_type)))
        ) {
            $source->forgetPropertyUnset($array_var_id);
        } elseif (!UnionTypeComparator::isContainedBy($codebase, $new_type, $declared_type, true, true)) {
            $source->recordPropertyUnset(
                $array_var_id,
                $property_ids[0],
                $declared_type,
                new CodeLocation($source, $var),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Whether $key is `count($list) - 1` or `array_key_last($list)`, the list being the variable $list_var_id
     */
    private static function isLastKeyOf(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $key,
        string $list_var_id,
    ): bool {
        $function_id = 'array_key_last';

        if ($key instanceof PhpParser\Node\Expr\BinaryOp\Minus
            && $key->right instanceof PhpParser\Node\Scalar\Int_
            && $key->right->value === 1
        ) {
            $key = $key->left;
            $function_id = 'count';
        }

        return $key instanceof PhpParser\Node\Expr\FuncCall
            && $key->name instanceof PhpParser\Node\Name
            && strtolower($key->name->getLast()) === $function_id
            && isset($key->args[0])
            && !isset($key->args[1])
            && $key->args[0] instanceof PhpParser\Node\Arg
            && ExpressionIdentifier::getExtendedVarId(
                $key->args[0]->value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            ) === $list_var_id;
    }

    /**
     * The atomic types of $array_type once its element under $key_type is unset
     *
     * @return non-empty-list<Atomic>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function removeOffset(Codebase $codebase, Union $array_type, Union $key_type): array
    {
        $root_types = [];

        foreach ($array_type->getAtomicTypes() as $atomic_root_type) {
            if ($atomic_root_type instanceof TKeyedArray
                && $atomic_root_type->disjoint_shapes !== null
                && ($key_type->isSingleIntLiteral() || $key_type->isSingleStringLiteral())
            ) {
                // each shape loses its own item under the key
                $shapes_left = [];
                foreach ($atomic_root_type->disjoint_shapes as $shape) {
                    foreach (self::removeOffset($codebase, new Union([$shape]), $key_type) as $shape_left) {
                        $shapes_left[] = $shape_left;
                    }
                }
                foreach (TypeCombiner::combine($shapes_left, $codebase)->getAtomicTypes() as $shape_left) {
                    $root_types[] = $shape_left;
                }
            } elseif ($atomic_root_type instanceof TKeyedArray) {
                $key_value = null;
                if ($key_type->isSingleIntLiteral()) {
                    $key_value = $key_type->getSingleIntLiteral()->value;
                } elseif ($key_type->isSingleStringLiteral()) {
                    $key_value = $key_type->getSingleStringLiteral()->value;
                }
                if ($key_value !== null) {
                    $properties = $atomic_root_type->properties;
                    $is_list = $atomic_root_type->is_list;
                    $list_key = null;
                    if ($atomic_root_type->fallback_params) {
                        $is_list = false;
                    } elseif (isset($properties[$key_value])) {
                        if ($is_list
                            && $key_value !== count($properties)-1
                        ) {
                            $is_list = false;
                        }
                    }
                    unset($properties[$key_value]);

                    if ($atomic_root_type->is_list && !$is_list && is_int($key_value)) {
                        if ($key_value === 0) {
                            $list_key = Type::getIntRange(1, null);
                        } elseif ($key_value === 1) {
                            $list_key = new Union([
                                new TLiteralInt(0),
                                new TIntRange(2, null),
                            ]);
                        } else {
                            $list_key = new Union([
                                new TIntRange(0, $key_value-1),
                                new TIntRange($key_value+1, null),
                            ]);
                        }
                    }

                    if (!$properties) {
                        if ($atomic_root_type->fallback_params) {
                            $root_types [] =
                                new TArray([
                                    $list_key ?? $atomic_root_type->fallback_params[0],
                                    $atomic_root_type->fallback_params[1],
                                ])
                            ;
                        } else {
                            $root_types [] =
                                new TArray([
                                    new Union([new TNever]),
                                    new Union([new TNever]),
                                ])
                            ;
                        }
                    } else {
                        $root_types []= TKeyedArray::make(
                            $properties,
                            null,
                            $atomic_root_type->fallback_params ? [
                                $list_key ?? $atomic_root_type->fallback_params[0],
                                $atomic_root_type->fallback_params[1],
                            ] : null,
                            $is_list,
                        );
                    }
                } else {
                    $properties = [];
                    foreach ($atomic_root_type->properties as $key => $type) {
                        $properties[$key] = $type->setPossiblyUndefined(true);
                    }
                    $root_types []= TKeyedArray::make(
                        $properties,
                        null,
                        $atomic_root_type->fallback_params,
                        false,
                    );
                }
            } elseif ($atomic_root_type instanceof TNonEmptyArray) {
                $root_types []= new TArray($atomic_root_type->type_params);
            } elseif ($atomic_root_type instanceof TNonEmptyMixed) {
                $root_types []= new TMixed();
            } else {
                $root_types []= $atomic_root_type;
            }
        }

        return $root_types;
    }

    /**
     * Gives the arrays $child_expr is an element of, up to the root variable or property, the type they have once
     * $child_expr has become $child_type by unsetting the element under the keys $path in it
     *
     * @param non-empty-list<Union> $path
     */
    private static function updateHoldingArrays(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $child_expr,
        Union $child_type,
        array $path,
    ): void {
        $codebase = $statements_analyzer->codebase;

        while ($child_expr instanceof PhpParser\Node\Expr\ArrayDimFetch && $child_expr->dim) {
            $parent_var_id = ExpressionIdentifier::getExtendedVarId(
                $child_expr->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
            $key_type = $statements_analyzer->node_data->getType($child_expr->dim);

            if ($parent_var_id === null || $key_type === null || !isset($context->vars_in_scope[$parent_var_id])) {
                return;
            }

            $parent_type = self::replaceElement(
                $codebase,
                $context->vars_in_scope[$parent_var_id],
                $key_type,
                $child_type,
                $path,
            );

            // an ArrayAccess object holds the element, and stays the same object
            if ($parent_type === null) {
                return;
            }

            $context->vars_in_scope[$parent_var_id] = $parent_type;
            $context->possibly_assigned_var_ids[$parent_var_id] = true;
            $context->releaseKeysBoundToList($parent_var_id);
            $context->removeVarFromConflictingClauses($parent_var_id, $parent_type, $statements_analyzer);

            $child_expr = $child_expr->var;
            $child_type = $parent_type;
            array_unshift($path, $key_type);
        }
    }

    /**
     * $array_type once the element under the keys $path is unset in its element under $key_type. That element
     * becomes $element_type when given and $key_type is a single key, otherwise each element $key_type may be is
     * computed from its own type. Null when $array_type holds no array
     *
     * @param non-empty-list<Union> $path
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function replaceElement(
        Codebase $codebase,
        Union $array_type,
        Union $key_type,
        ?Union $element_type,
        array $path,
    ): ?Union {
        // the keys the element may be under, null when it may be under any
        $keys = [];
        foreach ($key_type->getAtomicTypes() as $atomic_key_type) {
            if (!$atomic_key_type instanceof TLiteralInt && !$atomic_key_type instanceof TLiteralString) {
                $keys = null;
                break;
            }
            $keys[$atomic_key_type->value] = true;
        }

        $key = $keys !== null && count($keys) === 1 ? array_key_first($keys) : null;

        $atomic_types = [];
        $changed = false;
        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray && $atomic_type->disjoint_shapes !== null && $key !== null) {
                $changed = true;
                $replaced_shapes = [];
                foreach ($atomic_type->disjoint_shapes as $shape) {
                    $replaced = self::replaceElement($codebase, new Union([$shape]), $key_type, $element_type, $path);
                    foreach (($replaced ?? new Union([$shape]))->getAtomicTypes() as $replaced_shape) {
                        $replaced_shapes[] = $replaced_shape;
                    }
                }
                foreach (TypeCombiner::combine($replaced_shapes, $codebase)->getAtomicTypes() as $replaced_type) {
                    $atomic_types[] = $replaced_type;
                }
                continue;
            } elseif ($atomic_type instanceof TKeyedArray) {
                $changed = true;
                $properties = $atomic_type->properties;
                $fallback_params = $atomic_type->fallback_params;

                if ($key !== null && isset($properties[$key])) {
                    $properties[$key] = ($element_type !== null
                        ? self::replaceWithElement($properties[$key], $element_type)
                        : self::removePath($codebase, $properties[$key], $path)
                    )->setPossiblyUndefined($properties[$key]->possibly_undefined);
                } else {
                    foreach ($properties as $property_key => $property) {
                        if ($keys === null || isset($keys[$property_key])) {
                            $properties[$property_key] = Type::combineUnionTypes(
                                $property,
                                self::removePath($codebase, $property, $path),
                                $codebase,
                            )->setPossiblyUndefined($property->possibly_undefined);
                        }
                    }

                    if ($fallback_params !== null) {
                        $fallback_params[1] = Type::combineUnionTypes(
                            $fallback_params[1],
                            self::removePath($codebase, $fallback_params[1], $path),
                            $codebase,
                        );
                    }
                }

                $new_atomic_type = TKeyedArray::make(
                    $properties,
                    $atomic_type->class_strings,
                    $fallback_params,
                    $atomic_type->is_list,
                    $atomic_type->from_docblock,
                );

                // an element of a callable array is an object or a string, which unsetting through keeps
                $atomic_type = $atomic_type->is_callable && $new_atomic_type instanceof TKeyedArray
                    ? $new_atomic_type->setIsCallable(true)
                    : $new_atomic_type;
            } elseif ($atomic_type instanceof TArray && !$atomic_type->type_params[1]->isNever()) {
                $changed = true;
                $atomic_type = $atomic_type->setTypeParams([
                    $atomic_type->type_params[0],
                    Type::combineUnionTypes(
                        $atomic_type->type_params[1],
                        self::removePath($codebase, $atomic_type->type_params[1], $path),
                        $codebase,
                    ),
                ]);
            }

            $atomic_types[] = $atomic_type;
        }

        return $changed ? $array_type->getBuilder()->setTypes($atomic_types)->freeze() : null;
    }

    /**
     * The element $old_type of an array, replaced by $element_type, the type of that element in the context: reading
     * it where it's missing gives null, but unsetting from it doesn't create it
     *
     * @psalm-pure
     */
    private static function replaceWithElement(Union $old_type, Union $element_type): Union
    {
        if ($old_type->hasNull() || !$element_type->hasNull()) {
            return $element_type;
        }

        if ($element_type->isNull()) {
            return Type::getNever();
        }

        $element_type_builder = $element_type->getBuilder();
        $element_type_builder->removeType('null');

        return $element_type_builder->freeze();
    }

    /**
     * $type once the element under the keys $path is unset in it
     *
     * @param non-empty-list<Union> $path
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function removePath(Codebase $codebase, Union $type, array $path): Union
    {
        $key_type = array_shift($path);

        if ($path === []) {
            return $type->getBuilder()->setTypes(self::removeOffset($codebase, $type, $key_type))->freeze();
        }

        return self::replaceElement($codebase, $type, $key_type, null, $path) ?? $type;
    }

    /**
     * The array $root_var_id is once its offset $var is unset, of type $new_type: what it held under its other keys
     * flows into it, not what it held under that key (see ArrayAssignmentAnalyzer::getOverwritePathType()). Only
     * for a single literal key: for any other, the array keeps the nodes it had, since what it held under each of
     * the keys may still be there.
     */
    private static function taintUnsetOffset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $var,
        string $root_var_id,
        Union $old_type,
        Union $new_type,
        Union $key_type,
    ): Union {
        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();

        if ($key_type->isSingleStringLiteral()) {
            $key = $key_type->getSingleStringLiteral();
        } elseif ($key_type->isSingleIntLiteral()) {
            $key = $key_type->getSingleIntLiteral();
        } else {
            return $new_type->setParentNodes($old_type->parent_nodes);
        }

        if ($graph === null || $old_type->parent_nodes === []) {
            return $new_type;
        }

        $node = DataFlowNode::getForAssignment(
            $root_var_id,
            new CodeLocation($statements_analyzer, $var->var),
        );

        $graph->addNode($node);

        $path_type = ArrayAssignmentAnalyzer::getOverwritePathType($old_type, $key);

        foreach ($old_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $node, $path_type);
        }

        return $new_type->setParentNodes([$node->id => $node]);
    }
}
