<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Type\Atomic;
use Psalm\Type\Union;

/**
 * Why a part of a type (an entry of an array shape, a type param, a parameter of a callable…), named by $part and
 * $name, does not fit the container, as the comparator that compared it found it. It holds the types themselves:
 * MismatchReasonPrinter builds the text once an issue is reported.
 *
 * @internal
 * @psalm-immutable
 */
final class MismatchReason
{
    /**
     * @param int|string $name the key of an entry, the template of a type param, the name of a parameter or its
     *                         position from 1
     * @param Atomic $owner the type that has the part: for an entry, the shape that requires it or types it
     *                      differently, or the input shape for a key the container does not allow; for a parameter
     *                      the input callable requires, the container callable, which passes only its own
     * @param ?Union $expected the type of the part in the container, or, for a parameter of a callable, the type the
     *                         input callable takes
     * @param ?Union $provided the type of the part in the input, or, for a parameter of a callable, the type the
     *                         container callable passes
     * @param ?non-empty-list<self> $because the parts of $provided that do not fit $expected, when each of them has
     *                                       a reason
     * @param bool $among_others whether the list of the reason leaves out reasons that only some of the shapes the
     *                           value or the expected type may be give
     */
    public function __construct(
        public readonly MismatchKind $kind,
        public readonly int|string $name,
        public readonly Atomic $owner,
        public readonly ?Union $expected = null,
        public readonly ?Union $provided = null,
        public readonly ?array $because = null,
        public readonly bool $among_others = false,
        public readonly MismatchPart $part = MismatchPart::Offset,
    ) {
    }

    /**
     * The reason the keys (offset 0) or the values (offset 1) of an array or an iterable do not fit
     *
     * @param ?list<self> $because
     * @psalm-pure
     */
    public static function ofKeysOrValues(
        int $offset,
        Atomic $owner,
        Union $expected,
        Union $provided,
        ?array $because = null,
    ): self {
        return new self(
            MismatchKind::NotContained,
            $offset,
            $owner,
            $expected,
            $provided,
            $because === [] ? null : $because,
            false,
            $offset === 0 ? MismatchPart::Keys : MismatchPart::Values,
        );
    }

    /**
     * Whether the reasons, and those within them, are all about keys of array shapes
     *
     * @param list<self> $reasons
     * @psalm-pure
     */
    public static function nameKeysOnly(array $reasons): bool
    {
        foreach ($reasons as $reason) {
            if ($reason->part !== MismatchPart::Offset
                || ($reason->because !== null && !self::nameKeysOnly($reason->because))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The reasons cut down to the keys of array shapes: an entry with other parts within it is named with its types in
     * full. Null if a reason is not about a key.
     *
     * @param list<self> $reasons
     * @return ($reasons is non-empty-list ? ?non-empty-list<self> : ?list<self>)
     * @psalm-pure
     */
    public static function keysOnly(array $reasons): ?array
    {
        $keys_only = [];

        foreach ($reasons as $reason) {
            if ($reason->part !== MismatchPart::Offset) {
                return null;
            }

            $because = $reason->because === null ? null : self::keysOnly($reason->because);

            $keys_only[] = $because === $reason->because
                ? $reason
                : new self(
                    $reason->kind,
                    $reason->name,
                    $reason->owner,
                    $reason->expected,
                    $reason->provided,
                    $because,
                    $reason->among_others,
                    $reason->part,
                );
        }

        return $keys_only;
    }

    /**
     * Whether the other reason fails the same way, against the same types: compared as types, since the ids of two
     * types can read the same (a long literal is cut)
     *
     * @psalm-mutation-free
     */
    public function failsLike(self $other): bool
    {
        return $this->kind === $other->kind
            && self::isSameType($this->expected, $other->expected)
            && self::isSameType($this->provided, $other->provided);
    }

    /**
     * The reasons that are in both lists: those of the same part that fail the same way, against the same types. They
     * are among others: the reasons of either list may not be all of them.
     *
     * @param list<self> $reasons
     * @param list<self> $other_reasons
     * @return list<self>
     * @psalm-pure
     */
    public static function getCommon(array $reasons, array $other_reasons): array
    {
        $common_reasons = [];

        foreach ($reasons as $reason) {
            foreach ($other_reasons as $other_reason) {
                if ($other_reason->part === $reason->part
                    && $other_reason->name === $reason->name
                    && $other_reason->failsLike($reason)
                ) {
                    $common_reasons[] = $reason;
                    break;
                }
            }
        }

        return self::amongOthers($common_reasons);
    }

    /**
     * The reasons, as a list that leaves out others
     *
     * @param list<self> $reasons
     * @return ($reasons is non-empty-list ? non-empty-list<self> : list<self>)
     * @psalm-pure
     */
    public static function amongOthers(array $reasons): array
    {
        $reasons_among_others = [];

        foreach ($reasons as $reason) {
            $reasons_among_others[] = $reason->among_others
                ? $reason
                : new self(
                    $reason->kind,
                    $reason->name,
                    $reason->owner,
                    $reason->expected,
                    $reason->provided,
                    $reason->because,
                    true,
                    $reason->part,
                );
        }

        return $reasons_among_others;
    }

    /**
     * @psalm-pure
     */
    private static function isSameType(?Union $type, ?Union $other_type): bool
    {
        return $type === null || $other_type === null
            ? $type === $other_type
            : $type->equals($other_type, false, false, false);
    }
}
