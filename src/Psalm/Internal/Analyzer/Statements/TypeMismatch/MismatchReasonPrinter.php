<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\TypeMismatch;

use Psalm\Codebase;
use Psalm\Internal\Type\Comparator\MismatchKind;
use Psalm\Internal\Type\Comparator\MismatchReason;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_any;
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

    private const MAX_KEYS_PER_LINE = 5;

    /**
     * The lines that explain why $input_type does not fit $container_type, to append to the message of an issue.
     * Pass the null and false options of the comparison that found the mismatch.
     */
    public static function explain(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_null = true,
        bool $ignore_false = true,
    ): MismatchExplanation {
        // only the comparison of an array shape names a part that does not fit
        if (!array_any(
            $container_type->getAtomicTypes(),
            static fn(Atomic $container_type_part): bool => $container_type_part instanceof TKeyedArray,
        )) {
            return new MismatchExplanation();
        }

        $reasons = self::collect($codebase, $input_type, $container_type, $ignore_null, $ignore_false);

        if ($reasons === null) {
            return new MismatchExplanation();
        }

        [$lines, $names_each_key] = self::getLines($reasons);

        if ($lines === []) {
            return new MismatchExplanation();
        }

        $input_shape = $input_type->isSingleAtomic() ? $input_type->getSingleAtomic() : null;

        return new MismatchExplanation(
            "\n  " . implode("\n  ", $lines),
            $names_each_key
                && !self::leaveOutOthers($reasons)
                && $input_shape instanceof TKeyedArray
                && !$input_shape->isGenericList()
                && !$input_shape->is_callable
                && !$input_shape->hasDisjointMembers()
                ? ($input_shape->is_list ? 'list{…}' : 'array{…}')
                : null,
        );
    }

    /**
     * Whether the reasons, or those of an entry, are only those every shape gives, of several the value or the
     * expected type may be
     *
     * @param list<MismatchReason> $reasons
     * @psalm-pure
     */
    private static function leaveOutOthers(array $reasons): bool
    {
        foreach ($reasons as $reason) {
            if ($reason->among_others || ($reason->because !== null && self::leaveOutOthers($reason->because))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compares the two types once more, as the comparison that found the mismatch did, with a result that has the
     * comparators record the parts that do not fit
     *
     * @return ?non-empty-list<MismatchReason> null if the parts that do not fit are not all named
     */
    private static function collect(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_null,
        bool $ignore_false,
    ): ?array {
        $comparison_result = new TypeComparisonResult();
        $comparison_result->mismatch_reasons = [];

        if (UnionTypeComparator::isContainedBy(
            $codebase,
            $input_type,
            $container_type,
            $ignore_null,
            $ignore_false,
            $comparison_result,
        )) {
            return null;
        }

        return $comparison_result->mismatch_reasons === [] ? null : $comparison_result->mismatch_reasons;
    }

    /**
     * @param ?list<MismatchReason> $reasons
     * @return string a line for each way the keys fail, each after a line break and two spaces
     * @psalm-external-mutation-free
     */
    public static function print(?array $reasons): string
    {
        $lines = self::getLines($reasons)[0];

        return $lines === [] ? '' : "\n  " . implode("\n  ", $lines);
    }

    /**
     * Prints the keys that fail in the same way on one line, the lines in the order of MismatchKind's cases, and the
     * keys of a line in the order the shape that has them prints them
     *
     * @param ?list<MismatchReason> $reasons
     * @return array{list<string>, bool} the lines, and whether they name each key that fails
     * @psalm-external-mutation-free
     */
    private static function getLines(?array $reasons): array
    {
        if ($reasons === null || $reasons === []) {
            return [[], false];
        }

        $leaves = [];
        self::flatten($reasons, '', $leaves);

        /** @var list<array{MismatchReason, non-empty-list<string>}> the first reason of each line and its paths */
        $groups = [];
        /** @var array<string, int> the group of each line, by the line without its keys */
        $groups_by_line = [];

        foreach ($leaves as [$reason, $path]) {
            $expected_id = $reason->expected?->getId();
            $provided_id = $reason->provided?->getId();

            // the ids of two different types can read the same (a long literal is cut): such a line would not say
            // what differs, and the others would not be the whole of the mismatch
            if ($expected_id !== null && $expected_id === $provided_id) {
                return [[], false];
            }

            $line_key = $reason->kind->name . ' ' . ($expected_id ?? '') . ' ' . ($provided_id ?? '');

            if (isset($groups_by_line[$line_key])) {
                $i = $groups_by_line[$line_key];

                // two lines would read the same for keys that fail differently
                if (!$groups[$i][0]->failsLike($reason)) {
                    return [[], false];
                }

                $groups[$i][1][] = $path;

                continue;
            }

            $groups_by_line[$line_key] = count($groups);
            $groups[] = [$reason, [$path]];
        }

        $lines = [];
        $names_each_key = true;

        foreach (MismatchKind::cases() as $kind) {
            foreach ($groups as [$reason, $paths]) {
                if ($reason->kind === $kind) {
                    $lines[] = self::getLine($reason, $paths);
                    $names_each_key = $names_each_key && count($paths) <= self::MAX_KEYS_PER_LINE;
                }
            }
        }

        $more = count($lines) - self::MAX_LINES;

        if ($more > 0) {
            $lines = array_slice($lines, 0, self::MAX_LINES);
            $lines[] = '…and ' . $more . ' more';

            return [$lines, false];
        }

        return [$lines, $names_each_key];
    }

    /**
     * @param non-empty-list<string> $paths the keys that fail as $reason says
     * @psalm-pure
     */
    private static function getLine(MismatchReason $reason, array $paths): string
    {
        $several = count($paths) > 1;
        $more = count($paths) - self::MAX_KEYS_PER_LINE;
        $paths = implode(', ', array_slice($paths, 0, self::MAX_KEYS_PER_LINE))
            . ($more > 0 ? ' and ' . $more . ' more' : '');

        return match ($reason->kind) {
            MismatchKind::Missing => ($several ? 'keys ' . $paths . ' are' : 'key ' . $paths . ' is') . ' missing',
            MismatchKind::PossiblyUndefined => ($several ? 'keys ' . $paths . ' are' : 'key ' . $paths . ' is')
                . ' possibly undefined',
            MismatchKind::NotContained => ($several ? 'offsets ' . $paths . ' expect ' : 'offset ' . $paths
                . ' expects ') . ($reason->expected?->getId() ?? '') . ', ' . ($reason->provided?->getId() ?? '')
                . ' provided',
            MismatchKind::Unexpected => ($several ? 'extra keys ' : 'extra key ') . $paths,
        };
    }

    /**
     * Adds the reasons that name a key without naming the keys within it, with their paths. A reason whose entry fails
     * by the keys within it is replaced by them.
     *
     * @param list<MismatchReason> $reasons
     * @param string $within the path of the entry the reasons are within, `['user']`, or ''
     * @param list<array{MismatchReason, string}> $leaves
     * @psalm-external-mutation-free
     */
    private static function flatten(array $reasons, string $within, array &$leaves): void
    {
        foreach (self::sort($reasons) as $reason) {
            $key = self::getKey($reason->owner, $reason->name);

            if ($reason->because !== null) {
                self::flatten($reason->because, $within . '[' . $key . ']', $leaves);
            } else {
                $leaves[] = [$reason, $within === '' ? $key : $within . '[' . $key . ']'];
            }
        }
    }

    /**
     * Puts the reasons of each run of reasons about the keys of one shape in the order that shape prints its keys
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
     * Where the shape that has the key prints it: the offset of a list entry, or the start of the text a shape's id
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
