<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Scope\LoopScope;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function array_any;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_map;
use function array_unshift;
use function array_values;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function max;
use function min;
use function preg_match;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

use const ARRAY_FILTER_USE_BOTH;
use const ARRAY_FILTER_USE_KEY;

/**
 * A write under a key that is one of several literals leaves each of them possibly undefined. A foreach that visits
 * every item of an array and writes `$data[$k]` in each iteration sets them all: after
 * `foreach (['a', 'b'] as $k) { $data[$k] = 1; }`, `$data` is `array{a: 1, b: 1}`.
 *
 * @psalm-import-type CapabilitySet from Capabilities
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

        $iterations = self::getIterations($statements_analyzer, $stmt);

        if ($iterations === []
            || !self::mayWriteUnderAVariable($stmt, $inner_loop_context)
            || self::mayJumpOrWriteAnyVariable($stmt->stmts)
        ) {
            return;
        }

        $class_name = $statements_analyzer->getFQCLN();
        $context = $loop_scope->loop_parent_context;
        // what is written or unset, [] when it may be anything of the variable or property
        $chains = [];
        // how many offsets the shortest write to a variable or property has
        $depths = [];

        foreach (FormulaGenerator::getWrittenExprs($stmt->stmts, false, $statements_analyzer->node_data) as $expr) {
            $root_id = is_string($expr) ? $expr : ExpressionIdentifier::getRootVarId($expr, $class_name);

            if ($root_id !== null) {
                $chain = is_string($expr) ? [] : self::getChain($expr);
                $chains[$root_id][] = $chain;
                $depths[$root_id] = min($depths[$root_id] ?? count($chain), max(0, count($chain) - 1));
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

        $keeps_its_value = static fn(string $var_id): bool => !isset($depths[$var_id])
            && !ForeachAnalyzer::isSharedByReference($statements_analyzer, $context, $var_id);
        // the variables that are the same in every iteration
        $constants = array_filter(
            $context->vars_in_scope,
            static fn(Union $type, string $var_id): bool => !$type->possibly_undefined
                && self::getLiteral($type) !== null
                && $keeps_its_value($var_id),
            ARRAY_FILTER_USE_BOTH,
        );

        foreach ($iterations as $i => $types) {
            $iterations[$i] = array_filter($types, $keeps_its_value, ARRAY_FILTER_USE_KEY)
                + array_diff_key($constants, $types);
        }

        // a foreach by reference visits the array as the body changes it
        if ($stmt->byRef) {
            $iterated_id = ExpressionIdentifier::getRootVarId($stmt->expr, $class_name);

            if ($iterated_id === null || isset($depths[$iterated_id])) {
                return;
            }
        }

        $keys_of_every_iteration = in_array(ScopeAnalyzer::ACTION_CONTINUE, $loop_scope->final_actions, true)
            ? []
            : self::followStatementsOfTheBody($statements_analyzer, $stmt, $context, $chains, $iterations);

        $names = [];

        foreach ($depths as $written_id => $_) {
            $names[$written_id] = [$written_id => true] + array_fill_keys([
                ...$context->getVarsPossiblyBoundWith($written_id),
                ...$inner_loop_context->getVarsPossiblyBoundWith($written_id),
            ], true);
        }

        foreach ($chains as $root_id => $chains_of_root) {
            $depth = $depths[$root_id];
            $has_other_writes = false;

            foreach ($depths as $written_id => $written_depth) {
                if ($written_id === $root_id) {
                    continue;
                }

                if (str_starts_with($root_id, $written_id . '->')) {
                    $depth = 0;
                }

                foreach ($names[$root_id] as $name => $_) {
                    foreach ($names[$written_id] as $written_name => $_) {
                        if ($name === $written_name) {
                            $has_other_writes = true;
                            $depth = min($depth, $written_depth);
                        } elseif (str_starts_with($written_name, $name . '[')) {
                            // the item changes, its key stays
                            $has_other_writes = true;
                            $depth = min($depth, 1);
                        } elseif (str_starts_with($name, $written_name . '[')
                            && ($written_name !== $written_id
                                || array_any(
                                    $chains[$written_id] ?? [[]],
                                    static fn(array $chain): bool => self::mayChangeItem(
                                        $statements_analyzer,
                                        $chain,
                                        $name,
                                    ),
                                ))
                        ) {
                            $has_other_writes = true;
                            $depth = 0;
                        }
                    }
                }
            }

            self::markKeysOfChains(
                $statements_analyzer,
                $chains_of_root,
                $depth,
                $has_other_writes,
                $iterations,
                self::mayBeChangedByACall($statements_analyzer, $stmt->stmts, $root_id) ? [] : $keys_of_every_iteration,
                $inner_loop_context,
                $context,
            );
        }
    }

    /**
     * Whether the statements may leave a loop by a goto or write a variable without naming it
     *
     * @param array<PhpParser\Node> $stmts
     */
    public static function mayJumpOrWriteAnyVariable(array $stmts): bool
    {
        return (new NodeFinder())->findFirst(
            $stmts,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\Goto_
                || ExpressionIdentifier::mayWriteAnyVariable($node),
        ) !== null;
    }

    /**
     * Whether the statements run code that may change the property: what Context::removeMutableObjectVars() forgets
     *
     * @param array<PhpParser\Node> $stmts
     */
    private static function mayBeChangedByACall(
        StatementsAnalyzer $statements_analyzer,
        array $stmts,
        string $root_id,
    ): bool {
        $is_property = str_contains($root_id, '->');
        $is_static = str_contains($root_id, '::');

        return ($is_property || $is_static) && (new NodeFinder())->findFirst(
            $stmts,
            static function (PhpParser\Node $node) use ($statements_analyzer, $is_property, $is_static): bool {
                if (!$node instanceof PhpParser\Node\Expr\CallLike) {
                    return $node instanceof PhpParser\Node\Expr\Yield_
                        || $node instanceof PhpParser\Node\Expr\YieldFrom;
                }

                $capabilities = NewAnalyzer::getCalleeCapabilities($node)
                    ?? self::getCapabilitiesOfBuiltin($statements_analyzer, $node);

                return ($is_property && Capabilities::mayWriteProperties($capabilities))
                    || ($is_static && ($capabilities & Capabilities::WRITE_GLOBALS) !== 0);
            },
        ) !== null;
    }

    /**
     * Those of a builtin function, which are only recorded on its call where purity matters; all for any other call
     *
     * @return CapabilitySet
     */
    private static function getCapabilitiesOfBuiltin(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\CallLike $call,
    ): int {
        if (!$call instanceof PhpParser\Node\Expr\FuncCall
            || !$call->name instanceof PhpParser\Node\Name
            || $call->isFirstClassCallable()
        ) {
            return Capabilities::ALL;
        }

        $codebase = $statements_analyzer->codebase;
        $function_id = $codebase->functions->getCalledFunctionName($call->name, $statements_analyzer);

        return InternalCallMapHandler::inCallMap($function_id)
            ? $codebase->functions->getCallMapFunctionCapabilities(
                $statements_analyzer,
                $codebase,
                $function_id,
                $call->getArgs(),
            )
            : Capabilities::ALL;
    }

    /**
     * The statements right in the body of a loop without `continue` run in every iteration: adds to the iterations the
     * variables they alone assign, and returns the keys they write under
     *
     * @param array<string, non-empty-list<list<PhpParser\Node\Expr>>> $chains
     * @param list<array<string, ?Union>> $iterations
     * @param-out list<array<string, ?Union>> $iterations
     * @return array<int, array<int|string, true>> by the id of the ArrayDimFetch
     */
    private static function followStatementsOfTheBody(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        Context $context,
        array $chains,
        array &$iterations,
    ): array {
        $keys = [];

        foreach ($stmt->stmts as $body_stmt) {
            $assignment = $body_stmt instanceof PhpParser\Node\Stmt\Expression ? $body_stmt->expr : null;

            if (!$assignment instanceof PhpParser\Node\Expr\Assign
                && !$assignment instanceof PhpParser\Node\Expr\AssignOp
            ) {
                continue;
            }

            foreach (self::getChain($assignment->var) as $item) {
                if ($item instanceof ArrayDimFetch && $item->dim !== null) {
                    $keys[spl_object_id($item)] = self::getKeys($statements_analyzer, $item->dim, $iterations);
                }
            }

            $var_id = $assignment instanceof PhpParser\Node\Expr\Assign
                && $assignment->var instanceof PhpParser\Node\Expr\Variable
                && is_string($assignment->var->name)
                ? '$' . $assignment->var->name
                : null;

            if ($var_id !== null
                && count($chains[$var_id] ?? []) === 1
                && !ForeachAnalyzer::isSharedByReference($statements_analyzer, $context, $var_id)
            ) {
                foreach ($iterations as $i => $types) {
                    $iterations[$i][$var_id] = self::getTypeInIteration(
                        $statements_analyzer,
                        $assignment->expr,
                        $types,
                    );
                }
            }
        }

        return $keys;
    }

    /**
     * Whether a write to the last expression of the chain may change the item: `$a['x'] = 1` doesn't change `$a['y']`
     *
     * @param list<PhpParser\Node\Expr> $chain
     */
    private static function mayChangeItem(StatementsAnalyzer $statements_analyzer, array $chain, string $item_id): bool
    {
        $array_id = '';

        foreach ($chain as $expr) {
            if ($expr instanceof ArrayDimFetch
                && !$expr->dim instanceof PhpParser\Node\Scalar\String_
                && !$expr->dim instanceof PhpParser\Node\Scalar\Int_
            ) {
                return true;
            }

            $expr_id = ExpressionIdentifier::getExtendedVarId(
                $expr,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($expr_id === null) {
                return true;
            }

            if (!str_starts_with($item_id . '[', $expr_id . '[')) {
                // another key than the one of the item, if that one is known
                return preg_match('/^\[[\'\d-]/', substr($item_id, strlen($array_id))) !== 1;
            }

            $array_id = $expr_id;
        }

        return true;
    }

    /**
     * @param non-empty-list<list<PhpParser\Node\Expr>> $chains the writes to one variable or property
     * @param bool $has_other_writes whether the body may write to it through a reference
     * @param list<array<string, ?Union>> $iterations
     * @param array<int, array<int|string, true>> $keys_of_every_iteration by the id of the ArrayDimFetch
     */
    private static function markKeysOfChains(
        StatementsAnalyzer $statements_analyzer,
        array $chains,
        int $depth,
        bool $has_other_writes,
        array $iterations,
        array $keys_of_every_iteration,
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

                if ($item_id !== null && isset($marked[$item_id])) {
                    continue;
                }

                $item_type = $item_id === null ? null : $inner_loop_context->vars_in_scope[$item_id] ?? null;

                if ($item_id === null
                    || $item_type === null
                    || $item_type->possibly_undefined
                    || $item_type->possibly_undefined_from_try
                ) {
                    $item_type = null;
                    $keys = $keys_of_every_iteration[spl_object_id($item)] ?? [];
                } else {
                    $marked[$item_id] = true;
                    $keys = self::getKeys($statements_analyzer, $item->dim, $iterations);
                }

                if ($keys === []) {
                    continue;
                }

                // another write may change the item of an earlier iteration
                $is_only_write = !$has_other_writes && !array_any(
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

        if ($array_id === null || !isset($context->vars_in_scope[$array_id])) {
            return;
        }

        $array_type = $context->vars_in_scope[$array_id];
        $types = [];

        foreach ($array_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TKeyedArray) {
                $types[] = $atomic;
                continue;
            }

            $shapes = [];

            foreach ($atomic->getDisjointMembers() as $shape) {
                // the loop leaves an item
                if ($shape instanceof TKeyedArray) {
                    $shapes[] = self::setKeysOfShape($shape, $keys);
                }
            }

            $types = [
                ...$types,
                ...(count($shapes) > 1
                    ? array_values(TypeCombiner::combine($shapes, $statements_analyzer->codebase)->getAtomicTypes())
                    : $shapes),
            ];
        }

        if ($types === []) {
            return;
        }

        $array_type = $array_type->setTypes($types);
        $context->vars_in_scope[$array_id] = $array_type;
        ArrayAssignmentAnalyzer::updateArraysHoldingBoundItem(
            $statements_analyzer,
            $context,
            $array_id,
            new CodeLocation($statements_analyzer, $array),
        );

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
     * @param array<int|string, ?Union> $keys
     * @psalm-capabilities read-props
     */
    private static function setKeysOfShape(TKeyedArray $shape, array $keys): TKeyedArray|TArray
    {
        $properties = $shape->properties;

        foreach ($keys as $key => $item_type) {
            $property = $properties[$key] ?? null;

            if ($property !== null && ($property->possibly_undefined || count($keys) === 1)) {
                $properties[$key] = ($item_type?->addParentNodes($property->parent_nodes) ?? $property)
                    ->setPossiblyUndefined(false);
            }
        }

        return $shape->setProperties($properties);
    }

    /**
     * What each iteration over an item the array surely has gives the variables the loop assigns, null if unknown
     *
     * @return list<array<string, ?Union>>
     */
    private static function getIterations(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
    ): array {
        $iterator_type = $statements_analyzer->node_data->getType($stmt->expr);
        $array = $iterator_type?->isSingleAtomic() ? $iterator_type->getSingleAtomic() : null;

        if (!$array instanceof TKeyedArray) {
            return [];
        }

        $iterations = [];

        foreach ($array->properties as $key => $property) {
            if ($property->possibly_undefined) {
                continue;
            }

            // a reference to the item may change it
            $types = self::getTypesOfTarget($statements_analyzer, $stmt->valueVar, $stmt->byRef ? null : $property);

            if ($stmt->keyVar !== null) {
                $types = self::getTypesOfTarget($statements_analyzer, $stmt->keyVar, self::getLiteralType($key))
                    + $types;
            }

            $iterations[] = $types;
        }

        return $iterations;
    }

    /**
     * @return array<string, ?Union>
     */
    private static function getTypesOfTarget(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $target,
        ?Union $type,
    ): array {
        if ($target instanceof PhpParser\Node\Expr\Variable) {
            return is_string($target->name) ? ['$' . $target->name => $type] : [];
        }

        if (!$target instanceof PhpParser\Node\Expr\List_ && !$target instanceof PhpParser\Node\Expr\Array_) {
            return [];
        }

        $types = [];

        foreach ($target->items as $index => $item) {
            if ($item === null) {
                continue;
            }

            $key = $item->key === null
                ? $index
                : self::getLiteral(self::getTypeInIteration($statements_analyzer, $item->key, []));

            // a variable assigned twice ends with the last item
            $types = self::getTypesOfTarget(
                $statements_analyzer,
                $item->value,
                $item->byRef ? null : self::getItemAt($type, $key),
            ) + $types;
        }

        return $types;
    }

    private static function getLiteralType(int|string $value): Union
    {
        return is_int($value)
            ? new Union([new TLiteralInt($value)])
            : new Union([Type::getAtomicStringFromLiteral($value)]);
    }

    /**
     * @psalm-pure
     */
    private static function getLiteral(?Union $type): int|string|null
    {
        $atomic = $type?->isSingleAtomic() ? $type->getSingleAtomic() : null;

        return $atomic instanceof TLiteralInt || $atomic instanceof TLiteralString ? $atomic->value : null;
    }

    /**
     * @psalm-pure
     */
    private static function getItemAt(?Union $type, int|string|null $key): ?Union
    {
        $array = $type?->isSingleAtomic() ? $type->getSingleAtomic() : null;
        $item = $array instanceof TKeyedArray && $key !== null ? $array->properties[$key] ?? null : null;

        return $item?->possibly_undefined ? null : $item;
    }

    /**
     * Whether the loop ends with an item known under a variable (`$data[$k]`), or its body has a statement that writes
     * an item
     *
     * @psalm-capabilities read-props
     */
    private static function mayWriteUnderAVariable(PhpParser\Node\Stmt\Foreach_ $stmt, Context $context): bool
    {
        foreach ($stmt->stmts as $body_stmt) {
            if ($body_stmt instanceof PhpParser\Node\Stmt\Expression
                && ($body_stmt->expr instanceof PhpParser\Node\Expr\Assign
                    || $body_stmt->expr instanceof PhpParser\Node\Expr\AssignOp)
                && $body_stmt->expr->var instanceof ArrayDimFetch
            ) {
                return true;
            }
        }

        foreach ($context->vars_in_scope as $var_id => $_) {
            if (str_contains($var_id, '[$')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The expression after the arrays it is an item of, the variable or property first
     *
     * @return non-empty-list<PhpParser\Node\Expr>
     * @psalm-capabilities read-props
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
     * @param list<array<string, ?Union>> $iterations
     * @return array<int|string, true> the keys the iterations surely give the dim
     */
    private static function getKeys(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $dim,
        array $iterations,
    ): array {
        $keys = [];

        foreach ($iterations as $types) {
            $key = self::getLiteral(self::getTypeInIteration($statements_analyzer, $dim, $types));

            if ($key !== null) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }

    /**
     * @param array<string, ?Union> $types what the iteration gives the variables
     */
    private static function getTypeInIteration(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        array $types,
    ): ?Union {
        if ($expr instanceof PhpParser\Node\Expr\Variable) {
            return is_string($expr->name) ? $types['$' . $expr->name] ?? null : null;
        }

        if ($expr instanceof PhpParser\Node\Scalar\String_ || $expr instanceof PhpParser\Node\Scalar\Int_) {
            return self::getLiteralType($expr->value);
        }

        if ($expr instanceof PhpParser\Node\Expr\ClassConstFetch || $expr instanceof PhpParser\Node\Expr\ConstFetch) {
            return $statements_analyzer->node_data->getType($expr);
        }

        if ($expr instanceof ArrayDimFetch && $expr->dim !== null) {
            return self::getItemAt(
                self::getTypeInIteration($statements_analyzer, $expr->var, $types),
                self::getLiteral(self::getTypeInIteration($statements_analyzer, $expr->dim, $types)),
            );
        }

        if ($expr instanceof PhpParser\Node\Expr\PropertyFetch && $expr->name instanceof PhpParser\Node\Identifier) {
            $object_type = self::getTypeInIteration($statements_analyzer, $expr->var, $types);
            $case = $object_type?->isSingleAtomic() ? $object_type->getSingleAtomic() : null;

            if (!$case instanceof TEnumCase) {
                return null;
            }

            if ($expr->name->name === 'name') {
                return self::getLiteralType($case->case_name);
            }

            $codebase = $statements_analyzer->codebase;
            $value = $expr->name->name === 'value'
                ? ($codebase->classlike_storage_provider->get($case->value)->enum_cases[$case->case_name] ?? null)
                    ?->getValue($codebase->classlikes)
                : null;

            return $value === null ? null : new Union([$value]);
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $parts = [$expr->left, $expr->right];
        } elseif ($expr instanceof PhpParser\Node\Scalar\InterpolatedString) {
            $parts = $expr->parts;
        } elseif ($expr instanceof PhpParser\Node\Expr\Cast\String_) {
            $parts = [$expr->expr];
        } else {
            return null;
        }

        $string = '';

        foreach ($parts as $part) {
            $value = $part instanceof PhpParser\Node\InterpolatedStringPart
                ? $part->value
                : self::getLiteral(self::getTypeInIteration($statements_analyzer, $part, $types));

            if ($value === null) {
                return null;
            }

            $string .= $value;
        }

        return self::getLiteralType($string);
    }
}
