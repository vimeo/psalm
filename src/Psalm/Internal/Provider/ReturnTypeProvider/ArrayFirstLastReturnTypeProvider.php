<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_reverse;
use function array_shift;
use function array_values;

/**
 * array_first() and array_last() (PHP 8.5) return a value of the array, or null when it is empty.
 *
 * For a list this is the type of its first or last element. A shape doesn't fix the order of its keys,
 * so for other arrays it is their value type, as with reset() and end().
 *
 * @internal
 */
final class ArrayFirstLastReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_first', 'array_last'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $array_arg = $event->getCallArgs()[0] ?? null;

        if (!$statements_source instanceof StatementsAnalyzer || !$array_arg || $array_arg->unpack) {
            return null;
        }

        $codebase = $statements_source->getCodebase();

        // before PHP 8.5, array_first() and array_last() can only be user-defined functions, e.g. polyfills
        if ($codebase->analysis_php_version_id < 8_05_00) {
            return null;
        }

        $array_type = $statements_source->node_data->getType($array_arg->value);

        if (!$array_type) {
            return null;
        }

        $value_type = self::getElementType(
            $codebase,
            $array_type,
            $event->getFunctionId() === 'array_first',
        );

        if (!$value_type) {
            return null;
        }

        $offset_type = Type::getMixed();
        ArrayFetchAnalyzer::taintArrayFetch(
            $statements_source,
            $array_arg->value,
            null,
            $value_type,
            $offset_type,
        );

        return $value_type;
    }

    /**
     * The type of the first or last value of an array of the given type, also used for array_shift()/array_pop().
     * Returns null when it can't be inferred.
     *
     * Without $ordered, any value of a list may come first or last. The functions that move the array pointer
     * give false for an empty array instead of null, and also read the properties of an object.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getElementType(
        Codebase $codebase,
        Union $array_type,
        bool $is_first,
        bool $ordered = true,
        bool $is_pointer_function = false,
    ): ?Union {
        $atomic_types = $array_type->getAtomicTypes();
        $value_type = null;
        $possibly_empty = false;

        while ($atomic_type = array_shift($atomic_types)) {
            if ($atomic_type instanceof TTemplateParam) {
                // bound atomics share keys such as "array", so append them as a list
                $atomic_types = [...$atomic_types, ...array_values($atomic_type->as->getAtomicTypes())];
                continue;
            }

            if ($atomic_type instanceof TArray) {
                $atomic_value_type = $atomic_type->type_params[1];
                $possibly_empty = $possibly_empty || !$atomic_type instanceof TNonEmptyArray;
            } elseif ($atomic_type instanceof TKeyedArray) {
                if (!$ordered || !$atomic_type->is_list || !isset($atomic_type->properties[0])) {
                    // a shape doesn't fix the order of its keys
                    $atomic_value_type = $atomic_type->getGenericValueType();
                } elseif ($is_first) {
                    $atomic_value_type = $atomic_type->properties[0]->setPossiblyUndefined(false);
                } else {
                    $atomic_value_type = self::getLastListElementType($atomic_type);
                }

                $possibly_empty = $possibly_empty || !$atomic_type->isNonEmpty();
            } elseif (AtomicKind::isNeverArray($atomic_type)
                && !($is_pointer_function && ($atomic_type instanceof TNamedObject || $atomic_type instanceof TObject))
            ) {
                // not an array: throws a TypeError, reported by the callmap signature
                continue;
            } else {
                // e.g. mixed, iterable or class-string-map: keep the callmap signature
                return null;
            }

            $value_type = Type::combineUnionTypes($value_type, $atomic_value_type);
        }

        if (!$value_type) {
            return null;
        }

        if ($value_type->isNever()) {
            return $is_pointer_function ? Type::getFalse() : Type::getNull();
        }

        return $possibly_empty ? self::addEmptyValue($codebase, $value_type, $is_pointer_function) : $value_type;
    }

    /**
     * Adds the null, or the false, that a function returns for an empty array
     *
     * @psalm-capabilities read-props
     */
    public static function addEmptyValue(Codebase $codebase, Union $value_type, bool $false): Union
    {
        $value_type = $value_type->getBuilder();

        if ($false) {
            // the false of an item is still reported
            $value_type->flags = $codebase->config->ignore_internal_falsable_issues
                && (($value_type->flags & Union::IGNORE_FALSABLE_ISSUES) !== 0 || !$value_type->isFalsable())
                    ? $value_type->flags | Union::IGNORE_FALSABLE_ISSUES
                    : $value_type->flags & ~Union::IGNORE_FALSABLE_ISSUES;
            $value_type->addType(new TFalse());
        } else {
            $value_type->flags = $codebase->config->ignore_internal_nullable_issues
                && (($value_type->flags & Union::IGNORE_NULLABLE_ISSUES) !== 0 || !$value_type->isNullable())
                    ? $value_type->flags | Union::IGNORE_NULLABLE_ISSUES
                    : $value_type->flags & ~Union::IGNORE_NULLABLE_ISSUES;
            $value_type->addType(new TNull());
        }

        return $value_type->freeze();
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getLastListElementType(TKeyedArray $list): Union
    {
        $last_type = $list->fallback_params[1] ?? Type::getNever();

        // optional list elements follow the required ones: the last element is the last required one or any after it
        foreach (array_reverse($list->properties) as $element_type) {
            $last_type = Type::combineUnionTypes($element_type->setPossiblyUndefined(false), $last_type);

            if (($element_type->flags & Union::POSSIBLY_UNDEFINED) === 0) {
                break;
            }
        }

        return $last_type;
    }
}
