<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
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

use function in_array;
use function is_int;
use function preg_match;
use function strtolower;
use function strtoupper;

use const CASE_LOWER;

/**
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
        if (!$statements_source instanceof StatementsAnalyzer) {
            return null;
        }
        foreach ($call_args as $call_arg) {
            if ($call_arg->unpack) {
                return null;
            }
        }

        $array_arg = ArgumentsAnalyzer::getArgByPositionOrName($call_args, 0, 'array');
        $case_arg = ArgumentsAnalyzer::getArgByPositionOrName($call_args, 1, 'case');

        $array_type = $array_arg ? $statements_source->node_data->getType($array_arg->value) : null;
        if (!$array_type || !$array_type->isArray()) {
            return null;
        }

        // the call uses one case for the whole array: both are possible when it's not known which one
        $cases = [true, false];
        if ($case_arg === null) {
            $cases = [true];
        } elseif (($case_type = $statements_source->node_data->getType($case_arg->value))
            && $case_type->isSingleIntLiteral()
        ) {
            $cases = [$case_type->getSingleIntLiteral()->value === CASE_LOWER];
        }

        $array = $array_type->getArray();
        if (!$array instanceof TArray && !$array instanceof TKeyedArray) {
            return null;
        }

        $codebase = $statements_source->getCodebase();

        // before PHP 8.2 the case of a byte outside ASCII depends on the locale
        if ($codebase->analysis_php_version_id < 8_02_00 && self::hasNonAsciiKey($array)) {
            return null;
        }

        if ($array instanceof TKeyedArray) {
            $members = [];
            foreach ($array->getDisjointMembers() as $member) {
                if (!$member instanceof TKeyedArray) {
                    // the empty array
                    $members[] = $member;
                    continue;
                }

                foreach ($cases as $lower_case) {
                    $members[] = self::changeKeysOfShape($member, $lower_case);
                }
            }

            return TypeCombiner::combine($members, $codebase);
        }

        if ($array->isEmptyArray()
            || !(
                $array->type_params[0]->hasLiteralString()
                || (in_array(false, $cases, true) && self::hasLowercaseString($array->type_params[0]))
            )
        ) {
            return null;
        }

        $type_params = [self::changeCaseOfKeyType($array->type_params[0], $cases), $array->type_params[1]];

        return new Union([
            $array instanceof TNonEmptyArray ? new TNonEmptyArray($type_params) : new TArray($type_params),
        ]);
    }

    private static function changeKeysOfShape(TKeyedArray $shape, bool $lower_case): TKeyedArray|TArray
    {
        $fallback_params = $shape->fallback_params;

        $properties = [];
        foreach ($shape->properties as $key => $type) {
            if (is_int($key)) {
                $properties[$key] = $type;
                continue;
            }

            $new_key = self::changeCase($key, $lower_case);

            // an unknown key may be written in another case
            if ($fallback_params !== null
                && self::mayBeKeyInOtherCase($fallback_params[0], $key, $new_key, $lower_case)
            ) {
                $type = Type::combineUnionTypes($type, $fallback_params[1])
                    ->setPossiblyUndefined($type->possibly_undefined);
            }

            if (isset($properties[$new_key])) {
                // the order of the keys isn't known, so any of them can be the last one
                $type = Type::combineUnionTypes($properties[$new_key], $type)
                    ->setPossiblyUndefined($properties[$new_key]->possibly_undefined && $type->possibly_undefined);
            }
            $properties[$new_key] = $type;
        }

        if ($fallback_params !== null) {
            $fallback_params = self::changeCaseOfFallbackKeys($fallback_params, $properties, $lower_case);
        }

        $new_shape = TKeyedArray::make($properties, null, $fallback_params, $shape->is_list);

        // no item is dropped, so the array is as non-empty as before
        return $new_shape instanceof TKeyedArray ? $new_shape->keepFlagsOf($shape) : $new_shape;
    }

    /**
     * Whether a key of the type can be the given key written in another case
     *
     * @psalm-pure
     */
    private static function mayBeKeyInOtherCase(Union $key_type, string $key, string $new_key, bool $lower_case): bool
    {
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralString) {
                if ($atomic_type->value !== $key && self::changeCase($atomic_type->value, $lower_case) === $new_key) {
                    return true;
                }
            } elseif (!$atomic_type instanceof TInt) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fallback with its literal keys in the new case, without those that are now known keys
     *
     * @param array{Union, Union} $fallback_params
     * @param array<int|string, Union> $properties
     * @return array{Union, Union}|null
     */
    private static function changeCaseOfFallbackKeys(
        array $fallback_params,
        array $properties,
        bool $lower_case,
    ): ?array {
        $key_types = [];
        foreach (self::changeCaseOfKeyType($fallback_params[0], [$lower_case])->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString || !isset($properties[$atomic_type->value])) {
                $key_types[] = $atomic_type;
            }
        }

        return $key_types === [] ? null : [new Union($key_types), $fallback_params[1]];
    }

    /**
     * @psalm-pure
     */
    private static function changeCase(string $key, bool $lower_case): string
    {
        return $lower_case ? strtolower($key) : strtoupper($key);
    }

    /**
     * @param non-empty-list<bool> $lower_cases
     */
    private static function changeCaseOfKeyType(Union $key_type, array $lower_cases): Union
    {
        $key_types = [];
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            // a lowercase string key has another case when the keys are not lowercased
            if (self::isLowercaseString($atomic_type) && in_array(false, $lower_cases, true)) {
                $key_types[] = self::getStringWithAnyCase($atomic_type);
                continue;
            }

            if (!$atomic_type instanceof TLiteralString) {
                $key_types[] = $atomic_type;
                continue;
            }

            foreach ($lower_cases as $lower_case) {
                $key_types[] = Type::getAtomicStringFromLiteral(self::changeCase($atomic_type->value, $lower_case));
            }
        }

        return TypeCombiner::combine($key_types);
    }

    /**
     * @psalm-pure
     * @psalm-assert-if-true TString $atomic
     */
    private static function isLowercaseString(Atomic $atomic): bool
    {
        return $atomic instanceof TLowercaseString
            || $atomic instanceof TNonEmptyLowercaseString
            || $atomic instanceof TNonFalsyLowercaseString
            || $atomic instanceof TLowercaseNumericString
            || $atomic instanceof TNonFalsyLowercaseNumericString;
    }

    /**
     * @psalm-pure
     */
    private static function hasLowercaseString(Union $key_type): bool
    {
        foreach ($key_type->getAtomicTypes() as $atomic) {
            if (self::isLowercaseString($atomic)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The string a lowercase string is once its case may have changed
     *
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

    /**
     * @psalm-pure
     */
    private static function hasNonAsciiKey(TArray|TKeyedArray $array): bool
    {
        $key_types = [];
        if ($array instanceof TKeyedArray) {
            foreach ($array->properties as $key => $_) {
                if (!is_int($key) && preg_match('/[\x80-\xff]/', $key) === 1) {
                    return true;
                }
            }

            if ($array->fallback_params !== null) {
                $key_types[] = $array->fallback_params[0];
            }
        } else {
            $key_types[] = $array->type_params[0];
        }

        foreach ($key_types as $key_type) {
            foreach ($key_type->getLiteralStrings() as $literal) {
                if (preg_match('/[\x80-\xff]/', $literal->value) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
