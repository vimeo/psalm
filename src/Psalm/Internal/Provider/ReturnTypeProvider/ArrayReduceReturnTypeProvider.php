<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\PossiblyInvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_filter;
use function count;
use function explode;
use function strtolower;

/**
 * @internal
 */
final class ArrayReduceReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_reduce'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $statements_analyzer = $event->getStatementsSource();
        $call_args = $event->getCallArgs();

        if (!$statements_analyzer instanceof StatementsAnalyzer
            || !isset($call_args[0], $call_args[1])
            || array_any($call_args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)
        ) {
            return Type::getMixed();
        }

        $codebase = $statements_analyzer->codebase;
        $callback_arg = $call_args[1]->value;

        $array_type = $statements_analyzer->node_data->getType($call_args[0]->value);
        $callback_type = $statements_analyzer->node_data->getType($callback_arg);
        $initial_type = isset($call_args[2])
            ? $statements_analyzer->node_data->getType($call_args[2]->value)
            : new Union([new TNull()], ['ignore_nullable_issues' => true]);

        if (!$array_type || !$callback_type || !$initial_type) {
            return Type::getMixed();
        }

        $array_atomic_type = ArrayType::getOnlyArray(ArrayAnalyzer::getUnpackedType($codebase, $array_type));

        $callables = self::getCallables(
            $statements_analyzer,
            $event->getContext(),
            ArrayAnalyzer::getUnpackedType($codebase, $callback_type),
            ($array_atomic_type ? ArrayType::infer($array_atomic_type)?->value : null) ?? Type::getMixed(),
        );

        if (!$callables) {
            return Type::getMixed();
        }

        $callback_return_type = null;

        foreach ($callables as $callable) {
            $callable_return_type = $callable->return_type ?? Type::getMixed();

            if ($callable_return_type->isVoid()) {
                $callable_return_type = Type::getNull()->addParentNodes($callable_return_type->parent_nodes);
            }

            self::checkCarryParam(
                $statements_analyzer,
                $callback_arg,
                $callable,
                $initial_type,
                $callable_return_type,
            );

            $callback_return_type = Type::combineUnionTypes($callable_return_type, $callback_return_type);
        }

        // the initial value is returned only if there is no element to call the callback with, but the callback may
        // return something made of it: no data flow is followed through the parameters of a named one
        return $array_atomic_type && ArrayType::isNonEmpty($array_atomic_type)
            ? $callback_return_type->addParentNodes($initial_type->parent_nodes)
            : Type::combineUnionTypes($callback_return_type, $initial_type);
    }

    /**
     * The signatures of what the callback may be, none if one of them is unknown
     *
     * @return list<TCallable|TClosure>
     */
    private static function getCallables(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $callback_type,
        Union $item_type,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $expected_callable = new TCallable([
            new FunctionLikeParameter('carry', false, Type::getMixed()),
            new FunctionLikeParameter('item', false, $item_type),
        ], Type::getMixed());
        $callables = [];

        foreach (self::getCallbacks($callback_type) as $callback) {
            $callable = self::getRelativeCallable($statements_analyzer, $callback, $expected_callable)
                ?? CallableTypeComparator::getCallableFromAtomic(
                    $codebase,
                    $callback,
                    $expected_callable,
                    $statements_analyzer,
                    $context,
                    true,
                );

            if (!$callable) {
                return [];
            }

            $callables[] = CallableTemplates::atBounds($codebase, $callable);
        }

        return $callables;
    }

    /**
     * The callbacks of a type, one for each class and method of a `[$object, "method"]` pair. A null one is reported
     * with the arguments of the call.
     *
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getCallbacks(Union $callback_type): array
    {
        $callbacks = [];

        foreach ($callback_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray
                && isset($atomic_type->properties[0], $atomic_type->properties[1])
                && count($atomic_type->properties) === 2
            ) {
                foreach ($atomic_type->properties[0]->getAtomicTypes() as $receiver) {
                    foreach ($atomic_type->properties[1]->getAtomicTypes() as $method_name) {
                        if (!$receiver instanceof TNull) {
                            $callbacks[] = TKeyedArray::make(
                                [new Union([$receiver]), new Union([$method_name])],
                                null,
                                null,
                                true,
                            );
                        }
                    }
                }
            } elseif (!$atomic_type instanceof TNull) {
                $callbacks[] = $atomic_type;
            }
        }

        return $callbacks;
    }

    /**
     * The signature of `"self::method"` or `["parent", "method"]`, called on the class the code is in
     */
    private static function getRelativeCallable(
        StatementsAnalyzer $statements_analyzer,
        Atomic $callback,
        TCallable $expected_callable,
    ): ?TCallable {
        if ($callback instanceof TLiteralString) {
            $parts = explode('::', $callback->value);
        } elseif ($callback instanceof TKeyedArray) {
            $parts = [];

            foreach ($callback->properties as $property) {
                $parts[] = $property->isSingleStringLiteral() ? $property->getSingleStringLiteral()->value : '';
            }
        } else {
            return null;
        }

        if (count($parts) !== 2) {
            return null;
        }

        $calling_class = $statements_analyzer->getFQCLN();
        $class_name = match (strtolower($parts[0])) {
            'self', 'static' => $calling_class,
            'parent' => $statements_analyzer->getParentFQCLN(),
            default => null,
        };

        if ($calling_class === null || $class_name === null) {
            return null;
        }

        return CallableTypeComparator::getCallableFromMethodId(
            $statements_analyzer->codebase,
            new MethodIdentifier($class_name, strtolower($parts[1])),
            $expected_callable,
            new TNamedObject($calling_class, true),
            false,
        );
    }

    /**
     * The callback takes the initial value, then what it returned for the element before. Its second parameter is
     * checked with the arguments of the call, from the templates of array_reduce().
     */
    private static function checkCarryParam(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $callback_arg,
        TCallable|TClosure $callable,
        Union $initial_type,
        Union $return_type,
    ): void {
        if ($callable->params === null) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $carry_param = $callable->params[0] ?? null;

        if ($carry_param === null) {
            // a named function or method without parameters is reported with the arguments of the call
            if (!$callable instanceof TClosure) {
                return;
            }

            IssueBuffer::maybeAdd(
                new InvalidArgument(
                    'The closure passed to array_reduce must take at least one parameter',
                    new CodeLocation($statements_analyzer, $callback_arg),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        $param_type = $carry_param->type;

        if (!$param_type) {
            return;
        }

        $rejected_types = array_filter(
            [$initial_type, $return_type],
            static fn(Union $type): bool => !$type->hasMixed()
                && !UnionTypeComparator::isContainedBy($codebase, $type, $param_type),
        );

        if (!$rejected_types) {
            return;
        }

        $issue_class = array_all(
            $rejected_types,
            static fn(Union $type): bool => UnionTypeComparator::canBeContainedBy(
                $codebase,
                $type,
                $param_type,
                true,
                true,
                coerced_parts_match: true,
            ),
        ) ? PossiblyInvalidArgument::class : InvalidArgument::class;

        IssueBuffer::maybeAdd(
            new $issue_class(
                'The first param of the closure passed to array_reduce must take '
                    . (string) Type::combineUnionTypes($return_type, $initial_type)
                    . ' but only accepts ' . (string) $param_type,
                // a named function is reported at each call, as is a closure of another file
                $callable instanceof TClosure
                    && $carry_param->type_location?->file_path === $statements_analyzer->getFilePath()
                    ? $carry_param->type_location
                    : new CodeLocation($statements_analyzer, $callback_arg),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }
}
