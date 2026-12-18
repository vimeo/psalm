<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseNumericString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyLowercaseNumericString;
use Psalm\Type\Atomic\TNonFalsyLowercaseString;
use Psalm\Type\Atomic\TNonFalsyNumericString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function count;
use function is_int;
use function strtolower;
use function strtoupper;

/**
 * array_change_key_case() changes the case of the string keys, so the literal keys of the input are not the ones of the
 * result.
 *
 * @internal
 */
final class ArrayChangeKeyCaseReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_change_key_case'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();

        if (!$statements_source instanceof StatementsAnalyzer
            || $call_args === []
            || count($call_args) > 2
            || $call_args[0]->unpack
            || (isset($call_args[1]) && $call_args[1]->unpack)
        ) {
            return null;
        }

        $array_type = $statements_source->node_data->getType($call_args[0]->value);

        if (!$array_type || !$array_type->isArray()) {
            return null;
        }

        $array = $array_type->getArray();

        if (!$array instanceof TArray && !$array instanceof TKeyedArray) {
            return null;
        }

        if ($array instanceof TArray && $array->isEmptyArray()) {
            return $array_type;
        }

        $case_type = isset($call_args[1]) ? $statements_source->node_data->getType($call_args[1]->value) : null;
        $to_upper = null;

        if ($case_type === null && !isset($call_args[1])) {
            $to_upper = false;
        } elseif ($case_type !== null && $case_type->isSingleIntLiteral()) {
            // CASE_LOWER is 0 and CASE_UPPER is 1
            $case = $case_type->getSingleIntLiteral()->value;
            $to_upper = $case === 1 ? true : ($case === 0 ? false : null);
        }

        if ($array instanceof TKeyedArray && $array->fallback_params === null && $to_upper !== null) {
            $properties = [];

            foreach ($array->properties as $key => $value_type) {
                if (!is_int($key)) {
                    $key = $to_upper ? strtoupper($key) : strtolower($key);
                }

                if (isset($properties[$key])) {
                    // two keys have the same case afterwards: the last one wins at runtime
                    $properties = null;
                    break;
                }

                $properties[$key] = $value_type;
            }

            if ($properties !== null && $properties !== []) {
                return new Union([TKeyedArray::make($properties, null, null, $array->is_list)]);
            }
        }

        if ($array instanceof TKeyedArray) {
            $key_type = $array->getGenericKeyType();
            $value_type = $array->getGenericValueType();
            $non_empty = $array->isNonEmpty();
        } else {
            [$key_type, $value_type] = $array->type_params;
            $non_empty = $array instanceof TNonEmptyArray;
        }

        $key_type = self::getKeyTypeWithCase($key_type, $to_upper);

        return new Union([$non_empty
            ? new TNonEmptyArray([$key_type, $value_type])
            : new TArray([$key_type, $value_type])]);
    }

    /**
     * The keys a result may have: the int keys are kept, a literal key has the case of the result, and a lowercase
     * string key is no longer lowercase unless the keys are lowercased
     *
     * @param bool|null $to_upper null when the case is not known
     */
    private static function getKeyTypeWithCase(Union $key_type, ?bool $to_upper): Union
    {
        $builder = $key_type->getBuilder();

        foreach ($key_type->getAtomicTypes() as $key => $atomic) {
            if ($atomic instanceof TInt) {
                continue;
            }

            if (!$atomic instanceof TString) {
                return Type::getArrayKey();
            }

            if ($atomic instanceof TLiteralString) {
                $literal = $to_upper === null
                    ? null
                    : ($to_upper ? strtoupper($atomic->value) : strtolower($atomic->value));
                $builder->removeType($key);
                $builder->addType($literal === null ? new TString() : Type::getAtomicStringFromLiteral($literal));
            } elseif ($to_upper !== false
                && ($atomic instanceof TLowercaseString
                    || $atomic instanceof TNonEmptyLowercaseString
                    || $atomic instanceof TNonFalsyLowercaseString
                    || $atomic instanceof TLowercaseNumericString
                    || $atomic instanceof TNonFalsyLowercaseNumericString)
            ) {
                $builder->removeType($key);
                $builder->addType(self::getStringWithAnyCase($atomic));
            }
        }

        return $builder->freeze();
    }

    /**
     * @psalm-pure
     */
    private static function getStringWithAnyCase(TString $atomic): TString
    {
        if ($atomic instanceof TNumericString) {
            return $atomic instanceof TNonFalsyNumericString ? new TNonFalsyNumericString() : new TNumericString();
        }

        if ($atomic instanceof TNonFalsyString) {
            return new TNonFalsyString();
        }

        return $atomic instanceof TNonEmptyString ? new TNonEmptyString() : new TString();
    }
}
