<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser\Node;
use PhpParser\Node\Expr;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function array_any;
use function array_filter;
use function array_shift;
use function array_unshift;
use function count;
use function in_array;
use function is_numeric;
use function is_string;

/**
 * Tells from the code of a loop what its variables may hold where an iteration starts, before its body is analysed: one
 * pass over the body is then enough.
 *
 * @internal
 */
final class LoopStartTypes
{
    /**
     * The variables already predicted, never for those being so: what a copy of one of them adds is added by its other
     * writes
     *
     * @var array<string, Union>
     */
    private array $types = [];

    /**
     * Those of the variable predicted
     *
     * @var array<string, DataFlowNode>
     */
    private array $nodes = [];

    /**
     * @param array<string, array<int, array{Expr, Expr|null}>> $writes
     * @param array<string, true> $tested
     * @param array<string, array<1|-1, array{int, bool}>> $limits
     */
    private function __construct(
        private readonly StatementsAnalyzer $statements_analyzer,
        private readonly Context $context,
        private readonly array $writes,
        private readonly array $tested,
        private readonly array $limits,
        private readonly string $predicted,
    ) {
    }

    /**
     * @param array<string, array<int, array{Expr, Expr|null}>> $writes what the loop writes to each variable
     * @param array<string, true> $tested the variables a condition may narrow before they are copied
     * @param array<string, array<1|-1, array{int, bool}>> $limits see LoopCarriedVars::$limits
     * @return Union|null null if the variable isn't in scope; where the code doesn't tell, what the variable holds
     *                    before the loop with any value instead of a literal, which the pass is then to confirm
     */
    public static function predict(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $writes,
        array $tested,
        array $limits,
        string $name,
    ): ?Union {
        $self = new self($statements_analyzer, $context, $writes, $tested, $limits, $name);

        return $self->getTypeOfVar($name)?->addParentNodes($self->nodes);
    }

    private function getTypeOfVar(string $name): ?Union
    {
        if (isset($this->types[$name])) {
            return $this->types[$name];
        }

        $this->types[$name] = Type::getNever();
        $type = $this->context->vars_in_scope['$' . $name] ?? null;
        // assigning `$this` is an error that leaves it unchanged
        $writes = $name === 'this' ? [] : $this->writes[$name] ?? [];

        if ($type === null) {
            if ($writes === []) {
                return null;
            }

            // the iteration assigns it before anything copies it
            $type = Type::getNever();
        }

        if ($name === $this->predicted) {
            $this->nodes += $type->parent_nodes;
        }

        $has_written_items = array_any(
            $writes,
            static fn(array $write): bool => $write[0] instanceof Expr\ArrayDimFetch,
        );

        foreach ($writes as [$target, $value]) {
            // it starts over, for the items written next (`$a = []; $a[] = 1;`)
            $starts_over = $has_written_items && $value instanceof Expr\Array_ && $value->items === [];
            $written_to = $target;
            $offsets = [];

            while ($written_to instanceof Expr\ArrayDimFetch) {
                array_unshift($offsets, $written_to->dim);
                $written_to = $written_to->var;
            }

            // the declared type of a property covers what is written to it, and a condition may replace `null`, `false`
            // or an empty value before the next iteration starts
            if ($written_to instanceof Expr\Variable && !$starts_over) {
                $is_replaced = isset($this->tested[$name]) && $value !== null && self::isFalsy($value);
                $type = $value !== null && !$is_replaced
                    ? $this->getTypeOnceWritten($type, $offsets, $value, $this->limits[$name] ?? []) ?? $type
                    : $type;
            }

            if ($this->statements_analyzer->data_flow_graph && $value !== null) {
                $node = DataFlowNode::getForAssignment(
                    '$' . $name,
                    new CodeLocation($this->statements_analyzer, $written_to),
                );

                if ($name === $this->predicted) {
                    $this->nodes[$node->id] = $node;
                }

                $taint_flow_graph = $this->statements_analyzer->taint_flow_graph;
                $start = self::getLiteralStart($value);

                // for the keys of the keyed stores it is used as before the pass gets to the assignment
                if ($start !== ''
                    && $taint_flow_graph !== null
                    && $taint_flow_graph->getStringStart($node->id) === null
                ) {
                    $taint_flow_graph->addStringStart($node, $start);
                }
            }
        }

        return $this->types[$name] = $type;
    }

    /**
     * @param list<Expr|null> $offsets
     * @param array<1|-1, array{int, bool}> $limits
     */
    private function getTypeOnceWritten(?Union $type, array $offsets, Expr $value, array $limits = []): ?Union
    {
        if ($offsets === []) {
            $written = $this->getWrittenType($type, $value, $limits);

            return $written !== null ? Type::combineUnionTypes($type, $written) : null;
        }

        $offset = array_shift($offsets);
        $array = $type?->isSingleAtomic() === true ? $type->getSingleAtomic() : null;

        if (($type !== null && !$array instanceof TKeyedArray && !$array instanceof TArray)
            || ($array instanceof TKeyedArray && $array->hasDisjointMembers())
        ) {
            return null;
        }

        if ($offset instanceof Node\Scalar\String_ && !is_numeric($offset->value)) {
            if ($array instanceof TKeyedArray && !$array->is_list) {
                $property = $array->properties[$offset->value] ?? null;
                $written = $this->getTypeOnceWritten($property, $offsets, $value);

                return $written !== null
                    ? new Union([$array->setProperties([
                        ...$array->properties,
                        $offset->value => $written->setPossiblyUndefined(
                            $property === null || $property->possibly_undefined,
                        ),
                    ])])
                    : null;
            }

            if ($type !== null && !$type->isEmptyArray()) {
                return null;
            }

            $written = $this->getTypeOnceWritten(null, $offsets, $value);

            return $written !== null
                ? new Union([TKeyedArray::make([$offset->value => $written->setPossiblyUndefined(true)])])
                : null;
        }

        // an item of the array or a new one: only a push gives both the same type
        if (($array instanceof TKeyedArray && $offset !== null)
            || ($offsets !== [] && array_filter($offsets) !== [])
        ) {
            return null;
        }

        $written = $this->getTypeOnceWritten(null, $offsets, $value);

        if ($written === null) {
            return null;
        }

        if ($offset === null) {
            return Type::combineUnionTypes($type, new Union([Type::getNonEmptyListAtomic($written)]));
        }

        $key = $this->getTypeOf($offset);

        return $key !== null && ($key->isInt() || $key->isString()) && !$key->hasLiteralValue()
            ? Type::combineUnionTypes($type, new Union([new TNonEmptyArray([$key, $written])]))
            : null;
    }

    /**
     * @param array<1|-1, array{int, bool}> $limits
     */
    private function getWrittenType(?Union $type, Expr $value, array $limits): ?Union
    {
        if ($value instanceof Expr\AssignOp\Concat) {
            return self::isNeverEmpty($value->expr) ? Type::getNonEmptyString() : Type::getString();
        }

        $step = match (true) {
            $value instanceof Expr\PreInc, $value instanceof Expr\PostInc => 1,
            $value instanceof Expr\PreDec, $value instanceof Expr\PostDec => -1,
            $value instanceof Expr\AssignOp\Plus && $value->expr instanceof Node\Scalar\Int_ => $value->expr->value,
            $value instanceof Expr\AssignOp\Minus && $value->expr instanceof Node\Scalar\Int_ => -$value->expr->value,
            default => null,
        };

        if ($step !== null && $type !== null) {
            return self::getTypeOfCounter($type, $step, $limits[$step > 0 ? 1 : -1] ?? null);
        }

        return $value instanceof Expr\AssignOp || $step !== null ? null : $this->getTypeOf($value);
    }

    /**
     * @psalm-mutation-free
     */
    private static function isFalsy(Expr $expr): bool
    {
        return match (true) {
            $expr instanceof Expr\ConstFetch => $expr->name->toLowerString() !== 'true',
            $expr instanceof Node\Scalar\Int_ => $expr->value === 0,
            $expr instanceof Node\Scalar\String_ => $expr->value === '' || $expr->value === '0',
            $expr instanceof Expr\Array_ => $expr->items === [],
            $expr instanceof Expr\Ternary => ($expr->if !== null && self::isFalsy($expr->if))
                || self::isFalsy($expr->else),
            $expr instanceof Expr\Assign => self::isFalsy($expr->expr),
            default => false,
        };
    }

    /**
     * @param array{int, bool}|null $limit
     * @psalm-pure
     */
    private static function getTypeOfCounter(Union $type, int $step, ?array $limit): ?Union
    {
        if (!$type->isInt()) {
            return null;
        }

        $bound = null;

        foreach ($type->getAtomicTypes() as $atomic) {
            $atomic_bound = match (true) {
                $atomic instanceof TLiteralInt => $atomic->value,
                $atomic instanceof TIntRange => $step > 0 ? $atomic->min_bound : $atomic->max_bound,
                default => null,
            };

            if ($atomic_bound === null) {
                return Type::getInt();
            }

            $bound = $bound === null || ($step > 0 ? $atomic_bound < $bound : $atomic_bound > $bound)
                ? $atomic_bound
                : $bound;
        }

        // one the variable starts past bounds nothing
        $last = $limit !== null && ($step > 0 ? $limit[0] >= $bound : $limit[0] <= $bound)
            ? $limit[0] + ($limit[1] ? 0 : $step)
            : null;

        return new Union([$step > 0 ? new TIntRange($bound, $last) : new TIntRange($last, $bound)]);
    }

    private function getTypeOf(Expr $expr): ?Union
    {
        if ($expr instanceof Node\Scalar\Int_) {
            return Type::getInt(false, $expr->value);
        }

        if ($expr instanceof Node\Scalar\String_) {
            return new Union([Type::getAtomicStringFromLiteral($expr->value)]);
        }

        if ($expr instanceof Expr\ConstFetch) {
            return match ($expr->name->toLowerString()) {
                'true' => Type::getTrue(),
                'false' => Type::getFalse(),
                'null' => Type::getNull(),
                default => null,
            };
        }

        if ($expr instanceof Expr\Array_ && $expr->items === []) {
            return Type::getEmptyArray();
        }

        if ($expr instanceof Expr\Variable && is_string($expr->name) && $expr->name !== 'this') {
            if (isset($this->tested[$expr->name])) {
                return null;
            }

            // what this iteration assigned to it may not be what it starts with
            $type = $this->getTypeOfVar($expr->name);

            // a condition around the copy may have narrowed anything else
            return $type !== null && count($type->getAtomicTypes()) === 1 && !$type->hasMixed() && !$type->hasBool()
                && !$type->isNull() && !$type->hasArrayKey() && !$type->hasScalar()
                // the assignment links it to what it copies
                ? $type->setPossiblyUndefined(false, false)->setParentNodes([])
                : null;
        }

        if ($expr instanceof Expr\Ternary && $expr->if !== null) {
            $if = $this->getTypeOf($expr->if);
            $else = $if !== null ? $this->getTypeOf($expr->else) : null;

            return $else !== null ? Type::combineUnionTypes($if, $else) : null;
        }

        if ($expr instanceof Expr\Assign) {
            return $expr->var instanceof Expr\Variable ? $this->getTypeOf($expr->expr) : null;
        }

        return match (true) {
            $expr instanceof Expr\BooleanNot, $expr instanceof Expr\Isset_, $expr instanceof Expr\Empty_,
            $expr instanceof Expr\Instanceof_, $expr instanceof Expr\Cast\Bool_,
            $expr instanceof Expr\BinaryOp && in_array($expr->getOperatorSigil(), [
                '==', '!=', '===', '!==', '<', '<=', '>', '>=', '&&', '||', 'and', 'or', 'xor',
            ], true) => Type::getBool(),
            $expr instanceof Expr\Cast\Int_ => Type::getInt(),
            $expr instanceof Expr\Cast\Double => Type::getFloat(),
            $expr instanceof Expr\Cast\String_ => Type::getString(),
            $expr instanceof Expr\BinaryOp\Concat, $expr instanceof Node\Scalar\InterpolatedString
                => self::isNeverEmpty($expr) ? Type::getNonEmptyString() : Type::getString(),
            default => null,
        };
    }

    /**
     * The literal a string made of several parts starts with
     *
     * @psalm-mutation-free
     */
    private static function getLiteralStart(Expr $expr): string
    {
        while ($expr instanceof Expr\BinaryOp\Concat) {
            $expr = $expr->left;
        }

        $part = $expr instanceof Node\Scalar\InterpolatedString ? $expr->parts[0] ?? null : $expr;

        return $part instanceof Node\InterpolatedStringPart || $part instanceof Node\Scalar\String_ ? $part->value : '';
    }

    /**
     * @psalm-mutation-free
     */
    private static function isNeverEmpty(Expr $expr): bool
    {
        if ($expr instanceof Expr\BinaryOp\Concat) {
            return self::isNeverEmpty($expr->left) || self::isNeverEmpty($expr->right);
        }

        if ($expr instanceof Node\Scalar\InterpolatedString) {
            foreach ($expr->parts as $part) {
                if ($part instanceof Node\InterpolatedStringPart) {
                    return true;
                }
            }
        }

        return $expr instanceof Node\Scalar\String_ && $expr->value !== '';
    }
}
