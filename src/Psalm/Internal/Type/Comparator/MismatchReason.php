<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Type\Atomic;
use Psalm\Type\Union;

/**
 * Why a part of the input does not fit the container, as the comparator that compared the part found it. It holds
 * the types themselves: MismatchReasonPrinter builds the text once an issue is reported.
 *
 * @internal
 * @psalm-immutable
 */
final class MismatchReason
{
    /**
     * @param Atomic $owner the type that has the part: the container for a part it requires or types differently,
     *                      the input for a part the container does not allow
     * @param ?Union $expected the type of the part in the container, for MismatchKind::NotContained
     * @param ?Union $provided the type of the part in the input, for MismatchKind::NotContained
     * @param ?non-empty-list<self> $because the parts of $provided that do not fit $expected, when each of them has
     *                                       a reason
     */
    public function __construct(
        public readonly MismatchKind $kind,
        public readonly MismatchPart $part,
        public readonly int|string $name,
        public readonly Atomic $owner,
        public readonly ?Union $expected = null,
        public readonly ?Union $provided = null,
        public readonly ?array $because = null,
    ) {
    }

    /**
     * Whether the other reason is a part of the same kind that fails the same way, against the same types: compared
     * as types, since the ids of two types can read the same (a long literal is cut)
     *
     * @psalm-mutation-free
     */
    public function failsLike(self $other): bool
    {
        return $this->kind === $other->kind
            && $this->part === $other->part
            && self::isSameType($this->expected, $other->expected)
            && self::isSameType($this->provided, $other->provided);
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
