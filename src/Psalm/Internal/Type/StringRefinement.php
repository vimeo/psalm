<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseNumericString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyLowercaseNumericString;
use Psalm\Type\Atomic\TNonFalsyLowercaseString;
use Psalm\Type\Atomic\TNonFalsyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonFalsyNumericString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TSingleLetter;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTraitString;

use function is_numeric;
use function strtolower;

/**
 * The refinements of `string` that the string types are made of: a string type stands for the strings having all of
 * its refinements, so that the intersection of two string types has the refinements of both, and their union the
 * refinements they share.
 *
 * @psalm-immutable
 * @internal
 */
final class StringRefinement
{
    public const NON_EMPTY = 1;
    public const NON_FALSY = 2;
    public const LOWERCASE = 4;
    public const NUMERIC = 8;
    public const LITERAL = 16;

    /**
     * The refinements of a string type, or null for a string type that is not made of refinements, such as a
     * `class-string` or a `callable-string`
     *
     * @psalm-pure
     */
    public static function get(TString $type): ?int
    {
        if ($type instanceof TLiteralString) {
            return self::getOfValue($type->value);
        }

        return match ($type::class) {
            TString::class => 0,
            TNonEmptyString::class => self::NON_EMPTY,
            TNonFalsyString::class => self::NON_EMPTY | self::NON_FALSY,
            TLowercaseString::class => self::LOWERCASE,
            TNonEmptyLowercaseString::class => self::NON_EMPTY | self::LOWERCASE,
            TNonFalsyLowercaseString::class => self::NON_EMPTY | self::NON_FALSY | self::LOWERCASE,
            TNumericString::class => self::NON_EMPTY | self::NUMERIC,
            TNonFalsyNumericString::class => self::NON_EMPTY | self::NON_FALSY | self::NUMERIC,
            TLowercaseNumericString::class => self::NON_EMPTY | self::LOWERCASE | self::NUMERIC,
            TNonFalsyLowercaseNumericString::class => self::NON_EMPTY | self::NON_FALSY | self::LOWERCASE
                | self::NUMERIC,
            TNonspecificLiteralString::class => self::LITERAL,
            TNonEmptyNonspecificLiteralString::class => self::NON_EMPTY | self::LITERAL,
            TNonFalsyNonspecificLiteralString::class => self::NON_EMPTY | self::NON_FALSY | self::LITERAL,
            default => null,
        };
    }

    /**
     * The refinements of a literal string
     *
     * @psalm-pure
     */
    public static function getOfValue(string $value): int
    {
        return self::LITERAL
            | ($value !== '' ? self::NON_EMPTY : 0)
            | ($value !== '' && $value !== '0' ? self::NON_FALSY : 0)
            | (strtolower($value) === $value ? self::LOWERCASE : 0)
            | (is_numeric($value) ? self::NUMERIC : 0);
    }

    /**
     * The non-literal string type of the strings having the given refinements, or null when Psalm has no such type
     *
     * @psalm-pure
     */
    public static function getType(int $refinements, bool $from_docblock = false): ?TString
    {
        // a non-falsy or numeric string is non-empty
        if ($refinements & (self::NON_FALSY | self::NUMERIC)) {
            $refinements |= self::NON_EMPTY;
        }

        return match ($refinements) {
            0 => new TString($from_docblock),
            self::NON_EMPTY => new TNonEmptyString($from_docblock),
            self::NON_EMPTY | self::NON_FALSY => new TNonFalsyString($from_docblock),
            self::LOWERCASE => new TLowercaseString($from_docblock),
            self::NON_EMPTY | self::LOWERCASE => new TNonEmptyLowercaseString($from_docblock),
            self::NON_EMPTY | self::NON_FALSY | self::LOWERCASE => new TNonFalsyLowercaseString($from_docblock),
            self::NON_EMPTY | self::NUMERIC => new TNumericString($from_docblock),
            self::NON_EMPTY | self::NON_FALSY | self::NUMERIC => new TNonFalsyNumericString($from_docblock),
            self::NON_EMPTY | self::LOWERCASE | self::NUMERIC => new TLowercaseNumericString($from_docblock),
            self::NON_EMPTY | self::NON_FALSY | self::LOWERCASE | self::NUMERIC
                => new TNonFalsyLowercaseNumericString($from_docblock),
            self::LITERAL => new TNonspecificLiteralString($from_docblock),
            self::NON_EMPTY | self::LITERAL => new TNonEmptyNonspecificLiteralString($from_docblock),
            self::NON_EMPTY | self::NON_FALSY | self::LITERAL
                => new TNonFalsyNonspecificLiteralString($from_docblock),
            default => null,
        };
    }

    /**
     * The refinements of a string followed by another one: only "" and "0" are falsy, so a non-falsy string or two
     * non-empty ones give a non-falsy string. Two numeric strings may not give one (`1.5` and `2.5`).
     *
     * @psalm-pure
     */
    public static function concat(int $left, int $right): int
    {
        $refinements = (($left | $right) & (self::NON_EMPTY | self::NON_FALSY))
            | ($left & $right & (self::LOWERCASE | self::LITERAL));

        return ($left & $right & self::NON_EMPTY) !== 0 ? $refinements | self::NON_FALSY : $refinements;
    }

    /**
     * The non-literal string type of the strings having both types, or null when either is a literal string or not
     * made of refinements, or when Psalm has no type for the intersection
     *
     * @psalm-pure
     */
    public static function intersect(TString $type_1, TString $type_2): ?TString
    {
        if ($type_1 instanceof TLiteralString || $type_2 instanceof TLiteralString) {
            return null;
        }

        $refinements_1 = self::get($type_1);
        $refinements_2 = self::get($type_2);

        if ($refinements_1 === null || $refinements_2 === null) {
            return null;
        }

        return self::getType($refinements_1 | $refinements_2);
    }

    /**
     * The string type that a string of the first type being asserted to be of the second has, where neither contains
     * the other: the intersection of the refinements, or where Psalm has no type for the intersection of the two,
     * - for a literal string and a lowercase or numeric string, the first type with the refinements of the second
     *   that it can have: a literal string stays one (non-empty or non-falsy if the second type is), and another
     *   string gets the refinements of the literal string except being one
     * - for the name of a class, a callable or a trait (which can be lowercase and a literal, but never numeric) and
     *   a refined string, the name string
     *
     * @psalm-pure
     */
    public static function intersectAsserted(Atomic $type_1, Atomic $type_2): ?TString
    {
        if (!$type_1 instanceof TString || !$type_2 instanceof TString) {
            return null;
        }

        $refined = self::intersect($type_1, $type_2);

        if ($refined !== null) {
            return $refined;
        }

        if (!$type_1 instanceof TLiteralString && !$type_2 instanceof TLiteralString) {
            $refinements_1 = self::get($type_1);
            $refinements_2 = self::get($type_2);

            if ($refinements_1 !== null && $refinements_2 !== null) {
                $refinements = $refinements_1 | $refinements_2;

                if (($refinements_1 & self::LITERAL) === 0) {
                    return self::getType($refinements & ~self::LITERAL);
                }

                if (($refinements & self::NON_FALSY) !== 0) {
                    return new TNonFalsyNonspecificLiteralString();
                }

                return ($refinements & (self::NON_EMPTY | self::NUMERIC)) !== 0
                    ? new TNonEmptyNonspecificLiteralString()
                    : new TNonspecificLiteralString();
            }
        }

        if (self::isNameString($type_2)) {
            [$type_1, $type_2] = [$type_2, $type_1];
        }

        if (!self::isNameString($type_1) || $type_2 instanceof TLiteralString) {
            return null;
        }

        $refinements = self::get($type_2);

        return $refinements !== null
            && ($refinements & (self::LOWERCASE | self::LITERAL)) !== 0
            && !self::isNumeric($type_2)
                ? $type_1
                : null;
    }

    /**
     * e.g. a single letter and lowercase-string are non-empty-lowercase-string, as Psalm has no type for both
     *
     * @psalm-pure
     */
    public static function intersectSingleLetter(Atomic $letter, Atomic $type): ?TString
    {
        if (!$letter instanceof TSingleLetter || !$type instanceof TString || $type instanceof TLiteralString) {
            return null;
        }

        $refinements = self::get($type);

        return $refinements === null ? null : self::getType($refinements | self::NON_EMPTY);
    }

    /**
     * A type containing the values that a decimal-int-string or a non-decimal-int-string shares with another string
     * type when neither contains the other: the decimal-int-string itself (e.g. for a non-falsy-string, still with
     * "0"), or the other type for a non-decimal-int-string (e.g. a numeric-string, still with "1")
     *
     * @psalm-pure
     */
    public static function intersectDecimalIntString(Atomic $type_1_atomic, Atomic $type_2_atomic): ?TString
    {
        if (!$type_1_atomic instanceof TString
            || !$type_2_atomic instanceof TString
            || $type_1_atomic instanceof TLiteralString
            || $type_2_atomic instanceof TLiteralString
        ) {
            return null;
        }

        if ($type_2_atomic instanceof TDecimalIntString || $type_2_atomic instanceof TNonDecimalIntString) {
            [$type_1_atomic, $type_2_atomic] = [$type_2_atomic, $type_1_atomic];
        }

        if ($type_2_atomic instanceof TDecimalIntString || $type_2_atomic instanceof TNonDecimalIntString) {
            // a decimal-int-string and a non-decimal-int-string share no value
            return null;
        }

        if ($type_1_atomic instanceof TNonDecimalIntString) {
            return $type_2_atomic;
        }

        if ($type_1_atomic instanceof TDecimalIntString
            // no class, function or trait name is a decimal int
            && !$type_2_atomic instanceof TClassString
            && !$type_2_atomic instanceof TCallableString
            && !$type_2_atomic instanceof TTraitString
        ) {
            return $type_1_atomic;
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    public static function isNameString(TString $type): bool
    {
        return $type instanceof TCallableString || $type instanceof TClassString || $type instanceof TTraitString;
    }

    /**
     * Whether every string of the type is numeric, which the name of a function, a class or a trait never is
     *
     * @psalm-pure
     */
    public static function isNumeric(TString $type): bool
    {
        return (self::getImplied($type) & self::NUMERIC) !== 0;
    }

    /**
     * The refinements every string of a string type has, for a type not made of refinements
     *
     * @psalm-pure
     */
    public static function getImplied(TString $type): int
    {
        return self::get($type) ?? match (true) {
            // "0", "123" or "-5"
            $type instanceof TDecimalIntString => self::NON_EMPTY | self::LOWERCASE | self::NUMERIC,
            $type instanceof TNumericString => self::NON_EMPTY | self::NUMERIC,
            $type instanceof TNonFalsyString => self::NON_EMPTY | self::NON_FALSY,
            $type instanceof TNonEmptyString => self::NON_EMPTY,
            default => 0,
        };
    }
}
