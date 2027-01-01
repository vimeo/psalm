<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\NodeFinder;
use Psalm\Context;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Scope\LoopScope;
use Psalm\Type;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function array_any;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unshift;
use function array_values;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function min;
use function str_contains;
use function str_starts_with;

use const ARRAY_FILTER_USE_KEY;

/**
 * A write under a key that is one of several literals leaves each of them possibly undefined. A foreach that visits
 * every item of an array and writes `$data[$k]` in each iteration sets them all: after
 * `foreach (['a', 'b'] as $k) { $data[$k] = 1; }`, `$data` is `array{a: 1, b: 1}`.
 *
 * @internal
 */
final class KeysWrittenByForeach
{
    /**
     * @param Context $inner_loop_context where an iteration ends
     */
    public static function markAsSet(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        Context $inner_loop_context,
        LoopScope $loop_scope,
    ): void {
        if (in_array(ScopeAnalyzer::ACTION_BREAK, $loop_scope->final_actions, true)) {
            return;
        }

        $items = self::getItemsOfVariables($statements_analyzer, $stmt);

        if (!self::hasAnItemUnderAVariable($inner_loop_context, $items)
            // a goto may leave the loop early
            || (new NodeFinder())->findFirst(
                $stmt->stmts,
                static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\Goto_
                    || ExpressionIdentifier::mayWriteAnyVariable($node),
            ) !== null
        ) {
            return;
        }

        $class_name = $statements_analyzer->getFQCLN();
        $context = $loop_scope->loop_parent_context;
        $chains = [];
        // how many offsets the shortest write to a variable or property has
        $depths = [];

        foreach (FormulaGenerator::getWrittenExprs($stmt->stmts, false, $statements_analyzer->node_data) as $expr) {
            if (is_string($expr)) {
                $depths[$expr] = 0;
                continue;
            }

            $root_id = ExpressionIdentifier::getRootVarId($expr, $class_name);

            if ($root_id !== null) {
                $chain = self::getChain($expr);
                $chains[$root_id][] = $chain;
                $depths[$root_id] = min($depths[$root_id] ?? count($chain), count($chain) - 1);
            }
        }

        // an unset() changes the array holding the item
        foreach ((new NodeFinder())->findInstanceOf($stmt->stmts, PhpParser\Node\Stmt\Unset_::class) as $unset) {
            foreach ($unset->vars as $var) {
                $root_id = ExpressionIdentifier::getRootVarId($var, $class_name);

                if ($root_id !== null) {
                    $depths[$root_id] = min($depths[$root_id] ?? 0, count(self::getChain($var)) - 2);
                }
            }
        }

        $is_shared = static fn(string $var_id): bool => $statements_analyzer->isCapturedByReference($var_id)
            || isset($context->references_in_scope[$var_id])
            || isset($context->references_to_external_scope[$var_id])
            || ($context->referenced_counts[$var_id] ?? 0) > 0;

        $items = array_filter(
            $items,
            static fn(string $var_id): bool => !isset($depths[$var_id]) && !$is_shared($var_id),
            ARRAY_FILTER_USE_KEY,
        );

        // a foreach by reference visits the array as the body changes it
        if ($stmt->byRef) {
            $iterated_id = ExpressionIdentifier::getRootVarId($stmt->expr, $class_name);

            if ($iterated_id === null || isset($depths[$iterated_id])) {
                return;
            }
        }

        foreach ($chains as $root_id => $chains_of_root) {
            if ($is_shared($root_id)
                || array_any(
                    array_keys($depths),
                    static fn(string $written_id): bool => str_starts_with($root_id, $written_id . '->'),
                )
            ) {
                continue;
            }

            self::markKeysOfChains(
                $statements_analyzer,
                $chains_of_root,
                $depths[$root_id],
                $items,
                $inner_loop_context,
                $context,
            );
        }
    }

    /**
     * @param non-empty-list<non-empty-list<PhpParser\Node\Expr>> $chains the writes to one variable or property
     * @param array<string, list<Union>> $items
     */
    private static function markKeysOfChains(
        StatementsAnalyzer $statements_analyzer,
        array $chains,
        int $depth,
        array $items,
        Context $inner_loop_context,
        Context $context,
    ): void {
        $class_name = $statements_analyzer->getFQCLN();
        $marked = [];

        foreach ($chains as $chain) {
            foreach ($chain as $i => $item) {
                // a write replaces or shrinks an array that isn't deep enough
                if (!$item instanceof ArrayDimFetch || $item->dim === null || $i > $depth) {
                    continue;
                }

                $item_id = ExpressionIdentifier::getExtendedVarId($item, $class_name, $statements_analyzer);
                $item_type = $item_id === null ? null : $inner_loop_context->vars_in_scope[$item_id] ?? null;

                if ($item_type === null
                    || $item_type->possibly_undefined
                    || $item_type->possibly_undefined_from_try
                    || isset($marked[$item_id])
                ) {
                    continue;
                }

                $marked[$item_id] = true;
                $keys = self::getKeys($statements_analyzer, $item->dim, $items);

                if ($keys === []) {
                    continue;
                }

                // another write may change the item of an earlier iteration
                $is_only_write = !array_any(
                    $chains,
                    static fn(array $other): bool => !isset($other[$i])
                        || ExpressionIdentifier::getExtendedVarId(
                            $other[$i],
                            $class_name,
                            $statements_analyzer,
                        ) !== $item_id,
                );

                self::setKeys(
                    $statements_analyzer,
                    $item->var,
                    array_map(static fn(bool $_): ?Union => $is_only_write ? $item_type : null, $keys),
                    $context,
                );
            }
        }
    }

    /**
     * @param array<int|string, ?Union> $keys the keys that are set, with the type of their item when it is known
     */
    private static function setKeys(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $array,
        array $keys,
        Context $context,
    ): void {
        $array_id = ExpressionIdentifier::getExtendedVarId(
            $array,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        $array_type = $array_id === null ? null : $context->vars_in_scope[$array_id] ?? null;

        if ($array_type === null) {
            return;
        }

        $types = [];

        foreach ($array_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                $properties = $atomic->properties;

                foreach ($keys as $key => $item_type) {
                    $property = $properties[$key] ?? null;

                    if ($property !== null && ($property->possibly_undefined || count($keys) === 1)) {
                        $properties[$key] = ($item_type?->addParentNodes($property->parent_nodes) ?? $property)
                            ->setPossiblyUndefined(false);
                    }
                }

                $atomic = $atomic->setProperties($properties);
            }

            $types[] = $atomic;
        }

        $array_type = $array_type->setTypes($types);
        $context->vars_in_scope[$array_id] = $array_type;

        // the array holding this one under a known key
        $dim_type = $array instanceof ArrayDimFetch && $array->dim !== null
            ? $statements_analyzer->node_data->getType($array->dim)
            : null;
        $key = $dim_type?->isSingleAtomic() ? $dim_type->getSingleAtomic() : null;

        if ($array instanceof ArrayDimFetch && ($key instanceof TLiteralInt || $key instanceof TLiteralString)) {
            self::setKeys($statements_analyzer, $array->var, [$key->value => $array_type], $context);
        }
    }

    /**
     * What the iterations surely give the variables the loop assigns: one type per item the array surely has
     *
     * @return array<string, list<Union>>
     * @psalm-capabilities read-props
     */
    private static function getItemsOfVariables(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
    ): array {
        $iterator_type = $statements_analyzer->node_data->getType($stmt->expr);
        $array = $iterator_type?->isSingleAtomic() ? $iterator_type->getSingleAtomic() : null;

        if (!$array instanceof TKeyedArray) {
            return [];
        }

        $properties = array_filter(
            $array->properties,
            static fn(Union $property): bool => !$property->possibly_undefined,
        );

        // a reference to the item may change it
        $items = $stmt->byRef ? [] : self::getItemsOfTarget($stmt->valueVar, array_values($properties));

        if ($stmt->keyVar instanceof PhpParser\Node\Expr\Variable && is_string($stmt->keyVar->name)) {
            $items['$' . $stmt->keyVar->name] = array_map(
                static fn(int|string $key): Union => is_int($key)
                    ? Type::getInt(false, $key)
                    : new Union([Type::getAtomicStringFromLiteral($key)]),
                array_keys($properties),
            );
        }

        return $items;
    }

    /**
     * @param list<Union> $items
     * @return array<string, list<Union>>
     * @psalm-pure
     */
    private static function getItemsOfTarget(PhpParser\Node\Expr $target, array $items): array
    {
        if ($target instanceof PhpParser\Node\Expr\Variable) {
            return is_string($target->name) ? ['$' . $target->name => $items] : [];
        }

        if (!$target instanceof PhpParser\Node\Expr\List_ && !$target instanceof PhpParser\Node\Expr\Array_) {
            return [];
        }

        $items_of_variables = [];

        foreach ($target->items as $index => $item) {
            if ($item === null || $item->byRef) {
                continue;
            }

            $key = $item->key === null ? $index : self::getLiteralKey($item->key);

            if ($key !== null) {
                // a variable assigned twice ends with the last item
                $items_of_variables = self::getItemsOfTarget($item->value, self::getItemsAt($items, $key))
                    + $items_of_variables;
            }
        }

        return $items_of_variables;
    }

    /**
     * @psalm-pure
     */
    private static function getLiteralKey(?PhpParser\Node\Expr $dim): int|string|null
    {
        return $dim instanceof PhpParser\Node\Scalar\String_ || $dim instanceof PhpParser\Node\Scalar\Int_
            ? $dim->value
            : null;
    }

    /**
     * What the items that surely have the key hold under it
     *
     * @param list<Union> $items
     * @return list<Union>
     * @psalm-pure
     */
    private static function getItemsAt(array $items, int|string $key): array
    {
        $items_at_key = [];

        foreach ($items as $item) {
            $array = $item->isSingleAtomic() ? $item->getSingleAtomic() : null;
            $item_at_key = $array instanceof TKeyedArray ? $array->properties[$key] ?? null : null;

            if ($item_at_key !== null && !$item_at_key->possibly_undefined) {
                $items_at_key[] = $item_at_key;
            }
        }

        return $items_at_key;
    }

    /**
     * @param array<string, list<Union>> $items
     * @psalm-mutation-free
     */
    private static function hasAnItemUnderAVariable(Context $context, array $items): bool
    {
        foreach ($items as $variable_id => $_) {
            foreach ($context->vars_in_scope as $var_id => $_) {
                if (str_contains($var_id, '[' . $variable_id)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The expression after the arrays it is an item of, the variable or property first
     *
     * @return non-empty-list<PhpParser\Node\Expr>
     * @psalm-pure
     */
    private static function getChain(PhpParser\Node\Expr $expr): array
    {
        $chain = [$expr];

        while ($expr instanceof ArrayDimFetch) {
            $expr = $expr->var;
            array_unshift($chain, $expr);
        }

        return $chain;
    }

    /**
     * The keys the iterations surely give the dim: a variable the loop assigns, an item of it, or the value or name
     * of the enum case it holds
     *
     * @param array<string, list<Union>> $items
     * @return array<int|string, true>
     */
    private static function getKeys(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $dim,
        array $items,
    ): array {
        $property = $dim instanceof PhpParser\Node\Expr\PropertyFetch && $dim->name instanceof PhpParser\Node\Identifier
            ? $dim->name->name
            : null;
        $codebase = $statements_analyzer->codebase;
        $keys = [];

        foreach (self::getItemsOfExpr($property === null ? $dim : $dim->var, $items) as $item) {
            $atomic = $item->isSingleAtomic() ? $item->getSingleAtomic() : null;

            if ($atomic instanceof TEnumCase && $property === 'name') {
                $keys[$atomic->case_name] = true;
            } elseif ($atomic instanceof TEnumCase && $property === 'value') {
                $atomic = ($codebase->classlike_storage_provider->get($atomic->value)
                    ->enum_cases[$atomic->case_name] ?? null)?->getValue($codebase->classlikes);
            } elseif ($property !== null) {
                continue;
            }

            if ($atomic instanceof TLiteralInt || $atomic instanceof TLiteralString) {
                $keys[$atomic->value] = true;
            }
        }

        return $keys;
    }

    /**
     * @param array<string, list<Union>> $items
     * @return list<Union>
     * @psalm-pure
     */
    private static function getItemsOfExpr(PhpParser\Node\Expr $expr, array $items): array
    {
        if ($expr instanceof PhpParser\Node\Expr\Variable) {
            return is_string($expr->name) ? $items['$' . $expr->name] ?? [] : [];
        }

        $key = $expr instanceof ArrayDimFetch ? self::getLiteralKey($expr->dim) : null;

        return $key === null ? [] : self::getItemsAt(self::getItemsOfExpr($expr->var, $items), $key);
    }
}
