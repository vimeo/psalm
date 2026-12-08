<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Block\ForeachAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_merge;
use function array_shift;
use function array_values;
use function assert;

/**
 * @internal
 */
final class IteratorToArrayReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'iterator_to_array',
        ];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        $function_id = $event->getFunctionId();
        $context = $event->getContext();
        if (!$statements_source instanceof StatementsAnalyzer
            || !$call_args
        ) {
            return Type::getMixed();
        }

        if (!$call_args[0]->unpack
            && ($first_arg_type = $statements_source->node_data->getType($call_args[0]->value))
        ) {
            $key_type = null;
            $value_type = null;

            $codebase = $statements_source->getCodebase();

            $atomic_types = array_values($first_arg_type->getAtomicTypes());

            $second_arg_type = isset($call_args[1])
                ? $statements_source->node_data->getType($call_args[1]->value)
                : null;
            $preserves_keys = !isset($call_args[1]) || ($second_arg_type && $second_arg_type->isTrue());

            // Since PHP 8.2 arrays are accepted too
            $only_arrays = true;
            $only_non_empty_arrays = true;

            while ($call_arg_atomic_type = array_shift($atomic_types)) {
                if ($call_arg_atomic_type instanceof TTemplateParam) {
                    $atomic_types = array_merge(
                        $atomic_types,
                        array_values($call_arg_atomic_type->as->getAtomicTypes()),
                    );
                    continue;
                }

                // an array is taken as it is since PHP 8.2, and throws before
                if ($codebase->analysis_php_version_id >= 8_02_00) {
                    if ($call_arg_atomic_type instanceof TArray) {
                        [$array_key_type, $array_value_type] = $call_arg_atomic_type->type_params;
                        $key_type = Type::combineUnionTypes($key_type, $array_key_type, $codebase);
                        $value_type = Type::combineUnionTypes($value_type, $array_value_type, $codebase);
                        $only_non_empty_arrays = $only_non_empty_arrays
                            && $call_arg_atomic_type instanceof TNonEmptyArray;
                        continue;
                    }

                    if ($call_arg_atomic_type instanceof TKeyedArray) {
                        $key_type = Type::combineUnionTypes(
                            $key_type,
                            $call_arg_atomic_type->getGenericKeyType(),
                            $codebase,
                        );
                        $value_type = Type::combineUnionTypes(
                            $value_type,
                            $call_arg_atomic_type->getGenericValueType(),
                            $codebase,
                        );
                        $only_non_empty_arrays = $only_non_empty_arrays && $call_arg_atomic_type->isNonEmpty();
                        continue;
                    }
                }

                $only_arrays = false;

                if ($call_arg_atomic_type instanceof TIterable) {
                    [$iterable_key_type, $iterable_value_type] = $call_arg_atomic_type->type_params;
                    $key_type = Type::combineUnionTypes($key_type, $iterable_key_type, $codebase);
                    $value_type = Type::combineUnionTypes($value_type, $iterable_value_type, $codebase);
                    continue;
                }

                if ($call_arg_atomic_type instanceof TNamedObject
                    && AtomicTypeComparator::isContainedBy(
                        $codebase,
                        $call_arg_atomic_type,
                        new TIterable([Type::getMixed(), Type::getMixed()]),
                    )
                ) {
                    $has_valid_iterator = true;
                    // resolved on its own: handleIterable() only falls back to the Traversable type parameters when
                    // nothing was collected yet
                    $part_key_type = null;
                    $part_value_type = null;
                    ForeachAnalyzer::handleIterable(
                        $statements_source,
                        $call_arg_atomic_type,
                        $call_args[0]->value,
                        $codebase,
                        $context,
                        $part_key_type,
                        $part_value_type,
                        $has_valid_iterator,
                    );
                    $key_type = Type::combineUnionTypes($key_type, $part_key_type ?? Type::getMixed(), $codebase);
                    $value_type = Type::combineUnionTypes($value_type, $part_value_type ?? Type::getMixed(), $codebase);
                }
            }

            if ($value_type) {
                // An array is returned unchanged, so keep its shape, list-ness and templates
                if ($only_arrays && $preserves_keys) {
                    return new Union(
                        array_values($first_arg_type->getAtomicTypes()),
                        ['from_docblock' => $first_arg_type->from_docblock],
                    );
                }

                // a docblock `mixed` from an untyped iterator doesn't absorb the values it is combined with
                if ($value_type->hasMixed()) {
                    $value_type = Type::getMixed();
                }

                if ($second_arg_type
                    && $second_arg_type->isFalse()
                ) {
                    return $only_arrays && $only_non_empty_arrays && !$value_type->isNever()
                        ? Type::getNonEmptyList($value_type)
                        : Type::getList($value_type);
                }

                $key_type = $key_type && $preserves_keys
                    ? $key_type
                    : Type::getArrayKey();

                if ($key_type->hasMixed()) {
                    $key_type = Type::getArrayKey();
                }

                if ($key_type->isSingleAtomic() && $key_type->hasTemplate()) {
                    $template_types = $key_type->getTemplateTypes();
                    $template_type = array_shift($template_types);
                    assert($template_type !== null);
                    if ($template_type->as->hasMixed()) {
                        $template_type = $template_type->replaceAs(Type::getArrayKey());
                        $key_type = new Union([$template_type]);
                    }
                }

                return new Union([
                    new TArray([
                        $key_type,
                        $value_type,
                    ]),
                ]);
            }
        }

        $callmap_callables = InternalCallMapHandler::getCallablesFromCallMap($function_id);

        assert($callmap_callables && $callmap_callables[0]->return_type);

        return $callmap_callables[0]->return_type;
    }
}
