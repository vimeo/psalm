<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ParamsProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Plugin\EventHandler\Event\FunctionParamsProviderEvent;
use Psalm\Plugin\EventHandler\FunctionParamsProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_fill;
use function array_slice;
use function assert;
use function count;
use function max;

/**
 * @internal
 */
final class ArrayUArrayParamsProvider implements FunctionParamsProviderInterface
{

    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'array_diff_ukey',
            'array_diff_uassoc',
            'array_intersect_ukey',
            'array_intersect_uassoc',

            'array_udiff_uassoc',
            'array_uintersect_uassoc',

            'array_udiff',
            'array_udiff_assoc',
            'array_uintersect',
            'array_uintersect_assoc',
        ];
    }

    private static ?FunctionLikeParameter $arr = null;
    /**
     * @return ?list<FunctionLikeParameter>
     */
    #[Override]
    public static function getFunctionParams(FunctionParamsProviderEvent $event): ?array
    {
        $statements_source = $event->getStatementsSource();
        if (!($statements_source instanceof StatementsAnalyzer)) {
            // this is practically impossible
            // but the type in the caller is parent type StatementsSource
            // even though all callers provide StatementsAnalyzer
            return null;
        }

        /** @psalm-suppress PossiblyNullPropertyFetch, PossiblyNullArrayAccess */
        $cb = InternalCallMapHandler::getCallablesFromCallMap('array_udiff_uassoc')[0]->params;
        assert(isset($cb[2]) && isset($cb[3]));
        $valCb = $cb[2];
        $keyCb = $cb[3];
        $arr = self::$arr ??= new FunctionLikeParameter(
            "array",
            false,
            Type::getArray(),
            null,
            null,
            null,
            false,
        );

        $func = $event->getFunctionId();
        $call_args = $event->getCallArgs();
        $array_cnt = count($call_args)-1;

        if ($func === 'array_diff_ukey'
            || $func === 'array_diff_uassoc'
            || $func === 'array_intersect_ukey'
            || $func === 'array_intersect_uassoc'
        ) {
            // Key comparison
            $args = array_fill(0, max($array_cnt, 1), $arr);
            $args []= self::acceptKeysOfArrays(
                $keyCb,
                $statements_source,
                $event->getContext(),
                array_slice($call_args, 0, $array_cnt),
            );
        } elseif ($func === 'array_udiff_uassoc'
            || $func === 'array_uintersect_uassoc'
        ) {
            // Key+value comparison
            $args = array_fill(0, max($array_cnt-1, 1), $arr);
            $args []= $valCb;
            $args []= self::acceptKeysOfArrays(
                $keyCb,
                $statements_source,
                $event->getContext(),
                array_slice($call_args, 0, $array_cnt - 1),
            );
        } else {
            // Value comparison
            $array_cnt = max($array_cnt, 1);
            $args = array_fill(0, max($array_cnt, 1), $arr);
            $args []= $valCb;
        }

        return $args;
    }

    /**
     * The key callback is also given a callable taking the keys of the arrays the call compares, when they are known
     *
     * @param list<Arg> $array_args
     */
    private static function acceptKeysOfArrays(
        FunctionLikeParameter $key_callback,
        StatementsAnalyzer $statements_source,
        ?Context $context,
        array $array_args,
    ): FunctionLikeParameter {
        if ($array_args === [] || $key_callback->type === null) {
            return $key_callback;
        }

        $key_type = null;

        foreach ($array_args as $array_arg) {
            if ($array_arg->unpack) {
                return $key_callback;
            }

            // the arguments are analysed after their parameters are known, see ArrayFilterParamsProvider
            $array_type = SimpleTypeInferer::infer(
                $statements_source->getCodebase(),
                $statements_source->node_data,
                $array_arg->value,
                $statements_source->getAliases(),
                $statements_source,
            ) ?? $context?->vars_in_scope[
                ExpressionIdentifier::getExtendedVarId($array_arg->value, null, $statements_source) ?? ''
            ] ?? null;

            if ($array_type === null || !$array_type->isArray()) {
                return $key_callback;
            }

            foreach ($array_type->getAtomicTypes() as $array_atomic_type) {
                if ($array_atomic_type instanceof TKeyedArray) {
                    $array_key_type = $array_atomic_type->getGenericKeyType();
                } elseif ($array_atomic_type instanceof TArray) {
                    $array_key_type = $array_atomic_type->type_params[0];
                } else {
                    return $key_callback;
                }

                if (!$array_key_type->isNever()) {
                    $key_type = Type::combineUnionTypes($key_type, $array_key_type);
                }
            }
        }

        if ($key_type === null) {
            return $key_callback;
        }

        $key_param = new FunctionLikeParameter('key', false, $key_type, null, null, null, false);

        return $key_callback->setType(Type::combineUnionTypes(
            $key_callback->type,
            new Union([new TCallable([$key_param, $key_param], Type::getInt())]),
        ));
    }
}
