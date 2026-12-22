<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTrue;

use function strtolower;

/**
 * @internal
 * @psalm-immutable
 */
final class AtomicKind
{
    private const NULL = 1;
    private const BOOL = 2;
    private const INT = 4;
    private const FLOAT = 8;
    private const STRING = 16;
    private const ARRAY = 32;
    private const OBJECT = 64;
    private const RESOURCE = 128;

    /**
     * Whether the type stands for a single value: a literal int, float or string (class-strings included), an
     * enum case, null, true or false
     *
     * @psalm-pure
     */
    public static function isSingleValue(Atomic $type): bool
    {
        return $type instanceof TLiteralInt
            || $type instanceof TLiteralFloat
            || $type instanceof TLiteralString
            || $type instanceof TEnumCase
            || $type instanceof TNull
            || $type instanceof TTrue
            || $type instanceof TFalse;
    }

    /**
     * Whether no value of the type is an array
     *
     * @psalm-pure
     */
    public static function isNeverArray(Atomic $type): bool
    {
        return $type instanceof Scalar
            || $type instanceof TObject
            || $type instanceof TNamedObject
            || $type instanceof TNull
            || $type instanceof TResource
            || $type instanceof TClosedResource;
    }

    /**
     * Whether no value is of both types. False where it can't be told without the codebase.
     *
     * @psalm-pure
     */
    public static function areDisjoint(Atomic $type_1, Atomic $type_2): bool
    {
        if ((self::getKinds($type_1) & self::getKinds($type_2)) === 0) {
            return true;
        }

        // the name of a class may stand for those of its children
        if ($type_1 instanceof TLiteralClassString || $type_2 instanceof TLiteralClassString) {
            return false;
        }

        if ($type_1 instanceof TEnumCase && $type_2 instanceof TEnumCase) {
            return $type_1->case_name !== $type_2->case_name
                || strtolower($type_1->value) !== strtolower($type_2->value);
        }

        return ($type_1 instanceof TLiteralInt && $type_2 instanceof TLiteralInt && $type_1->value !== $type_2->value)
            || ($type_1 instanceof TLiteralFloat
                && $type_2 instanceof TLiteralFloat
                && $type_1->value !== $type_2->value)
            || ($type_1 instanceof TLiteralString
                && $type_2 instanceof TLiteralString
                && $type_1->value !== $type_2->value)
            || ($type_1 instanceof TTrue && $type_2 instanceof TFalse)
            || ($type_1 instanceof TFalse && $type_2 instanceof TTrue);
    }

    /**
     * The kinds of values a type may have, as a mask: every kind for a type not known here
     *
     * @psalm-pure
     */
    private static function getKinds(Atomic $type): int
    {
        return match (true) {
            $type instanceof TNull => self::NULL,
            $type instanceof TBool => self::BOOL,
            $type instanceof TInt => self::INT,
            $type instanceof TFloat => self::FLOAT,
            $type instanceof TString => self::STRING,
            $type instanceof TArrayKey => self::INT | self::STRING,
            $type instanceof TNumeric => self::INT | self::FLOAT | self::STRING,
            $type instanceof Scalar => self::BOOL | self::INT | self::FLOAT | self::STRING,
            $type instanceof TArray, $type instanceof TKeyedArray => self::ARRAY,
            $type instanceof TNamedObject, $type instanceof TObject => self::OBJECT,
            $type instanceof TIterable => self::ARRAY | self::OBJECT,
            $type instanceof TCallable => self::STRING | self::ARRAY | self::OBJECT,
            $type instanceof TResource, $type instanceof TClosedResource => self::RESOURCE,
            default => -1,
        };
    }
}
