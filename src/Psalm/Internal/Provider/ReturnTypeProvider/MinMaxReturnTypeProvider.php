<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\LoopTypeWidener;
use Psalm\NodeTypeProvider;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function count;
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

        return self::getIntType($compared_types, $event->getFunctionId() === 'min');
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

                $compared_types[] = [$arg_type, false];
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
                $compared_types[] = [$array_type->type_params[1], !$array_type instanceof TNonEmptyArray];
            } else {
                return null;
            }
        }

        return $compared_types;
    }

    /**
     * @param list<array{Union, bool}> $compared_types
     * @psalm-pure
     */
    private static function getIntType(array $compared_types, bool $is_min): Union
    {
        $range = null;
        // min() returns at most the highest int of each value that is always there, max() at least the lowest one
        $limits = [];

        foreach ($compared_types as [$type, $is_optional]) {
            $bounds = LoopTypeWidener::getIntBounds($type);
            if ($bounds === null) {
                continue;
            }

            $range = $range === null ? $bounds : [
                TIntRange::getNewLowestBound($range[0], $bounds[0]),
                TIntRange::getNewHighestBound($range[1], $bounds[1]),
            ];

            $limit = $is_min ? $bounds[1] : $bounds[0];
            if (!$is_optional && $limit !== null) {
                $limits[] = $limit;
            }
        }

        [$min_bound, $max_bound] = $range ?? [null, null];

        if ($limits !== []) {
            if ($is_min) {
                $max_bound = min($limits);
            } else {
                $min_bound = max($limits);
            }
        }

        if ($min_bound === null && $max_bound === null) {
            return Type::getInt();
        }

        if ($min_bound === $max_bound) {
            return Type::getInt(false, $min_bound);
        }

        return Type::getIntRange($min_bound, $max_bound);
    }
}
