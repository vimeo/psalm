<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\TypeMismatch;

use Psalm\Codebase;
use Psalm\Internal\Type\Comparator\MismatchKind;
use Psalm\Internal\Type\Comparator\MismatchPart;
use Psalm\Internal\Type\Comparator\MismatchReason;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_slice;
use function count;
use function implode;
use function is_int;
use function usort;

/**
 * Names the parts of a type that do not fit the type expected of it, as the lines that follow the message of the
 * issue
 *
 * @internal
 */
final class MismatchReasonPrinter
{
    private const MAX_LINES = 5;

    /**
     * Compares the two types once more, as the comparison that found the mismatch did, with a result that has the
     * comparators record the parts that do not fit
     *
     * @return ?non-empty-list<MismatchReason> null if the parts that do not fit are not all named
     */
    public static function collect(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_false = true,
    ): ?array {
        $comparison_result = new TypeComparisonResult();
        $comparison_result->mismatch_reasons = [];

        if (UnionTypeComparator::isContainedBy(
            $codebase,
            $input_type,
            $container_type,
            true,
            $ignore_false,
            $comparison_result,
        )) {
            return null;
        }

        return $comparison_result->mismatch_reasons === [] ? null : $comparison_result->mismatch_reasons;
    }

    /**
     * The lines that explain why $input_type does not fit $container_type, to append to the message of an issue
     */
    public static function explain(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_false = true,
    ): string {
        return self::print(self::collect($codebase, $input_type, $container_type, $ignore_false));
    }

    /**
     * Prints the parts that fail in the same way on one line, the lines in the order of MismatchKind's cases, and
     * the parts of a line in the order the type that has them prints them
     *
     * @param ?list<MismatchReason> $reasons
     * @return string a line for each way the parts fail, each after a line break and two spaces
     * @psalm-pure
     */
    public static function print(?array $reasons): string
    {
        if ($reasons === null || $reasons === []) {
            return '';
        }

        /** @var array<string, array{MismatchReason, list<string>}> the first reason of each group and its paths */
        $groups = [];
        $leaves = self::flatten($reasons, []);

        foreach (MismatchKind::cases() as $kind) {
            foreach ($leaves as [$reason, $path]) {
                if ($reason->kind === $kind) {
                    $group_key = $kind->name . ' ' . ($reason->expected?->getId() ?? '')
                        . ' ' . ($reason->provided?->getId() ?? '');

                    $groups[$group_key] ??= [$reason, []];
                    $groups[$group_key][1][] = $path;
                }
            }
        }

        $lines = [];

        foreach ($groups as [$reason, $paths]) {
            $several = count($paths) > 1;
            $paths = implode(', ', $paths);

            $lines[] = match ($reason->kind) {
                MismatchKind::Missing => ($several ? 'keys ' . $paths . ' are' : 'key ' . $paths . ' is') . ' missing',
                MismatchKind::PossiblyUndefined => ($several ? 'keys ' . $paths . ' are' : 'key ' . $paths . ' is')
                    . ' possibly undefined',
                MismatchKind::NotContained => ($several ? 'offsets ' . $paths . ' expect ' : 'offset ' . $paths
                    . ' expects ') . ($reason->expected?->getId() ?? '') . ', ' . ($reason->provided?->getId() ?? '')
                    . ' provided',
                MismatchKind::Unexpected => ($several ? 'extra keys ' : 'extra key ') . $paths,
            };
        }

        $more = count($lines) - self::MAX_LINES;

        if ($more > 0) {
            $lines = array_slice($lines, 0, self::MAX_LINES);
            $lines[] = '…and ' . $more . ' more';
        }

        return "\n  " . implode("\n  ", $lines);
    }

    /**
     * The reasons that name a part without naming its own parts, with their paths. A reason whose part fails by its
     * own parts is replaced by them.
     *
     * @param list<MismatchReason> $reasons
     * @param list<string> $path the segments of the part the reasons are within
     * @return list<array{MismatchReason, string}>
     * @psalm-pure
     */
    private static function flatten(array $reasons, array $path): array
    {
        $leaves = [];

        foreach (self::sort($reasons) as $reason) {
            $part_path = [...$path, self::getSegment($reason)];

            if ($reason->because !== null) {
                $leaves = [...$leaves, ...self::flatten($reason->because, $part_path)];

                continue;
            }

            $leaves[] = [$reason, count($part_path) === 1 ? $part_path[0] : '[' . implode('][', $part_path) . ']'];
        }

        return $leaves;
    }

    /**
     * Puts the reasons of each run of reasons about the parts of one type in the order that type prints its parts
     *
     * @param list<MismatchReason> $reasons
     * @return list<MismatchReason>
     * @psalm-pure
     */
    private static function sort(array $reasons): array
    {
        $sorted = [];
        $run = [];

        foreach ($reasons as $reason) {
            if ($run !== [] && $run[0]->owner !== $reason->owner) {
                usort($run, self::compare(...));
                $sorted = [...$sorted, ...$run];
                $run = [];
            }

            $run[] = $reason;
        }

        usort($run, self::compare(...));

        return [...$sorted, ...$run];
    }

    /**
     * @psalm-pure
     */
    private static function compare(MismatchReason $reason, MismatchReason $other_reason): int
    {
        return self::getOrder($reason) <=> self::getOrder($other_reason);
    }

    /**
     * Where the type that has the part prints it: the offset of a list entry, or the start of the text a shape's id
     * sorts its entries by (`a0: int` before `a: int`), which never compares as a number. The `?` of an optional key
     * never changes the order: it follows the key where `:` would, and both sort after digits, before letters and `_`.
     *
     * @psalm-pure
     */
    private static function getOrder(MismatchReason $reason): int|string
    {
        $owner = $reason->owner;

        if (!$owner instanceof TKeyedArray) {
            return 0;
        }

        if ($owner->is_list && is_int($reason->name)) {
            return $reason->name;
        }

        return $owner->getKeyId($reason->name) . ':';
    }

    /**
     * @psalm-pure
     */
    private static function getSegment(MismatchReason $reason): string
    {
        return match ($reason->part) {
            MismatchPart::Offset => self::getKey($reason->owner, $reason->name),
        };
    }

    /**
     * A key as the shape's id prints it, but a string key it prints bare quoted
     *
     * @psalm-pure
     */
    private static function getKey(Atomic $owner, int|string $name): string
    {
        $key_id = $owner instanceof TKeyedArray ? $owner->getKeyId($name) : (string) $name;

        return $key_id === $name ? '\'' . $key_id . '\'' : $key_id;
    }
}
