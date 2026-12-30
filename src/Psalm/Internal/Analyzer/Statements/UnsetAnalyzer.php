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
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\DestructorAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\ImpureStaticProperty;
use Psalm\Issue\InvalidArrayAssignment;
use Psalm\Issue\InvalidScope;
use Psalm\Issue\PossiblyInvalidArrayAssignment;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_all;
use function array_pop;
use function array_shift;
use function array_unshift;
use function array_values;
use function count;
use function end;
use function implode;
use function is_int;
use function is_string;
use function max;
use function strlen;
use function substr;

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
     *
     * @psalm-capabilities read-props
     */
    public static function isOnTargetChain(Context $context, PhpParser\Node\Expr $stmt): bool
    {
        return $context->inside_unset && $stmt->getAttribute(self::CHAIN_ATTRIBUTE) === true;
    }

    /**
     * Whether unsetting writes the property the expression fetches: when it's the expression unset() removes, or
     * holds the array an element is removed from. An element of an object (an ArrayAccess) is removed by its
     * offsetUnset(), charged as that call, and the property keeps holding the same object
     *
     * @psalm-capabilities read-props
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
                self::checkContainer($statements_analyzer, $var);
            }

            self::chargeWrite($statements_analyzer, $var, $context);
            PropertyWrites::record($statements_analyzer, $context, $var);

            self::forgetUnset($statements_analyzer, $stmt, $var, $context);

            if ($var instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                self::updateHoldingArrays($statements_analyzer, $context, $var);
            }
        }

        $context->inside_unset = false;
    }

    /**
     * PHP throws an Error when an offset of a string is unset, whatever the offset is
     */
    private static function checkContainer(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $var,
    ): void {
        $container_type = $statements_analyzer->node_data->getType($var->var);

        if ($container_type === null || !$container_type->hasString()) {
            return;
        }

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

    /**
     * Forgets what is known of the variable, property or array element $var
     */
    private static function forgetUnset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Unset_ $stmt,
        PhpParser\Node\Expr $var,
        Context $context,
    ): void {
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

            if ($var instanceof PhpParser\Node\Expr\PropertyFetch && $var->name instanceof PhpParser\Node\Identifier) {
                $object_id = ExpressionIdentifier::getExtendedVarId(
                    $var->var,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                );

                if ($object_id !== null && isset($context->vars_in_scope[$object_id])) {
                    $context->vars_in_scope[$object_id] = CallAnalyzer::removePropertyFromCreationShape(
                        $statements_analyzer->codebase,
                        $context->vars_in_scope[$object_id],
                        $var->name->name,
                    );
                    CallAnalyzer::updateEnclosingCreationShapes($statements_analyzer->codebase, $context, $object_id);
                }
            }
            // unsetting `$o->{$p}` unsets one of the properties `$p` names
            $context->forgetPropertiesAliasedBy($var_id);
            // "possibly assigned" also stands for "possibly unset": either way it differs from the outer scope
            $context->possibly_assigned_var_ids[$var_id] = true;
            unset($context->references_possibly_from_confusing_scope[$var_id]);

            if ($var instanceof PhpParser\Node\Expr\PropertyFetch
                && ($property_name = self::getPropertyName($statements_analyzer, $var)) !== null
            ) {
                $object_var_id = ExpressionIdentifier::getExtendedVarId(
                    $var->var,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                );

                if ($object_var_id !== null && isset($context->vars_in_scope[$object_var_id])) {
                    $context->vars_in_scope[$object_var_id] = self::markShapePropertyUnset(
                        $context->vars_in_scope[$object_var_id],
                        $property_name,
                    );
                }
            }
        } elseif ($var instanceof PhpParser\Node\Expr\PropertyFetch) {
            $object_var_id = ExpressionIdentifier::getExtendedVarId(
                $var->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($object_var_id !== null) {
                // a name that isn't known may be the name of any property of the object
                $context->forgetFoundProperty($object_var_id . '->{}');

                if (isset($context->vars_in_scope[$object_var_id])) {
                    $codebase = $statements_analyzer->codebase;
                    $context->vars_in_scope[$object_var_id] = CallAnalyzer::makeCreationShapePropertiesOptional(
                        $codebase,
                        $context->vars_in_scope[$object_var_id],
                    );
                    CallAnalyzer::updateEnclosingCreationShapes($codebase, $context, $object_var_id);
                }
            }
        }
    }

    /**
     * The name of the property, also when it is given by an expression of a single literal string
     *
     * @psalm-capabilities read-props
     */
    private static function getPropertyName(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $var,
    ): ?string {
        if ($var->name instanceof PhpParser\Node\Identifier) {
            return $var->name->name;
        }

        $name_type = $statements_analyzer->node_data->getType($var->name);

        return $name_type !== null && $name_type->isSingleStringLiteral()
            ? $name_type->getSingleStringLiteral()->value
            : null;
    }

    /**
     * An object shape records that a property it has is unset: the property is no longer set, and a value assigned to
     * it later is still a property of the shape
     *
     * @psalm-pure
     */
    private static function markShapePropertyUnset(Union $object_type, string $property_name): Union
    {
        $atomic_types = [];
        $changed = false;

        foreach ($object_type->getAtomicTypes() as $atomic_type) {
            $new_atomic_type = self::markShapePropertyUnsetInAtomic($atomic_type, $property_name);
            $changed = $changed || $new_atomic_type !== $atomic_type;
            $atomic_types[] = $new_atomic_type;
        }

        return $changed ? $object_type->setTypes($atomic_types) : $object_type;
    }

    /**
     * @psalm-pure
     */
    private static function markShapePropertyUnsetInAtomic(Atomic $atomic_type, string $property_name): Atomic
    {
        if ($atomic_type instanceof TObjectWithProperties) {
            return self::markPropertyOfShapeUnset($atomic_type, $property_name);
        }

        if (!$atomic_type instanceof TNamedObject || $atomic_type->extra_types === []) {
            return $atomic_type;
        }

        $extra_types = [];
        foreach ($atomic_type->extra_types as $key => $extra_type) {
            $extra_types[$key] = $extra_type instanceof TObjectWithProperties
                ? self::markPropertyOfShapeUnset($extra_type, $property_name)
                : $extra_type;
        }

        return $atomic_type->setIntersectionTypes($extra_types);
    }

    /**
     * @psalm-pure
     */
    private static function markPropertyOfShapeUnset(
        TObjectWithProperties $shape,
        string $property_name,
    ): TObjectWithProperties {
        if (!isset($shape->properties[$property_name])) {
            return $shape;
        }

        $properties = $shape->properties;
        $properties[$property_name] = Type::getNever()->setPossiblyUndefined(true);

        return $shape->setProperties($properties);
    }

    /**
     * Unsetting an element writes the variable or static property holding the array, while unsetting a variable only
     * drops the binding of the local scope, unless it is a superglobal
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
        } elseif ($root instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
            $statements_analyzer->signalMutation(
                Capabilities::WRITE_GLOBALS,
                $context,
                'writing a static property',
                ImpureStaticProperty::class,
                $root,
            );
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
            && $statements_analyzer->codebase->functions->getCalledFunctionAmong(
                $key->name,
                $statements_analyzer,
                [$function_id],
            ) !== null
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
     * $array_type once its element under $key_type is unset
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private static function removeOffset(Codebase $codebase, Union $array_type, Union $key_type): Union
    {
        $key = ArrayAssignmentAnalyzer::getOnlyLiteralKey($key_type);
        $atomic_types = [];

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray && $key === null) {
                $atomic_types[] = self::removeItemUnderOneOf($atomic_type, $key_type);
            } elseif ($atomic_type instanceof TKeyedArray && $atomic_type->disjoint_shapes !== null) {
                // each shape loses its own item under the key
                $shapes_left = [];
                foreach ($atomic_type->disjoint_shapes as $shape) {
                    $shapes_left[] = self::removeItem($shape, $key);
                }
                foreach (TypeCombiner::combine($shapes_left, $codebase)->getAtomicTypes() as $shape_left) {
                    $atomic_types[] = $shape_left;
                }
            } elseif ($atomic_type instanceof TKeyedArray) {
                $atomic_types[] = self::removeItem($atomic_type, $key);
            } elseif ($atomic_type instanceof TNonEmptyArray) {
                $atomic_types[] = new TArray($atomic_type->type_params, $atomic_type->from_docblock);
            } elseif ($atomic_type instanceof TNonEmptyMixed) {
                $atomic_types[] = new TMixed(false, $atomic_type->from_docblock);
            } else {
                $atomic_types[] = $atomic_type;
            }
        }

        return $atomic_types === array_values($array_type->getAtomicTypes())
            ? $array_type
            : $array_type->setTypes($atomic_types);
    }

    /**
     * $shape once its item under $key is unset
     *
     * @psalm-pure
     */
    private static function removeItem(TKeyedArray $shape, int|string $key): TKeyedArray|TArray
    {
        $properties = $shape->properties;
        $fallback_params = $shape->fallback_params;
        $is_list = $shape->is_list;
        $next_key = $shape->next_key;

        if ($fallback_params === null ? !isset($properties[$key]) : $is_list && (is_string($key) || $key < 0)) {
            return $shape;
        }

        if ($fallback_params !== null) {
            if ($is_list) {
                $fallback_params[0] = match ($key) {
                    0 => Type::getIntRange(1, null),
                    1 => new Union([new TLiteralInt(0), new TIntRange(2, null)]),
                    default => new Union([new TIntRange(0, $key - 1), new TIntRange($key + 1, null)]),
                };
            }
            $is_list = false;
        } elseif ($is_list) {
            $next_key = $shape->getNextKey();
            $is_list = $key === count($properties) - 1;
        } elseif (is_int($key)) {
            $next_key = false;
        }

        unset($properties[$key]);

        if ($properties === []) {
            return $fallback_params !== null
                ? new TArray($fallback_params, $shape->from_docblock)
                : Type::getEmptyArrayAtomic()->setNextKey($next_key);
        }

        $shape_left = TKeyedArray::make(
            $properties,
            $shape->class_strings,
            $fallback_params,
            $is_list,
            $shape->from_docblock,
        )->setNextKey($next_key);

        return $shape_left instanceof TKeyedArray
            ? $shape_left->setRefinesNativeArray($shape->refines_native_array)
            : $shape_left;
    }

    /**
     * $shape once its item under one of the keys $key_type can be is unset
     *
     * @psalm-pure
     */
    private static function removeItemUnderOneOf(TKeyedArray $shape, Union $key_type): TKeyedArray|TArray
    {
        $properties = $shape->properties;
        $may_remove = $shape->fallback_params !== null;

        foreach ($properties as $key => $property) {
            if (self::canBeKey($key_type, $key)) {
                $properties[$key] = $property->setPossiblyUndefined(true);
                $may_remove = true;
            }
        }

        return $may_remove
            ? TKeyedArray::make(
                $properties,
                $shape->class_strings,
                $shape->fallback_params,
                false,
                $shape->from_docblock,
            )
            : $shape;
    }

    /**
     * Whether an offset of type $key_type can be the key $key of an array
     *
     * @psalm-pure
     */
    private static function canBeKey(Union $key_type, int|string $key): bool
    {
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralInt || $atomic_type instanceof TLiteralString) {
                // PHP takes a decimal integer string as that integer
                $can_be_key = (string) $atomic_type->value === (string) $key;
            } elseif ($atomic_type instanceof TIntRange) {
                $can_be_key = is_int($key) && $atomic_type->contains($key);
            } else {
                $can_be_key = is_int($key) || !$atomic_type instanceof TInt;
            }

            if ($can_be_key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gives the arrays $var is an element of, up to the root variable or property, the type they have once it is unset
     */
    private static function updateHoldingArrays(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ArrayDimFetch $var,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $var_id = ExpressionIdentifier::getExtendedVarId(
            $var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        $path = [];
        $element = $var;
        $element_type = null;
        $forgets_taints = true;

        while ($element instanceof PhpParser\Node\Expr\ArrayDimFetch && $element->dim) {
            $array_var_id = ExpressionIdentifier::getExtendedVarId(
                $element->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
            $key_type = $statements_analyzer->node_data->getType($element->dim);

            if ($array_var_id === null || $key_type === null || !isset($context->vars_in_scope[$array_var_id])) {
                return;
            }

            $old_type = $context->vars_in_scope[$array_var_id];
            $new_type = $path === []
                ? self::removeOffset($codebase, $old_type, $key_type)
                : self::replaceElement($codebase, $old_type, $key_type, $element_type, $path);

            // an ArrayAccess object holds the element, and stays the same object
            if ($new_type === null) {
                return;
            }

            if ($forgets_taints) {
                $tainted_type = self::taintHoldingArray(
                    $statements_analyzer,
                    $element,
                    $array_var_id,
                    $old_type,
                    $new_type,
                    $key_type,
                    $element_type,
                );
                $forgets_taints = $tainted_type !== null;
                $new_type = $tainted_type ?? $new_type;
            }

            $context->vars_in_scope[$array_var_id] = $new_type;

            if ($element === $var) {
                self::recordPropertyUnset(
                    $statements_analyzer,
                    $var,
                    $element->dim,
                    $array_var_id,
                    $old_type,
                    $new_type,
                    $context,
                );
            }

            $context->possibly_assigned_var_ids[$array_var_id] = true;
            $context->forgetFunctionCallsDependingOn($array_var_id);
            $context->releaseKeysBoundToList($array_var_id);
            $context->removeVarFromConflictingClauses($array_var_id, $new_type, $statements_analyzer);

            array_unshift($path, $key_type);
            self::updateBoundArrays(
                $statements_analyzer,
                $context,
                $array_var_id,
                $var_id !== null ? substr($var_id, strlen($array_var_id)) : null,
                $path,
            );

            $element = $element->var;
            $element_type = $new_type;
        }
    }

    /**
     * Removes the element unset under the keys $path of the array $array_var_id (`['x']['y']`, $offsets, when they can
     * be named) from what is, or may be, bound to that array by reference, and from the arrays holding it
     *
     * @param non-empty-list<Union> $path
     */
    private static function updateBoundArrays(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $array_var_id,
        ?string $offsets,
        array $path,
    ): void {
        if ($context->references_in_scope) {
            $referenced_id = $context->getReferencedVarId($array_var_id);

            foreach ([$referenced_id => $referenced_id] + $context->references_in_scope as $bound_var_id => $_) {
                // it shares the type of the array already
                if ($bound_var_id !== $array_var_id
                    && isset($context->vars_in_scope[$bound_var_id])
                    && $context->getReferencedVarId($bound_var_id) === $referenced_id
                ) {
                    if ($offsets !== null) {
                        $context->remove($bound_var_id . $offsets);
                        $context->removeVarFromConflictingClauses($bound_var_id . $offsets);
                    }

                    self::updateArraysHoldingItem($statements_analyzer, $context, $bound_var_id, $path, false);
                }
            }
        }

        foreach ($context->references_possibly_bound_to[$array_var_id] ?? [] as $target_id => $_) {
            if (isset($context->vars_in_scope[$target_id])) {
                self::removeFromBoundArray($statements_analyzer, $context, $target_id, $path, true);
            }

            // an item bound by reference stays so where the array is not the one written
            $context->forgetDescendantsOf($target_id);
            self::updateArraysHoldingItem($statements_analyzer, $context, $target_id, $path, true);
        }
    }

    /**
     * Removes the element unset under the keys $path of the item $item_id (`$a['k']`) from the arrays holding the item
     *
     * @param non-empty-list<Union> $path
     */
    private static function updateArraysHoldingItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $item_id,
        array $path,
        bool $is_possible,
    ): void {
        $key_parts = Reconciler::breakUpPathIntoParts($item_id);

        while (count($key_parts) > 3 && end($key_parts) === ']') {
            array_pop($key_parts);
            $offset = array_pop($key_parts);
            array_pop($key_parts);
            $array_id = implode('', $key_parts);

            if ($offset === null || !isset($context->vars_in_scope[$array_id])) {
                return;
            }

            array_unshift($path, ArrayAssignmentAnalyzer::getTypeOfOffset($context, $offset));
            self::removeFromBoundArray($statements_analyzer, $context, $array_id, $path, $is_possible);
        }
    }

    /**
     * @param non-empty-list<Union> $path
     */
    private static function removeFromBoundArray(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $array_id,
        array $path,
        bool $is_possible,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $old_type = $context->vars_in_scope[$array_id];
        $new_type = self::removePath($codebase, $old_type, $path);

        if ($is_possible) {
            $new_type = Type::combineUnionTypes($old_type, $new_type, $codebase);
        }

        $context->vars_in_scope[$array_id] = $new_type;
        $context->possibly_assigned_var_ids[$array_id] = true;
        $context->removeVarFromConflictingClauses($array_id, $new_type, $statements_analyzer);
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
        $key = ArrayAssignmentAnalyzer::getOnlyLiteralKey($key_type);

        $atomic_types = [];
        $changed = false;
        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray && $atomic_type->disjoint_shapes !== null && $key !== null) {
                $changed = true;
                $shapes = [];
                foreach ($atomic_type->disjoint_shapes as $shape) {
                    $shapes[] = self::replaceItem($codebase, $shape, $key_type, $key, $element_type, $path);
                }
                foreach (TypeCombiner::combine($shapes, $codebase)->getAtomicTypes() as $shape) {
                    $atomic_types[] = $shape;
                }
                continue;
            }

            if ($atomic_type instanceof TKeyedArray) {
                $changed = true;
                $atomic_type = self::replaceItem($codebase, $atomic_type, $key_type, $key, $element_type, $path);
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

        return $changed ? $array_type->setTypes($atomic_types) : null;
    }

    /**
     * $shape once the element under the keys $path is unset in its item under $key_type (see replaceElement()), which
     * is $key when it can only be one
     *
     * @param non-empty-list<Union> $path
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function replaceItem(
        Codebase $codebase,
        TKeyedArray $shape,
        Union $key_type,
        int|string|null $key,
        ?Union $element_type,
        array $path,
    ): TKeyedArray|TArray {
        $properties = $shape->properties;
        $fallback_params = $shape->fallback_params;

        if ($key !== null && isset($properties[$key])) {
            $properties[$key] = ($element_type !== null
                ? self::replaceWithElement($properties[$key], $element_type)
                : self::removePath($codebase, $properties[$key], $path)
            )->setPossiblyUndefined($properties[$key]->possibly_undefined);
        } else {
            foreach ($properties as $property_key => $property) {
                if (self::canBeKey($key_type, $property_key)) {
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

        // the item of a callable array is an object or a string, which unsetting through keeps
        return $shape->withItems($properties, $fallback_params);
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
            return self::removeOffset($codebase, $type, $key_type);
        }

        return self::replaceElement($codebase, $type, $key_type, null, $path) ?? $type;
    }

    /**
     * The array $array_var_id is once $element is unset, or an element is unset in it, of type $new_type: what it held
     * under its other keys flows into it, and under that key only what $element, of type $element_type, still holds
     * (see ArrayAssignmentAnalyzer::getOverwritePathType()). Null when the array keeps the nodes it had instead: for a
     * key that isn't a single literal, as what it held under each of the keys may still be there, and where $element
     * may not have the nodes of what the array held under the key (an array passed by reference).
     */
    private static function taintHoldingArray(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $element,
        string $array_var_id,
        Union $old_type,
        Union $new_type,
        Union $key_type,
        ?Union $element_type,
    ): ?Union {
        if ($key_type->isSingleStringLiteral()) {
            $key = $key_type->getSingleStringLiteral();
        } elseif ($key_type->isSingleIntLiteral()) {
            $key = $key_type->getSingleIntLiteral();
        } else {
            return null;
        }

        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();

        if ($graph === null) {
            return $new_type;
        }

        // the element only has the nodes of what the array held under the key where its fetch was added below
        $fetched_type = $statements_analyzer->node_data->getType($element->var);
        if ($element_type !== null
            && ($fetched_type === null || ArrayAssignmentAnalyzer::getCopyPathType($fetched_type, [$key]) === '=')
        ) {
            return null;
        }

        $old_nodes = ArrayAssignmentAnalyzer::fetchItemOfAnOverwrittenKey(
            $statements_analyzer,
            $element->var,
            $array_var_id,
            $old_type,
        )->parent_nodes;
        $element_nodes = $element_type->parent_nodes ?? [];

        if ($old_nodes === [] && $element_nodes === []) {
            return $new_type;
        }

        $node = DataFlowNode::getForAssignment(
            $array_var_id,
            new CodeLocation($statements_analyzer, $element->var),
        );

        $graph->addNode($node);

        $path_type = ArrayAssignmentAnalyzer::getOverwritePathType($old_type, $key);

        foreach ($old_nodes as $old_node) {
            $graph->addPath($old_node, $node, $path_type);
        }

        foreach ($element_nodes as $element_node) {
            $graph->addPath($element_node, $node, 'arrayvalue-assignment-\'' . $key->value . '\'');
        }

        return $new_type->setParentNodes([$node->id => $node]);
    }
}
