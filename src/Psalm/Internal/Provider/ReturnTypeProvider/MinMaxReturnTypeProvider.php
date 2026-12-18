<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Type\ArrayType;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_filter;
use function assert;
use function count;
use function in_array;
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
        $nodeTypeProvider = $statements_source->getNodeTypeProvider();

        if (count($call_args) === 1
            && ($array_arg_type = $nodeTypeProvider->getType($call_args[0]->value))
            && $array_arg_type->isSingleAtomic()
        ) {
            $array_atomic_type = $array_arg_type->getSingleAtomic();
            while ($array_atomic_type instanceof TTemplateParam && $array_atomic_type->as->isSingleAtomic()) {
                $array_atomic_type = $array_atomic_type->as->getSingleAtomic();
            }

            $array_type = ArrayType::infer($array_atomic_type);
            if ($array_type !== null) {
                return $array_type->value;
            }
        }

        $all_int = true;
        $is_min = $event->getFunctionId() === 'min';
        $min_bounds = [];
        $max_bounds = [];
        $optional_min_bounds = [];
        $optional_max_bounds = [];
        foreach ($call_args as $arg) {
            if ($arg_type = $nodeTypeProvider->getType($arg->value)) {
                /** @var list<array{Union, bool}> $possibly_unpacked_arg_types */
                $possibly_unpacked_arg_types = [];
                if ($arg->unpack) {
                    if (!$arg_type->isSingleAtomic() || !$arg_type->isArray()) {
                        return Type::getMixed();
                    }

                    $array_arg_type = $arg_type->getArray();
                    if ($array_arg_type instanceof TKeyedArray) {
                        foreach ($array_arg_type->properties as $property_type) {
                            $possibly_unpacked_arg_types[] = [$property_type, $property_type->possibly_undefined];
                        }
                        if ($array_arg_type->fallback_params !== null) {
                            $possibly_unpacked_arg_types[] = [$array_arg_type->fallback_params[1], true];
                        }
                    } else {
                        assert($array_arg_type instanceof TArray);
                        $possibly_unpacked_arg_types[] = [
                            $array_arg_type->type_params[1],
                            !$array_arg_type instanceof TNonEmptyArray,
                        ];
                    }
                } else {
                    $possibly_unpacked_arg_types[] = [$arg_type, false];
                }
                foreach ($possibly_unpacked_arg_types as [$possibly_unpacked_arg_type, $is_optional]) {
                    $arg_min_bounds = [];
                    $arg_max_bounds = [];
                    foreach ($possibly_unpacked_arg_type->getAtomicTypes() as $atomic_type) {
                        if (!$atomic_type instanceof TInt) {
                            $all_int = false;
                            break 2;
                        }

                        if ($atomic_type instanceof TLiteralInt) {
                            $arg_min_bounds[] = $atomic_type->value;
                            $arg_max_bounds[] = $atomic_type->value;
                        } elseif ($atomic_type instanceof TIntRange) {
                            $arg_min_bounds[] = $atomic_type->min_bound;
                            $arg_max_bounds[] = $atomic_type->max_bound;
                        } elseif ($atomic_type::class === TInt::class) {
                            $arg_min_bounds[] = null;
                            $arg_max_bounds[] = null;
                        } else {
                            throw new UnexpectedValueException('Unexpected type');
                        }
                    }

                    assert($arg_min_bounds !== []);
                    assert($arg_max_bounds !== []);

                    $arg_min = in_array(null, $arg_min_bounds, true) ? null : min($arg_min_bounds);
                    $arg_max = in_array(null, $arg_max_bounds, true) ? null : max($arg_max_bounds);

                    if (!$is_optional) {
                        $min_bounds[] = $arg_min;
                        $max_bounds[] = $arg_max;
                    } elseif ($is_min) {
                        $min_bounds[] = $arg_min;
                        $optional_max_bounds[] = $arg_max;
                    } else {
                        $optional_min_bounds[] = $arg_min;
                        $max_bounds[] = $arg_max;
                    }
                }
            } else {
                return Type::getMixed();
            }
        }

        if ($all_int && ($min_bounds !== [] || $max_bounds !== [])) {
            if ($is_min) {
                assert(count($min_bounds) !== 0);
                $min_potential_int = in_array(null, $min_bounds, true) ? null : min($min_bounds);
                if ($max_bounds !== []) {
                    //null values in $max_bounds doesn't make sense for min() so we remove them
                    $max_bounds = array_filter($max_bounds, static fn($v): bool => $v !== null) ?: [null];
                    $max_potential_int = in_array(null, $max_bounds, true) ? null : min($max_bounds);
                } else {
                    $max_potential_int = $optional_max_bounds === [] || in_array(null, $optional_max_bounds, true)
                        ? null
                        : max($optional_max_bounds);
                }
            } else {
                assert(count($max_bounds) !== 0);
                $max_potential_int = in_array(null, $max_bounds, true) ? null : max($max_bounds);
                if ($min_bounds !== []) {
                    //null values in $min_bounds doesn't make sense for max() so we remove them
                    $min_bounds = array_filter($min_bounds, static fn($v): bool => $v !== null) ?: [null];
                    $min_potential_int = in_array(null, $min_bounds, true) ? null : max($min_bounds);
                } else {
                    $min_potential_int = $optional_min_bounds === [] || in_array(null, $optional_min_bounds, true)
                        ? null
                        : min($optional_min_bounds);
                }
            }

            if ($min_potential_int === null && $max_potential_int === null) {
                return Type::getInt();
            }

            if ($min_potential_int === $max_potential_int) {
                return Type::getInt(false, $min_potential_int);
            }

            return Type::getIntRange($min_potential_int, $max_potential_int);
        }

        //if we're dealing with non-int elements, just combine them all together
        $return_type = null;
        foreach ($call_args as $arg) {
            if ($arg_type = $nodeTypeProvider->getType($arg->value)) {
                if ($arg->unpack) {
                    if ($arg_type->isSingleAtomic() && $arg_type->isArray()) {
                        $array_type = ArrayType::infer($arg_type->getSingleAtomic());
                        assert($array_type !== null);
                        $additional_type = $array_type->value;
                    } else {
                        $additional_type = Type::getMixed();
                    }
                } else {
                    $additional_type = $arg_type;
                }
                $return_type = Type::combineUnionTypes(
                    $return_type,
                    $additional_type,
                );
            } else {
                return Type::getMixed();
            }
        }

        return $return_type;
    }
}
