<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Cast\Int_;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\LoopTypeWidener;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\NodeTypeProvider;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function array_filter;
use function count;
use function in_array;
use function is_int;
use function max;
use function min;

/**
 * @internal
 */
final class MinMaxReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['min', 'max'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        if (count($call_args) === 0) {
            return null;
        }

        $statements_source = $event->getStatementsSource();
        $node_type_provider = $statements_source->getNodeTypeProvider();
        $codebase = $statements_source->getCodebase();

        if (count($call_args) === 1) {
            $array_type = self::getArrayType($call_args[0], $node_type_provider, $codebase);

            return $array_type === null
                ? Type::getMixed()
                : ArrayType::infer($array_type)->value ?? Type::getMixed();
        }

        $compared_types = self::getComparedTypes($call_args, $node_type_provider, $codebase);
        if ($compared_types === null) {
            return Type::getMixed();
        }

        $combined_type = null;
        foreach ($compared_types as [$type]) {
            $combined_type = Type::combineUnionTypes($combined_type, $type);
        }

        if ($combined_type === null || !$combined_type->isInt()) {
            return $combined_type;
        }

        return self::getIntType($compared_types, $event->getFunctionId() === 'min')->setProperties([
            // the call returns one of the values it compares, whatever its type is
            'kind_from_docblock' => $combined_type->from_docblock || $combined_type->kind_from_docblock,
            'excludes_by_docblock' => ProjectAnalyzer::tracksDocblockExclusions()
                && $combined_type->excludes_by_docblock,
        ]);
    }

    /**
     * @return TArray|TKeyedArray|TClassStringMap|null
     */
    private static function getArrayType(Arg $arg, NodeTypeProvider $node_type_provider, Codebase $codebase): ?Atomic
    {
        $type = $node_type_provider->getType($arg->value);
        if ($type === null) {
            return null;
        }

        $type = ArrayAnalyzer::getUnpackedType($codebase, $type);

        // `...` also unpacks the values of a Traversable
        return $arg->unpack && $type->hasObjectType() ? null : ArrayType::getOnlyArray($type);
    }

    /**
     * The type of each value the call compares, and whether that value may be missing
     *
     * @param list<Arg> $call_args
     * @return list<array{Union, bool}>|null null if the type of some of them is not known
     */
    private static function getComparedTypes(
        array $call_args,
        NodeTypeProvider $node_type_provider,
        Codebase $codebase,
    ): ?array {
        $compared_types = [];

        foreach ($call_args as $arg) {
            if (!$arg->unpack) {
                $arg_type = $node_type_provider->getType($arg->value);
                if ($arg_type === null) {
                    return null;
                }

                // PHP guarantees that a cast gives an int, whatever the docblock says
                $compared_types[] = [
                    $arg->value instanceof Int_ ? $arg_type->setFromDocblock(false) : $arg_type,
                    false,
                ];
                continue;
            }

            $array_type = self::getArrayType($arg, $node_type_provider, $codebase);

            if ($array_type instanceof TKeyedArray) {
                foreach ($array_type->properties as $property_type) {
                    $compared_types[] = [
                        $property_type->setPossiblyUndefined(false),
                        $property_type->possibly_undefined,
                    ];
                }
                if ($array_type->fallback_params !== null) {
                    $compared_types[] = [$array_type->fallback_params[1], true];
                }
            } elseif ($array_type instanceof TArray) {
                if ($array_type instanceof TNonEmptyArray) {
                    $compared_types[] = [$array_type->type_params[1], false];
                }
                $compared_types[] = [$array_type->type_params[1], true];
            } else {
                return null;
            }
        }

        return $compared_types;
    }

    /**
     * @param list<array{Union, bool}> $compared_types
     * @psalm-external-mutation-free
     */
    private static function getIntType(array $compared_types, bool $is_min): Union
    {
        // min() returns at most the highest int of each value that is always there, max() at least the lowest one
        $limits = [];
        $optional_limits = [];

        foreach ($compared_types as [$type, $is_optional]) {
            $bounds = LoopTypeWidener::getIntBounds($type);
            if ($bounds === null) {
                continue;
            }

            if ($is_optional) {
                $optional_limits[] = $bounds[$is_min ? 1 : 0];
            } else {
                $limits[] = $bounds[$is_min ? 1 : 0];
            }
        }

        // a single int is a TypeError, so one of the optional values is there too
        if (count($limits) === 1 && $optional_limits !== [] && !in_array(null, $optional_limits, true)) {
            $limits[] = $is_min ? max($optional_limits) : min($optional_limits);
        }

        $limits = array_filter($limits, is_int(...));
        $limit = $limits === [] ? null : ($is_min ? min($limits) : max($limits));
        $possible_range = $is_min ? new TIntRange(null, $limit) : new TIntRange($limit, null);

        $ranges = [];
        foreach ($compared_types as [$type]) {
            foreach ($type->getAtomicTypes() as $atomic_type) {
                $range = $atomic_type instanceof TInt
                    ? TIntRange::intersectIntRanges(TIntRange::convertToIntRange($atomic_type), $possible_range)
                    : null;

                if ($range !== null) {
                    $ranges[] = new TIntRange($range->min_bound, $range->max_bound);
                }
            }
        }

        $int_type = $ranges === [] ? Type::getInt() : TypeCombiner::combine($ranges);
        if (!$int_type->isSingleAtomic()) {
            return $int_type;
        }

        [$min_bound, $max_bound] = LoopTypeWidener::getIntBounds($int_type) ?? [null, null];

        return $min_bound !== null && $min_bound === $max_bound
            ? Type::getInt(false, $min_bound)
            : Type::getIntRange($min_bound, $max_bound);
    }
}
