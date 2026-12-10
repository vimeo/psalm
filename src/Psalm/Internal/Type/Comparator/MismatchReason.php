<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function count;

/**
 * Why an entry of an array shape, named by its key, does not fit the container, as the comparator that compared it
 * found it. It holds the types themselves: MismatchReasonPrinter builds the text once an issue is reported.
 *
 * @internal
 * @psalm-immutable
 */
final class MismatchReason
{
    /**
     * @param Atomic $owner the shape that has the key: the container for a key it requires or types differently, the
     *                      input for a key the container does not allow
     * @param ?Union $expected the type of the entry in the container, for MismatchKind::NotContained
     * @param ?Union $provided the type of the entry in the input, for MismatchKind::NotContained
     * @param ?non-empty-list<self> $because the entries of $provided that do not fit $expected, when each of them has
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
    ) {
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
     * The reasons that are in both lists: those of the same key that fail the same way, against the same types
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
                if ($other_reason->name === $reason->name && $other_reason->failsLike($reason)) {
                    $common_reasons[] = $reason;
                    break;
                }
            }
        }

        return count($common_reasons) < count($reasons) || count($common_reasons) < count($other_reasons)
            ? self::amongOthers($common_reasons)
            : $common_reasons;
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
