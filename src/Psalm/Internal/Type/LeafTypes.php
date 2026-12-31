<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyLowercaseString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\MutableUnion;
use Psalm\Type\Union;

/**
 * @internal
 * @psalm-immutable
 */
final class LeafTypes
{
    /**
     * The atomics with no child type node that no expansion changes. Exact classes, so subclasses
     * (`TGenericObject`, `TTemplateParamClass`, `TEnumCase`, plugin types) are never leaves
     */
    public const LEAF_CLASSES = [
        TArrayKey::class => true,
        TBool::class => true,
        TClosedResource::class => true,
        TFalse::class => true,
        TFloat::class => true,
        TInt::class => true,
        TIntRange::class => true,
        TLiteralFloat::class => true,
        TLiteralInt::class => true,
        TLiteralString::class => true,
        TLowercaseString::class => true,
        TMixed::class => true,
        TNever::class => true,
        TNonEmptyLowercaseString::class => true,
        TNonEmptyMixed::class => true,
        TNonEmptyString::class => true,
        TNonFalsyLowercaseString::class => true,
        TNonFalsyString::class => true,
        TNonspecificLiteralInt::class => true,
        TNonspecificLiteralString::class => true,
        TNull::class => true,
        TNumeric::class => true,
        TNumericString::class => true,
        TObject::class => true,
        TResource::class => true,
        TScalar::class => true,
        TString::class => true,
        TTrue::class => true,
        TVoid::class => true,
    ];

    /**
     * Whether every atomic of the union has no child type node and holds no template or type variable, so a
     * visitor over it only sees the union and its atomics
     *
     * @psalm-pure
     */
    public static function isLeafUnion(Union|MutableUnion $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!isset(self::LEAF_CLASSES[$atomic_type::class])
                && !($atomic_type instanceof TNamedObject
                    && $atomic_type::class === TNamedObject::class
                    && $atomic_type->extra_types === [])
            ) {
                return false;
            }
        }

        return true;
    }
}
