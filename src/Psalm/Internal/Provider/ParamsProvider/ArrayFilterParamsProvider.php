<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ParamsProvider;

use Override;
use PhpParser\Node\Expr\ConstFetch;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\PossiblyInvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\FunctionParamsProviderEvent;
use Psalm\Plugin\EventHandler\FunctionParamsProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function strtolower;

use const ARRAY_FILTER_USE_BOTH;
use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class ArrayFilterParamsProvider implements FunctionParamsProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ArgumentsAnalyzer::ARRAY_FILTERLIKE;
    }

    /**
     * @return ?list<FunctionLikeParameter>
     */
    #[Override]
    public static function getFunctionParams(FunctionParamsProviderEvent $event): ?array
    {
        $call_args = $event->getCallArgs();
        $array_arg = ArgumentsAnalyzer::getArgByPositionOrName($call_args, 0, 'array', stop_at_unpack: false);
        $callback_arg = ArgumentsAnalyzer::getArgByPositionOrName($call_args, 1, 'callback', stop_at_unpack: false);
        $mode_arg = ArgumentsAnalyzer::getArgByPositionOrName($call_args, 2, 'mode', stop_at_unpack: false);
        if (!$array_arg || !$callback_arg) {
            return null;
        }

        $statements_source = $event->getStatementsSource();
        if (!($statements_source instanceof StatementsAnalyzer)) {
            // this is practically impossible
            // but the type in the caller is parent type StatementsSource
            // even though all callers provide StatementsAnalyzer
            return null;
        }

        $function_id = $event->getFunctionId();
        $code_location = $event->getCodeLocation();
        if ($mode_arg) {
            if ($function_id !== 'array_filter') {
                if ($code_location) {
                    IssueBuffer::maybeAdd(
                        new InvalidArgument(
                            "$function_id only takes two arguments",
                            $code_location,
                            $function_id,
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }

                return null;
            }

            if ($callback_arg->value instanceof ConstFetch
                && strtolower($callback_arg->value->name->toString()) === 'null'
            ) {
                if ($code_location) {
                    // using e.g. ARRAY_FILTER_USE_KEY as 3rd arg won't have any effect if the 2nd arg is null
                    // as it will still filter on the values
                    IssueBuffer::maybeAdd(
                        new InvalidArgument(
                            'The 3rd argument of array_filter is not used, when the 2nd argument is null',
                            $code_location,
                            'array_filter',
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }

                return null;
            }
        }

        $context = $event->getContext();
        // the arguments before the array may write it
        $first_arg_type = $array_arg === ($call_args[0] ?? null)
            ? SimpleTypeInferer::inferArgType($statements_source, $array_arg->value, $context)
            : null;
        $first_arg_array = $first_arg_type !== null ? ArrayType::getOnlyArray($first_arg_type) : null;
        $array_type = $first_arg_array ? ArrayType::infer($first_arg_array) : null;

        if ($array_type === null) {
            // the array type is unknown, so its keys are as unknown as its values
            $inner_type = Type::getMixed();
            $key_type = Type::getMixed();
        } else {
            $inner_type = $array_type->value;
            $key_type = $array_type->key;
        }

        $key_type = ArrayAnalyzer::getReadKeyType(
            $key_type,
            $statements_source->getCodebase()->config->report_unsafe_array_string_key_casting,
        );

        $has_both = false;
        if ($mode_arg) {
            $mode_type = SimpleTypeInferer::inferArgType($statements_source, $mode_arg->value, $context);

            if (!$mode_type || !$mode_type->allIntLiterals()) {
                // if we have multiple possible types, keep the default args
                return null;
            }

            if ($mode_type->isSingleIntLiteral()) {
                $mode = $mode_type->getSingleIntLiteral()->value;
            } else {
                $mode = 0;
                foreach ($mode_type->getLiteralInts() as $atomic) {
                    if ($atomic->value === ARRAY_FILTER_USE_BOTH) {
                        // we have one which uses both keys and values and one that uses only keys/values
                        $has_both = true;
                        continue;
                    }

                    if ($atomic->value === ARRAY_FILTER_USE_KEY) {
                        // if one of them is ARRAY_FILTER_USE_KEY, all the other types will behave like mode 0
                        $inner_type = Type::combineUnionTypes(
                            $inner_type,
                            $key_type,
                            $statements_source->getCodebase(),
                        );

                        continue;
                    }

                    // to report an error later on
                    if ($mode === 0 && $atomic->value !== 0) {
                        $mode = $atomic->value;
                    }
                }
            }

            if ($mode > ARRAY_FILTER_USE_KEY || $mode < 0) {
                if ($code_location) {
                    IssueBuffer::maybeAdd(
                        new PossiblyInvalidArgument(
                            'The provided 3rd argument of array_filter contains a value of ' . $mode
                            . ', which will behave like 0 and filter on values only',
                            $code_location,
                            'array_filter',
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }

                $mode = 0;
            }
        } else {
            $mode = $function_id === 'array_filter' ? 0 : ARRAY_FILTER_USE_BOTH;
        }

        $callback_arg_value = new FunctionLikeParameter('value', false, $inner_type, is_optional: false);
        // if we have both + other flags, the 2nd arg is optional
        $callback_arg_key = new FunctionLikeParameter('key', false, $key_type, is_optional: $has_both);

        if ($mode === ARRAY_FILTER_USE_KEY) {
            $callback_arg = [$callback_arg_key];
        } elseif ($mode === ARRAY_FILTER_USE_BOTH || $has_both) {
            $callback_arg = [$callback_arg_value, $callback_arg_key];
        } else {
            $callback_arg = [$callback_arg_value];
        }

        $callable = new TCallable(
            $callback_arg,
            Type::getMixed(),
        );

        $callback_type = new Union([$callable]);

        if ($function_id === 'array_filter' && $statements_source->codebase->analysis_php_version_id >= 8_00_00) {
            $callback_type = $callback_type->getBuilder()->addType(new TNull())->freeze();
        }

        return [
            new FunctionLikeParameter('array', false, Type::getArray(), Type::getArray(), is_optional: false),
            new FunctionLikeParameter('callback', false, $callback_type),
            new FunctionLikeParameter('mode', false, Type::getInt(), Type::getInt()),
        ];
    }
}
