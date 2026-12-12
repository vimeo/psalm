<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TTrue;

/**
 * @internal
 * @psalm-immutable
 */
final class AtomicKind
{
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
}
